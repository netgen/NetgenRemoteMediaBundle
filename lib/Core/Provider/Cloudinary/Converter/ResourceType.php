<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Core\Provider\Cloudinary\Converter;

use Netgen\RemoteMedia\API\Values\RemoteResource;

use function in_array;

final class ResourceType
{
    /**
     * Cloudinary supported audio formats.
     *
     * @var string[]
     */
    private array $audioFormats = ['aac', 'aiff', 'amr', 'flac', 'm4a', 'mp3', 'ogg', 'opus', 'wav'];

    /**
     * Document formats that Cloudinary treats as image or RAW.
     *
     * @var string[]
     */
    private array $documentFormats = ['pdf', 'doc', 'docx', 'ppt', 'pptx', 'txt'];

    public function fromCloudinaryData(string $type, ?string $format = null): string
    {
        switch ($type) {
            case 'video':
                if ($format !== null && $this->isAudioFormat($format)) {
                    return RemoteResource::TYPE_AUDIO;
                }

                return RemoteResource::TYPE_VIDEO;

            case 'image':
                if ($format !== null && $this->isDocumentFormat($format)) {
                    return RemoteResource::TYPE_DOCUMENT;
                }

                return RemoteResource::TYPE_IMAGE;

            case 'raw':
                if ($format !== null && $this->isDocumentFormat($format)) {
                    return RemoteResource::TYPE_DOCUMENT;
                }

                return RemoteResource::TYPE_OTHER;

            default:
                return RemoteResource::TYPE_OTHER;
        }
    }

    public function toCloudinaryType(string $type): string
    {
        return match ($type) {
            RemoteResource::TYPE_IMAGE => 'image',
            RemoteResource::TYPE_DOCUMENT => 'image|raw',
            RemoteResource::TYPE_VIDEO, RemoteResource::TYPE_AUDIO => 'video',
            default => 'raw',
        };
    }

    /**
     * @return string[]
     */
    public function getAudioFormats(): array
    {
        return $this->audioFormats;
    }

    /**
     * @return string[]
     */
    public function getDocumentFormats(): array
    {
        return $this->documentFormats;
    }

    private function isAudioFormat(string $format): bool
    {
        return in_array($format, $this->audioFormats, true);
    }

    private function isDocumentFormat(string $format): bool
    {
        return in_array($format, $this->documentFormats, true);
    }
}
