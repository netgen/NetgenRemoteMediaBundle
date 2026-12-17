<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Core\Provider\Cloudinary\Gateway;

use Cloudinary\Api\ApiResponse;
use Cloudinary\Api\Upload\UploadApi as BaseUploadApi;
use Cloudinary\Api\Upload\UploadEndPoint;

/**
 * Adds the methods of the Upload API which the SDK doesn't have.
 *
 * @internal
 *
 * @final
 */
class UploadApi extends BaseUploadApi
{
    /**
     * Destroys the asset with the given asset ID (`POST /v1_1/<cloud>/asset/destroy`).
     *
     * Like destroy() by the public ID, it's an Upload API call, so it doesn't count against the Admin API rate limit.
     *
     * @param array{invalidate?: bool} $options
     */
    public function destroyByAssetId(string $assetId, array $options = []): ApiResponse
    {
        $params = ['asset_id' => $assetId];

        if (($options['invalidate'] ?? false) === true) {
            $params['invalidate'] = true;
        }

        return $this->callUploadApiAsync(UploadEndPoint::DESTROY, $params, ['resource_type' => 'asset'])->wait();
    }
}
