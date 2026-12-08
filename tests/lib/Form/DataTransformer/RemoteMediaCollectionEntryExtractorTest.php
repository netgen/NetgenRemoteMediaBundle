<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Tests\Form\DataTransformer;

use Netgen\RemoteMedia\Form\DataTransformer\RemoteMediaCollectionEntryExtractor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Form\Exception\TransformationFailedException;

use function array_column;
use function json_encode;

#[CoversClass(RemoteMediaCollectionEntryExtractor::class)]
final class RemoteMediaCollectionEntryExtractorTest extends TestCase
{
    public function testFromPayloadNormalizesEntries(): void
    {
        $payload = json_encode([
            [
                'locationId' => 12,
                'remoteId' => 'upload|image|first.jpg',
                'type' => 'image',
                'altText' => 'Alt',
                'caption' => 'Caption',
                'altTextOverride' => 'Local alt',
                'captionOverride' => 'Local caption',
                'watermarkText' => 'Watermark',
                'tags' => ['one', '', 'two'],
                'cropSettings' => '{"hero":{"x":1,"y":2,"w":300,"h":200}}',
                'source' => 'own_source',
                'loaded' => ['altText' => 'Old alt', 'caption' => '', 'tags' => ['one', '']],
            ],
            [
                'locationId' => '',
                'remoteId' => 'upload|image|second.jpg',
                'caption' => '',
                'source' => '',
            ],
            [
                'locationId' => '15',
                'remoteId' => 'upload|image|third.jpg',
                'altText' => null,
                'tags' => null,
                'cropSettings' => null,
                'loaded' => [],
            ],
        ]);

        self::assertSame(
            [
                [
                    'locationId' => 12,
                    'remoteId' => 'upload|image|first.jpg',
                    'type' => 'image',
                    'altText' => 'Alt',
                    'caption' => 'Caption',
                    'altTextOverride' => 'Local alt',
                    'captionOverride' => 'Local caption',
                    'watermarkText' => 'Watermark',
                    'tags' => ['one', 'two'],
                    'cropSettings' => '{"hero":{"x":1,"y":2,"w":300,"h":200}}',
                    'source' => 'own_source',
                    'loaded' => ['altText' => 'Old alt', 'caption' => null, 'tags' => ['one']],
                ],
                [
                    'locationId' => null,
                    'remoteId' => 'upload|image|second.jpg',
                    'type' => null,
                    'altText' => null,
                    'caption' => null,
                    'altTextOverride' => null,
                    'captionOverride' => null,
                    'watermarkText' => null,
                    'tags' => [],
                    'cropSettings' => '{}',
                    'source' => 'form_gallery',
                    'loaded' => null,
                ],
                [
                    'locationId' => 15,
                    'remoteId' => 'upload|image|third.jpg',
                    'type' => null,
                    'altText' => null,
                    'caption' => null,
                    'altTextOverride' => null,
                    'captionOverride' => null,
                    'watermarkText' => null,
                    'tags' => [],
                    'cropSettings' => '{}',
                    'source' => 'form_gallery',
                    'loaded' => ['altText' => null, 'caption' => null, 'tags' => []],
                ],
            ],
            RemoteMediaCollectionEntryExtractor::fromPayload($payload, 'form_gallery'),
        );
    }

    public function testFromPayloadReturnsNoEntriesForEmptyList(): void
    {
        self::assertSame([], RemoteMediaCollectionEntryExtractor::fromPayload('[]'));
    }

    public function testFromPayloadSkipsEntriesWithoutRemoteId(): void
    {
        $entries = RemoteMediaCollectionEntryExtractor::fromPayload(json_encode([
            ['remoteId' => 'r1'],
            ['caption' => 'no remote ID'],
            ['remoteId' => ''],
            ['remoteId' => null],
            ['remoteId' => 'r2'],
        ]));

        self::assertSame(['r1', 'r2'], array_column($entries, 'remoteId'));
    }

    public function testFromPayloadKeepsOnlyTheFirstEntryOfARepeatedLocation(): void
    {
        $entries = RemoteMediaCollectionEntryExtractor::fromPayload(json_encode([
            ['locationId' => 6, 'remoteId' => 'r1', 'caption' => 'first'],
            ['locationId' => 7, 'remoteId' => 'r2'],
            ['locationId' => '6', 'remoteId' => 'r1', 'caption' => 'repeated'],
        ]));

        self::assertSame([6, 7], array_column($entries, 'locationId'));
        self::assertSame(['first', null], array_column($entries, 'caption'));
    }

    /**
     * The interface doesn't let the same resource be added to a field twice,
     * so a new entry repeating a resource of the payload is left out.
     */
    public function testFromPayloadKeepsOnlyOneNewEntryOfAResource(): void
    {
        $entries = RemoteMediaCollectionEntryExtractor::fromPayload(json_encode([
            ['remoteId' => 'r1', 'caption' => 'new, r1 has a location further down'],
            ['locationId' => 6, 'remoteId' => 'r1', 'caption' => 'location of r1'],
            ['locationId' => null, 'remoteId' => 'r1', 'caption' => 'new, r1 has a location'],
            ['remoteId' => 'r2', 'caption' => 'first new entry of r2'],
            ['locationId' => '', 'remoteId' => 'r2', 'caption' => 'second new entry of r2'],
            ['remoteId' => 'r3', 'caption' => 'only entry of r3'],
        ]));

        self::assertSame(
            ['location of r1', 'first new entry of r2', 'only entry of r3'],
            array_column($entries, 'caption'),
        );
    }

