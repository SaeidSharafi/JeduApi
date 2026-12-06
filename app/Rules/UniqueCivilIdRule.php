<?php

declare(strict_types=1);

namespace App\Rules;

use App\Enums\User\CivilIdTypeEnum;
use App\Helpers\CanonicalCivilId;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;

final class UniqueCivilIdRule implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    private array $data = [];

    public function __construct(private readonly ?int $userId = null) {}

    /**
     * Set the data under validation.
     * This method is automatically called by Laravel.
     */
    /**
     * @param  array<string, mixed>  $data
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    /**
     * Run the validation rule.
     *
     * @param  Closure(string): \Illuminate\Translation\PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $idTypeInput = $this->data['civil_id_type'] ?? null;

        if (! is_string($idTypeInput) || ! is_string($value) || $value === '') {
            // This rule shouldn't run if the type is missing.
            // The 'required' rule on id_type should catch this, but this makes our rule robust.
            return;
        }

        $idTypeEnum = CivilIdTypeEnum::tryFrom($idTypeInput);
        if (is_null($idTypeEnum)) {
            // The id_type value was invalid (e.g., 'invalid_type').
            // The Enum rule on id_type will catch this, but again, we are being safe.
            return;
        }

        $userId = null;
        if ($this->userId) {
            $userId = $this->userId;
        }

        $routeUser = request()->route()?->parameter('user');

        if ($userId === null && $routeUser instanceof User) {
            $userId = (int) $routeUser->getKey();
        } elseif ($userId === null && is_string($routeUser) && ctype_digit($routeUser)) {
            $userId = (int) $routeUser;
        }

        $query = User::query()
            ->whereNotNull('civil_id')
            ->where('civil_id_type', $idTypeEnum->value)
            ->when($userId, fn ($query) => $query->whereNot('id', $userId));

        // PostgreSQL has the jedu_canonical_civil_id expression index. Other
        // supported drivers have no such function, so fall back to comparing
        // the normalized values in PHP rather than emitting a failing SQL call.
        $normalized = CanonicalCivilId::normalize($value);
        $duplicate  = DB::getDriverName() === 'pgsql'
            ? (clone $query)->whereRaw('jedu_canonical_civil_id(civil_id) = ?', [$normalized])->exists()
            : $query->pluck('civil_id')->contains(
                static fn (string $existing): bool => CanonicalCivilId::normalize($existing) === $normalized
            );

        if ($duplicate) {
            $fail(__('validation.unique', ['attribute' => __('validation.attributes.civil_id')]));
        }

    }
}
