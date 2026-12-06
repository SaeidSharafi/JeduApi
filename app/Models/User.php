<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\User\CivilIdTypeEnum;
use App\Enums\User\EducationLevelEnum;
use App\Enums\User\EducationStatusEnum;
use App\Enums\User\GenderEnum;
use App\Helpers\PhoneNumberHelper;
use App\Traits\HasMedia;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Plank\Mediable\Mediable;

final class User extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasMedia;
    use Mediable;
    use Notifiable;

    protected string $guard_name = 'user';

    protected $fillable
        = [
            'first_name',
            'last_name',
            'email',
            'phone',
            'avatar_url',
            'password',
            'is_banned',
            'banned_at',
            'phone2',
            'civil_id',
            'civil_id_type',
            'date_of_birth',
            'father_name',
            'gender',
            'education_level',
            'field_of_study',
            'education_status',
        ];

    protected $hidden
        = [
            'password',
            'remember_token',
        ];

    public function hasSetPassword(): bool
    {
        return ! is_null($this->password);
    }

    /**
     * @return HasOne<Teacher, $this>
     */
    public function teacherData(): HasOne
    {
        return $this->hasOne(Teacher::class);
    }

    /**
     * @return HasMany<Enrollment, $this>
     */
    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class, 'customer_id');
    }

    /**
     * @return HasOne<Wallet, $this>
     */
    public function wallet(): HasOne
    {
        return $this->hasOne(Wallet::class);
    }

    /**
     * @return HasOne<Cart, $this>
     */
    public function cart(): HasOne
    {
        return $this->hasOne(Cart::class);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'customer_id');
    }

    /**
     * @return HasMany<UserDevice, $this>
     */
    public function devices(): HasMany
    {
        return $this->hasMany(UserDevice::class);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'customer_id');
    }

    /**
     * @return HasMany<ProviderIdentity, $this>
     */
    public function providerIdentities(): HasMany
    {
        return $this->hasMany(ProviderIdentity::class);
    }

    public function profileCompleted(): bool
    {
        return $this->first_name    !== null
            && $this->last_name     !== null
            && $this->email         !== null
            && $this->civil_id      !== null
            && $this->civil_id_type !== null
            && $this->date_of_birth !== null
            && $this->father_name   !== null;
    }

    public function routeNotificationForSms(mixed $notification): string
    {
        return $this->phone;
    }

    protected static function boot(): void
    {
        parent::boot();
        self::creating(function ($model): void {
            $model->uuid = (string) Str::uuid7();
        });

        self::created(function ($model): void {
            // Automatically create a wallet for new users
            $model->wallet()->create([
                'balance'      => 0,
                'gift_balance' => 0,
                'status'       => \App\Enums\Wallet\WalletStatusEnum::ACTIVE,
            ]);
        });
    }

    protected function casts(): array
    {
        return [
            'phone_verified_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'password'          => 'hashed',
            'is_banned'         => 'boolean',
            'banned_at'         => 'datetime',
            'date_of_birth'     => 'date:Y-m-d',
            'created_at'        => 'datetime',
            'updated_at'        => 'datetime',
            'education_level'   => EducationLevelEnum::class,
            'education_status'  => EducationStatusEnum::class,
            'gender'            => GenderEnum::class,
            'civil_id_type'     => CivilIdTypeEnum::class,
        ];
    }

    /** @return Attribute<never, ?string> */
    protected function phone(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value): ?string => $value === null ? null : PhoneNumberHelper::normalize($value),
        );
    }

    /**
     * Civil IDs are stored in a stable presentation form: surrounding
     * whitespace is dropped and ASCII letters are uppercased. Passport
     * numbers are case-insensitive by rule, so storing the submitted case
     * would otherwise make the same document look like two values.
     *
     * @return Attribute<never, ?string>
     */
    protected function civilId(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value): ?string => $value === null ? null : mb_strtoupper(mb_trim($value)),
        );
    }

    /** @return Attribute<string, never> */
    protected function fullName(): Attribute
    {
        return Attribute::make(
            get: fn (): string => mb_trim(implode(' ', array_filter([$this->first_name, $this->last_name]))),
        );
    }

    /** @return Attribute<bool, never> */
    protected function isProfileCompleted(): Attribute
    {
        return Attribute::make(
            get: fn (): bool => $this->profileCompleted(),
        );
    }

    /** @return Attribute<bool, never> */
    protected function isTeacher(): Attribute
    {
        return Attribute::make(
            get: fn (): bool => $this->teacherData !== null,
        );
    }
}
