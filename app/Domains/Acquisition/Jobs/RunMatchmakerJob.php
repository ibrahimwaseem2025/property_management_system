<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Jobs;

use App\Domains\Acquisition\Enums\MatchRunTrigger;
use App\Domains\Acquisition\Services\MatchmakerService;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * RunMatchmakerJob — the queued wrapper around MatchmakerService (roadmap
 * R4). The service marks its run header `failed` before rethrowing, so a
 * Horizon failure leaves the traceability header consistent; retries are
 * Horizon's business (the default queue configuration).
 */
class RunMatchmakerJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * The number of times the job may be attempted before the run header's
     * failed state is treated as final (the service re-marks it per try).
     */
    public int $tries = 3;

    public function __construct(
        public readonly ClientProfile $client,
        public readonly MatchRunTrigger $trigger,
        public readonly ?User $staff = null,
    ) {}

    /**
     * @throws Throwable (the run header records `failed` first)
     */
    public function handle(MatchmakerService $service): void
    {
        $service->run($this->client, $this->trigger, $this->staff);
    }
}
