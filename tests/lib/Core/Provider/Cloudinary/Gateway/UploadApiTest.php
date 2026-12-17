<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Tests\Core\Provider\Cloudinary\Gateway;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\Gateway\UploadApi;
use Netgen\RemoteMedia\Tests\Core\Provider\Cloudinary\CloudinaryConfigurationInitializer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

use function parse_str;

#[CoversClass(UploadApi::class)]
final class UploadApiTest extends TestCase
{
    public function testDestroyByAssetId(): void
    {
        $this->assertDestroyRequest(['invalidate' => true], ['asset_id' => 'a1b2', 'invalidate' => '1']);
    }

    public function testDestroyByAssetIdWithoutInvalidation(): void
    {
        $this->assertDestroyRequest([], ['asset_id' => 'a1b2']);
    }

    /**
     * @param array<string, string> $expectedParams
     */
    private function assertDestroyRequest(array $options, array $expectedParams): void
    {
        /** @var array<int, array{request: RequestInterface}> $history */
        $history = [];
        $handlerStack = HandlerStack::create(new MockHandler([new Response(200, [], '{"result":"ok"}')]));
        $handlerStack->push(Middleware::history($history));

        $uploadApi = new UploadApi(CloudinaryConfigurationInitializer::getConfiguration());
        $uploadApi->setHttpClient(new Client(['handler' => $handlerStack]));

        $response = $uploadApi->destroyByAssetId('a1b2', $options);

        self::assertSame('ok', $response['result']);
        self::assertCount(1, $history);

        $request = $history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v1_1/' . CloudinaryConfigurationInitializer::CLOUD_NAME . '/asset/destroy', $request->getUri()->getPath());

        parse_str((string) $request->getBody(), $params);

        foreach ($expectedParams as $name => $value) {
            self::assertSame($value, $params[$name] ?? null, $name);
        }

        self::assertArrayNotHasKey('public_id', $params);
        self::assertArrayHasKey('signature', $params);
        self::assertSame(CloudinaryConfigurationInitializer::API_KEY, $params['api_key']);
    }
}
