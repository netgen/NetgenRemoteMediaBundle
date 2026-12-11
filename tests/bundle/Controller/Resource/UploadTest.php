<?php

declare(strict_types=1);

namespace Netgen\Bundle\RemoteMediaBundle\Tests\Controller\Resource;

use Cloudinary\Api\Exception\BadRequest as CloudinaryBadRequest;
use Netgen\Bundle\RemoteMediaBundle\Controller\Resource\AbstractController;
use Netgen\Bundle\RemoteMediaBundle\Controller\Resource\Upload as UploadController;
use Netgen\RemoteMedia\API\Factory\FileHash as FileHashFactoryInterface;
use Netgen\RemoteMedia\API\ProviderInterface;
use Netgen\RemoteMedia\API\Upload\FileStruct;
use Netgen\RemoteMedia\API\Upload\ResourceStruct;
use Netgen\RemoteMedia\API\Values\AuthenticatedRemoteResource;
use Netgen\RemoteMedia\API\Values\AuthToken;
use Netgen\RemoteMedia\API\Values\Folder;
use Netgen\RemoteMedia\API\Values\RemoteResource;
use Netgen\RemoteMedia\API\Values\RemoteResourceLocation;
use Netgen\RemoteMedia\API\Values\RemoteResourceVariation;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CloudinaryProvider;
use Netgen\RemoteMedia\Exception\RemoteResourceExistsException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

use function file_put_contents;
use function json_decode;
use function json_encode;
use function preg_match;
use function str_repeat;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const PHP_INT_MAX;
use const UPLOAD_ERR_FORM_SIZE;
use const UPLOAD_ERR_INI_SIZE;

#[CoversClass(UploadController::class)]
#[CoversClass(AbstractController::class)]
final class UploadTest extends TestCase
{
    private MockObject $fileHashFactoryMock;

    private MockObject $providerMock;

    private MockObject $translatorMock;

    private UploadController $controller;

    #[\Override]
    protected function setUp(): void
    {
        $this->providerMock = $this->createMock(ProviderInterface::class);
        $this->fileHashFactoryMock = $this->createMock(FileHashFactoryInterface::class);
        $this->translatorMock = $this->createMock(TranslatorInterface::class);

        $this->controller = new UploadController(
            $this->providerMock,
            $this->fileHashFactoryMock,
            $this->translatorMock,
        );
    }

