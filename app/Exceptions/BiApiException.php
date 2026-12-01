<?php

namespace App\Exceptions;

use RuntimeException;

class BiApiException extends RuntimeException
{
    public function __construct(public readonly string $safeCode, public readonly ?int $httpStatus = null, public readonly ?int $retryAfter = null)
    {
        parent::__construct('BI request failed: '.$safeCode);
    }
}
