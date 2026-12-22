<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\API\Values;

use Doctrine\Common\Collections\Collection;

use function array_diff;
use function array_key_exists;
use function array_unique;
use function array_values;
use function in_array;

class RemoteResource
{
    use TimestampableTrait;

    public const TYPE_IMAGE = 'image';

    public const TYPE_VIDEO = 'video';

    public const TYPE_AUDIO = 'audio';

    public const TYPE_DOCUMENT = 'document';

    public const TYPE_OTHER = 'other';

    public const VISIBILITY_PUBLIC = 'public';

    public const VISIBILITY_PROTECTED = 'protected';

    public const SUPPORTED_TYPES = [
        self::TYPE_IMAGE,
        self::TYPE_VIDEO,
        self::TYPE_AUDIO,
        self::TYPE_DOCUMENT,
        self::TYPE_OTHER,
    ];

    public const SUPPORTED_VISIBILITIES = [
        self::VISIBILITY_PUBLIC,
        self::VISIBILITY_PROTECTED,
    ];

    /**
     * The path of the folder, it's stored as a string.
     */
    private ?string $folder = null;

    /**
     * The remote ID the resource had before the provider switched to an immutable remote ID.
     * It's set once and never updated, so old references keep working after the resource is renamed.
     */
    private ?string $legacyRemoteId = null;

    /**
     * Nullable because the column is nullable, rows stored before 4.0 may have no provider data.
     *
     * @var array<string,mixed>|null
     */
    private ?array $providerData = [];

