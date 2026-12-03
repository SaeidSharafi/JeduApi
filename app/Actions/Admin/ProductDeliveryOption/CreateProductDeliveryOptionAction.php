<?php

declare(strict_types=1);

namespace App\Actions\Admin\ProductDeliveryOption;

use App\Contracts\Cache\CacheStore;
use App\Data\Admin\ProductDeliveryOption\ProductDeliveryOptionCreateData;
use App\Enums\Product\FulfillmentTypeEnum;
use App\Enums\Product\ProductableEnum;
use App\Enums\System\CacheTag;
use App\Enums\System\StorefrontTag;
use App\Events\ProductAvailabilityCacheInvalidated;
use App\Events\ProductCacheInvalidated;
use App\Events\ProductSearchIndexInvalidated;
use App\Events\StorefrontCacheInvalidated;
use App\Models\Product;
use App\Models\ProductDeliveryOption;
use App\Services\SkuGeneratorService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class CreateProductDeliveryOptionAction
{
    public function __construct(
        private SkuGeneratorService $skuGenerator,
        private SyncBundleCompositionAction $composition,
        private CacheStore $cache,
    ) {}

    /**
     * Execute the action.
     */
    public function handle(ProductDeliveryOptionCreateData $data, Product $product): ProductDeliveryOption
    {
        $pdo = DB::transaction(function () use ($data, $product): ProductDeliveryOption {
            $pdoData = $data->except('teachers', 'components')->toArray();
            if ($data->is_recommended) {
                Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
                $product->productDeliveryOptions()->where('is_recommended', true)->update(['is_recommended' => false]);
            }
            $surveyEligible = ProductableEnum::tryFrom($product->productable_type)?->supportsEnrollmentSurvey() ?? false;
            if (! $surveyEligible) {
                unset($pdoData['survey_required'], $pdoData['survey_url']);
            }
            if ($product->productable_type === ProductableEnum::BUNDLE->value) {
                $pdoData['fulfillment_type'] = 'composite';
                $pdoData['delivery_method']  = 'bundle';
                $pdoData['details_json']     = [];
            }
            if (($pdoData['fulfillment_type'] ?? null) === FulfillmentTypeEnum::COMPOSITE->value) {
                $pdoData['is_prepayment_available']   = false;
                $pdoData['prepayment_amount']         = null;
                $pdoData['is_featured']               = false;
                $pdoData['featured_price']            = null;
                $pdoData['featured_price_start_date'] = null;
                $pdoData['featured_price_end_date']   = null;
            }
            $providedSku    = data_get($pdoData, 'sku');
            $pdoData['sku'] = filled($providedSku)
                ? $providedSku
                : ($product->productable_type === ProductableEnum::BUNDLE->value
                    ? 'BND-'.$product->id.'-'.Str::upper(Str::random(8))
                    : $this->skuGenerator->generateBaseSku($data, $product));
            $pdo = $product->productDeliveryOptions()->create($pdoData)->fresh();
            if ($product->productable_type !== ProductableEnum::BUNDLE->value) {
                $pdo->teachers()->attach(collect($data->teachers)
                    ->values()
                    ->mapWithKeys(fn (int $teacherId, int $sortOrder): array => [
                        $teacherId => ['sort_order' => $sortOrder],
                    ])
                    ->all());
            }
            $this->composition->handle($pdo, $data->components);

            return $pdo;
        });
        ProductCacheInvalidated::dispatch($pdo->product_id);
        ProductAvailabilityCacheInvalidated::dispatch([$pdo->product_id]);
        ProductSearchIndexInvalidated::dispatch([$pdo->product_id]);

        $this->cache->invalidate(CacheTag::Catalog);
        StorefrontCacheInvalidated::dispatch(...StorefrontTag::catalogWith(StorefrontTag::HomeBlocks));

        return $pdo;
    }
}
