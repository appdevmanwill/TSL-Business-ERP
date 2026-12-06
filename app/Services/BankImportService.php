<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class BankImportService
{
    public function import(BankAccount $account, UploadedFile $file): array
    {
        if (! $account->active) {
            throw new DomainException('Bank account is inactive.');
        }
        $extension = strtolower($file->getClientOriginalExtension());
        $rows = match ($extension) {
            'csv' => $this->csv($file->getRealPath()),
            'qif' => $this->qif($file->getRealPath()),
            'ofx', 'qfx', 'qbo' => $this->ofx($file->getRealPath()),
            default => throw new DomainException('Use CSV, QIF, OFX, QFX or QBO statements.'),
        };
        if (! $rows || count($rows) > 20000) {
            throw new DomainException('Statement must contain between one and 20,000 transactions.');
        }

        return DB::transaction(function () use ($account, $rows, $extension) {
            $account = BankAccount::lockForUpdate()->findOrFail($account->id);
            if (! $account->active) {
                throw new DomainException('Bank account is inactive.');
            }
            $imported = $duplicates = 0;
            $occurrences = [];
            foreach ($rows as $row) {
                if (isset($row['currency']) && $row['currency'] !== $account->currency) {
                    throw new DomainException('The statement declares a different currency from this bank profile.');
                }
                $row['date'] = $this->date($row['date']);
                if ($row['amount_minor'] === 0) {
                    throw new DomainException('Zero-value statement rows require source correction.');
                }
                $identity = json_encode([$account->id, $row['date'], $row['description'], $row['reference'] ?? '', $row['amount_minor']], JSON_THROW_ON_ERROR);
                $occurrence = ($occurrences[$identity] ?? 0) + 1;
                $occurrences[$identity] = $occurrence;
                $hash = hash('sha256', $identity.'|occurrence:'.$occurrence);
                if (BankTransaction::where('source_hash', $hash)->exists()) {
                    $duplicates++;

                    continue;
                }
                BankTransaction::create(['bank_account_id' => $account->id, 'transaction_date' => $row['date'], 'description' => $row['description'], 'reference' => $row['reference'] ?? null, 'amount_minor' => $row['amount_minor'], 'currency' => $account->currency, 'source' => $extension, 'source_hash' => $hash, 'status' => 'unmatched']);
                $imported++;
            }

            return ['imported' => $imported, 'duplicates' => $duplicates, 'format' => $extension];
        });
    }

    private function date(string $value): string
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) || ! checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            throw new DomainException('Use valid ISO dates (YYYY-MM-DD) in statement files.');
        }

        return $value;
    }

    private function csv(string $path): array
    {
        $handle = fopen($path, 'r');
        try {
            $header = fgetcsv($handle, escape: '');
            if (! $header) {
                throw new DomainException('CSV header missing.');
            }
            $header = array_map(fn ($value) => strtolower(trim(ltrim((string) $value, "\xEF\xBB\xBF"))), $header);
            if (count(array_unique($header)) !== count($header) || (! in_array('date', $header) && ! in_array('transaction date', $header)) || (! in_array('amount', $header) && ! in_array('debit', $header) && ! in_array('credit', $header))) {
                throw new DomainException('CSV requires unique headers including date and amount, or debit/credit.');
            }
            $rows = [];
            while (($row = fgetcsv($handle, escape: '')) !== false) {
                if ($row === [null]) {
                    continue;
                }
                if (count($row) !== count($header) || count($rows) >= 20000) {
                    throw new DomainException('CSV row width or statement size is invalid.');
                }
                $data = array_combine($header, $row);
                $amount = isset($data['amount']) ? Money::fromDecimal($data['amount']) : Money::fromDecimal(($data['credit'] ?? '') === '' ? 0 : $data['credit']) - Money::fromDecimal(($data['debit'] ?? '') === '' ? 0 : $data['debit']);
                $currency = strtoupper(trim($data['currency'] ?? ''));
                $rows[] = ['date' => $data['date'] ?? $data['transaction date'], 'description' => mb_substr($data['description'] ?? $data['narration'] ?? 'Bank transaction', 0, 255), 'reference' => mb_substr($data['reference'] ?? '', 0, 255), 'amount_minor' => $amount, 'currency' => $currency !== '' ? $currency : null];
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    private function qif(string $path): array
    {
        $current = $rows = [];
        foreach (preg_split('/\R/', file_get_contents($path)) as $line) {
            if ($line === '^') {
                if (! isset($current['D'], $current['T'])) {
                    throw new DomainException('QIF date or amount missing.');
                }
                $rows[] = ['date' => $current['D'], 'description' => mb_substr($current['P'] ?? $current['M'] ?? 'QIF', 0, 255), 'reference' => $current['N'] ?? null, 'amount_minor' => Money::fromDecimal($current['T'])];
                $current = [];
            } elseif ($line !== '' && ! str_starts_with($line, '!')) {
                $current[$line[0]] = substr($line, 1);
            }
        }
        if ($current) {
            throw new DomainException('QIF final transaction is incomplete; every record must end with a caret.');
        }

        return $rows;
    }

    private function ofx(string $path): array
    {
        $rows = [];
        $contents = file_get_contents($path);
        preg_match_all('/<CURDEF>\s*([A-Z]{3})(?=[\s<]|$)/i', $contents, $defaults);
        $currencies = array_unique(array_map('strtoupper', $defaults[1]));
        if (count($currencies) > 1) {
            throw new DomainException('Import one statement currency at a time.');
        }
        $currency = reset($currencies) ?: null;
        preg_match_all('/<STMTTRN>(.*?)(?:<\/STMTTRN>|(?=<STMTTRN>|<\/BANKTRANLIST>))/is', $contents, $matches);
        foreach ($matches[1] as $block) {
            $get = fn ($tag) => preg_match('/<'.$tag.'>([^<\r\n]+)/i', $block, $match) ? trim($match[1]) : null;
            $date = $get('DTPOSTED');
            $amount = $get('TRNAMT');
            if (! $date || $amount === null || ! preg_match('/^\d{8}/', $date)) {
                throw new DomainException('OFX transaction date or amount invalid.');
            }
            $iso = substr($date, 0, 4).'-'.substr($date, 4, 2).'-'.substr($date, 6, 2);
            $rows[] = ['date' => $iso, 'description' => mb_substr(trim(($get('NAME') ?? '').' '.($get('MEMO') ?? '')) ?: 'OFX', 0, 255), 'reference' => $get('FITID'), 'amount_minor' => Money::fromDecimal($amount), 'currency' => $currency];
        }

        return $rows;
    }
}
