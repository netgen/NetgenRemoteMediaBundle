<?php

declare(strict_types=1);

namespace Netgen\Bundle\RemoteMediaBundle\Controller\Folder;

use Netgen\RemoteMedia\API\ProviderInterface;
use Netgen\RemoteMedia\API\Values\Folder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final readonly class Load
{
    public function __construct(private ProviderInterface $provider) {}

    public function __invoke(Request $request): JsonResponse
    {
        $parent = $request->query->get('folder') ? Folder::fromPath($request->query->get('folder')) : null;

        $folders = $this->provider->listFolders($parent);
        $formattedFolders = [];

        /** @var Folder $folder */
        foreach ($folders as $folder) {
            $formattedFolders[] = [
                'id' => $folder->getPath(),
                'label' => $folder->getName(),
                'children' => null,
            ];
        }

        return new JsonResponse($formattedFolders);
    }
}
