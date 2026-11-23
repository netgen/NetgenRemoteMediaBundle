<?php

declare(strict_types=1);

namespace Netgen\Bundle\RemoteMediaBundle\Tests\Controller;

use Netgen\Bundle\RemoteMediaBundle\Controller\Configuration as ConfigurationController;
use Netgen\Bundle\RemoteMediaBundle\Security\CsrfProtection;
use Netgen\Bundle\RemoteMediaBundle\Translation\VueTranslations;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CloudinaryProvider;
use Netgen\RemoteMedia\Core\Resolver\Variation as VariationResolver;
use Netgen\RemoteMedia\Core\Transformation\Registry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function json_decode;

#[CoversClass(ConfigurationController::class)]
#[CoversClass(VueTranslations::class)]
#[CoversClass(CsrfProtection::class)]
final class ConfigurationTest extends TestCase
{
    #[DataProvider('folderScopedUploadsDataProvider')]
    public function testFolderScopedUploads(string $folderMode, bool $useAssetFolderAsPublicIdPrefix, bool $expected): void
    {
        $data = $this->invoke($folderMode, $useAssetFolderAsPublicIdPrefix);

        self::assertSame($expected, $data['folderScopedUploads']);
    }

    public static function folderScopedUploadsDataProvider(): iterable
    {
        yield [CloudinaryProvider::FOLDER_MODE_FIXED, false, true];

        yield [CloudinaryProvider::FOLDER_MODE_FIXED, true, true];

        yield [CloudinaryProvider::FOLDER_MODE_DYNAMIC, false, false];

        yield [CloudinaryProvider::FOLDER_MODE_DYNAMIC, true, true];
    }

    public function testExistingResourceTranslations(): void
    {
        $data = $this->invoke(CloudinaryProvider::FOLDER_MODE_FIXED, false);

        self::assertArrayHasKey('upload_error_existing_resource', $data['translations']);
        self::assertArrayHasKey('upload_error_existing_resource_in_folder', $data['translations']);
    }

    public function testTranslationsUseTheSharedList(): void
    {
        $data = $this->invoke(CloudinaryProvider::FOLDER_MODE_FIXED, false);

        self::assertSame(VueTranslations::MESSAGES, $data['translations']);
    }

    public function testNoCsrfTokenWithoutProtection(): void
    {
        self::assertArrayNotHasKey('csrfToken', $this->invoke(CloudinaryProvider::FOLDER_MODE_FIXED, false));
        self::assertArrayNotHasKey('csrfToken', $this->invoke(CloudinaryProvider::FOLDER_MODE_FIXED, false, new CsrfProtection(false)));
    }

    public function testCsrfTokenWithProtection(): void
    {
        $tokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $tokenManager->method('getToken')->willReturn(new CsrfToken('netgen_remote_media', 'token-value'));

        $data = $this->invoke(CloudinaryProvider::FOLDER_MODE_FIXED, false, new CsrfProtection(true, $tokenManager));

        self::assertSame('token-value', $data['csrfToken']);
    }

    private function invoke(string $folderMode, bool $useAssetFolderAsPublicIdPrefix, ?CsrfProtection $csrfProtection = null): array
    {
        $translatorMock = $this->createMock(TranslatorInterface::class);
        $translatorMock->method('trans')->willReturnArgument(0);

        $controller = new ConfigurationController(
            $this->createMock(RouterInterface::class),
            new VueTranslations($translatorMock),
            new VariationResolver(new Registry(), null, []),
            $folderMode,
            $useAssetFolderAsPublicIdPrefix,
            $csrfProtection,
        );

        return json_decode((string) $controller(new Request())->getContent(), true);
    }
}
