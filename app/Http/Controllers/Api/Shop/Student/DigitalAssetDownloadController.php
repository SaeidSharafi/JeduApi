<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Shop\Student;

use App\Contracts\ApiResponseInterface;
use App\Enums\EnrollmentStatusEnum;
use App\Enums\MediaTagEnum;
use App\Enums\Product\ProductableEnum;
use App\Exceptions\BundleStructuralInvariantException;
use App\Exceptions\EnrollmentAccessDeniedException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Http\Controllers\Controller;
use App\Models\DigitalAsset;
use App\Models\Enrollment;
use App\Services\Enrollment\AccessWindowResolver;
use App\Services\Enrollment\EnrollmentAccessState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @group Shop - Student - Digital Assets
 *
 * @authenticated user
 */
final class DigitalAssetDownloadController extends Controller
{
    /**
     * Download a digital asset file.
     *
     * Streams for local disk, 302 redirect to S3 presigned URL (resumable, up to 7 days) otherwise.
     *
     * @response 200 <<binary>> file
     * @response 302 redirect to S3 temporaryUrl
     *
     * @responseFile 403 resources/responses/403.json
     * @responseFile 404 resources/responses/404.json
     *
     * @response 422 {"message": "The enrollment access window has expired or has not started."}
     */
    public function __invoke(
        Enrollment $enrollment,
        DigitalAsset $digitalAsset,
        EnrollmentAccessState $accessState,
        AccessWindowResolver $windows,
    ): ApiResponseInterface|StreamedResponse|RedirectResponse {
        $user = auth()->user();

        // 1. Verify ownership
        if ($enrollment->customer_id !== $user->id) {
            return apiResponse()->forbidden(__('messages.digital_asset.no_access'));
        }

        // Preserve the existing forbidden response for non-window lifecycle states.
        if (in_array($enrollment->enrollment_status, [
            EnrollmentStatusEnum::AWAITING_PAYMENT,
            EnrollmentStatusEnum::SUSPENDED,
            EnrollmentStatusEnum::CANCELLED,
        ], true)) {
            return apiResponse()->forbidden(__('messages.digital_asset.enrollment_not_active'));
        }

        // 2.4 A stored ACTIVE row can still be past its window before the
        // sweep runs; a download is access, so it obeys the same guard as entry.
        try {
            $accessState->assertCanEnter($enrollment);
        } catch (EnrollmentAccessDeniedException|UnrecoverableProvisioningException $e) {
            return apiResponse()->validationError($e->getMessage());
        }

        // 2.5 Defensive seam: a structural Bundle PDO has no downloadable
        // entitlement of its own.
        if ($enrollment->productDeliveryOption->product->productable_type === ProductableEnum::BUNDLE->value) {
            throw new BundleStructuralInvariantException();
        }

        // 3. Verify the digital asset belongs to this enrollment's productable context
        $productable = $enrollment->productDeliveryOption->product->productable;

        if ($productable instanceof DigitalAsset) {
            if ($productable->id !== $digitalAsset->id) {
                return apiResponse()->notFound(__('messages.digital_asset.not_found_for_enrollment'));
            }
        } elseif (method_exists($productable, 'digitalAssets')) {
            $attached = $productable->digitalAssets()->where('digital_assets.id', $digitalAsset->id)->exists();
            if (! $attached) {
                return apiResponse()->notFound(__('messages.digital_asset.not_found_for_enrollment'));
            }
        } else {
            return apiResponse()->notFound(__('messages.digital_asset.not_found_for_enrollment'));
        }

        // 4. Load downloadable media — prefer 'main' tag. Deliberately avoid
        // loadMediaWithVariantsMatchAll(): its match-all subquery groups the
        // mediables pivot by media_id only, so any media row shared with another
        // model (same tag) stops matching this asset and the download 404s.
        $media = $digitalAsset->firstMedia(MediaTagEnum::MAIN->value);

        if (! $media) {
            return apiResponse()->notFound(__('messages.digital_asset.no_downloadable_file'));
        }

        // 5. Deliver the file — s3 via 302 redirect (resumable, 7-day window), local via stream
        $disk = Storage::disk($media->disk);
        $path = $media->getDiskPath();

        if (! $disk->exists($path)) {
            return apiResponse()->notFound(__('messages.file.storage_not_found'));
        }

        if (config("filesystems.disks.{$media->disk}.driver") === 's3') {
            $expiryDays = (int) config("filesystems.disks.{$media->disk}.temporary_url_expiry_days", 7);
            $expiryDays = max(1, min($expiryDays, 7));
            $expiresAt  = now()->addDays($expiryDays);
            $windowEnd  = $windows->for($enrollment)->end;
            if ($windowEnd !== null && $windowEnd->lessThan($expiresAt)) {
                $expiresAt = $windowEnd;
            }

            $url = $disk->temporaryUrl($path, $expiresAt, [
                'ResponseContentType'        => $media->mime_type,
                'ResponseContentDisposition' => 'attachment; filename="'.$media->filename.'.'.$media->extension.'"',
            ]);

            return redirect()->away($url, 302);
        }

        return $disk->download($path, "{$media->filename}.{$media->extension}", [
            'Content-Type' => $media->mime_type,
        ]);
    }
}
