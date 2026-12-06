<?php

namespace App\Services;

use DomainException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Shared\Date;

/** Bounded source-to-candidate extraction. No accounting service is invoked here. */
class IntakeExtractor
{
    public const NATIVE_SECONDS_PER_BATCH = 24;

    public function extract(string $path, string $extension, ?float $deadline = null, ?array $clientOcr = null): array
    {
        $deadline ??= hrtime(true) / 1e9 + self::NATIVE_SECONDS_PER_BATCH;
        $warnings = ['Extraction is a suggestion. Check every amount, date, supplier, currency and line against the source.'];
        $method = 'Deterministic text parsing';
        $text = '';
        if (in_array($extension, ['xlsx', 'xls', 'csv'], true)) {
            return $this->sheet($path, $extension, $warnings);
        }
        if ($extension === 'docx') {
            app(OfficeArchiveGuard::class)->inspect($path);
            $zip = new \ZipArchive;
            $zip->open($path);
            try {
                $xml = $zip->getFromName('word/document.xml');
            } finally {
                $zip->close();
            }
            if (! $xml || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
                throw new DomainException('DOCX content is missing or unsafe.');
            }
            $dom = new \DOMDocument;
            if (! @$dom->loadXML($xml, LIBXML_NONET)) {
                throw new DomainException('Invalid DOCX XML.');
            }
            $xpath = new \DOMXPath($dom);
            $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
            foreach ($xpath->query('//w:p') as $node) {
                $text .= $node->textContent."\n";
                if (strlen($text) > 60000) {
                    break;
                }
            }
        } elseif ($extension === 'pdf') {
            [$text, $method, $pdfWarnings] = $this->pdf($path, $deadline, $clientOcr);
            $warnings = [...$warnings, ...$pdfWarnings];
        } elseif (in_array($extension, ['png', 'jpg', 'jpeg', 'webp'], true)) {
            $dimensions = @getimagesize($path);
            if (! $dimensions || $dimensions[0] * $dimensions[1] > 20000000) {
                throw new DomainException('Use a readable image no larger than 20 megapixels.');
            }
            try {
                $ocr = app(LocalOcr::class)->recognise($path, $this->timeLeft($deadline));
                $text = $ocr['text'];
                $method = $ocr['method'];
            } catch (DomainException $e) {
                $clientText = $this->sanitizeClientOcrText($clientOcr);
                if ($clientText !== '') {
                    $text = $clientText;
                    $method = 'Browser OCR (Tesseract.js)';
                    $warnings[] = 'Browser OCR read this image in your browser. Verify every extracted value against the retained source.';
                } else {
                    $warnings[] = $e->getMessage();
                    $method = 'Manual review required';
                }
            }
        } elseif ($extension === 'txt') {
            $text = mb_substr(file_get_contents($path), 0, 30000);
        } else {
            throw new DomainException('This source format is not supported.');
        }
        if (strlen($text) > 60000) {
            $text = mb_strcut($text, 0, 60000);
        }
        $warnings[] = 'No numeric OCR confidence is supplied by this adapter. Confidence is unavailable; human review is required.';

        return ['method' => $method, 'text' => $text, 'warnings' => $warnings, 'items' => [$this->textCandidate($text)]];
    }

