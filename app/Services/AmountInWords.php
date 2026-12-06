<?php

namespace App\Services;

use DomainException;

/** Deterministic English wording for the engine's supported two-decimal currencies. */
final class AmountInWords
{
    private const CURRENCIES = [
        'NGN' => ['Naira', 'Kobo'], 'USD' => ['US Dollars', 'Cents'], 'GBP' => ['Pounds Sterling', 'Pence'],
        'EUR' => ['Euros', 'Cents'], 'CAD' => ['Canadian Dollars', 'Cents'], 'AUD' => ['Australian Dollars', 'Cents'],
        'GHS' => ['Ghana Cedis', 'Pesewas'], 'ZAR' => ['Rand', 'Cents'], 'KES' => ['Kenyan Shillings', 'Cents'],
        'EGP' => ['Egyptian Pounds', 'Piastres'], 'CHF' => ['Swiss Francs', 'Centimes'],
    ];

    public function format(int $minor, string $currency): string
    {
        if ($minor < 0 || $minor > Money::MAX_MINOR || ! isset(self::CURRENCIES[$currency])) {
            throw new DomainException('Amount wording requires a supported nonnegative two-decimal amount.');
        }
        [$major, $fraction] = self::CURRENCIES[$currency];

        return $this->integer(intdiv($minor, 100)).' '.$major
            .($minor % 100 ? ' and '.$this->integer($minor % 100).' '.$fraction : '').' Only';
    }

    private function integer(int $number): string
    {
        $small = ['Zero', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten',
            'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        if ($number < 20) {
            return $small[$number];
        }
        if ($number < 100) {
            return ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'][intdiv($number, 10)]
                .($number % 10 ? '-'.$small[$number % 10] : '');
        }
        foreach ([1000000000000 => 'Trillion', 1000000000 => 'Billion', 1000000 => 'Million', 1000 => 'Thousand', 100 => 'Hundred'] as $scale => $label) {
            if ($number >= $scale) {
                return $this->integer(intdiv($number, $scale)).' '.$label
                    .($number % $scale ? ($scale === 100 ? ' and ' : ' ').$this->integer($number % $scale) : '');
            }
        }
        throw new DomainException('Unsupported amount wording.');
    }
}
