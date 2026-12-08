<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\API\Values;

use function array_pop;
use function count;
use function explode;
use function implode;

final readonly class Folder implements \Stringable
{
    public function __construct(
        private string $name,
        private ?self $parent = null
    ) {}

    #[\Override]
    public function __toString(): string
    {
        return $this->getPath();
    }

    public static function fromPath(string $path): self
    {
        $folders = explode('/', $path);

        if (count($folders) === 1) {
            return new self($folders[0]);
        }

        return new self(
            array_pop($folders),
            self::fromPath(implode('/', $folders)),
        );
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function isRoot(): bool
    {
        return !$this->parent instanceof self;
    }

    public function getParent(): ?self
    {
        return $this->parent;
    }

    public function getPath(): string
    {
        return $this->isRoot()
            ? $this->name
            : $this->parent->getPath() . '/' . $this->name;
    }
}
