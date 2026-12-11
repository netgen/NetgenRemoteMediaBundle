<?php

declare(strict_types=1);

namespace Netgen\Bundle\RemoteMediaBundle\Tests\Security;

use LogicException;
use Netgen\Bundle\RemoteMediaBundle\Security\CsrfProtection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

#[CoversClass(CsrfProtection::class)]
final class CsrfProtectionTest extends TestCase
{
    public function testDisabled(): void
    {
        $tokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $tokenManager->expects(self::never())->method('getToken');
        $tokenManager->expects(self::never())->method('isTokenValid');

        $csrfProtection = new CsrfProtection(false, $tokenManager);

        self::assertFalse($csrfProtection->isEnabled());
        self::assertNull($csrfProtection->getToken());
        self::assertTrue($csrfProtection->isTokenValid(null));
    }

    public function testDisabledWithoutTokenManager(): void
    {
        $csrfProtection = new CsrfProtection(false);

        self::assertNull($csrfProtection->getToken());
        self::assertTrue($csrfProtection->isTokenValid('anything'));
    }

    public function testEnabledWithoutTokenManagerFails(): void
    {
        $this->expectException(LogicException::class);

        new CsrfProtection(true);
    }

    public function testGetToken(): void
    {
        $tokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $tokenManager
            ->expects(self::once())
            ->method('getToken')
            ->with('netgen_remote_media')
            ->willReturn(new CsrfToken('netgen_remote_media', 'token-value'));

        $csrfProtection = new CsrfProtection(true, $tokenManager);

        self::assertTrue($csrfProtection->isEnabled());
        self::assertSame('token-value', $csrfProtection->getToken());
    }

    public function testValidToken(): void
    {
        $tokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $tokenManager
            ->expects(self::once())
            ->method('isTokenValid')
            ->with(new CsrfToken('netgen_remote_media', 'token-value'))
            ->willReturn(true);

        self::assertTrue((new CsrfProtection(true, $tokenManager))->isTokenValid('token-value'));
    }

    public function testWrongToken(): void
    {
        $tokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $tokenManager->method('isTokenValid')->willReturn(false);

        self::assertFalse((new CsrfProtection(true, $tokenManager))->isTokenValid('wrong'));
    }

    #[DataProvider('missingTokenDataProvider')]
    public function testMissingToken(mixed $value): void
    {
        $tokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $tokenManager->expects(self::never())->method('isTokenValid');

        self::assertFalse((new CsrfProtection(true, $tokenManager))->isTokenValid($value));
    }

    public static function missingTokenDataProvider(): iterable
    {
        return [
            'null' => [null],
            'empty' => [''],
            'not a string' => [['token']],
        ];
    }
}
