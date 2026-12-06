<?php

declare(strict_types=1);

namespace App\Actions\Admin\ImportExport;

use App\Data\Provisioning\ProviderIdentityData;
use App\Enums\ImportExport\ImportRunStatusEnum;
use App\Enums\ImportExport\ProviderOutcomeStatusEnum;
use App\Enums\ImportExport\UserProvisioningProviderEnum;
use App\Enums\ProviderKeySourceEnum;
use App\Exceptions\Integrations\RecoverableProvisioningException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Models\User;
use App\Services\ImportExport\UserProviderRegistry;
use App\Services\Provisioning\ProviderIdentityService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class ProvisionImportUserAction
{
    public const int MAX_ATTEMPTS = 3;

    public function __construct(
        private UserProviderRegistry $providers,
        private ProviderIdentityService $identities,
    ) {}

    public function handle(int $rowId, UserProvisioningProviderEnum $provider): void
    {
        $row            = ImportRunRow::query()->findOrFail($rowId);
        $idempotencyKey = 'import-user:'.$row->local_resource_id.':'.$provider->value;
        Cache::lock($idempotencyKey, 75)->block(2, function () use ($row, $provider, $idempotencyKey): void {
            $row->refresh();
            if (! $row->is_valid || $row->importRun->approved_at === null || ! (ProviderOutcomeStatusEnum::tryFrom($row->providers[$provider->value]['status'] ?? '')?->isPending() ?? false)) {
                return;
            }
            $user    = User::query()->findOrFail($row->local_resource_id);
            $account = $this->identities->record($user, $provider->value, null, null, $idempotencyKey);
            $adapter = $this->providers->resolve($provider);
            if (in_array($account->status, ['processing', 'ambiguous'], true) && ! $adapter->canReplay()) {
                $this->record($row, $provider, 'failed', __('imports.provider_results.manual_verification'));

                return;
            }
            // An import replay must not trust the local success marker when a
            // known Moodle account can be verified by its numeric ID.
            $needsProvider = $account->status !== 'succeeded'
                || ($provider === UserProvisioningProviderEnum::MOODLE && $account->external_id !== null);
            if ($needsProvider && ($row->providers[$provider->value]['attempts'] ?? 0) >= self::MAX_ATTEMPTS) {
                $this->record($row, $provider, $adapter->canReplay() ? 'retryable_failed' : 'failed', __('imports.provider_results.failed'));

                return;
            }
            if ($account->key !== null) {
                try {
                    $expectedKey = $adapter->expectedKey($user);
                } catch (UnrecoverableProvisioningException) {
                    $this->identities->record($user, $provider->value, null, 'failed');
                    $this->record($row, $provider, 'failed', __('imports.provider_results.manual_verification'));

                    return;
                }
                if ($expectedKey !== null && $account->key !== $expectedKey) {
                    // The recorded key and today's derivation disagree, so the
                    // provider would address a second account. Stop and let staff
                    // reconcile it instead of overwriting the recorded identity.
                    $this->identities->record($user, $provider->value, null, 'failed');
                    $this->record($row, $provider, 'failed', __('imports.provider_results.manual_verification'));

                    return;
                }
            }
            $this->record($row, $provider, 'processing', null, true);
            if ($needsProvider) {
                $this->identities->record($user, $provider->value, null, 'processing');
                try {
                    $recorded = $provider === UserProvisioningProviderEnum::MOODLE && ($account->key !== null || $account->external_id !== null)
                        ? new ProviderIdentityData($account->key, $account->external_id, $account->key_source ?? ProviderKeySourceEnum::DERIVED)
                        : null;
                    $identity = $adapter->ensureUser($user, $recorded);
                    $this->identities->record($user, $provider->value, $identity, 'succeeded');
                } catch (Throwable $exception) {
                    if ($exception instanceof UnrecoverableProvisioningException && ($exception->metaData['identity_drift'] ?? false)) {
                        $this->identities->record($user, $provider->value, null, 'failed');
                        $this->record($row, $provider, 'failed', __('imports.provider_results.manual_verification'));

                        return;
                    }
                    $transient = $exception instanceof RecoverableProvisioningException || $exception instanceof ConnectionException;
                    $retryable = $transient              && $adapter->canReplay();
                    $ambiguous = ! $adapter->canReplay() && (! ($exception instanceof UnrecoverableProvisioningException) || ($exception->metaData['ambiguous_outcome'] ?? false));
                    $this->identities->record($user, $provider->value, null, $ambiguous ? 'ambiguous' : 'pending');
                    if ($retryable && $row->providers[$provider->value]['attempts'] < self::MAX_ATTEMPTS) {
                        $this->record($row, $provider, 'queued', __('imports.provider_results.retrying'));

                        throw $exception;
                    }
                    $this->record($row, $provider, $retryable ? 'retryable_failed' : 'failed',
                        __($ambiguous ? 'imports.provider_results.manual_verification' : 'imports.provider_results.failed'));

                    return;
                }
            }
            $this->record($row, $provider, 'succeeded', null);
        });
    }

    public function fail(int $rowId, UserProvisioningProviderEnum $provider, ?Throwable $exception = null): void
    {
        $row = ImportRunRow::query()->find($rowId);
        if ($row === null) {
            return;
        }
        DB::transaction(function () use ($row, $provider, $exception): void {
            ImportRun::query()->lockForUpdate()->findOrFail($row->import_run_id);
            $row->refresh();
            if (! (ProviderOutcomeStatusEnum::tryFrom($row->providers[$provider->value]['status'] ?? '')?->isPending() ?? false)) {
                return;
            }
            $retryable = $this->providers->resolve($provider)->canReplay()
                && ($exception instanceof RecoverableProvisioningException
                    || $exception instanceof ConnectionException
                    || $exception instanceof MaxAttemptsExceededException
                    || $exception instanceof LockTimeoutException);
            $this->record($row, $provider, $retryable ? 'retryable_failed' : 'failed', __('imports.provider_results.failed'));
        });
    }

    private function record(ImportRunRow $row, UserProvisioningProviderEnum $provider, string $status, ?string $message, bool $incrementAttempts = false): void
    {
        DB::transaction(function () use ($row, $provider, $status, $message, $incrementAttempts): void {
            $run = ImportRun::query()->lockForUpdate()->findOrFail($row->import_run_id);
            $row->refresh();
            $outcomes                   = $row->providers;
            $outcomes[$provider->value] = ['status' => $status, 'message' => $message, 'attempts' => ($outcomes[$provider->value]['attempts'] ?? 0) + (int) $incrementAttempts];
            $row->update(['providers' => $outcomes]);
            $pending = $failed = false;
            foreach ($run->rows()->pluck('providers') as $providerOutcomes) {
                foreach ($providerOutcomes ?? [] as $outcome) {
                    $pending = $pending || ProviderOutcomeStatusEnum::from($outcome['status'])->isPending();
                    $failed  = $failed  || ProviderOutcomeStatusEnum::from($outcome['status'])->isFailure();
                }
            }
            $status = $pending ? ImportRunStatusEnum::PROCESSING : ($failed ? ImportRunStatusEnum::COMPLETED_WITH_PROVIDER_FAILURES : ImportRunStatusEnum::COMPLETED);
            $run->update([
                'status'               => $status,
                'artifacts_expires_at' => $run->status === ImportRunStatusEnum::PROCESSING && $status !== ImportRunStatusEnum::PROCESSING
                    ? now()->addHours((int) config('import-export.retention_hours', 24))
                    : $run->artifacts_expires_at,
            ]);
        });
    }
}