    /**
     * Two stored locations of the same resource (eg. from before the interface
     * prevented it) are both kept.
     */
    public function testFromPayloadKeepsStoredLocationsOfTheSameResource(): void
    {
        $entries = RemoteMediaCollectionEntryExtractor::fromPayload(json_encode([
            ['locationId' => 6, 'remoteId' => 'r1'],
            ['locationId' => 7, 'remoteId' => 'r1'],
        ]));

        self::assertSame([6, 7], array_column($entries, 'locationId'));
    }

    #[DataProvider('acceptedEntryDataProvider')]
    public function testFromPayloadAcceptsEntry(array $entry, string $field, mixed $expectedValue): void
    {
        $entries = RemoteMediaCollectionEntryExtractor::fromPayload(json_encode([$entry]));

        self::assertCount(1, $entries);
        self::assertSame($expectedValue, $entries[0][$field]);
    }

    #[DataProvider('invalidPayloadDataProvider')]
    public function testFromPayloadRejectsInvalidPayload(mixed $payload): void
    {
        $this->expectException(TransformationFailedException::class);
        $this->expectExceptionMessage('The remote media collection payload');

        RemoteMediaCollectionEntryExtractor::fromPayload($payload);
    }

    #[DataProvider('invalidEntryDataProvider')]
    public function testFromPayloadRejectsEntryFieldsOfUnexpectedType(mixed $entry, string $expectedMessage): void
    {
        $this->expectException(TransformationFailedException::class);
        $this->expectExceptionMessage($expectedMessage);

        RemoteMediaCollectionEntryExtractor::fromPayload(json_encode([$entry]));
    }

    public function testFromPayloadLenientSkipsWhatCannotBeRead(): void
    {
        $entries = RemoteMediaCollectionEntryExtractor::fromPayloadLenient(
            json_encode([
                ['remoteId' => 'r1', 'cropSettings' => ['hero' => ['x' => 1]]],
                'not an entry',
                ['remoteId' => 'r2', 'caption' => 'kept'],
                ['remoteId' => 'r3', 'tags' => 'not a list'],
                ['locationId' => 4, 'remoteId' => 'r4'],
                ['locationId' => 4, 'remoteId' => 'r4'],
            ]),
            'form_gallery',
        );

        self::assertSame(['r2', 'r4'], array_column($entries, 'remoteId'));
        self::assertSame(['kept', null], array_column($entries, 'caption'));
        self::assertSame(['form_gallery', 'form_gallery'], array_column($entries, 'source'));
    }

    #[DataProvider('invalidPayloadDataProvider')]
    public function testFromPayloadLenientReturnsNoEntriesForInvalidPayload(mixed $payload): void
    {
        self::assertSame([], RemoteMediaCollectionEntryExtractor::fromPayloadLenient($payload));
    }

    public static function invalidPayloadDataProvider(): iterable
    {
        return [
            'missing' => [null],
            'empty string' => [''],
            'not a string' => [['remoteId' => 'r1']],
            'malformed JSON' => ['{"remoteId":'],
            'JSON scalar' => ['"r1"'],
            'JSON object' => ['{"remoteId":"r1"}'],
            'empty JSON object' => ['{}'],
            'JSON null' => ['null'],
        ];
    }

    public static function acceptedEntryDataProvider(): iterable
    {
        return [
            'location ID as a numeric string' => [
                ['remoteId' => 'r1', 'locationId' => '12'],
                'locationId',
                12,
            ],
            'location ID as an empty string' => [
                ['remoteId' => 'r1', 'locationId' => ''],
                'locationId',
                null,
            ],
            'missing crop settings' => [
                ['remoteId' => 'r1'],
                'cropSettings',
                '{}',
            ],
            'empty crop settings' => [
                ['remoteId' => 'r1', 'cropSettings' => ''],
                'cropSettings',
                '{}',
            ],
            // Twig prints an empty array of crop settings as a list.
            'crop settings as an empty list' => [
                ['remoteId' => 'r1', 'cropSettings' => '[]'],
                'cropSettings',
                '[]',
            ],
            // Anything but the coordinates of a variation is ignored when the crop settings are resolved.
            'crop settings as a list' => [
                ['remoteId' => 'r1', 'cropSettings' => '[1,2]'],
                'cropSettings',
                '[1,2]',
            ],
            'variation which is not an object' => [
                ['remoteId' => 'r1', 'cropSettings' => '{"hero":"wide","small":{"x":1,"y":2,"w":3,"h":4}}'],
                'cropSettings',
                '{"hero":"wide","small":{"x":1,"y":2,"w":3,"h":4}}',
            ],
        ];
    }