    public function testUpload(): void
    {
        $request = new Request();
        $request->request->add([
            'folder' => 'media/image',
        ]);

        $uploadedFileMock = $this->createMock(UploadedFile::class);

        $uploadedFileMock
            ->expects(self::once())
            ->method('isFile')
            ->willReturn(true);

        $uploadedFileMock
            ->expects(self::exactly(3))
            ->method('getRealPath')
            ->willReturn('/var/www/project/media/images/sample_image.jpg');

        $uploadedFileMock
            ->expects(self::exactly(2))
            ->method('getClientOriginalName')
            ->willReturn('sample_image');

        $uploadedFileMock
            ->expects(self::exactly(3))
            ->method('getClientOriginalExtension')
            ->willReturn('jpg');

        $request->files->add([
            'file' => $uploadedFileMock,
        ]);

        $this->fileHashFactoryMock
            ->expects(self::once())
            ->method('createHash')
            ->with('/var/www/project/media/images/sample_image.jpg')
            ->willReturn('a522f23sf81aa0afd03387c37e2b6eax');

        $fileStruct = FileStruct::fromUploadedFile($uploadedFileMock);

        $resourceStruct = new ResourceStruct(
            $fileStruct,
            'auto',
            Folder::fromPath('media/image'),
            'public',
            $request->request->get('filename'),
        );

        $resource = new RemoteResource(
            remoteId: 'upload|image|media/image/sample_image.jpg',
            type: 'image',
            url: 'https://cloudinary.com/test/upload/image/media/image/sample_image.jpg',
            md5: 'a522f23sf81aa0afd03387c37e2b6eax',
            name: 'sample_image.jpg',
            folder: Folder::fromPath('media/image'),
            size: 123,
        );

        $this->providerMock
            ->expects(self::once())
            ->method('upload')
            ->with($resourceStruct)
            ->willReturn($resource);

        $browseVariation = new RemoteResourceVariation(
            $resource,
            'https://cloudinary.com/test/c_fit_160_120/upload/image/media/image/sample_image.jpg',
        );

        $previewVariation = new RemoteResourceVariation(
            $resource,
            'https://cloudinary.com/test/c_fit_800_600/upload/image/media/image/sample_image.jpg',
        );

        $this->providerMock
            ->expects(self::exactly(2))
            ->method('buildVariation')
            ->willReturnCallback(
                static fn (
                    RemoteResourceLocation $location,
                    string $variationGroup,
                    string $variationName
                ): ?\Netgen\RemoteMedia\API\Values\RemoteResourceVariation => match ($location->getRemoteResource()->getRemoteId()) {
                    'upload|image|media/image/sample_image.jpg' => $variationName === 'browse_image' ? $browseVariation : $previewVariation,
                    default => null,
                },
            );

        $expectedResponseContent = json_encode([
            'remoteId' => 'upload|image|media/image/sample_image.jpg',
            'folder' => 'media/image',
            'tags' => [],
            'type' => 'image',
            'visibility' => 'public',
            'size' => 123,
            'width' => null,
            'height' => null,
            'filename' => 'sample_image.jpg',
            'originalFilename' => null,
            'format' => null,
            'browseUrl' => 'https://cloudinary.com/test/c_fit_160_120/upload/image/media/image/sample_image.jpg',
            'previewUrl' => 'https://cloudinary.com/test/c_fit_800_600/upload/image/media/image/sample_image.jpg',
            'url' => 'https://cloudinary.com/test/upload/image/media/image/sample_image.jpg',
            'altText' => null,
            'caption' => null,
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

    public function testUploadEncryptedPdfIsRaw(): void
    {
        $tmpPdfPath = (string) tempnam(sys_get_temp_dir(), 'ngrm_encrypted_pdf_');
        file_put_contents($tmpPdfPath, "%PDF-1.7\n1 0 obj\n<< /Encrypt 2 0 R >>\nendobj\n");

        $request = new Request();
        $request->request->add([
            'folder' => 'media/document',
        ]);

        $uploadedFileMock = $this->createMock(UploadedFile::class);

        $uploadedFileMock
            ->expects(self::once())
            ->method('isFile')
            ->willReturn(true);

        // getRealPath is used for md5 hash + FileStruct + encryption detector
        $uploadedFileMock
            ->expects(self::exactly(4))
            ->method('getRealPath')
            ->willReturn($tmpPdfPath);

        $uploadedFileMock
            ->expects(self::exactly(2))
            ->method('getClientOriginalName')
            ->willReturn('protected.pdf');

        // getClientOriginalExtension is used for FileStruct + encryption detector
        $uploadedFileMock
            ->expects(self::exactly(3))
            ->method('getClientOriginalExtension')
            ->willReturn('pdf');

        $request->files->add([
            'file' => $uploadedFileMock,
        ]);

        $this->fileHashFactoryMock
            ->expects(self::once())
            ->method('createHash')
            ->with($tmpPdfPath)
            ->willReturn('md5hash');

        $fileStruct = FileStruct::fromUploadedFile($uploadedFileMock);

        $resourceStruct = new ResourceStruct(
            $fileStruct,
            'raw',
            Folder::fromPath('media/document'),
            'public',
            $request->request->get('filename'),
        );

        $resource = new RemoteResource(
            remoteId: 'upload|raw|media/document/protected.pdf',
            type: 'raw',
            url: 'https://cloudinary.com/test/upload/raw/media/document/protected.pdf',
            md5: 'md5hash',
            name: 'protected.pdf',
            folder: Folder::fromPath('media/document'),
            size: 123,
        );

        $this->providerMock
            ->expects(self::once())
            ->method('upload')
            ->with($resourceStruct)
            ->willReturn($resource);

        $this->providerMock
            ->expects(self::exactly(0))
            ->method('buildVariation')
            ->willReturnCallback(
                static fn (): RemoteResourceVariation => new RemoteResourceVariation(
                    $resource,
                    'https://cloudinary.com/test/variation/url',
                ),
            );

        $response = $this->controller->__invoke($request);

        self::assertInstanceOf(JsonResponse::class, $response);

        unlink($tmpPdfPath);
    }

    public function testUploadPdfWithEncryptInMetadataIsAuto(): void
    {
        $tmpPdfPath = (string) tempnam(sys_get_temp_dir(), 'ngrm_unencrypted_pdf_metadata_');
        file_put_contents(
            $tmpPdfPath,
            "%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n"
            . "/Title (/Encrypt)\n"
            . "%%EOF\n",
        );

        $request = new Request();
        $request->request->add([
            'folder' => 'media/document',
        ]);

        $uploadedFileMock = $this->createMock(UploadedFile::class);

        $uploadedFileMock
            ->expects(self::once())
            ->method('isFile')
            ->willReturn(true);

        // getRealPath is used for md5 hash + FileStruct + encryption detector
        $uploadedFileMock
            ->expects(self::exactly(4))
            ->method('getRealPath')
            ->willReturn($tmpPdfPath);

        $uploadedFileMock
            ->expects(self::exactly(2))
            ->method('getClientOriginalName')
            ->willReturn('unencrypted.pdf');

        // getClientOriginalExtension is used for FileStruct + encryption detector
        $uploadedFileMock
            ->expects(self::exactly(3))
            ->method('getClientOriginalExtension')
            ->willReturn('pdf');

        $request->files->add([
            'file' => $uploadedFileMock,
        ]);

        $this->fileHashFactoryMock
            ->expects(self::once())
            ->method('createHash')
            ->with($tmpPdfPath)
            ->willReturn('md5hash');

        $fileStruct = FileStruct::fromUploadedFile($uploadedFileMock);

        $resourceStruct = new ResourceStruct(
            $fileStruct,
            'auto',
            Folder::fromPath('media/document'),
            'public',
            $request->request->get('filename'),
        );

        $resource = new RemoteResource(
            remoteId: 'upload|auto|media/document/unencrypted.pdf',
            type: 'auto',
            url: 'https://cloudinary.com/test/upload/auto/media/document/unencrypted.pdf',
            md5: 'md5hash',
            name: 'unencrypted.pdf',
            folder: Folder::fromPath('media/document'),
            size: 123,
        );

        $this->providerMock
            ->expects(self::once())
            ->method('upload')
            ->with($resourceStruct)
            ->willReturn($resource);

        $this->providerMock
            ->expects(self::exactly(0))
            ->method('buildVariation');

        $response = $this->controller->__invoke($request);

        self::assertInstanceOf(JsonResponse::class, $response);

        unlink($tmpPdfPath);
    }

    public function testUploadPdfWithEncryptInTrailingCommentAfterEofIsAuto(): void
    {
        $tmpPdfPath = (string) tempnam(sys_get_temp_dir(), 'ngrm_unencrypted_pdf_comment_');
        file_put_contents(
            $tmpPdfPath,
            "%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n"
            . "%%EOF\n"
            . "% /Encrypt 2 0 R\n",
        );

        $request = new Request();
        $request->request->add([
            'folder' => 'media/document',
        ]);

        $uploadedFileMock = $this->createMock(UploadedFile::class);

        $uploadedFileMock
            ->expects(self::once())
            ->method('isFile')
            ->willReturn(true);

        // getRealPath is used for md5 hash + FileStruct + encryption detector
        $uploadedFileMock
            ->expects(self::exactly(4))
            ->method('getRealPath')
            ->willReturn($tmpPdfPath);

        $uploadedFileMock
            ->expects(self::exactly(2))
            ->method('getClientOriginalName')
            ->willReturn('unencrypted.pdf');

        // getClientOriginalExtension is used for FileStruct + encryption detector
        $uploadedFileMock
            ->expects(self::exactly(3))
            ->method('getClientOriginalExtension')
            ->willReturn('pdf');

        $request->files->add([
            'file' => $uploadedFileMock,
        ]);

        $this->fileHashFactoryMock
            ->expects(self::once())
            ->method('createHash')
            ->with($tmpPdfPath)
            ->willReturn('md5hash');

        $fileStruct = FileStruct::fromUploadedFile($uploadedFileMock);

        $resourceStruct = new ResourceStruct(
            $fileStruct,
            'auto',
            Folder::fromPath('media/document'),
            'public',
            $request->request->get('filename'),
        );

        $resource = new RemoteResource(
            remoteId: 'upload|auto|media/document/unencrypted.pdf',
            type: 'auto',
            url: 'https://cloudinary.com/test/upload/auto/media/document/unencrypted.pdf',
            md5: 'md5hash',
            name: 'unencrypted.pdf',
            folder: Folder::fromPath('media/document'),
            size: 123,
        );

        $this->providerMock
            ->expects(self::once())
            ->method('upload')
            ->with($resourceStruct)
            ->willReturn($resource);

        $this->providerMock
            ->expects(self::exactly(0))
            ->method('buildVariation');

        $response = $this->controller->__invoke($request);

        self::assertInstanceOf(JsonResponse::class, $response);

        unlink($tmpPdfPath);
    }

    public function testUploadProtectedWithContext(): void
    {
        $uploadContext = [
            'type' => 'product_image',
            'test' => 'test_value',
        ];

        $request = new Request();
        $request->request->add([
            'folder' => 'media/image',
            'visibility' => 'protected',
            'upload_context' => $uploadContext,
        ]);

        $uploadedFileMock = $this->createMock(UploadedFile::class);

        $uploadedFileMock
            ->expects(self::once())
            ->method('isFile')
            ->willReturn(true);

        $uploadedFileMock
            ->expects(self::exactly(3))
            ->method('getRealPath')
            ->willReturn('/var/www/project/media/images/sample_image.jpg');

        $uploadedFileMock
            ->expects(self::exactly(2))
            ->method('getClientOriginalName')
            ->willReturn('sample_image');

        $uploadedFileMock
            ->expects(self::exactly(3))
            ->method('getClientOriginalExtension')
            ->willReturn('jpg');

        $request->files->add([
            'file' => $uploadedFileMock,
        ]);

        $this->fileHashFactoryMock
            ->expects(self::once())
            ->method('createHash')
            ->with('/var/www/project/media/images/sample_image.jpg')
            ->willReturn('a522f23sf81aa0afd03387c37e2b6eax');

        $fileStruct = FileStruct::fromUploadedFile($uploadedFileMock);

        $resourceStruct = new ResourceStruct(
            $fileStruct,
            'auto',
            Folder::fromPath('media/image'),
            'protected',
            $request->request->get('filename'),
            false,
            false,
            null,
            null,
            [],
            $uploadContext,
        );

        $resource = new RemoteResource(
            remoteId: 'authenticated|image|media/image/sample_image.jpg',
            type: 'image',
            url: 'https://cloudinary.com/test/authenticated/image/media/image/sample_image.jpg',
            md5: 'a522f23sf81aa0afd03387c37e2b6eax',
            name: 'sample_image.jpg',
            visibility: 'protected',
            folder: Folder::fromPath('media/image'),
            size: 123,
        );

        $this->providerMock
            ->expects(self::once())
            ->method('upload')
            ->with($resourceStruct)
            ->willReturn($resource);

        $authToken = AuthToken::fromDuration(600);

        $authenticatedResource = new AuthenticatedRemoteResource(
            remoteResource: $resource,
            url: 'https://cloudinary.com/test/authenticated/image/media/image/sample_image.jpg?token=c2f306cbe596eafd3e2eaf4d3a820832',
            token: $authToken,
        );

        $this->providerMock
            ->expects(self::exactly(2))
            ->method('authenticateRemoteResource')
            ->willReturn($authenticatedResource);

        $browseVariation = new RemoteResourceVariation(
            $authenticatedResource,
            'https://cloudinary.com/test/c_fit_160_120/authenticated/image/media/image/sample_image.jpg',
        );

        $previewVariation = new RemoteResourceVariation(
            $authenticatedResource,
            'https://cloudinary.com/test/c_fit_800_600/authenticated/image/media/image/sample_image.jpg',
        );

        $this->providerMock
            ->expects(self::exactly(2))
            ->method('buildVariation')
            ->willReturnCallback(
                static fn (
                    RemoteResourceLocation $location,
                    string $variationGroup,
                    string $variationName
                ): ?\Netgen\RemoteMedia\API\Values\RemoteResourceVariation => match ($location->getRemoteResource()->getRemoteId()) {
                    'authenticated|image|media/image/sample_image.jpg' => $variationName === 'browse_protected_image' ? $browseVariation : $previewVariation,
                    default => null,
                },
            );

        $expectedResponseContent = json_encode([
            'remoteId' => 'authenticated|image|media/image/sample_image.jpg',
            'folder' => 'media/image',
            'tags' => [],
            'type' => 'image',
            'visibility' => 'protected',
            'size' => 123,
            'width' => null,
            'height' => null,
            'filename' => 'sample_image.jpg',
            'originalFilename' => null,
            'format' => null,
            'browseUrl' => 'https://cloudinary.com/test/c_fit_160_120/authenticated/image/media/image/sample_image.jpg',
            'previewUrl' => 'https://cloudinary.com/test/c_fit_800_600/authenticated/image/media/image/sample_image.jpg',
            'url' => 'https://cloudinary.com/test/authenticated/image/media/image/sample_image.jpg',
            'altText' => null,
            'caption' => null,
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

    public function testUploadInvalidVisibility(): void
    {
        $request = new Request();
        $request->request->add([
            'folder' => 'media/image',
            'visibility' => 'test',
        ]);

        $uploadedFileMock = $this->createMock(UploadedFile::class);

        $request->files->add([
            'file' => $uploadedFileMock,
        ]);

        $this->providerMock
            ->expects(self::once())
            ->method('getSupportedVisibilities')
            ->willReturn(['public', 'protected']);

        $this->translatorMock
            ->expects(self::once())
            ->method('trans')
            ->with(
                'ngrm.edit.vue.upload.error.invalid_visibility',
                [
                    '%visibility%' => 'test',
                    '%supported_visibilities%' => 'public", "protected',
                ],
                'ngremotemedia',
            )
            ->willReturn('Invalid visibility option "test", supported options: "public", "protected".');

        $response = $this->controller->__invoke($request);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(
            ['detail' => 'Invalid visibility option "test", supported options: "public", "protected".'],
            json_decode((string) $response->getContent(), true),
        );
    }

    #[DataProvider('rootFolderSentinelDataProvider')]
    public function testUploadNormalizesRootFolderSentinels(string $folder): void
    {
        $request = new Request();
        $request->request->add([
            'folder' => $folder,
        ]);

        $uploadedFileMock = $this->createMock(UploadedFile::class);

        $uploadedFileMock
            ->expects(self::once())
            ->method('isFile')
            ->willReturn(true);

        $uploadedFileMock
            ->expects(self::atLeastOnce())
            ->method('getRealPath')
            ->willReturn('/var/www/project/media/files/sample.pdf');

        $uploadedFileMock
            ->expects(self::exactly(2))
            ->method('getClientOriginalName')
            ->willReturn('sample');

        $uploadedFileMock
            ->expects(self::atLeastOnce())
            ->method('getClientOriginalExtension')
            ->willReturn('pdf');

        $request->files->add([
            'file' => $uploadedFileMock,
        ]);

        $this->fileHashFactoryMock
            ->expects(self::once())
            ->method('createHash')
            ->with('/var/www/project/media/files/sample.pdf')
            ->willReturn('a522f23sf81aa0afd03387c37e2b6eax');

        $fileStruct = FileStruct::fromUploadedFile($uploadedFileMock);

        $resourceStruct = new ResourceStruct(
            $fileStruct,
            'auto',
            null,
            'public',
            $request->request->get('filename'),
        );

        $resource = new RemoteResource(
            remoteId: 'upload|document|sample.pdf',
            type: 'document',
            url: 'https://cloudinary.com/test/upload/document/sample.pdf',
            md5: 'a522f23sf81aa0afd03387c37e2b6eax',
            name: 'sample.pdf',
            size: 123,
        );

        $this->providerMock
            ->expects(self::once())
            ->method('upload')
            ->with($resourceStruct)
            ->willReturn($resource);

        $response = $this->controller->__invoke($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(
            json_encode([
                'remoteId' => 'upload|document|sample.pdf',
                'folder' => null,
                'tags' => [],
                'type' => 'document',
                'visibility' => 'public',
                'size' => 123,
                'width' => null,
                'height' => null,
                'filename' => 'sample.pdf',
                'originalFilename' => null,
                'format' => null,
                'browseUrl' => '',
                'previewUrl' => '',
                'url' => 'https://cloudinary.com/test/upload/document/sample.pdf',
                'altText' => null,
                'caption' => null,
            ]),
            $response->getContent(),
        );
    }

    public function testUploadExistingFile(): void
    {
        $request = new Request();
        $request->request->add([
            'folder' => 'null',
            'upload_context' => 4,
        ]);

        $uploadedFileMock = $this->createMock(UploadedFile::class);

        $uploadedFileMock
            ->expects(self::once())
            ->method('isFile')
            ->willReturn(true);

        $uploadedFileMock
            ->expects(self::exactly(3))
            ->method('getRealPath')
            ->willReturn('/var/www/project/sample_video.mp4');

        $uploadedFileMock
            ->expects(self::exactly(2))
            ->method('getClientOriginalName')
            ->willReturn('sample_image');

        $uploadedFileMock
            ->expects(self::exactly(3))
            ->method('getClientOriginalExtension')
            ->willReturn('jpg');

        $request->files->add([
            'file' => $uploadedFileMock,
        ]);

        $this->fileHashFactoryMock
            ->expects(self::once())
            ->method('createHash')
            ->with('/var/www/project/sample_video.mp4')
            ->willReturn('a522f23sf81aa0afd03387c37e2b6eax');

        $fileStruct = FileStruct::fromUploadedFile($uploadedFileMock);

        $resourceStruct = new ResourceStruct(
            $fileStruct,
            'auto',
            null,
            'public',
            $request->request->get('filename'),
        );

        $resource = new RemoteResource(
            remoteId: 'upload|video|sample_video.mp4',
            type: 'video',
            url: 'https://cloudinary.com/test/upload/video/sample_video.mp4',
            md5: 'a522f23sf81aa0afd03387c37e2b6eax',
            name: 'sample_video.mp4',
            size: 12345,
        );

        $this->providerMock
            ->expects(self::once())
            ->method('upload')
            ->with($resourceStruct)
            ->willThrowException(new RemoteResourceExistsException($resource));

        $browseVariation = new RemoteResourceVariation(
            $resource,
            'https://cloudinary.com/test/c_fit_160_120/f_jpg/upload/video/sample_video.mp4',
        );

        $previewVariation = new RemoteResourceVariation(
            $resource,
            'https://cloudinary.com/test/c_fit_800_600/upload/video/sample_video.mp4',
        );

        $this->providerMock
            ->expects(self::once())
            ->method('buildVariation')
            ->with(new RemoteResourceLocation($resource), 'ngrm_interface', 'preview')
            ->willReturn($previewVariation);

        $this->providerMock
            ->expects(self::once())
            ->method('buildVideoThumbnailVariation')
            ->with(new RemoteResourceLocation($resource), 'ngrm_interface', 'browse')
            ->willReturn($browseVariation);

        $expectedResponseContent = json_encode([
            'remoteId' => 'upload|video|sample_video.mp4',
            'folder' => null,
            'tags' => [],
            'type' => 'video',
            'visibility' => 'public',
            'size' => 12345,
            'width' => null,
            'height' => null,
            'filename' => 'sample_video.mp4',
            'originalFilename' => null,
            'format' => null,
            'browseUrl' => 'https://cloudinary.com/test/c_fit_160_120/f_jpg/upload/video/sample_video.mp4',
            'previewUrl' => 'https://cloudinary.com/test/c_fit_800_600/upload/video/sample_video.mp4',
            'url' => 'https://cloudinary.com/test/upload/video/sample_video.mp4',
            'altText' => null,
            'caption' => null,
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

    public function testUploadInvalidFile(): void
    {
        $request = new Request();
        $request->request->add([
            'folder' => 'null',
        ]);

        $uploadedFileMock = $this->createMock(UploadedFile::class);

        $uploadedFileMock
            ->expects(self::once())
            ->method('isFile')
            ->willReturn(false);

        $request->files->add([
            'file' => $uploadedFileMock,
        ]);

        $this->translatorMock
            ->expects(self::once())
            ->method('trans')
            ->with(
                'ngrm.edit.vue.upload.error.file_upload_failed',
                [],
                'ngremotemedia',
            )
            ->willReturn('File upload failed; the file might be too big or corrupted. Check your server file upload size settings.');

        $response = $this->controller->__invoke($request);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(
            ['detail' => 'File upload failed; the file might be too big or corrupted. Check your server file upload size settings.'],
            json_decode((string) $response->getContent(), true),
        );
    }

    public function testUploadExistingFileName(): void
    {
        $request = new Request();
        $request->request->add([
            'folder' => 'media/image',
            'upload_context' => 'test',
        ]);

        $uploadedFileMock = $this->createMock(UploadedFile::class);

        $uploadedFileMock
            ->expects(self::once())
            ->method('isFile')
            ->willReturn(true);

        $uploadedFileMock
            ->expects(self::exactly(3))
            ->method('getRealPath')
            ->willReturn('/var/www/project/media/images/sample_image.jpg');

        $uploadedFileMock
            ->expects(self::exactly(2))
            ->method('getClientOriginalName')
            ->willReturn('sample_image');

        $uploadedFileMock
            ->expects(self::exactly(3))
            ->method('getClientOriginalExtension')
            ->willReturn('jpg');

        $request->files->add([
            'file' => $uploadedFileMock,
        ]);

        $this->fileHashFactoryMock
            ->expects(self::once())
            ->method('createHash')
            ->with('/var/www/project/media/images/sample_image.jpg')
            ->willReturn('c572a23sf31aa0afd03387c37e2b6q3g');

        $fileStruct = FileStruct::fromUploadedFile($uploadedFileMock);

        $resourceStruct = new ResourceStruct(
            $fileStruct,
            'auto',
            Folder::fromPath('media/image'),
            'public',
            $request->request->get('filename'),
        );

        $resource = new RemoteResource(
            remoteId: 'upload|image|media/image/sample_image.jpg',
            type: 'image',
            url: 'https://cloudinary.com/test/upload/image/media/image/sample_image.jpg',
            md5: 'a522f23sf81aa0afd03387c37e2b6eax',
            name: 'sample_image.jpg',
            folder: Folder::fromPath('media/image'),
            size: 123,
        );

        $this->providerMock
            ->expects(self::once())
            ->method('upload')
            ->with($resourceStruct)
            ->willThrowException(new RemoteResourceExistsException($resource));

        $browseVariation = new RemoteResourceVariation(
            $resource,
            'https://cloudinary.com/test/c_fit_160_120/upload/image/media/image/sample_image.jpg',
        );

        $previewVariation = new RemoteResourceVariation(
            $resource,
            'https://cloudinary.com/test/c_fit_800_600/upload/image/media/image/sample_image.jpg',
        );

        $this->providerMock
            ->expects(self::exactly(2))
            ->method('buildVariation')
            ->willReturnCallback(
                static fn (
                    RemoteResourceLocation $location,
                    string $variationGroup,
                    string $variationName
                ): ?\Netgen\RemoteMedia\API\Values\RemoteResourceVariation => match ($location->getRemoteResource()->getRemoteId()) {
                    'upload|image|media/image/sample_image.jpg' => $variationName === 'browse_image' ? $browseVariation : $previewVariation,
                    default => null,
                },
            );

        $expectedResponseContent = json_encode([
            'remoteId' => 'upload|image|media/image/sample_image.jpg',
            'folder' => 'media/image',
            'tags' => [],
            'type' => 'image',
            'visibility' => 'public',
            'size' => 123,
            'width' => null,
            'height' => null,
            'filename' => 'sample_image.jpg',
            'originalFilename' => null,
            'format' => null,
            'browseUrl' => 'https://cloudinary.com/test/c_fit_160_120/upload/image/media/image/sample_image.jpg',
            'previewUrl' => 'https://cloudinary.com/test/c_fit_800_600/upload/image/media/image/sample_image.jpg',
            'url' => 'https://cloudinary.com/test/upload/image/media/image/sample_image.jpg',
            'altText' => null,
            'caption' => null,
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
            Response::HTTP_CONFLICT,
            $response->getStatusCode(),
        );
    }

    public function testUploadWithoutFile(): void
    {
        $request = new Request();

        $this->translatorMock
            ->expects(self::once())
            ->method('trans')
            ->with(
                'ngrm.edit.vue.upload.error.missing_file',
                [],
                'ngremotemedia',
            )
            ->willReturn('Missing file to upload');

        $response = $this->controller->__invoke($request);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(
            ['detail' => 'Missing file to upload'],
            json_decode((string) $response->getContent(), true),
        );
    }

    #[DataProvider('tooLongNameDataProvider')]
    public function testUploadTooLongNameIsRejectedBeforeUploading(array $postData, string $originalName, int $expectedLength): void
    {
        $request = new Request();
        $request->request->add($postData);

        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->method('isFile')->willReturn(true);
        $uploadedFileMock->method('getRealPath')->willReturn('/var/www/project/media/images/sample_image.jpg');
        $uploadedFileMock->method('getClientOriginalName')->willReturn($originalName);
        $uploadedFileMock->method('getClientOriginalExtension')->willReturn('jpg');

        $request->files->add([
            'file' => $uploadedFileMock,
        ]);

        $this->providerMock
            ->expects(self::never())
            ->method('upload');

        $this->translatorMock
            ->expects(self::once())
            ->method('trans')
            ->with(
                'ngrm.edit.vue.upload.error.name_too_long',
                [
                    '%length%' => $expectedLength,
                    '%max%' => 240,
                ],
                'ngremotemedia',
            )
            ->willReturn('The folder and the file name are too long.');

        $response = $this->controller->__invoke($request);

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(
            ['detail' => 'The folder and the file name are too long.'],
            json_decode((string) $response->getContent(), true),
        );
    }

    /**
     * The folder counts only where it is part of the public ID: not in the
     * dynamic folder mode, unless the asset folder is used as the prefix.
     */
    #[DataProvider('folderOutsideOfPublicIdDataProvider')]
    public function testFolderIsCountedOnlyWhenItIsPartOfThePublicId(string $folderMode, bool $useAssetFolderAsPublicIdPrefix, bool $expectedRejected): void
    {
        $controller = new UploadController(
            $this->providerMock,
            $this->fileHashFactoryMock,
            $this->translatorMock,
            $folderMode,
            $useAssetFolderAsPublicIdPrefix,
        );

        // The file name alone fits, with the folder it's too long.
        $request = new Request();
        $request->request->add([
            'folder' => 'media/image',
            'filename' => str_repeat('a', 236) . '.jpg',
        ]);

        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->method('isFile')->willReturn(true);
        $uploadedFileMock->method('getRealPath')->willReturn('/var/www/project/media/images/sample_image.jpg');
        $uploadedFileMock->method('getClientOriginalName')->willReturn('sample_image.jpg');
        $uploadedFileMock->method('getClientOriginalExtension')->willReturn('jpg');

        $request->files->add([
            'file' => $uploadedFileMock,
        ]);

        $resource = new RemoteResource(
            remoteId: 'upload|image|' . str_repeat('a', 236),
            type: 'image',
            url: 'https://cloudinary.com/test/upload/image/long.jpg',
            md5: 'a522f23sf81aa0afd03387c37e2b6eax',
        );

        $this->fileHashFactoryMock
            ->expects($expectedRejected ? self::never() : self::once())
            ->method('createHash')
            ->willReturn('a522f23sf81aa0afd03387c37e2b6eax');

        $this->providerMock
            ->expects($expectedRejected ? self::never() : self::once())
            ->method('upload')
            ->willReturn($resource);

        $this->providerMock
            ->expects($expectedRejected ? self::never() : self::exactly(2))
            ->method('buildVariation')
            ->willReturn(new RemoteResourceVariation($resource, 'https://cloudinary.com/test/variation.jpg'));

        $this->translatorMock
            ->expects($expectedRejected ? self::once() : self::never())
            ->method('trans')
            ->with(
                'ngrm.edit.vue.upload.error.name_too_long',
                ['%length%' => 252, '%max%' => 240],
                'ngremotemedia',
            )
            ->willReturn('The folder and the file name are too long.');

        $response = $controller->__invoke($request);

        self::assertSame($expectedRejected ? Response::HTTP_BAD_REQUEST : Response::HTTP_OK, $response->getStatusCode());
    }

    public function testNameAloneIsStillLimitedWhenTheFolderIsNotPartOfThePublicId(): void
    {
        $controller = new UploadController(
            $this->providerMock,
            $this->fileHashFactoryMock,
            $this->translatorMock,
            CloudinaryProvider::FOLDER_MODE_DYNAMIC,
            false,
        );

        $request = new Request();
        $request->request->add([
            'folder' => 'media/image',
            'filename' => str_repeat('a', 237) . '.jpg',
        ]);

        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->method('isFile')->willReturn(true);
        $uploadedFileMock->method('getRealPath')->willReturn('/var/www/project/media/images/sample_image.jpg');
        $uploadedFileMock->method('getClientOriginalName')->willReturn('sample_image.jpg');
        $uploadedFileMock->method('getClientOriginalExtension')->willReturn('jpg');

        $request->files->add([
            'file' => $uploadedFileMock,
        ]);

        $this->providerMock
            ->expects(self::never())
            ->method('upload');

        $this->translatorMock
            ->expects(self::once())
            ->method('trans')
            ->with(
                'ngrm.edit.vue.upload.error.name_too_long',
                ['%length%' => 241, '%max%' => 240],
                'ngremotemedia',
            )
            ->willReturn('The file name is too long.');

        self::assertSame(Response::HTTP_BAD_REQUEST, $controller->__invoke($request)->getStatusCode());
    }

    public static function folderOutsideOfPublicIdDataProvider(): iterable
    {
        yield 'fixed folder mode' => [CloudinaryProvider::FOLDER_MODE_FIXED, false, true];

        yield 'dynamic folder mode with the asset folder as the prefix' => [CloudinaryProvider::FOLDER_MODE_DYNAMIC, true, true];

        yield 'dynamic folder mode' => [CloudinaryProvider::FOLDER_MODE_DYNAMIC, false, false];
    }

    public function testUploadLongestAllowedNameIsUploaded(): void
    {
        // "media/image/" and the file name are 240 characters together.
        $filename = str_repeat('a', 224) . '.jpg';

        $request = new Request();
        $request->request->add([
            'folder' => 'media/image',
            'filename' => $filename,
        ]);

        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->method('isFile')->willReturn(true);
        $uploadedFileMock->method('getRealPath')->willReturn('/var/www/project/media/images/sample_image.jpg');
        $uploadedFileMock->method('getClientOriginalName')->willReturn('sample_image.jpg');
        $uploadedFileMock->method('getClientOriginalExtension')->willReturn('jpg');

        $request->files->add([
            'file' => $uploadedFileMock,
        ]);

        $this->fileHashFactoryMock
            ->expects(self::once())
            ->method('createHash')
            ->willReturn('a522f23sf81aa0afd03387c37e2b6eax');

        $resource = new RemoteResource(
            remoteId: 'upload|image|media/image/' . str_repeat('a', 224),
            type: 'image',
            url: 'https://cloudinary.com/test/upload/image/media/image/long.jpg',
            md5: 'a522f23sf81aa0afd03387c37e2b6eax',
        );

        $this->providerMock
            ->expects(self::once())
            ->method('upload')
            ->willReturn($resource);

        $this->providerMock
            ->expects(self::exactly(2))
            ->method('buildVariation')
            ->willReturn(new RemoteResourceVariation($resource, 'https://cloudinary.com/test/variation.jpg'));

        $this->translatorMock
            ->expects(self::never())
            ->method('trans');

        $response = $this->controller->__invoke($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testEmptyFileIsRejectedBeforeUploading(): void
    {
        $request = new Request();

        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->method('isFile')->willReturn(true);
        $uploadedFileMock->method('getSize')->willReturn(0);

        $request->files->add(['file' => $uploadedFileMock]);

        $this->providerMock
            ->expects(self::never())
            ->method('upload');

        $this->translatorMock
            ->expects(self::once())
            ->method('trans')
            ->with('ngrm.edit.vue.upload.error.empty_file', [], 'ngremotemedia')
            ->willReturn('The file is empty.');

        $response = $this->controller->__invoke($request);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(['detail' => 'The file is empty.'], json_decode((string) $response->getContent(), true));
    }

    #[DataProvider('fileSizeUploadErrorDataProvider')]
    public function testFileOverServerLimitIsRejected(int $error): void
    {
        $request = new Request();

        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->method('getError')->willReturn($error);
        $uploadedFileMock->method('isFile')->willReturn(false);

        $request->files->add(['file' => $uploadedFileMock]);

        $this->providerMock
            ->expects(self::never())
            ->method('upload');

        $this->translatorMock
            ->expects(self::once())
            ->method('trans')
            ->with(
                'ngrm.edit.vue.upload.error.file_too_large',
                self::callback(static fn (array $parameters): bool => (bool) preg_match('/^\d+(\.\d)? (MB|kB|B)$/', $parameters['%max%'] ?? '')),
                'ngremotemedia',
            )
            ->willReturn('The file is too large.');

        $response = $this->controller->__invoke($request);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(['detail' => 'The file is too large.'], json_decode((string) $response->getContent(), true));
    }

    public static function fileSizeUploadErrorDataProvider(): iterable
    {
        return [
            'upload_max_filesize' => [UPLOAD_ERR_INI_SIZE],
            'MAX_FILE_SIZE of the form' => [UPLOAD_ERR_FORM_SIZE],
        ];
    }

    public function testRequestOverPostMaxSizeIsRejectedAsTooLarge(): void
    {
        $request = new Request();
        $request->server->set('CONTENT_LENGTH', (string) PHP_INT_MAX);

        $this->translatorMock
            ->expects(self::once())
            ->method('trans')
            ->with('ngrm.edit.vue.upload.error.file_too_large', self::arrayHasKey('%max%'), 'ngremotemedia')
            ->willReturn('The file is too large.');

        $response = $this->controller->__invoke($request);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(['detail' => 'The file is too large.'], json_decode((string) $response->getContent(), true));
    }

    #[DataProvider('rejectedByCloudinaryDataProvider')]
    public function testFileRejectedByCloudinaryReturnsTranslatedMessage(string $cloudinaryMessage, string $expectedMessageId, array $expectedParameters): void
    {
        $request = $this->createRequestWithValidFile();

        $this->providerMock
            ->expects(self::once())
            ->method('upload')
            ->willThrowException(new CloudinaryBadRequest($cloudinaryMessage));

        $this->translatorMock
            ->expects(self::once())
            ->method('trans')
            ->with($expectedMessageId, $expectedParameters, 'ngremotemedia')
            ->willReturn('Translated');

        $response = $this->controller->__invoke($request);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(['detail' => 'Translated'], json_decode((string) $response->getContent(), true));
    }

    public static function rejectedByCloudinaryDataProvider(): iterable
    {
        return [
            'empty file' => [
                'Empty file',
                'ngrm.edit.vue.upload.error.empty_file',
                [],
            ],
            'over the limit of the plan' => [
                'File size too large. Got 43306258. Maximum is 41943040.',
                'ngrm.edit.vue.upload.error.file_too_large',
                ['%max%' => '40 MB'],
            ],
            'limit of the free plan' => [
                'File size too large. Got 20000000. Maximum is 10485760.',
                'ngrm.edit.vue.upload.error.file_too_large',
                ['%max%' => '10 MB'],
            ],
            'limit under a megabyte' => [
                'File size too large. Got 2000. Maximum is 1536.',
                'ngrm.edit.vue.upload.error.file_too_large',
                ['%max%' => '1.5 kB'],
            ],
        ];
    }

    public function testOtherCloudinaryErrorIsNotHandled(): void
    {
        $request = $this->createRequestWithValidFile();

        $exception = new CloudinaryBadRequest('Invalid image file');

        $this->providerMock
            ->expects(self::once())
            ->method('upload')
            ->willThrowException($exception);

        $this->expectExceptionObject($exception);

        $this->controller->__invoke($request);
    }

    public static function tooLongNameDataProvider(): iterable
    {
        yield 'file name sent by the interface' => [
            ['folder' => 'media/image', 'filename' => str_repeat('a', 225) . '.jpg'],
            'sample_image.jpg',
            241,
        ];

        yield 'original file name' => [
            ['folder' => 'media/image'],
            str_repeat('a', 225) . '.jpg',
            241,
        ];

        yield 'no folder' => [
            ['folder' => '(root)', 'filename' => str_repeat('a', 237) . '.jpg'],
            'sample_image.jpg',
            241,
        ];

        yield 'multibyte characters are counted once' => [
            ['folder' => 'media/šđ', 'filename' => str_repeat('č', 228) . '.jpg'],
            'sample_image.jpg',
            241,
        ];
    }

    public static function rootFolderSentinelDataProvider(): iterable
    {
        yield 'empty' => [''];

        yield 'null string' => ['null'];

        yield 'undefined string' => ['undefined'];

        yield 'root sentinel' => ['(root)'];
    }

    private function createRequestWithValidFile(): Request
    {
        $request = new Request();
        $request->request->add(['folder' => 'media/image']);

        $uploadedFileMock = $this->createMock(UploadedFile::class);
        $uploadedFileMock->method('isFile')->willReturn(true);
        $uploadedFileMock->method('getSize')->willReturn(123);
        $uploadedFileMock->method('getRealPath')->willReturn('/var/www/project/media/images/sample_image.jpg');
        $uploadedFileMock->method('getClientOriginalName')->willReturn('sample_image.jpg');
        $uploadedFileMock->method('getClientOriginalExtension')->willReturn('jpg');

        $request->files->add(['file' => $uploadedFileMock]);

        $this->fileHashFactoryMock
            ->expects(self::once())
            ->method('createHash')
            ->willReturn('a522f23sf81aa0afd03387c37e2b6eax');

        return $request;
    }
}
