<?php

namespace App\Exceptions;

final class WarmupSubmissionBlocked extends PilotSubmissionBlocked
{
    public function __construct(
        public readonly string $reason,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($reason);
    }
}
