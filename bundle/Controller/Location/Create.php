<?php

declare(strict_types=1);

namespace Netgen\Bundle\RemoteMediaBundle\Controller\Location;

use InvalidArgumentException;
use Netgen\RemoteMedia\API\ProviderInterface;
use Netgen\RemoteMedia\API\Values\RemoteResourceLocation;
use Netgen\RemoteMedia\Exception\RemoteResourceNotFoundException;
use Netgen\RemoteMedia\Service\RemoteResourceService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

use function json_decode;

final readonly class Create
{
    public function __construct(
        private ProviderInterface $provider,
        private RemoteResourceService $service,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $selectedImage = json_decode($request->getContent(), true);

        if ($selectedImage['id'] === null) {
            throw new InvalidArgumentException('No image selected.');
        }

        try {
            $remoteResource = $this->provider->loadByRemoteId($selectedImage['id']);
        } catch (RemoteResourceNotFoundException) {
            // A legacy remote ID resolves to a resource which can be stored already under its asset ID,
            // store() returns the stored one then, so the location doesn't get a second copy of it.
            $remoteResource = $this->provider->store($this->provider->loadFromRemote($selectedImage['id']));
        }

        $this->service->handleRemoteUpdate(
            $remoteResource,
            [
                'altText' => $selectedImage['alternateText'],
                'caption' => $selectedImage['caption'],
                'tags' => $selectedImage['tags'],
            ],
            true,
        );

        $remoteResourceLocation = new RemoteResourceLocation($remoteResource);
        $this->service->handleLocationUpdate($remoteResourceLocation, $selectedImage, true);

        return new JsonResponse(['locationId' => $remoteResourceLocation->getId()]);
    }
}
