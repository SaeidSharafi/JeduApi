<?php

declare(strict_types=1);

namespace App\Actions\Admin\Enrollment;

use App\Data\Admin\Enrollment\EnrollmentUpdateData;
use App\Enums\EnrollmentStatusEnum;
use App\Models\Enrollment;
use App\Services\Enrollment\EnrollmentAccessState;
use App\Services\Provisioning\ProvisioningAttemptService;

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
        $enrollment->update([
            'access_start_date' => $data->access_start_date,
            'access_end_date'   => $data->access_end_date,
            'notes'             => $data->notes,
        ]);
        $accessDatesChanged = $enrollment->wasChanged(['access_start_date', 'access_end_date']);

        if ($data->reason !== null && $data->reason !== '') {
            $timestamp = now()->format('Y-m-d H:i:s');
            $staffId   = auth('staff')->id();
            $auditNote = "[{$timestamp}] Access dates changed by staff {$staffId}: {$data->reason}";
            $enrollment->update(['notes' => mb_trim(($enrollment->notes ?? '').PHP_EOL.$auditNote)]);
        }

        if ($accessDatesChanged) {
            $requestedStatus = $enrollment->enrollment_status;

            // An extension that grants access now re-opens an expired row; the
            // reconciliation must then re-grant as ACTIVE so the job records the
            // new window instead of skipping it.
            if ($requestedStatus === EnrollmentStatusEnum::EXPIRED
                && $this->accessState->hasEffectiveAccess($enrollment)
            ) {
                $enrollment->update(['enrollment_status' => EnrollmentStatusEnum::ACTIVE]);
                $requestedStatus = EnrollmentStatusEnum::ACTIVE;
            }

            $this->attempts->recordAccessReconciliation(
                $enrollment,
                ['reason'               => $data->reason ?? 'Enrollment access dates changed.',
                    'status'            => $requestedStatus->value,
                    'access_start_date' => $data->access_start_date, 'access_end_date' => $data->access_end_date,
                ],
                auth('staff')->id(),
            );
        }

        return $enrollment->fresh();
    }
}
