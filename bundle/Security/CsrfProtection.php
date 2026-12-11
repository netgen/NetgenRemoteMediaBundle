<?php

declare(strict_types=1);

namespace Netgen\Bundle\RemoteMediaBundle\Security;

use LogicException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

use function is_string;

/**
 * CSRF protection of the AJAX endpoints which change something (upload, folder
 * create, location create, update and delete), enabled with the
 * "netgen_remote_media.csrf_protection" setting.
 *
 * The interface gets the token in its configuration ("csrfToken") and sends it
 * in the header of those requests.
 */
final class CsrfProtection
{
    public const TOKEN_ID = 'netgen_remote_media';

    public const HEADER = 'X-CSRF-Token';

    public function __construct(
        private readonly bool $enabled,
        private readonly ?CsrfTokenManagerInterface $tokenManager = null,
    ) {
        if ($this->enabled && $this->tokenManager === null) {
            throw new LogicException('The CSRF protection of Netgen Remote Media needs the CSRF token manager of Symfony. Install "symfony/security-csrf" and enable "framework.csrf_protection".');
        }
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * The token for the interface, null when the protection is disabled.
     */
    public function getToken(): ?string
    {
        if (!$this->enabled || $this->tokenManager === null) {
            return null;
        }

        return $this->tokenManager->getToken(self::TOKEN_ID)->getValue();
    }

    /**
     * Always true when the protection is disabled.
     */
    public function isTokenValid(mixed $value): bool
    {
        if (!$this->enabled || $this->tokenManager === null) {
            return true;
        }

        if (!is_string($value) || $value === '') {
            return false;
        }

        return $this->tokenManager->isTokenValid(new CsrfToken(self::TOKEN_ID, $value));
    }
}
