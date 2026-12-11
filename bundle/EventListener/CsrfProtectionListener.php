<?php

declare(strict_types=1);

namespace Netgen\Bundle\RemoteMediaBundle\EventListener;

use Netgen\Bundle\RemoteMediaBundle\Security\CsrfProtection;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Translation\TranslatorInterface;

use function is_string;
use function str_starts_with;

/**
 * Refuses a request to an AJAX endpoint of the bundle which changes something
 * (any method but GET, HEAD and OPTIONS) without a valid CSRF token.
 */
final class CsrfProtectionListener implements EventSubscriberInterface
{
    private const ROUTE_PREFIX = 'netgen_remote_media_ajax_';

    public function __construct(
        private readonly CsrfProtection $csrfProtection,
        private readonly TranslatorInterface $translator,
    ) {}

    public static function getSubscribedEvents(): array
    {
        // After the router (32), the locale (16) and the firewall (8)
        return [KernelEvents::REQUEST => ['onKernelRequest', 0]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$this->csrfProtection->isEnabled() || !$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $route = $request->attributes->get('_route');

        if (!is_string($route) || !str_starts_with($route, self::ROUTE_PREFIX) || $request->isMethodSafe()) {
            return;
        }

        if ($this->csrfProtection->isTokenValid($request->headers->get(CsrfProtection::HEADER))) {
            return;
        }

        $event->setResponse(
            new JsonResponse(
                [
                    'detail' => $this->translator->trans(
                        'ngrm.edit.vue.error.invalid_csrf_token',
                        [],
                        'ngremotemedia',
                    ),
                ],
                Response::HTTP_FORBIDDEN,
            ),
        );
    }
}