    /**
     * @param string[] $tags
     * @param array<string,mixed> $metadata
     * @param array<string,mixed> $context
     * @param Collection|RemoteResourceLocation[] $locations
     * @param array<string,mixed> $providerData Data the provider needs to address the resource on the remote, opaque to the core
     */
    public function __construct(
        private string $remoteId,
        private string $type,
        private string $url,
        private string $md5,
        private ?int $id = null,
        private ?string $name = null,
        private ?string $originalFilename = null,
        private ?string $version = null,
        private string $visibility = self::VISIBILITY_PUBLIC,
        ?Folder $folder = null,
        private int $size = 0,
        private ?string $altText = null,
        private ?string $caption = null,
        private array $tags = [],
        private array $metadata = [],
        private array $context = [],
        private array|Collection $locations = [],
        array $providerData = [],
    ) {
        $this->setFolder($folder);
        $this->providerData = $providerData;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRemoteId(): string
    {
        return $this->remoteId;
    }

    public function setRemoteId(string $remoteId): self
    {
        $this->remoteId = $remoteId;

        return $this;
    }

    /**
     * @deprecated since 4.0, the remote ID is immutable now. Old remote IDs are still resolved by
     *             ProviderInterface::loadByRemoteId() and ProviderInterface::loadFromRemote(), this will be removed in 5.0.
     */
    public function getLegacyRemoteId(): ?string
    {
        return $this->legacyRemoteId;
    }

    /**
     * @internal
     */
    public function setLegacyRemoteId(?string $legacyRemoteId): self
    {
        $this->legacyRemoteId = $legacyRemoteId;

        return $this;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): self
    {
        $this->type = $type;

        return $this;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function setUrl(string $url): self
    {
        $this->url = $url;

        return $this;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getOriginalFilename(): ?string
    {
        return $this->originalFilename;
    }

    public function setOriginalFilename(?string $originalFilename): self
    {
        $this->originalFilename = $originalFilename;

        return $this;
    }

    public function getVersion(): ?string
    {
        return $this->version;
    }

    public function setVersion(?string $version): self
    {
        $this->version = $version;

        return $this;
    }

    public function getFolder(): ?Folder
    {
        return $this->folder !== null ? Folder::fromPath($this->folder) : null;
    }

    public function setFolder(?Folder $folder): self
    {
        $this->folder = $folder?->getPath();

        return $this;
    }

    public function isPublic(): bool
    {
        return $this->visibility === self::VISIBILITY_PUBLIC;
    }

    public function isProtected(): bool
    {
        return $this->visibility === self::VISIBILITY_PROTECTED;
    }

    public function getVisibility(): string
    {
        return $this->visibility;
    }

    public function setVisibility(string $visibility): self
    {
        $this->visibility = $visibility;

        return $this;
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function setSize(int $size): self
    {
        $this->size = $size;

        return $this;
    }

    public function getAltText(): ?string
    {
        return $this->altText;
    }

    public function setAltText(?string $altText): self
    {
        $this->altText = $altText;

        return $this;
    }

    public function getCaption(): ?string
    {
        return $this->caption;
    }

    public function setCaption(?string $caption): self
    {
        $this->caption = $caption;

        return $this;
    }

    /**
     * @return string[]
     */
    public function getTags(): array
    {
        return array_unique(array_values($this->tags));
    }

    /**
     * @param string[] $tags
     */
    public function setTags(array $tags): self
    {
        $this->tags = array_unique(array_values($tags));

        return $this;
    }

    public function hasTag(string $tag): bool
    {
        return in_array($tag, $this->tags, true);
    }

    public function addTag(string $tag): void
    {
        if (!$this->hasTag($tag)) {
            $this->tags[] = $tag;
        }

        $this->tags = array_unique(array_values($this->tags));
    }

    public function removeTag(string $tag): void
    {
        if (!in_array($tag, $this->tags, true)) {
            return;
        }

        $this->tags = array_unique(array_values(array_diff($this->tags, [$tag])));
    }

    public function getMd5(): string
    {
        return $this->md5;
    }

    public function setMd5(string $md5): self
    {
        $this->md5 = $md5;

        return $this;
    }

    /**
     * @return array<string,mixed>
     */
    public function getMetadata(): array
    {
        return $this->metadata;
    }

    /**
     * @param array<string,mixed> $metadata
     */
    public function setMetadata(array $metadata): self
    {
        $this->metadata = $metadata;

        return $this;
    }

    public function hasMetadataProperty(string $name): bool
    {
        return array_key_exists($name, $this->metadata);
    }

    public function getMetadataProperty(string $name): mixed
    {
        if (!$this->hasMetadataProperty($name)) {
            return null;
        }

        return $this->metadata[$name];
    }

    /**
     * @return array<string,mixed>
     */
    public function getContext(): array
    {
        return $this->context;
    }

    /**
     * @param array<string,mixed> $context
     */
    public function setContext(array $context): self
    {
        $this->context = $context;

        return $this;
    }

    public function hasContextProperty(string $name): bool
    {
        return array_key_exists($name, $this->context);
    }

    public function getContextProperty(string $name): mixed
    {
        if (!$this->hasContextProperty($name)) {
            return null;
        }

        return $this->context[$name];
    }

    public function addContextProperty(string $name, string $value): self
    {
        $this->context[$name] = $value;

        return $this;
    }

    public function removeContextProperty(string $name): self
    {
        unset($this->context[$name]);

        return $this;
    }

    /**
     * @return array<string,mixed>
     */
    public function getProviderData(): array
    {
        return $this->providerData ?? [];
    }

    /**
     * @param array<string,mixed> $providerData
     */
    public function setProviderData(array $providerData): self
    {
        $this->providerData = $providerData;

        return $this;
    }

    public function getProviderDataProperty(string $name): mixed
    {
        return $this->getProviderData()[$name] ?? null;
    }

    /**
     * @return Collection|RemoteResourceLocation[]
     */
    public function getLocations(): array|Collection
    {
        return $this->locations;
    }

    public function refresh(self $remoteResource): self
    {
        $this
            ->setRemoteId($remoteResource->getRemoteId())
            ->setType($remoteResource->getType())
            ->setUrl($remoteResource->getUrl())
            ->setName($remoteResource->getName())
            ->setOriginalFilename($remoteResource->getOriginalFilename())
            ->setVersion($remoteResource->getVersion())
            ->setFolder($remoteResource->getFolder())
            ->setVisibility($remoteResource->getVisibility())
            ->setSize($remoteResource->getSize())
            ->setAltText($remoteResource->getAltText())
            ->setCaption($remoteResource->getCaption())
            ->setTags($remoteResource->getTags())
            ->setMd5($remoteResource->getMd5())
            ->setMetadata($remoteResource->getMetadata())
            ->setContext($remoteResource->getContext())
            ->setProviderData($remoteResource->getProviderData());

        if ($this->legacyRemoteId === null && $remoteResource->legacyRemoteId !== null) {
            $this->legacyRemoteId = $remoteResource->legacyRemoteId;
        }

        return $this;
    }
}
