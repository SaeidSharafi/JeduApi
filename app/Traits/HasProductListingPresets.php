<?php

declare(strict_types=1);

namespace App\Traits;

use App\Enums\Content\PublicationStatusEnum;
use App\Enums\MediaTagEnum;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;

trait HasProductListingPresets
{
    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    #[Scope]
    protected function forListing(Builder $query): Builder
    {
        return $query->with([
            'vendor:id,name,logo_url',
            'categories:id,name,slug',
            'productDeliveryOptions' => function ($query): void {
                $query->where('status', PublicationStatusEnum::PUBLISHED)
                    ->with([
                        'productDeliveryOptionDiscountPrice',
                        'teachers:id,first_name,last_name,gender,uuid,avatar_url,rate,title,bio',
                    ]);
            },
            'productable' => function (MorphTo $productable): void {
                $productable->withMediaAndVariants([MediaTagEnum::MAIN->value]);
            },
        ]);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    #[Scope]
    protected function forDetail(Builder $query): Builder
    {
        return $query->with([
            'vendor:id,name,logo_url',
            'categories:id,name,slug',
            'productDeliveryOptions' => function ($query): void {
                $query->where('status', PublicationStatusEnum::PUBLISHED)
                    ->with([
                        'productDeliveryOptionDiscountPrice',
                        'teachers:id,first_name,last_name,gender,uuid,avatar_url,rate,title,bio',
                    ]);
            },
            'productableWithAllRelations',
        ]);
    }
}
