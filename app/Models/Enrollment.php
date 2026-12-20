<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EnrollmentRevocationStatusEnum;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\Product\ProductableEnum;
use App\Enums\ProvisioningOutcomeStatusEnum;
use App\Enums\ProvisioningProviderEnum;
use App\Enums\ProvisioningStatusEnum;
use App\Events\EnrollmentStatusChanged;
use App\Services\Enrollment\ProvisioningPlanResolver;
use Database\Factories\EnrollmentFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

final class Enrollment extends Model
{
    /** @use HasFactory<EnrollmentFactory> */
    use HasFactory;

    protected $hidden = [
        'survey_token',
        'survey_token_digest',
    ];

    protected $attributes
        = [
            'provisioning_plan'   => '{"version":1,"providers":[],"status":"healthy"}',
            'provisioning_status' => 'healthy',
        ];

    protected $fillable
        = [
            'order_id',
            'order_item_id',
            'customer_id',
            'product_delivery_option_id',
            'enrollment_status',
            'access_start_date',
            'access_end_date',
            'provisioning_data',
            'provisioning_plan',
            'provisioning_status',
            'revocation_status',
            'notes',
        ];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function isHistorical(): bool
    {
        return $this->historicalCourse() !== null;
    }

    /** @return array<string, mixed>|null */
    public function historicalCourse(): ?array
    {
        if ($this->product_delivery_option_id !== null) {
            return null;
        }

        $course = $this->orderItem?->product_data_snapshot_json['historical_course'] ?? null;

        return is_array($course) ? $course : null;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    /**
     * @return BelongsTo<ProductDeliveryOption, $this>
     */
    public function productDeliveryOption(): BelongsTo
    {
        return $this->belongsTo(ProductDeliveryOption::class, 'product_delivery_option_id');
    }

    /**
     * @return HasOneThrough<Product, ProductDeliveryOption, $this>
     */
    public function product(): HasOneThrough
    {
        return $this->hasOneThrough(
            Product::class,
            ProductDeliveryOption::class,
            'id', // Foreign key on ProductDeliveryOption table
            'id', // Foreign key on Product table
            'product_delivery_option_id', // Local key on Enrollment table
            'product_id' // Local key on ProductDeliveryOption table
        );
    }

    /** @return HasMany<ProvisioningAttempt, $this> */
    public function provisioningAttempts(): HasMany
    {
        return $this->hasMany(ProvisioningAttempt::class);
    }

    public function hasRequiredProvisioningProviders(): bool
    {
        return ($this->provisioning_plan['providers'] ?? []) !== [];
    }

    public function canRetryProvisioning(): bool
    {
        return $this->dispatchableProviderKeys() !== [];
    }

    /** @return array<int, string> */
    public function dispatchableProviderKeys(): array
    {
        $plan = $this->provisioning_plan;
        if (! is_array($plan) || ! array_key_exists('version', $plan)) {
            $deliveryOption = $this->productDeliveryOption;
            if (! $deliveryOption) {
                return [];
            }
            $plan = app(ProvisioningPlanResolver::class)->resolve($deliveryOption);
        }
        $planned = collect($plan['providers'] ?? [])->pluck('provider')
            ->filter(fn (mixed $key): bool => is_string($key) && ProvisioningProviderEnum::tryFrom($key) !== null)
            ->unique()->values()->all();
        sort($planned, SORT_STRING);

        return $this->provisioning_data === null
            ? $planned
            : array_values(array_intersect($planned, $this->failedProviderKeys()));
    }

    /** @return array<int, string> */
    public function failedProviderKeys(): array
    {
        $providers = data_get($this->provisioning_data, 'providers', []);
        if (! is_array($providers)) {
            return [];
        }
        $keys = [];
        foreach ($providers as $key => $data) {
            if (is_string($key)
                && is_array($data)
                && in_array($data['status'] ?? null, ['failed', 'manual_action_required'], true)
            ) {
                $keys[] = $key;
            }
        }
        sort($keys, SORT_STRING);

        return $keys;
    }

    /**
     * Whether the enrolled product's productable is of the given type.
     */
    public function isOfProductableType(ProductableEnum $type): bool
    {
        if ($this->product_delivery_option_id === null) {
            return $type === ProductableEnum::COURSE && $this->isHistorical();
        }

        return $this->productDeliveryOption?->product?->productable_type === $type->value;
    }

    public function activateIfNoProvisioningRequired(): void
    {
        if (! array_key_exists('version', $this->provisioning_plan ?? [])
            || $this->hasRequiredProvisioningProviders()
        ) {
            return;
        }

        $this->forceFill([
            'provisioning_status' => ProvisioningStatusEnum::HEALTHY,
        ])->save();
    }

    public function hasHealthyProvisioningOutcomes(): bool
    {
        foreach ($this->provisioning_plan['providers'] ?? [] as $provider) {
            $status = data_get($this->provisioning_data, "providers.{$provider['provider']}.status");

            $isReady              = ($provider['readiness'] ?? null) === 'ready';
            $hasSuccessfulOutcome = in_array($status, [
                ProvisioningOutcomeStatusEnum::SUCCESS->value,
                ProvisioningOutcomeStatusEnum::WAIVED->value,
            ], true);

            if (! $isReady || ! $hasSuccessfulOutcome) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether every required external provider access for this Enrollment has
     * been revoked. A never-required revocation (null) is not complete.
     */
    public function isRevocationComplete(): bool
    {
        return $this->revocation_status === EnrollmentRevocationStatusEnum::REVOKED;
    }

    /**
     * Whether a revocation was started but has not yet succeeded.
     */
    public function hasIncompleteRevocation(): bool
    {
        return $this->revocation_status !== null && ! $this->isRevocationComplete();
    }

    protected static function boot(): void
    {
        parent::boot();

        self::creating(function (Enrollment $enrollment): void {
            if (filled($enrollment->survey_token) && filled($enrollment->survey_token_digest)) {
                return;
            }

            $token                           = bin2hex(random_bytes(32));
            $enrollment->survey_token        = $token;
            $enrollment->survey_token_digest = hash('sha256', $token);
        });

        self::saved(function (Enrollment $enrollment): void {
            if ($enrollment->product_delivery_option_id === null) {
                return;
            }

            // Only dispatch when occupancy-relevant data changed. Access dates,
            // notes, provisioning_data and other metadata updates do NOT affect
            // enrolled_count / availability, so dispatching on every save floods
            // the queue with pointless recount + availability jobs.
            if ($enrollment->wasRecentlyCreated
                || $enrollment->wasChanged(['enrollment_status', 'product_delivery_option_id'])
            ) {
                EnrollmentStatusChanged::dispatch($enrollment);
            }
        });

        // No saving guard here: payment grants local entitlement (ACTIVE) and
        // provisioning readiness is owned by provisioning_status, not the
        // lifecycle status. Initial provisioning health is enforced by the
        // canonical ProvisioningAttemptService::resolveEnrollment() and by
        // provisioning diagnostics, not by blocking status transitions.

        self::deleting(function (Enrollment $enrollment): void {
            if ($enrollment->product_delivery_option_id !== null) {
                EnrollmentStatusChanged::dispatch($enrollment);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'enrollment_status'   => EnrollmentStatusEnum::class,
            'access_start_date'   => 'date:Y-m-d',
            'access_end_date'     => 'date:Y-m-d',
            'provisioning_data'   => 'array',
            'provisioning_plan'   => 'array',
            'provisioning_status' => ProvisioningStatusEnum::class,
            'revocation_status'   => EnrollmentRevocationStatusEnum::class,
            'survey_token'        => 'encrypted',
            'created_at'          => 'datetime',
            'updated_at'          => 'datetime',
        ];
    }

    protected function provisioningSummary(): Attribute
    {
        return Attribute::make(
            get: function (): array {
                $providers = $this->dispatchableProviderKeys();

                return [
                    'status'                => $this->provisioning_status,
                    'plan'                  => $this->provisioning_plan,
                    'reconciliation_status' => data_get($this->provisioning_data, 'reconciliation.status'),
                    'retryable'             => $providers !== [],
                    'retryable_providers'   => $providers,
                ];
            },
        );
    }
}