    private function pdf(string $path, float $deadline, ?array $clientOcr = null): array
    {
        $warnings = [];
        $reader = app(LocalPdfOcr::class);
        $pageCount = null;
        $method = 'Deterministic text parsing';
        try {
            $decoded = app(LocalPdfText::class)->extract($path, perPage: true, timeout: $this->timeLeft($deadline));
            $pages = $decoded['page_texts'];
            $pageCount = $decoded['pages'];
            if ($decoded['truncated']) {
                $warnings[] = 'PDF text extraction reached its review limits. Inspect the complete retained PDF.';
            }
        } catch (\Throwable) {
            $warnings[] = 'Selectable text or the page count could not be read. Review every page of the retained PDF.';
            $pages = array_fill(0, LocalPdfOcr::MAX_PAGES, '');
        }

        $attempts = 0;
        $recognised = [];
        $manual = [];
        $canOcr = null;
        foreach ($pages as $index => $text) {
            if (mb_strlen(trim($text)) >= 30) {
                continue;
            }
            $page = $index + 1;
            $canOcr ??= $reader->available();
            if (! $canOcr || $attempts >= LocalPdfOcr::MAX_PAGES || $deadline <= hrtime(true) / 1e9) {
                $manual[] = $page;

                continue;
            }
            $attempts++;
            try {
                $read = $reader->recognise($path, $page, $deadline);
                if (trim($read['text']) === '') {
                    $manual[] = $page;

                    continue;
                }
                $pages[$index] = $read['text'];
                $recognised[] = $page;
                $method = $read['method'].' · PDF';
            } catch (\Throwable) {
                $manual[] = $page;
                if ($pageCount === null) {
                    break;
                }
            }
        }

        if ($recognised) {
            $warnings[] = 'Local OCR read PDF page(s) '.implode(', ', $recognised).'. Verify the extracted text against the retained PDF.';
        }
        if ($manual) {
            $warnings[] = $pageCount === null
                ? 'Some PDF pages could not be verified by OCR. Enter missing values from the retained PDF.'
                : 'Check PDF page(s) '.implode(', ', $manual).' manually for missing or unreadable text.';
            if ($canOcr === false) {
                $warnings[] = 'PDF OCR is unavailable on this host. It requires a local OCR engine and a PDF rasterizer.';
            } elseif ($attempts >= LocalPdfOcr::MAX_PAGES || $deadline <= hrtime(true) / 1e9) {
                $warnings[] = 'OCR reached its file or batch limit. For a new capture, use fewer files or split a long scan.';
            }
        }
        $text = implode("\n\n", array_filter(array_map('trim', $pages), fn ($text) => $text !== ''));
        $clientText = $this->sanitizeClientOcrText($clientOcr);
        if ($clientText !== '' && ($text === '' || ($canOcr === false && (! empty($clientOcr['ocr_used']) || count($manual) > 0)))) {
            $clientWarnings = [];
            $pagesRead = $this->positivePageList($clientOcr['pages_read'] ?? []);
            $manualPages = $this->positivePageList($clientOcr['manual_pages'] ?? []);
            $pagesTotal = (int) ($clientOcr['pages_total'] ?? 0);
            if ($pagesRead) {
                $clientWarnings[] = 'Browser OCR read PDF page(s) '.implode(', ', $pagesRead).'. Verify every extracted value against the retained PDF.';
            } else {
                $clientWarnings[] = 'Browser PDF reader extracted text from this PDF. Verify every extracted value against the retained PDF.';
            }
            if ($manualPages) {
                $clientWarnings[] = 'Check PDF page(s) '.implode(', ', $manualPages).' manually for missing or unreadable text.';
            }
            if ($pagesTotal > LocalPdfOcr::MAX_PAGES) {
                $clientWarnings[] = 'Browser OCR reached the '.LocalPdfOcr::MAX_PAGES.'-page per-file limit. Check remaining pages manually or split long scans.';
            }
            $clientMethod = ! empty($clientOcr['ocr_used'])
                ? 'Browser OCR (Tesseract.js) · PDF'
                : 'Browser PDF text extraction';

            return [$clientText, $clientMethod, $clientWarnings];
        }
        if (mb_strlen($text) > 30000) {
            $warnings[] = 'The text preview reached its size limit. Verify every page of the retained PDF.';
        }

        return [mb_substr($text, 0, 30000), $text === '' ? 'Manual review required' : $method, $warnings];
    }

    private function sanitizeClientOcrText(?array $clientOcr): string
    {
        if (! is_array($clientOcr) || ! isset($clientOcr['text']) || ! is_string($clientOcr['text'])) {
            return '';
        }
        $clean = str_replace("\0", '', $clientOcr['text']);
        $clean = preg_replace('/\r\n?/', "\n", $clean) ?? $clean;
        $clean = trim($clean);
        if ($clean === '') {
            return '';
        }

        return mb_substr($clean, 0, 30000);
    }

    private function positivePageList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $pages = [];
        foreach ($raw as $value) {
            $num = (int) $value;
            if ($num >= 1 && $num <= 5000) {
                $pages[$num] = $num;
            }
        }
        ksort($pages);

