<?php

declare(strict_types=1);

namespace Netgen\Bundle\RemoteMediaBundle\Controller\Folder;

use Netgen\RemoteMedia\API\ProviderInterface;
use Netgen\RemoteMedia\API\Values\Folder;
use Netgen\RemoteMedia\Exception\FolderNotFoundException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class Load
{
    public function __construct(
        private ProviderInterface $provider,
        private TranslatorInterface $translator,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $parent = $request->query->get('folder') ? Folder::fromPath($request->query->get('folder')) : null;

        try {
            $folders = $this->provider->listFolders($parent);
        } catch (FolderNotFoundException) {
            // The interface shows the message where the folders are listed.
            return new JsonResponse(
                [
                    'detail' => $this->translator->trans(
                        'ngrm.edit.vue.upload.error.folder_not_found',
                        ['%folder%' => $parent instanceof Folder ? $parent->getPath() : ''],
                        'ngremotemedia',
                    ),
                ],
                Response::HTTP_NOT_FOUND,
            );
        }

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
