<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\User\GenderEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Plank\Mediable\Media;
use Plank\Mediable\Mediable;

/**
 * @method Collection<string, Collection<int, Media>> getAllMediaByTag()
 */
final class Teacher extends Model
{
    /** @use HasFactory<\Database\Factories\TeacherFactory> */
    use HasFactory;

    use Mediable;

    protected $fillable
        = [
            'uuid',
            'first_name',
            'last_name',
            'bio',
            'title',
            'avatar_url',
            'rate',
            'email',
            'phone',
            'gender',
            'birth_date',
            'social_links',
            'user_id',
        ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsToMany<ProductDeliveryOption, $this>
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(ProductDeliveryOption::class);
    }

    protected static function boot(): void
    {
        parent::boot();

        self::creating(function ($model): void {
            if (! $model->uuid) {
                $model->uuid = Str::uuid7();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'social_links' => 'json',
            'rate'         => 'float',
            'gender'       => GenderEnum::class,
            'birth_date'   => 'date:Y-m-d',
            'created_at'   => 'date',
            'updated_at'   => 'date',
        ];
    }
}