        return array_values($pages);
    }

    private function timeLeft(float $deadline): float
    {
        $remaining = $deadline - hrtime(true) / 1e9;
        if ($remaining <= 0) {
            throw new DomainException('The batch reached the local extraction time limit. The source remains available for manual review.');
        }

        return $remaining;
    }

    private function textCandidate(string $text): array
    {
        $fields = ['vendor' => '', 'reference' => '', 'date' => '', 'due_date' => '', 'currency' => '', 'subtotal' => '', 'tax' => '', 'total' => '', 'description' => '', 'lines' => []];
        $trimmed = trim($text);
        $lines = $trimmed === '' ? [] : array_values(array_filter(array_map('trim', preg_split('/[\r\n]+/u', $trimmed) ?: []), fn ($line) => $line !== ''));
        $fields['vendor'] = mb_substr($lines[0] ?? '', 0, 255);
        foreach (['subtotal' => 'sub[\s-]*total', 'tax' => '(?:vat|tax)', 'total' => '(?:grand\s+total|total(?:\s+due)?)'] as $key => $label) {
            if (preg_match('/(?:^|\n)\s*'.$label.'\s*[:=-]?\s*(?:NGN|USD|GBP|EUR|₦|\$)?\s*([0-9][0-9,]*(?:\.[0-9]{1,2})?)/imu', $text, $m)) {
                $fields[$key] = str_replace(',', '', $m[1]);
            }
        }
        if (preg_match('/\b(NGN|USD|GBP|EUR)\b/u', $text, $m)) {
            $fields['currency'] = $m[1];
        } elseif (str_contains($text, '₦')) {
            $fields['currency'] = 'NGN';
        }
        if (preg_match('/\b(?:invoice|receipt|bill)\s*(?:no\.?|number|#|ref)?\s*[:#-]\s*([A-Z0-9][A-Z0-9\/-]{1,79})/iu', $text, $m)) {
            $fields['reference'] = $m[1];
        }
        if (preg_match('/\b(20[0-9]{2}-[01][0-9]-[0-3][0-9])\b/', $text, $m)) {
            $fields['date'] = $m[1];
        }
        if (preg_match('/due(?:\s+date)?\s*[:=-]?\s*(20[0-9]{2}-[01][0-9]-[0-3][0-9])/iu', $text, $m)) {
            $fields['due_date'] = $m[1];
        }
        $fields['description'] = mb_substr(implode(' ', array_slice($lines, 1, 3)), 0, 255);
        if ($fields['subtotal'] === '' && $fields['total'] !== '' && $fields['tax'] === '') {
            $fields['subtotal'] = $fields['total'];
        }
        if ($fields['subtotal'] !== '') {
            $fields['lines'] = [['description' => $fields['description'] ?: 'Reviewed source item', 'quantity' => '1', 'unit_price' => $fields['subtotal']]];
        }

        return $fields;
    }

    private function sheet(string $path, string $extension, array $warnings): array
    {
        $magic = @file_get_contents($path, false, null, 0, 4);
        $isZip = is_string($magic) && in_array($magic, ["PK\x03\x04", "PK\x05\x06", "PK\x07\x08"], true);
        if ($isZip || $extension === 'xlsx') {
            app(OfficeArchiveGuard::class)->inspect($path);
        }
        $reader = match ($extension) {
            'xlsx' => IOFactory::createReader('Xlsx'),
            'xls' => IOFactory::createReader('Xls'),
            'csv' => new Csv,
            default => throw new DomainException('Unsupported structured intake format.'),
        };
        $reader->setReadDataOnly(false);
        $cells = 0;
        foreach ($reader->listWorksheetInfo($path) as $info) {
            $cells += $info['totalRows'] * $info['totalColumns'];
            if ($info['totalRows'] > 501 || $info['totalColumns'] > 40 || $cells > 20000) {
                throw new DomainException('Split structured intake into at most 500 rows and 40 columns.');
            }
        }
        $book = $reader->load($path);
        $items = [];
        try {
            foreach ($book->getWorksheetIterator() as $sheet) {
                $headers = [];
                foreach ($sheet->getRowIterator(1, 1) as $row) {
                    foreach ($row->getCellIterator() as $cell) {
                        $headers[$cell->getColumn()] = strtolower(trim(str_replace([' ', '-'], '_', (string) $cell->getValue())));
                    }
                }
                for ($r = 2; $r <= $sheet->getHighestDataRow(); $r++) {
                    $fields = ['vendor' => '', 'reference' => '', 'date' => '', 'due_date' => '', 'currency' => '', 'subtotal' => '', 'tax' => '', 'total' => '', 'description' => '', 'lines' => []];
                    $nonempty = false;
                    foreach ($headers as $column => $name) {
                        $cell = $sheet->getCell($column.$r);
                        $value = $cell->getValue();
                        if (! $cell->isFormula() && is_numeric($value) && Date::isDateTime($cell)) {
                            $value = Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
                        }
                        if ($cell->isFormula()) {
                            $warnings[] = 'Formula values are not executed; replace formula cells with reviewed values.';

                            continue;
                        }
                        if ($value !== null && $value !== '') {
                            $nonempty = true;
                        }
                        $key = match ($name) {
                            'supplier','supplier_name','vendor_name' => 'vendor','invoice_no','document_number','invoice_number' => 'reference','invoice_date','transaction_date','booking_date','value_date' => 'date','narration','item','line_description' => 'description','amount' => 'subtotal','credit_amount','money_in','deposit' => 'credit','debit_amount','money_out','withdrawal' => 'debit','transaction_type','direction' => 'suggested_mode',default => $name
                        };
                        if (in_array($key, ['vendor', 'reference', 'date', 'due_date', 'currency', 'subtotal', 'tax', 'total', 'description', 'quantity', 'unit_price', 'credit', 'debit', 'suggested_mode'], true)) {
                            $fields[$key] = mb_substr((string) $value, 0, 255);
                        }
                    }
                    if (! $nonempty) {
                        continue;
                    }
                    // Bank columns suggest direction only. They cannot post or replace the user's reviewed purpose.
                    $credit = $debit = null;
                    foreach (['credit', 'debit'] as $column) {
                        $value = trim(str_replace(',', '', $fields[$column] ?? ''));
                        if ($value !== '' && preg_match('/^\d+(?:\.\d{1,2})?$/D', $value)) {
                            $$column = Money::fromDecimal($value);
                        }
                    }
                    if (($credit ?? 0) > 0 xor ($debit ?? 0) > 0) {
                        $fields['suggested_mode'] = ($credit ?? 0) > 0 ? 'income' : 'expense';
                        if ($fields['subtotal'] === '') {
                            $fields['subtotal'] = Money::toDecimal(max($credit ?? 0, $debit ?? 0));
                        }
                        $warnings[] = 'Bank debit/credit columns suggest a direction only. Verify transfers, loans, capital, tax and settlements before choosing an income/expense draft.';
                    } elseif (($credit ?? 0) > 0 && ($debit ?? 0) > 0) {
                        $warnings[] = 'A row has both debit and credit values. Its amount and purpose need manual review.';
                    }
                    $fields['suggested_mode'] = match (strtolower(trim($fields['suggested_mode'] ?? ''))) {
                        'income', 'credit', 'receipt', 'money in' => 'income',
                        'expense', 'debit', 'payment', 'money out' => 'expense',
                        default => '',
                    };
                    unset($fields['credit'], $fields['debit']);
                    if ($fields['total'] === '' && $fields['subtotal'] !== '' && trim($fields['tax']) === '') {
                        $fields['total'] = $fields['subtotal'];
                    }
                    $fields['lines'] = [['description' => $fields['description'] ?: 'Review imported item', 'quantity' => $fields['quantity'] ?? '1', 'unit_price' => $fields['unit_price'] ?? $fields['subtotal']]];
                    $items[] = $fields;
                    if (count($items) > 500) {
                        throw new DomainException('Split intake into batches of 500 candidates or fewer.');
                    }
                }
            }
        } finally {
            $book->disconnectWorksheets();
        }

        return ['method' => 'Structured rows · formulas not executed', 'text' => 'Headers: vendor, reference, date (YYYY-MM-DD), due_date, currency, subtotal, tax, total, description, quantity, unit_price, transaction_type/direction, debit/money_out and credit/money_in. Each data row is one draft candidate.', 'warnings' => array_values(array_unique($warnings)), 'items' => $items ?: [$this->textCandidate('')]];
    }
}
