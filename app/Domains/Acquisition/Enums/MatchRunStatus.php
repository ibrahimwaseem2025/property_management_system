<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Enums;

/**
 * The run outcome (§2.5.3): every run starts `running`; evaluation either
 * completes (counts written) or fails loudly (the exception rethrows after
 * the header records `failed`).
 */
enum MatchRunStatus: string
{
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
}
