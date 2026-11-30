<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\Settings;

use App\Contracts\ApiResponseInterface;
use App\Data\Admin\Settings\Sms\SmsLogData;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\SmsLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * @group Admin - Settings Management
 *
 * @authenticated
 */
final class SmsLogController extends Controller
{
    /**
     * List outbound SMS attempts.
     *
     * Supports filtering by type, status, provider, mechanism, recipient and a
     * sent-at date range. A skipped attempt has `status = 0` and its cause in
     * `data.reason`.
     */
    public function index(Request $request): ApiResponseInterface
    {
        Gate::authorize('viewAny', Setting::class);

        $filters = $request->validate([
            'type'      => ['nullable', 'string', 'max:64'],
            'status'    => ['nullable', 'integer'],
            'provider'  => ['nullable', 'string', 'max:64'],
            'mechanism' => ['nullable', 'string', 'max:32'],
            'to'        => ['nullable', 'string', 'max:32'],
            'from_date' => ['nullable', 'date'],
            'to_date'   => ['nullable', 'date'],
            'per_page'  => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $logs = SmsLog::query()
            ->when($filters['type'] ?? null, fn (Builder $query, string $type): Builder => $query->where('type', $type))
            ->when($filters['status'] ?? null, fn (Builder $query, int $status): Builder => $query->where('status', $status))
            ->when($filters['provider'] ?? null, fn (Builder $query, string $provider): Builder => $query->where('provider', $provider))
            ->when($filters['mechanism'] ?? null, fn (Builder $query, string $mechanism): Builder => $query->where('mechanism', $mechanism))
            ->when($filters['to'] ?? null, fn (Builder $query, string $to): Builder => $query->whereJsonContains('to', $to))
            ->when($filters['from_date'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('sent_at', '>=', $date))
            ->when($filters['to_date'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('sent_at', '<=', $date))
            ->latest('id')
            ->paginate($filters['per_page'] ?? 25)
            ->withQueryString();

        return apiResponse()->success($logs->through(SmsLogData::fromModel(...)));
    }
}
