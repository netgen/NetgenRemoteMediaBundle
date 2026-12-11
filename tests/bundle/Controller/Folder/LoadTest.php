<?php

declare(strict_types=1);

namespace Netgen\Bundle\RemoteMediaBundle\Tests\Controller\Folder;

use Netgen\Bundle\RemoteMediaBundle\Controller\Folder\Load as LoadController;
use Netgen\RemoteMedia\API\ProviderInterface;
use Netgen\RemoteMedia\API\Values\Folder;
use Netgen\RemoteMedia\Exception\FolderNotFoundException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

use function json_decode;
use function json_encode;

#[CoversClass(LoadController::class)]
final class LoadTest extends TestCase
{
    private LoadController $controller;

    private MockObject $providerMock;

    private MockObject|TranslatorInterface $translatorMock;

    #[\Override]
    protected function setUp(): void
    {
        $this->providerMock = $this->createMock(ProviderInterface::class);

        $this->translatorMock = $this->createMock(TranslatorInterface::class);

        $this->controller = new LoadController($this->providerMock, $this->translatorMock);
    }

    public function test(): void
    {
        $request = new Request();

        $folders = [
            Folder::fromPath('media'),
            Folder::fromPath('media/images'),
            Folder::fromPath('media/videos'),
            Folder::fromPath('media/raw'),
        ];

        $this->providerMock
            ->expects(self::once())
            ->method('listFolders')
            ->willReturn($folders);

        $expectedResponseContent = json_encode([
            [
                'id' => 'media',
                'label' => 'media',
                'children' => null,
            ],
            [
                'id' => 'media/images',
                'label' => 'images',
                'children' => null,
            ],
            [
                'id' => 'media/videos',
                'label' => 'videos',
                'children' => null,
            ],
            [
                'id' => 'media/raw',
                'label' => 'raw',
                'children' => null,
            ],
        ]);

        $response = $this->controller->__invoke($request);

        self::assertInstanceOf(
            JsonResponse::class,
            $response,
        );

        self::assertSame(
            $expectedResponseContent,
            $response->getContent(),
        );

        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
        );
    }

    public function testWithParent(): void
    {
        $request = new Request();
        $request->query->add([
            'folder' => 'media',
        ]);

        $folders = [
            Folder::fromPath('media/images'),
            Folder::fromPath('media/videos'),
            Folder::fromPath('media/raw'),
        ];

        $this->providerMock
            ->expects(self::once())
            ->method('listFolders')
            ->with(Folder::fromPath('media'))
            ->willReturn($folders);

        $expectedResponseContent = json_encode([
            [
                'id' => 'media/images',
                'label' => 'images',
                'children' => null,
            ],
            [
                'id' => 'media/videos',
                'label' => 'videos',
                'children' => null,
            ],
            [
                'id' => 'media/raw',
                'label' => 'raw',
                'children' => null,
            ],
        ]);

        $response = $this->controller->__invoke($request);

        self::assertInstanceOf(
            JsonResponse::class,
            $response,
        );

        self::assertSame(
            $expectedResponseContent,
            $response->getContent(),
        );

        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
        );
    }

    public function testFolderNotFound(): void
    {
        $request = new Request();
        $request->query->add(['folder' => 'media/missing']);

        $this->providerMock
            ->expects(self::once())
            ->method('listFolders')
            ->with(Folder::fromPath('media/missing'))
            ->willThrowException(new FolderNotFoundException(Folder::fromPath('media/missing')));

        $this->translatorMock
            ->expects(self::once())
            ->method('trans')
            ->with(
                'ngrm.edit.vue.upload.error.folder_not_found',
                ['%folder%' => 'media/missing'],
                'ngremotemedia',
            )
            ->willReturn('The folder "media/missing" does not exist.');

        $response = $this->controller->__invoke($request);

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame(
            ['detail' => 'The folder "media/missing" does not exist.'],
            json_decode((string) $response->getContent(), true),
        );
    }
}
