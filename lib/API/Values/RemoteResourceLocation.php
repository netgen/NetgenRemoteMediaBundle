<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\API\Values;

use Netgen\RemoteMedia\Exception\CropSettingsNotFoundException;

use function array_map;
use function trim;

class RemoteResourceLocation
{
    use TimestampableTrait;

    /**
     * The crop settings are stored as arrays, see CropSettings::toArray().
     *
     * @var array<array{variationName: string, x: int, y: int, width: int, height: int}>
     */
    private array $cropSettings = [];

    /**
     * @param CropSettings[] $cropSettings
     */
    public function __construct(
        private RemoteResource $remoteResource,
        private ?string $source = null,
        array $cropSettings = [],
        private ?string $watermarkText = null,
        private ?int $id = null,
        private ?string $altTextOverride = null,
        private ?string $captionOverride = null,
        private ?int $position = null,
    ) {
        $this->setCropSettings($cropSettings);
        $this->setAltTextOverride($altTextOverride);
        $this->setCaptionOverride($captionOverride);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRemoteResource(): RemoteResource
    {
        return $this->remoteResource;
    }

    public function getSource(): ?string
    {
        return $this->source;
    }

    public function setSource(?string $source): self
    {
        $this->source = $source;

        return $this;
    }

    /**
     * @return CropSettings[]
     */
    public function getCropSettings(): array
    {
        return array_map(
            static fn (array $cropSettings): CropSettings => CropSettings::fromArray($cropSettings['variationName'], $cropSettings),
            $this->cropSettings,
        );
    }

    /**
     * @param CropSettings[] $cropSettings
     */
    public function setCropSettings(array $cropSettings): self
    {
        $this->cropSettings = array_map(
            static fn (CropSettings $cropSettings): array => $cropSettings->toArray(),
            $cropSettings,
        );

        return $this;
    }

    /**
     * @throws CropSettingsNotFoundException
     */
    public function getCropSettingsForVariation(string $variationName): CropSettings
    {
        foreach ($this->getCropSettings() as $cropSettings) {
            if ($cropSettings->getVariationName() === $variationName) {
                return $cropSettings;
            }
        }

        throw new CropSettingsNotFoundException($variationName);
    }

    public function getWatermarkText(): ?string
    {
        return $this->watermarkText;
    }

    public function setWatermarkText(?string $waterMarkText): self
    {
        $this->watermarkText = $waterMarkText;

        return $this;
    }

    /**
     * Alt text local to this location which takes precedence over the alt text of the remote resource.
     */
    public function getAltTextOverride(): ?string
    {
        return $this->altTextOverride;
    }

    /**
     * Empty (or whitespace only) value removes the override, so the alt text of the remote resource is used.
     */
    public function setAltTextOverride(?string $altTextOverride): self
    {
        $this->altTextOverride = self::normalizeOverride($altTextOverride);

        return $this;
    }

    /**
     * Caption local to this location which takes precedence over the caption of the remote resource.
     */
    public function getCaptionOverride(): ?string
    {
        return $this->captionOverride;
    }

    /**
     * Empty (or whitespace only) value removes the override, so the caption of the remote resource is used.
     */
    public function setCaptionOverride(?string $captionOverride): self
    {
        $this->captionOverride = self::normalizeOverride($captionOverride);

        return $this;
    }

    /**
     * Alt text for this location: local override if set, otherwise the alt text of the remote resource.
     */
    public function getAltText(): ?string
    {
        return $this->altTextOverride ?? $this->remoteResource->getAltText();
    }

    /**
     * Caption for this location: local override if set, otherwise the caption of the remote resource.
     */
    public function getCaption(): ?string
    {
        return $this->captionOverride ?? $this->remoteResource->getCaption();
    }

    /**
     * Zero-based position of this location in the collection it is part of.
     *
     * Null when the location is not part of an ordered collection, or was stored before positions existed.
     */
    public function getPosition(): ?int
    {
        return $this->position;
    }

    public function setPosition(?int $position): self
    {
        $this->position = $position;

        return $this;
    }

    public function refresh(self $remoteResourceLocation): self
    {
        $this->setSource($remoteResourceLocation->getSource());
        $this->setCropSettings($remoteResourceLocation->getCropSettings());
        $this->setWatermarkText($remoteResourceLocation->getWatermarkText());
        $this->setAltTextOverride($remoteResourceLocation->getAltTextOverride());
        $this->setCaptionOverride($remoteResourceLocation->getCaptionOverride());
        $this->setPosition($remoteResourceLocation->getPosition());

        return $this;
    }

    private static function normalizeOverride(?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : $value;
    }
}
