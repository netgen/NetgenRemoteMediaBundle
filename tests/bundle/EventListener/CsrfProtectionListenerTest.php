<?php

declare(strict_types=1);

namespace Netgen\Bundle\RemoteMediaBundle\Tests\EventListener;

use Netgen\Bundle\RemoteMediaBundle\EventListener\CsrfProtectionListener;
use Netgen\Bundle\RemoteMediaBundle\Security\CsrfProtection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function json_decode;

#[CoversClass(CsrfProtectionListener::class)]
final class CsrfProtectionListenerTest extends TestCase
{
    public function testSubscribedEvents(): void
    {
        self::assertSame(
            [KernelEvents::REQUEST => ['onKernelRequest', 0]],
            CsrfProtectionListener::getSubscribedEvents(),
        );
    }

    #[DataProvider('protectedRequestDataProvider')]
    public function testRequestWithoutValidTokenIsRefused(string $route, string $method, ?string $token): void
    {
        $event = $this->createEvent($route, $method, $token);

        $this->createListener(true)->onKernelRequest($event);

        $response = $event->getResponse();

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(
            ['detail' => 'The request could not be verified.'],
            json_decode((string) $response->getContent(), true),
        );
    }

    public static function protectedRequestDataProvider(): iterable
    {
        return [
            'upload without token' => ['netgen_remote_media_ajax_resource_upload', 'POST', null],
            'upload with wrong token' => ['netgen_remote_media_ajax_resource_upload', 'POST', 'wrong'],
            'folder create' => ['netgen_remote_media_ajax_folder_create', 'POST', null],
            'location create' => ['netgen_remote_media_ajax_location_create', 'POST', null],
            'location update' => ['netgen_remote_media_ajax_location_update', 'PUT', null],
            'location delete' => ['netgen_remote_media_ajax_location_delete', 'DELETE', null],
        ];
    }

    public function testRequestWithValidTokenPasses(): void
    {
        $event = $this->createEvent('netgen_remote_media_ajax_resource_upload', 'POST', 'valid');

        $this->createListener(true)->onKernelRequest($event);

        self::assertNull($event->getResponse());
    }

    #[DataProvider('unprotectedRequestDataProvider')]
    public function testOtherRequestsPass(string $route, string $method): void
    {
        $event = $this->createEvent($route, $method, null);

        $this->createListener(true)->onKernelRequest($event);

        self::assertNull($event->getResponse());
    }

    public static function unprotectedRequestDataProvider(): iterable
    {
        return [
            'browse' => ['netgen_remote_media_ajax_resource_browse', 'GET'],
            'folder load' => ['netgen_remote_media_ajax_folder_load', 'GET'],
            'configuration' => ['netgen_remote_media_ajax_configuration', 'GET'],
            'head' => ['netgen_remote_media_ajax_resource_view', 'HEAD'],
            'Cloudinary notification' => ['netgen_remote_media_callback_cloudinary_notify', 'POST'],
            'route of the application' => ['app_product_update', 'POST'],
        ];
    }

    public function testNothingIsCheckedWhenDisabled(): void
    {
        $event = $this->createEvent('netgen_remote_media_ajax_resource_upload', 'POST', null);

        $this->createListener(false)->onKernelRequest($event);

        self::assertNull($event->getResponse());
    }

    public function testSubRequestIsNotChecked(): void
    {
        $request = Request::create('/upload', 'POST');
        $request->attributes->set('_route', 'netgen_remote_media_ajax_resource_upload');

        $event = new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::SUB_REQUEST);

        $this->createListener(true)->onKernelRequest($event);

        self::assertNull($event->getResponse());
    }

    private function createListener(bool $enabled): CsrfProtectionListener
    {
        $tokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $tokenManager
            ->method('isTokenValid')
            ->willReturnCallback(static fn (CsrfToken $token): bool => $token->getId() === 'netgen_remote_media' && $token->getValue() === 'valid');

        $translator = $this->createMock(TranslatorInterface::class);
        $translator
            ->method('trans')
            ->with('ngrm.edit.vue.error.invalid_csrf_token', [], 'ngremotemedia')
            ->willReturn('The request could not be verified.');

        return new CsrfProtectionListener(new CsrfProtection($enabled, $tokenManager), $translator);
    }

    private function createEvent(string $route, string $method, ?string $token): RequestEvent
    {
        $request = Request::create('/ngremotemedia/ajax/test', $method);
        $request->attributes->set('_route', $route);

        if ($token !== null) {
            $request->headers->set('X-CSRF-Token', $token);
        }

        return new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
