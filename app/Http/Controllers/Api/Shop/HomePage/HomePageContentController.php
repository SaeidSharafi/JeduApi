<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Shop\HomePage;

use App\Actions\Shop\GetHomePageBlockAction;
use App\Actions\Shop\GetHomePageBlocksListAction;
use App\Contracts\ApiResponseInterface;
use App\Data\Shop\HomePage\HomePageBlocksListRequestData;
use App\Http\Controllers\Controller;
use App\Models\HomePageBlock;

/**
 * @group Shop - Home Page
 *
 * @unauthenticated
 *
 * APIs for retrieving Home Page Content
 */
final class HomePageContentController extends Controller
{
    /**
     * Get home page blocks list
     *
     * Retrieves active home page blocks with id, location, and preset. Full content may be
     * included for all blocks with the include_content query parameter.
     *
     * @responseFile 200 resources/responses/shop/home/index.json
     */
    public function index(HomePageBlocksListRequestData $data, GetHomePageBlocksListAction $action): ApiResponseInterface
    {
        return apiResponse()->success($action->handle($data->include_content));
    }

    /**
     * Get single home page block
     *
     * Retrieves the full formatted content for a specific home page block.
     * This allows the frontend to load individual blocks on demand.
     *
     * @responseFile 200 resources/responses/shop/home/all.json
     * @responseFile status=200 scenario="banner" resources/responses/shop/home/show-banner.json
     * @responseFile status=200 scenario="webinar-banner" resources/responses/shop/home/show-webinar-banner.json
     * @responseFile status=200 scenario="curated-list-products" resources/responses/shop/home/show-list-products.json
     * @responseFile status=200 scenario="curated-list-categories" resources/responses/shop/home/show-list-categories.json
     * @responseFile status=200 scenario="dynamic-list-products" resources/responses/shop/home/show-list-courses.json
     * @responseFile status=200 scenario="dynamic-list-blog" resources/responses/shop/home/show-dlist-blog.json
     */
    public function show(HomePageBlock $homePageBlock, GetHomePageBlockAction $action): ApiResponseInterface
    {
        return apiResponse()->success($action->handle($homePageBlock));
    }
}
