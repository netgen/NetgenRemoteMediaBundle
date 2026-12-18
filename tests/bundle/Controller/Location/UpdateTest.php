<?php

declare(strict_types=1);

namespace Netgen\Bundle\RemoteMediaBundle\Tests\Controller\Location;

use InvalidArgumentException;
use Netgen\Bundle\RemoteMediaBundle\Controller\Location\Update as UpdateController;
use Netgen\RemoteMedia\API\ProviderInterface;
use Netgen\RemoteMedia\API\Values\RemoteResource;
use Netgen\RemoteMedia\API\Values\RemoteResourceLocation;
use Netgen\RemoteMedia\Exception\RemoteResourceNotFoundException;
use Netgen\RemoteMedia\Service\RemoteResourceService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function json_encode;

#[CoversClass(UpdateController::class)]
final class UpdateTest extends TestCase
{
    private UpdateController $controller;

    private MockObject $providerMock;

    #[\Override]
    protected function setUp(): void
    {
        $this->providerMock = $this->createMock(ProviderInterface::class);
        $remoteResourceService = new RemoteResourceService($this->providerMock);
        $this->controller = new UpdateController($this->providerMock, $remoteResourceService);
    }

    public function testInvalid(): void
    {
        $request = new Request(content: json_encode(['id' => null]));

        self::expectException(InvalidArgumentException::class);

        $this->controller->__invoke(1, $request);
    }

    public function testWrongRemoteResource(): void
    {
        $request = new Request(content: json_encode(['id' => '2']));

        $location = new RemoteResourceLocation($this->getRemoteResource(), id: 1);

        $this->providerMock
            ->expects(self::once())
            ->method('loadLocation')
            ->with(1)
            ->willReturn($location);

        self::expectException(InvalidArgumentException::class);

        $this->controller->__invoke($location->getId(), $request);
    }

    public function testSuccess(): void
    {
        $request = new Request(
            content: json_encode([
                'id' => '1',
                'alternateText' => 'altText',
                'caption' => 'caption',
                'tags' => [],
            ]),
        );

        $location = new RemoteResourceLocation($this->getRemoteResource(), id: 1);

        $this->providerMock
            ->expects(self::once())
            ->method('loadLocation')
            ->with(1)
            ->willReturn($location);

        $response = $this->controller->__invoke($location->getId(), $request);

        self::assertInstanceOf(
            Response::class,
            $response,
        );

        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
        );
    }

    public function testFormOpenedBeforeTheBackfillSendsTheLegacyRemoteId(): void
    {
        $request = new Request(
            content: json_encode([
                'id' => 'upload|image|media/sample',
                'alternateText' => 'altText',
                'caption' => 'caption',
                'tags' => [],
            ]),
        );

        $resource = $this->getRemoteResource()->setLegacyRemoteId('upload|image|media/sample');
        $location = new RemoteResourceLocation($resource, id: 1);

        $this->providerMock
            ->expects(self::once())
            ->method('loadLocation')
            ->with(1)
            ->willReturn($location);

        $response = $this->controller->__invoke($location->getId(), $request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testResourceMissingOnRemoteIsKept(): void
    {
        $request = new Request(
            content: json_encode([
                'id' => '1',
                'alternateText' => 'New alt text',
                'caption' => 'caption',
                'tags' => [],
                'watermarkText' => 'Watermark',
            ]),
        );

        $location = new RemoteResourceLocation($this->getRemoteResource(), id: 1);

        $this->providerMock
            ->expects(self::once())
            ->method('loadLocation')
            ->with(1)
            ->willReturn($location);

        $this->providerMock
            ->expects(self::once())
            ->method('updateOnRemote')
            ->willThrowException(new RemoteResourceNotFoundException('1'));

        $this->providerMock
            ->expects(self::never())
            ->method('remove');

        $this->providerMock
            ->expects(self::once())
            ->method('store')
            ->with($location->getRemoteResource());

        $this->providerMock
            ->expects(self::once())
            ->method('storeLocation')
            ->with($location);

        $response = $this->controller->__invoke($location->getId(), $request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('New alt text', $location->getRemoteResource()->getAltText());
        self::assertSame('Watermark', $location->getWatermarkText());
    }

    public function testValuesTakenOverFromAnotherFieldKeepTheStoredOnes(): void
    {
        $request = new Request(
            content: json_encode([
                'id' => '1',
                'alternateText' => 'Alt text from the form field',
                'caption' => 'New caption',
                'tags' => ['from-field'],
                'takenOver' => ['alternateText', 'tags'],
            ]),
        );

        $location = new RemoteResourceLocation($this->getRemoteResource(), id: 1);

        $this->providerMock
            ->expects(self::once())
            ->method('loadLocation')
            ->with(1)
            ->willReturn($location);

        $this->providerMock
            ->expects(self::once())
            ->method('updateOnRemote')
            ->with($location->getRemoteResource());

        $this->controller->__invoke($location->getId(), $request);

        self::assertSame('altText', $location->getRemoteResource()->getAltText());
        self::assertSame('New caption', $location->getRemoteResource()->getCaption());
        self::assertSame([], $location->getRemoteResource()->getTags());
    }

    public function testOnlyValuesTakenOverAreNotWritten(): void
    {
        $request = new Request(
            content: json_encode([
                'id' => '1',
                'alternateText' => 'Alt text from the form field',
                'caption' => 'caption',
                'tags' => [],
                'takenOver' => ['alternateText'],
            ]),
        );

        $location = new RemoteResourceLocation($this->getRemoteResource(), id: 1);

        $this->providerMock
            ->expects(self::once())
            ->method('loadLocation')
            ->with(1)
            ->willReturn($location);

        $this->providerMock
            ->expects(self::never())
            ->method('updateOnRemote');

        $this->controller->__invoke($location->getId(), $request);

        self::assertSame('altText', $location->getRemoteResource()->getAltText());
    }

    private function getRemoteResource(): RemoteResource
    {
        return new RemoteResource(
            remoteId: '1',
            type: 'image',
            url: 'url',
            md5: 'md5',
            altText: 'altText',
            caption: 'caption',
            tags: [],
        );
    }
}
