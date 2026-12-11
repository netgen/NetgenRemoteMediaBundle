<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Core\Provider\Cloudinary\Converter;

use Netgen\RemoteMedia\API\Values\RemoteResource;

final class VisibilityType
{
    public function fromCloudinaryType(string $type): string
    {
        return match ($type) {
            'private', 'authenticated' => RemoteResource::VISIBILITY_PROTECTED,
            default => RemoteResource::VISIBILITY_PUBLIC,
        };
    }

    public function toCloudinaryType(string $visibility): string
    {
        return match ($visibility) {
            RemoteResource::VISIBILITY_PROTECTED => 'authenticated',
            default => 'upload',
        };
    }

    public function toCloudinaryAccessControl(string $visibility): array
    {
        return match ($visibility) {
            RemoteResource::VISIBILITY_PROTECTED => [
                ['access_type' => 'token'],
            ],
            default => [
                ['access_type' => 'anonymous'],
            ],
        };
    }
}
