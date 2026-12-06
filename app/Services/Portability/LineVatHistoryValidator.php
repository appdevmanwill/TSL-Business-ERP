<?php

namespace App\Services\Portability;

use App\Domain\Accounting\SupportedMinor;
use App\Services\Money;
use DomainException;

final class LineVatHistoryValidator
{
    public function check(array $documents, array $lines, array $purchaseCreditBasis = []): void
    {
        $balances = $credits = [];
        foreach ($lines as $ref => $line) {
            $documentRef = $line['business_document_id'];
            $document = $documents[$documentRef];
            $mode = $document['line_vat'] ?? false;
            $vat = $line['metadata']['tax'] ?? null;
            $posting = $line['metadata']['vat_posting'] ?? null;
            if ($mode) {
                if (! in_array($document['type'], ['invoice', 'bill', 'quote', 'proforma'], true)
                    || isset($line['source_line_id'])
                    || ($vat !== null && (! isset($vat['rate'], $vat['version']) || Money::fromDecimal($vat['rate'], 6) < 0 || Money::fromDecimal($vat['rate'], 6) > 1000000))
                    || $line['tax_minor'] !== ($vat === null ? 0 : Money::multiply($line['subtotal_minor'], $vat['rate']))) {
                    throw new DomainException('The recorded per-line VAT does not reconcile to its frozen tax code and amount.');
                }
                if (in_array($document['status'], ['posted', 'paid'], true)) {
                    $this->requirePosting($posting);
                    if (($posting['account_id'] ?? null) !== ($vat['account_id'] ?? null) || isset($posting['prior_credited_minor'])) {
                        throw new DomainException('The source VAT posting does not match the recorded tax control.');
                    }
                    $totals = $balances[$documentRef] ?? [0, 0];
                    $balances[$documentRef] = [
                        SupportedMinor::sum([$totals[0], $posting['base_subtotal_minor']]),
                        SupportedMinor::sum([$totals[1], $posting['base_tax_minor']]),
                    ];
                }

                continue;
            }
            $origin = $documents[$document['source_document_id'] ?? ''] ?? [];
            if (($origin['line_vat'] ?? false) || isset($line['source_line_id'])) {
                $source = $line['source_line_id'] ?? '';
                $original = $lines[$source] ?? [];
                $purchaseBasis = $purchaseCreditBasis[$source] ?? null;
                if ((! ($origin['line_vat'] ?? false) && ! $purchaseBasis) || ! in_array($document['type'], ['sales_credit', 'purchase_credit'], true)
                    || ($original['business_document_id'] ?? null) !== ($document['source_document_id'] ?? null)
                    || $source === $ref || $line['subtotal_minor'] <= 0 || ($purchaseBasis['requires_stock_return'] ?? false)) {
                    throw new DomainException('A VAT credit line must reference its original invoice or bill line.');
                }
                $this->requirePosting($posting);
                $originalPosting = $purchaseBasis['posting'] ?? $original['metadata']['vat_posting'] ?? null;
                $this->requirePosting($originalPosting);
                $prior = $posting['prior_credited_minor'] ?? null;
                $after = is_int($prior) ? SupportedMinor::sum([$prior, $line['subtotal_minor']]) : null;
                if ($after === null || $prior < 0 || $after > $original['subtotal_minor']
                    || ($posting['account_id'] ?? null) !== ($originalPosting['account_id'] ?? null)
                    || $posting['detail_account_id'] !== $originalPosting['detail_account_id']
                    || $vat !== ($original['metadata']['tax'] ?? null)) {
                    throw new DomainException('A VAT credit exceeds or differs from its original posted line.');
                }
                $share = fn (int $amount) => Money::proportion($amount, $after, $original['subtotal_minor']) - Money::proportion($amount, $prior, $original['subtotal_minor']);
                if ($line['tax_minor'] !== $share($original['tax_minor'])
                    || $posting['base_tax_minor'] !== $share($originalPosting['base_tax_minor'])
                    || $posting['base_subtotal_minor'] !== $share($originalPosting['base_subtotal_minor'])) {
                    throw new DomainException('A VAT credit amount does not reconcile to the original posted tax and net amounts.');
                }
                if ($document['status'] === 'posted') {
                    if (isset($credits[$source][$prior])) {
                        throw new DomainException('Posted VAT credits overlap on the same original line.');
                    }
                    $credits[$source][$prior] = $after;
                }
            } elseif ($posting !== null || isset($vat['version'])) {
                throw new DomainException('Recorded VAT line provenance has no per-line VAT document or source.');
            }
        }
        foreach ($balances as $ref => [$net, $tax]) {
            if ($tax !== $documents[$ref]['base_tax_minor'] || SupportedMinor::sum([$net, $tax]) !== $documents[$ref]['base_total_minor']) {
                throw new DomainException('Functional VAT line totals do not reconcile to the posted document.');
            }
        }
        foreach ($credits as $claims) {
            ksort($claims, SORT_NUMERIC);
            $previous = 0;
            foreach ($claims as $before => $after) {
                if ($before !== $previous) {
                    throw new DomainException('The archive is missing a preceding posted credit for an original VAT line.');
                }
                $previous = $after;
            }
        }
    }

    private function requirePosting(mixed $posting): void
    {
        if (! is_array($posting) || ! isset($posting['detail_account_id'])
            || ! is_int($posting['base_subtotal_minor'] ?? null) || ! is_int($posting['base_tax_minor'] ?? null)
            || min($posting['base_subtotal_minor'], $posting['base_tax_minor']) < 0
            || ($posting['base_tax_minor'] > 0 && ! isset($posting['account_id']))) {
            throw new DomainException('A VAT line is missing its recorded accounting amounts or account references.');
        }
    }
}
