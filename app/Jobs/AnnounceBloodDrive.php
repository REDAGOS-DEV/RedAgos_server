<?php

namespace App\Jobs;

use App\Models\MobileEvent;
use App\Service\BloodDriveAnnouncer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tell a centre's donors about a drive it just published, one batch at a time.
 *
 * Dispatched when a drive is created published or a draft is published, so
 * saving the drive returns at once. Each run tells one batch of donors
 * (BloodDriveAnnouncer::BATCH) and queues the next, so no single job comes
 * near the worker's time limit however many donors the centre has.
 *
 * A drive cancelled, deleted or turned back into a draft before its turn is
 * not announced any further.
 */
class AnnounceBloodDrive implements ShouldQueue
{
    use Queueable;

    /**
     * Once only: a second attempt would tell the batch's donors twice.
     */
    public int $tries = 1;

    /**
     * Seconds before a stuck run is killed. Below the queue's retry_after (90).
     */
    public int $timeout = 60;

    /**
     * Create the job for one drive, starting after the donor id given.
     */
    public function __construct(
        public int $driveId,
        public int $afterDonorId = 0
    ) {}

    /**
     * Tell the next batch, then queue the one after it.
     */
    public function handle(BloodDriveAnnouncer $announcer): void
    {
        $drive = MobileEvent::query()->find($this->driveId);

        if ($drive === null || $drive->isCancelled() || ! $drive->isPublished()) {
            return;
        }

        $lastDonorId = $announcer->announceBatch($drive, $this->afterDonorId);

        if ($lastDonorId !== null) {
            self::dispatch($this->driveId, $lastDonorId);
        }
    }
}
