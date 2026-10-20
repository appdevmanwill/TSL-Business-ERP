<?php

namespace App\Exceptions;

use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** Internal control flow: roll back a rendered failure while preserving its validation response. */
final class UnsuccessfulPosting extends RuntimeException
{
    public function __construct(public readonly Response $response)
    {
        parent::__construct('Posting was not completed.');
    }
}
