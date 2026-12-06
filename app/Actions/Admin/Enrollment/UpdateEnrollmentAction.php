<?php

declare(strict_types=1);

namespace App\Actions\Admin\Enrollment;

use App\Data\Admin\Enrollment\EnrollmentUpdateData;
use App\Enums\EnrollmentStatusEnum;
use App\Models\Enrollment;
use App\Services\Enrollment\EnrollmentAccessState;
use App\Services\Provisioning\ProvisioningAttemptService;
use Illuminate\Support\Facades\DB;

final readonly class UpdateEnrollmentAction
{
    public function __construct(
        private ProvisioningAttemptService $attempts,
        private EnrollmentAccessState $accessState,
    ) {}

    /**
     * Execute the action.
     */
    public function handle(Enrollment $enrollment, EnrollmentUpdateData $data): Enrollment
    {
        DB::transaction(function () use ($enrollment, $data): void {
            $current = Enrollment::query()->lockForUpdate()->findOrFail($enrollment->id);
            $current->fill([
                'access_start_date' => $data->access_start_date,
                'access_end_date'   => $data->access_end_date,
                'notes'             => $data->notes,
            ]);
            $accessDatesChanged = $current->isDirty(['access_start_date', 'access_end_date']);
            $staffId            = auth('staff')->id();

            if ($data->reason !== null && $data->reason !== '') {
                $timestamp      = now()->format('Y-m-d H:i:s');
                $auditNote      = "[{$timestamp}] Access dates changed by staff {$staffId}: {$data->reason}";
                $current->notes = mb_trim(($current->notes ?? '').PHP_EOL.$auditNote);
            }

            // A valid future window is active entitlement, even though entry is
            // not permitted yet. Send its dates rather than revoking the grant.
            $requestedStatus = $accessDatesChanged ? $this->accessState->status($current) : null;
            if ($current->enrollment_status === EnrollmentStatusEnum::EXPIRED && $requestedStatus === EnrollmentStatusEnum::ACTIVE) {
                $current->enrollment_status = EnrollmentStatusEnum::ACTIVE;
            }
            $current->save();

            if ($requestedStatus !== null && $current->revocation_status === null) {
                $this->attempts->recordAccessReconciliation($current, [
                    'reason'            => $data->reason ?? 'Enrollment access dates changed.',
                    'status'            => $requestedStatus->value,
                    'access_start_date' => $data->access_start_date,
                    'access_end_date'   => $data->access_end_date,
                ], $staffId);
            }
        });

        return $enrollment->fresh();
    }
}
