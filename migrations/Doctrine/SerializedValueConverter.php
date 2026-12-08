<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Migrations\Doctrine;

use JsonException;
use Netgen\RemoteMedia\API\Values\CropSettings;
use Netgen\RemoteMedia\API\Values\Folder;
use UnexpectedValueException;

use function in_array;
use function is_array;
use function json_decode;
use function json_encode;
use function serialize;
use function unserialize;

use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Converts the values of the columns which were stored with the Doctrine `array` and `object` types
 * (PHP serialize()) to the storage used since 4.0 (a folder path and JSON), and back.
 *
 * A value which can't be converted without changes throws an UnexpectedValueException.
 *
 * @internal
 */
final class SerializedValueConverter
{
    private const JSON_FLAGS = JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    public function folderToPath(?string $value): ?string
    {
        $folder = $this->unserialize($value, [Folder::class]);

        if ($folder === null) {
            return null;
        }

        if (!$folder instanceof Folder) {
            throw new UnexpectedValueException('The value is not a serialized folder.');
        }

        $path = $folder->getPath();

        if (serialize(Folder::fromPath($path)) !== serialize($folder)) {
            throw new UnexpectedValueException('The folder can\'t be stored as a path, a folder name contains "/".');
        }

        return $path;
    }

    public function pathToFolder(?string $path): ?string
    {
        return $path !== null ? serialize(Folder::fromPath($path)) : null;
    }

    public function arrayToJson(?string $value): ?string
    {
        $array = $this->unserialize($value, false);

        if ($array === null) {
            return null;
        }

        if (!is_array($array)) {
            throw new UnexpectedValueException('The value is not a serialized array.');
        }

        return $this->encode($array);
    }

    public function jsonToArray(?string $json): ?string
    {
        return $json !== null ? serialize($this->decode($json)) : null;
    }

    /**
     * Crop settings are stored as arrays (CropSettings::toArray()), the keys are kept.
     */
    public function cropSettingsToJson(?string $value): string
    {
        $cropSettings = $this->unserialize($value, [CropSettings::class]) ?? [];

        if (!is_array($cropSettings)) {
            throw new UnexpectedValueException('The value is not a serialized array of crop settings.');
        }

        $data = [];
        foreach ($cropSettings as $key => $variationCropSettings) {
            if (!$variationCropSettings instanceof CropSettings) {
                throw new UnexpectedValueException('The value is not a serialized array of crop settings.');
            }

            $data[$key] = $variationCropSettings->toArray();
        }

        return $this->encode($data);
    }

    public function jsonToCropSettings(string $json): string
    {
        $cropSettings = [];
        foreach ($this->decode($json) as $key => $data) {
            if (!is_array($data) || !isset($data['variationName'])) {
                throw new UnexpectedValueException('The value is not a JSON array of crop settings.');
            }

            $cropSettings[$key] = CropSettings::fromArray($data['variationName'], $data);
        }

        return serialize($cropSettings);
    }

    /**
     * An empty value, `N;` (null) and NULL are all NULL.
     *
     * @param string[]|false $allowedClasses
     */
    private function unserialize(?string $value, array|false $allowedClasses): mixed
    {
        if (in_array($value, [null, '', 'N;'], true)) {
            return null;
        }

        $result = @unserialize($value, ['allowed_classes' => $allowedClasses]);

        if ($result === false && $value !== 'b:0;') {
            throw new UnexpectedValueException('The value is not a valid serialized value.');
        }

        return $result;
    }

    /**
     * @param mixed[] $array
     */
    private function encode(array $array): string
    {
        try {
            $json = json_encode($array, self::JSON_FLAGS);
        } catch (JsonException $jsonException) {
            throw new UnexpectedValueException("The value can't be stored as JSON: " . $jsonException->getMessage() . '.', 0, $jsonException);
        }

        if ($this->decode($json) !== $array) {
            throw new UnexpectedValueException("The value can't be stored as JSON without changes, it contains objects.");
        }

        return $json;
    }

    /**
     * @return mixed[]
     */
    private function decode(string $json): array
    {
        try {
            $array = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new UnexpectedValueException('The value is not valid JSON: ' . $jsonException->getMessage() . '.', 0, $jsonException);
        }

        if (!is_array($array)) {
            throw new UnexpectedValueException('The value is not a JSON array or object.');
        }

        return $array;
    }
}
