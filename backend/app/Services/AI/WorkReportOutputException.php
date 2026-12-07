<?php

namespace App\Services\AI;

use RuntimeException;

/** Only fixed rule names and structural paths may enter diagnostics, never content. */
final class WorkReportOutputException extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly string $location)
    {
        parent::__construct('AI_INVALID_SCHEMA');
    }
}
