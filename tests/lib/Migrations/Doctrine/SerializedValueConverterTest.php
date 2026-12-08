<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Tests\Migrations\Doctrine;

use Netgen\RemoteMedia\API\Values\CropSettings;
use Netgen\RemoteMedia\API\Values\Folder;
use Netgen\RemoteMedia\Migrations\Doctrine\SerializedValueConverter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use UnexpectedValueException;

use function serialize;
use function unserialize;

#[CoversClass(SerializedValueConverter::class)]
final class SerializedValueConverterTest extends TestCase
{
    private SerializedValueConverter $converter;

    protected function setUp(): void
    {
        $this->converter = new SerializedValueConverter();
    }

    public static function emptyValueDataProvider(): iterable
    {
        return [
            'NULL' => [null],
            'empty' => [''],
            'serialized null' => ['N;'],
        ];
    }

    public function testFolderToPath(): void
    {
        $folder = new Folder('child', new Folder('parent', new Folder('root')));

        self::assertSame('root/parent/child', $this->converter->folderToPath(serialize($folder)));
        self::assertSame('root', $this->converter->folderToPath(serialize(new Folder('root'))));
    }

    #[DataProvider('emptyValueDataProvider')]
    public function testFolderToPathWithEmptyValue(?string $value): void
    {
        self::assertNull($this->converter->folderToPath($value));
    }

    public function testFolderToPathRefusesOtherValues(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('The value is not a serialized folder.');

        $this->converter->folderToPath(serialize(['root']));
    }

    public function testFolderToPathRefusesAFolderNameWithASlash(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('a folder name contains "/"');

        $this->converter->folderToPath(serialize(new Folder('a/b')));
    }

    public function testFolderToPathRefusesAnInvalidValue(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('The value is not a valid serialized value.');

        $this->converter->folderToPath('O:8:"broken');
    }

    public function testPathToFolder(): void
    {
        $folder = new Folder('child', new Folder('root'));

        self::assertSame(serialize($folder), $this->converter->pathToFolder('root/child'));
        self::assertNull($this->converter->pathToFolder(null));
    }

    public function testArrayToJsonAndBack(): void
    {
        $metadata = [
            'width' => 1920,
            'ratio' => 1.0,
            'name' => 'Šešir/ćup "x"',
            'nested' => ['a' => [1, 2], 'empty' => []],
            'null' => null,
            'flag' => false,
        ];

        $json = $this->converter->arrayToJson(serialize($metadata));

        self::assertSame(
            '{"width":1920,"ratio":1.0,"name":"Šešir/ćup \"x\"","nested":{"a":[1,2],"empty":[]},"null":null,"flag":false}',
            $json,
        );
        self::assertSame($metadata, unserialize($this->converter->jsonToArray($json)));
    }

    public function testArrayToJsonKeepsListsAndKeys(): void
    {
        self::assertSame('["a","b"]', $this->converter->arrayToJson(serialize(['a', 'b'])));
        self::assertSame('{"1":"a","3":"b"}', $this->converter->arrayToJson(serialize([1 => 'a', 3 => 'b'])));
        self::assertSame('[]', $this->converter->arrayToJson('a:0:{}'));
        self::assertSame([1 => 'a', 3 => 'b'], unserialize($this->converter->jsonToArray('{"1":"a","3":"b"}')));
    }

    #[DataProvider('emptyValueDataProvider')]
    public function testArrayToJsonWithEmptyValue(?string $value): void
    {
        self::assertNull($this->converter->arrayToJson($value));
    }

    public function testJsonToArrayWithNull(): void
    {
        self::assertNull($this->converter->jsonToArray(null));
    }

    public function testArrayToJsonRefusesObjects(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('it contains objects');

        $this->converter->arrayToJson(serialize(['object' => new stdClass()]));
    }

    public function testArrayToJsonRefusesInvalidUtf8(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('can\'t be stored as JSON');

        $this->converter->arrayToJson(serialize(["\xB1\x31"]));
    }

    public function testArrayToJsonRefusesOtherValues(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('The value is not a serialized array.');

        $this->converter->arrayToJson(serialize('string'));
    }

    public function testCropSettingsToJsonAndBack(): void
    {
        $cropSettings = [
            new CropSettings('small', 10, 20, 300, 200),
            new CropSettings('large', 0, 0, 1920, 1080),
        ];

        $json = $this->converter->cropSettingsToJson(serialize($cropSettings));

        self::assertSame(
            '[{"variationName":"small","x":10,"y":20,"width":300,"height":200},{"variationName":"large","x":0,"y":0,"width":1920,"height":1080}]',
            $json,
        );
        self::assertSame(serialize($cropSettings), $this->converter->jsonToCropSettings($json));
    }

    public function testCropSettingsToJsonKeepsKeys(): void
    {
        $cropSettings = ['small' => new CropSettings('small', 1, 2, 3, 4)];

        $json = $this->converter->cropSettingsToJson(serialize($cropSettings));

        self::assertSame('{"small":{"variationName":"small","x":1,"y":2,"width":3,"height":4}}', $json);
        self::assertSame(serialize($cropSettings), $this->converter->jsonToCropSettings($json));
    }

    #[DataProvider('emptyValueDataProvider')]
    public function testCropSettingsToJsonWithEmptyValue(?string $value): void
    {
        self::assertSame('[]', $this->converter->cropSettingsToJson($value));
    }

    public function testCropSettingsToJsonRefusesOtherValues(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('The value is not a serialized array of crop settings.');

        $this->converter->cropSettingsToJson(serialize([['x' => 1]]));
    }

    public function testJsonToCropSettingsRefusesOtherValues(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('The value is not a JSON array of crop settings.');

        $this->converter->jsonToCropSettings('[{"x":1}]');
    }

    public function testJsonToArrayRefusesInvalidJson(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('The value is not valid JSON');

        $this->converter->jsonToArray('{broken');
    }
}
