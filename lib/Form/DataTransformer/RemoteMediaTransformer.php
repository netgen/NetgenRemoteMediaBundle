<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Form\DataTransformer;

use Netgen\RemoteMedia\API\ProviderInterface;
use Netgen\RemoteMedia\API\Values\RemoteResource;
use Netgen\RemoteMedia\API\Values\RemoteResourceLocation;
use Netgen\RemoteMedia\Exception\RemoteResourceLocationNotFoundException;
use Netgen\RemoteMedia\Exception\RemoteResourceNotFoundException;
use Netgen\RemoteMedia\Service\RemoteResourceService;
use Symfony\Component\Form\DataTransformerInterface;

use function array_key_exists;

final class RemoteMediaTransformer implements DataTransformerInterface
{
    /**
     * Resources loaded from the remote in this request, which aren't stored
     * yet. Every field of a form shares this transformer, so a resource picked
     * in two fields becomes one object, and one row when the form is saved.
     *
     * @var array<string, RemoteResource>
     */
    private array $loadedFromRemote = [];

    public function __construct(
        private ProviderInterface $provider,
        private RemoteResourceService $service,
    ) {}

    public function transform($value)
    {
        if (!$value instanceof RemoteResourceLocation) {
            return null;
        }

        return [
            'locationId' => $value->getId(),
            'remoteId' => $value->getRemoteResource()->getRemoteId(),
            'type' => $value->getRemoteResource()->getType(),
            'altText' => $value->getRemoteResource()->getAltText(),
            'caption' => $value->getRemoteResource()->getCaption(),
            'tags' => $value->getRemoteResource()->getTags(),
            'cropSettings' => $this->service->resolveCropSettingsString($value),
            'source' => $value->getSource(),
            'watermarkText' => $value->getWatermarkText(),
            'altTextOverride' => $value->getAltTextOverride(),
            'captionOverride' => $value->getCaptionOverride(),
        ];
    }

    public function reverseTransform($value)
    {
        if ($value['remoteId'] === null) {
            return null;
        }

        $remoteResource = $this->loadRemoteResource((string) $value['remoteId']);
        if (!$remoteResource instanceof RemoteResource) {
            return null;
        }

        try {
            $remoteResourceLocation = $value['locationId'] !== null && $value['locationId'] !== ''
                ? $this->provider->loadLocation((int) $value['locationId'])
                : new RemoteResourceLocation($remoteResource);
        } catch (RemoteResourceLocationNotFoundException $e) {
            $remoteResourceLocation = new RemoteResourceLocation($remoteResource);
        }

        if ($remoteResourceLocation->getRemoteResource()->getRemoteId() !== $remoteResource->getRemoteId()) {
            $remoteResourceLocation = new RemoteResourceLocation($remoteResource);
        }

        $needsUpdateOnRemote = $this->service->needsUpdateOnRemote($remoteResource, $value);

        $remoteResource->setAltText($value['altText'] ?? null);
        $remoteResource->setCaption($value['caption'] ?? null);
        $remoteResource->setTags($value['tags']);

        if ($needsUpdateOnRemote) {
            try {
                $this->provider->updateOnRemote($remoteResource);
            } catch (RemoteResourceNotFoundException $e) {
                unset($this->loadedFromRemote[$remoteResource->getRemoteId()]);
                $this->provider->remove($remoteResource);

                return null;
            }
        }

        $remoteResourceLocation->setSource($value['source'] ?? null);
        $remoteResourceLocation->setWatermarkText($value['watermarkText'] ?? null);
        $remoteResourceLocation->setAltTextOverride($value['altTextOverride'] ?? null);
        $remoteResourceLocation->setCaptionOverride($value['captionOverride'] ?? null);

        $remoteResourceLocation->setCropSettings(
            $this->service->resolveCropSettings($value['cropSettings'] ?? null),
        );

        return $remoteResourceLocation;
    }

    public function reset(): void
    {
        $this->loadedFromRemote = [];
    }

    private function loadRemoteResource(string $remoteId): ?RemoteResource
    {
        try {
            return $this->provider->loadByRemoteId($remoteId);
        } catch (RemoteResourceNotFoundException) {
        }

        if (array_key_exists($remoteId, $this->loadedFromRemote)) {
            return $this->loadedFromRemote[$remoteId];
        }

        try {
            return $this->loadedFromRemote[$remoteId] = $this->provider->loadFromRemote($remoteId);
        } catch (RemoteResourceNotFoundException) {
            return null;
        }
    }
}
