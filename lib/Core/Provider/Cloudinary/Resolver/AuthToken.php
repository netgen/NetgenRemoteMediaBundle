<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Core\Provider\Cloudinary\Resolver;

use DateTimeImmutable;
use Netgen\RemoteMedia\API\Values\AuthToken as AuthTokenEntity;

final readonly class AuthToken
{
    public function __construct(
        private ?string $encryptionKey = null
    ) {}

    public function resolve(AuthTokenEntity $token): array
    {
        $options = [
            'secure' => true,
            'sign_url' => true,
            'auth_token' => [
                'key' => $this->encryptionKey,
            ],
        ];

        if ($token->getStartsAt() instanceof DateTimeImmutable) {
            $options['auth_token']['start_time'] = $token->getStartsAt()->getTimestamp();
        }

        if ($token->getExpiresAt() instanceof DateTimeImmutable) {
            $options['auth_token']['expiration'] = $token->getExpiresAt()->getTimestamp();
        }

        if ($token->getIpAddress()) {
            $options['auth_token']['ip'] = $token->getIpAddress();
        }

        return $options;
    }

    public function hasEncryptionKey(): bool
    {
        return $this->encryptionKey !== null;
    }
}