    public static function invalidEntryDataProvider(): iterable
    {
        return [
            'location ID is negative' => [
                ['remoteId' => 'r1', 'locationId' => -6],
                'The "locationId" field of a remote media collection entry must be a positive integer, int given',
            ],
            'location ID is a negative numeric string' => [
                ['remoteId' => 'r1', 'locationId' => '-6'],
                'The "locationId" field of a remote media collection entry must be a positive integer, string given',
            ],
            'location ID is a float' => [
                ['remoteId' => 'r1', 'locationId' => 6.5],
                'The "locationId" field of a remote media collection entry must be a positive integer, float given',
            ],
            'location ID is a float string' => [
                ['remoteId' => 'r1', 'locationId' => '6.0'],
                'The "locationId" field of a remote media collection entry must be a positive integer, string given',
            ],
            'location ID is a zero string' => [
                ['remoteId' => 'r1', 'locationId' => '0'],
                'The "locationId" field of a remote media collection entry must be a positive integer, int given',
            ],
            'crop coordinate is a float' => [
                ['remoteId' => 'r1', 'cropSettings' => '{"hero":{"x":1.5,"y":2,"w":3,"h":4}}'],
                'The "cropSettings" field of a remote media collection entry must be a JSON string with integer crop coordinates, float given',
            ],
            'crop settings are a JSON scalar' => [
                ['remoteId' => 'r1', 'cropSettings' => '5'],
                'The "cropSettings" field of a remote media collection entry must be a JSON string holding an object, int given',
            ],
            'entry is a string' => [
                'r1',
                'entry must be a JSON object, string given',
            ],
            'remote ID is a number' => [
                ['remoteId' => 5],
                'The "remoteId" field of a remote media collection entry must be a string, int given',
            ],
            'location ID is a list' => [
                ['remoteId' => 'r1', 'locationId' => ['nested']],
                'The "locationId" field of a remote media collection entry must be a positive integer, array given',
            ],
            'location ID is not numeric' => [
                ['remoteId' => 'r1', 'locationId' => 'abc'],
                'The "locationId" field of a remote media collection entry must be a positive integer, string given',
            ],
            'location ID is zero' => [
                ['remoteId' => 'r1', 'locationId' => 0],
                'The "locationId" field of a remote media collection entry must be a positive integer, int given',
            ],
            'alt text is an object' => [
                ['remoteId' => 'r1', 'altText' => ['en' => 'Alt']],
                'The "altText" field of a remote media collection entry must be a string, array given',
            ],
            'caption is a number' => [
                ['remoteId' => 'r1', 'caption' => 1.5],
                'The "caption" field of a remote media collection entry must be a string, float given',
            ],
            'alt text override is a boolean' => [
                ['remoteId' => 'r1', 'altTextOverride' => true],
                'The "altTextOverride" field of a remote media collection entry must be a string, bool given',
            ],
            'watermark text is a list' => [
                ['remoteId' => 'r1', 'watermarkText' => ['text']],
                'The "watermarkText" field of a remote media collection entry must be a string, array given',
            ],
            'source is a list' => [
                ['remoteId' => 'r1', 'source' => ['form']],
                'The "source" field of a remote media collection entry must be a string, array given',
            ],
            'tags are a string' => [
                ['remoteId' => 'r1', 'tags' => 'one,two'],
                'The "tags" field of a remote media collection entry must be a list of strings, string given',
            ],
            'a tag is a list' => [
                ['remoteId' => 'r1', 'tags' => ['one', ['two']]],
                'The "tags" field of a remote media collection entry must be a list of strings, array given',
            ],
            'loaded values are a list' => [
                ['remoteId' => 'r1', 'loaded' => ['alt']],
                'The "loaded" field of a remote media collection entry must be an object, array given',
            ],
            'loaded alt text is a list' => [
                ['remoteId' => 'r1', 'loaded' => ['altText' => ['alt']]],
                'The "loaded" field of a remote media collection entry must be an object with the altText, caption and tags fields, array given',
            ],
            'crop settings are an object' => [
                ['remoteId' => 'r1', 'cropSettings' => ['hero' => ['x' => 1, 'y' => 2, 'w' => 3, 'h' => 4]]],
                'The "cropSettings" field of a remote media collection entry must be a JSON string, array given',
            ],
            'crop settings are an empty object' => [
                ['remoteId' => 'r1', 'cropSettings' => new stdClass()],
                'The "cropSettings" field of a remote media collection entry must be a JSON string, array given',
            ],
            'crop settings are not JSON' => [
                ['remoteId' => 'r1', 'cropSettings' => 'hero'],
                'The "cropSettings" field of a remote media collection entry must be a JSON string holding an object, null given',
            ],
            'crop coordinate is a string' => [
                ['remoteId' => 'r1', 'cropSettings' => '{"hero":{"x":"1","y":2,"w":3,"h":4}}'],
                'The "cropSettings" field of a remote media collection entry must be a JSON string with integer crop coordinates, string given',
            ],
        ];
    }
}
