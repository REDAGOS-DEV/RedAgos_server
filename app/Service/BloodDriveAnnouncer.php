<?php

namespace App\Service;

use App\Enums\AccountStatus;
use App\Models\MobileEvent;
use App\Models\User;
use App\Notifications\BloodDriveScheduled;
use App\Repository\DonorDirectoryRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Tell a centre's donors about a drive it just scheduled.
 *
 * "A centre's donors" is the Donors page's list (DonorDirectoryRepository):
 * anyone who booked, donated or was registered there, less closed accounts. Without donor locations on file this
 * stands in for "nearby": the centres a donor uses are the ones they can reach.
 *
 * Each donor's own switches decide the channels (BloodDriveScheduled::via), so
 * a donor who turned both off is skipped there. A mailer error is logged,
 * never a reason to fail the scheduling.
 *
 * Runs on the queue (AnnounceBloodDrive), one batch of donors per job, never
 * inside the request that saves the drive: each donor costs several queries
 * (about 7,400 for a centre of 1,230 donors), which outlasted the portal's
 * 30-second wait. The drive was saved but the staff member saw an error, and
 * trying again was refused as a duplicate.
 */
class BloodDriveAnnouncer
{
    public const BATCH = 200;

    public function __construct(
        private readonly DonorDirectoryRepository $donorDirectoryRepository,
        private readonly int $batchSize = self::BATCH
    ) {}

    /**
     * Tell the next batch of the centre's donors, in id order, after the
     * donor id given.
     *
     * @return int|null the last donor id in this batch, or null when there are
     *                  no more donors to tell
     */
    public function announceBatch(MobileEvent $drive, int $afterDonorId = 0): ?int
    {
        if ($drive->event_date->isBefore(Carbon::today())) {
            return null;
        }

        $drive->loadMissing('facility');

        $donors = $this->donorDirectoryRepository
            ->facilityDonorQuery($drive->facility_id)
            ->reorder()
            ->where('users.id', '>', $afterDonorId)
            ->orderBy('users.id')
            ->limit($this->batchSize)
            ->get();

        if ($donors->isEmpty()) {
            return null;
        }

        $recipients = $donors->filter(fn (User $donor): bool => ! in_array(
            $donor->account_status,
            [AccountStatus::Suspended, AccountStatus::Deactivated],
            true
        ));

        try {
            Notification::send($recipients, new BloodDriveScheduled($drive));
        } catch (Throwable $exception) {
            Log::warning('Could not send a blood drive notice.', [
                'mobile_event_id' => $drive->id,
                'exception' => $exception->getMessage(),
            ]);
        }

        return $donors->count() < $this->batchSize ? null : (int) $donors->last()->id;
    }
}
