<?php

declare(strict_types=1);

namespace Amyla\IpLookup;

/** @internal Checks apply to the uncompressed MMDB. */
final readonly class DatabaseRelease
{
    public function __construct(
        public string $revision,
        public ?string $sha256,
        public ?string $sha1 = null,
        public ?int $bytes = null,
    ) {}

    public function matches(string $path, string $sha256): bool
    {
        return ($this->sha256 !== null || $this->sha1 !== null)
            && ($this->bytes === null || filesize($path) === $this->bytes)
            && ($this->sha256 === null || hash_equals($this->sha256, $sha256))
            && ($this->sha1 === null || hash_equals($this->sha1, hash_file('sha1', $path)));
    }
}
