<?php

namespace App\Exceptions;

use DomainException;

final class FinancialRangeException extends DomainException
{
    public const MESSAGE = 'Financial totals exceed the supported monetary range. Review the selected reporting scope with your accountant.';

    public function __construct()
    {
        // Never include raw amounts, SQL, or private ledger details in this error.
        parent::__construct(self::MESSAGE);
    }
}
