<?php

declare(strict_types=1);

namespace Netgen\Bundle\RemoteMediaBundle\Controller\Location;

use InvalidArgumentException;
use Netgen\RemoteMedia\API\ProviderInterface;
use Netgen\RemoteMedia\Service\RemoteResourceService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function in_array;
use function json_decode;

final readonly class Update
{
    public function __construct(
        private ProviderInterface $provider,
        private RemoteResourceService $service,
    ) {}

    public function __invoke(int $locationId, Request $request): Response
    {
        $selectedImage = json_decode($request->getContent(), true);

        if ($selectedImage['id'] === null) {
            throw new InvalidArgumentException('No selected image data.');
        }

        $remoteResourceLocation = $this->provider->loadLocation($locationId);
        $storedResource = $remoteResourceLocation->getRemoteResource();

        // A form opened before the backfill switched the resource to its asset ID still sends the legacy remote ID.
        if ($storedResource->getRemoteId() !== $selectedImage['id'] && $storedResource->getLegacyRemoteId() !== $selectedImage['id']) {
            throw new InvalidArgumentException('Trying to update location with new resource. Instead, delete this location and create a new one.');
        }

        $remoteResource = $remoteResourceLocation->getRemoteResource();
        $takenOver = (array) ($selectedImage['takenOver'] ?? []);

        // A value the embed took over from another field on the page is only shown
        // there, it's stored when that field is saved. The resource keeps its value.
        $this->service->handleRemoteUpdate(
            $remoteResource,
            [
                'altText' => in_array('alternateText', $takenOver, true) ? $remoteResource->getAltText() : $selectedImage['alternateText'],
                'caption' => in_array('caption', $takenOver, true) ? $remoteResource->getCaption() : $selectedImage['caption'],
                'tags' => in_array('tags', $takenOver, true) ? $remoteResource->getTags() : $selectedImage['tags'],
            ],
            true,
        );

        $this->service->handleLocationUpdate($remoteResourceLocation, $selectedImage, true);

        return new Response();
    }
}
