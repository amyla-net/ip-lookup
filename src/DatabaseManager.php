<?php

declare(strict_types=1);

namespace Amyla\IpLookup;

use MaxMind\Db\Reader;
use RuntimeException;
use Throwable;

/** @internal Called only by the explicit deployment command. */
final class DatabaseManager
{
    public const WARN_AFTER_DAYS = 60;

    private readonly string $manifest;

    public function __construct(private readonly string $path, private readonly IpLocate|DbIpCity $source = new IpLocate)
    {
        if (! CountryLookup::isLocalPath($path) || ! str_ends_with($path, '.mmdb')) {
            throw new RuntimeException('Use a trusted local file path ending in .mmdb.');
        }

        $this->manifest = $path.'.ip-lookup.json';
    }

    /** @return array{provider:string,revision:?string,sha256:string,bytes:int,built_at:string,stale:bool} */
    public function status(?int $now = null): array
    {
        // The checksum and the MMDB reader open the path separately. If a
        // rename splits those reads, retry even when both builds share a month.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $version = $this->fileVersion();
            try {
                $status = $this->readStatus($now);
            } catch (RuntimeException $error) {
                if ($version === $this->fileVersion()) {
                    throw $error;
                }

                continue;
            }
            if ($version === $this->fileVersion()) {
                return $status;
            }
        }

        throw new RuntimeException('The database changed repeatedly during the status check. Try again.');
    }

    /** @return array{int,int,int,int} */
    private function fileVersion(): array
    {
        clearstatcache(true, $this->path);
        $stat = @stat($this->path);
        if ($stat === false || ! is_file($this->path) || ! is_readable($this->path)) {
            throw new RuntimeException('No readable database. Install a database or configure an existing local file.');
        }

        return [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime']];
    }

    private function readStatus(?int $now): array
    {
        $digest = hash_file('sha256', $this->path);
        if ($digest === false) {
            throw new RuntimeException('Cannot read the database checksum.');
        }
        $revision = null;
        if ($this->hasManifest()) {
            $manifest = $this->readManifest();
            $revision = $manifest['revisions'][$digest] ?? null;
            if ($revision === null) {
                throw new RuntimeException('Database checksum does not match the installation record.');
            }
        }

        $builtAt = $this->inspect($this->path, $revision);

        return [
            'provider' => $revision === null ? 'local' : $this->source::NAME,
            'revision' => $revision,
            'sha256' => $digest,
            'bytes' => filesize($this->path),
            'built_at' => gmdate('Y-m-d\TH:i:s\Z', $builtAt),
            'stale' => $builtAt < ($now ?? time()) - self::WARN_AFTER_DAYS * 86400,
        ];
    }

    /** Returns true when the file changed. */
    public function sync(bool $update, ?string $revision, ?string $expectedHash): bool
    {
        $directory = dirname($this->path);
        if (! is_dir($directory) && ($update || (! @mkdir($directory, 0750, true) && ! is_dir($directory)))) {
            throw new RuntimeException('Missing database directory. Check permissions or run install '.$this->source::NAME.' first.');
        }

        $lockPath = $this->path.'.ip-lookup.lock';
        if (is_link($this->path) || is_link($lockPath) || is_link($this->manifest)) {
            throw new RuntimeException('Refusing to manage a symlink.');
        }

        $lock = @fopen($lockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open database lock.');
        }

        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Another database installation is in progress.');
            }

            return $this->installLocked($update, $revision, $expectedHash);
        } finally {
            fclose($lock);
        }
    }

    private function installLocked(bool $update, ?string $revision, ?string $expectedHash): bool
    {
        clearstatcache();
        $current = null;
        if (file_exists($this->path)) {
            if (! $this->hasManifest()) {
                throw new RuntimeException('Refusing to overwrite an unmanaged file. Choose a separate --path.');
            }
            $current = $this->status();
        } elseif ($update) {
            throw new RuntimeException('Run install '.$this->source::NAME.' before update.');
        } elseif ($this->hasManifest()) {
            // Recover from interruption between writing the first manifest and publishing the file.
            $this->readManifest();
        }

        if ($current !== null && $revision === $current['revision']
            && ($expectedHash === null || hash_equals($expectedHash, $current['sha256']))) {
            return false;
        }

        $snapshot = $this->source->snapshot($revision, $expectedHash);
        if ($this->source instanceof DbIpCity && $revision === null && $current !== null && $snapshot->revision < $current['revision']) {
            throw new RuntimeException('Refusing to replace City Lite with an older release without a pin.');
        }
        if ($current !== null && $snapshot->matches($this->path, $current['sha256'])) {
            // Different Git revisions can point at the same bytes. Record the new pin for offline reuse.
            if ($current['revision'] !== $snapshot->revision) {
                $this->inspect($this->path, $snapshot->revision);
                $this->publishManifest([$current['sha256'] => $snapshot->revision]);
            }

            return false;
        }

        $temporary = $this->path.'.ip-lookup.'.bin2hex(random_bytes(12));
        $file = self::create($temporary);
        try {
            try {
                $this->source->download($snapshot, $file);
                if (! fflush($file)) {
                    throw new RuntimeException('Could not flush the staged database.');
                }
            } finally {
                fclose($file);
            }

            $digest = hash_file('sha256', $temporary);
            if (! $snapshot->matches($temporary, $digest)) {
                throw new RuntimeException('Database size or checksum verification failed.');
            }
            $this->inspect($temporary, $snapshot->revision);

            // Both fingerprints remain valid if interrupted between the two same-directory renames.
            $revisions = [$digest => $snapshot->revision];
            if ($current !== null) {
                $revisions[$current['sha256']] = $current['revision'];
            }
            $this->publishManifest($revisions);
            if (! @rename($temporary, $this->path)) {
                throw new RuntimeException('Could not activate the new database.');
            }

            return true;
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function publishManifest(array $revisions): void
    {
        $json = json_encode(['provider' => $this->source::NAME, 'revisions' => $revisions], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)."\n";
        $record = $this->manifest.'.'.bin2hex(random_bytes(12));
        $file = self::create($record);
        try {
            try {
                if (fwrite($file, $json) !== strlen($json) || ! fflush($file)) {
                    throw new RuntimeException('Could not write installation record.');
                }
            } finally {
                fclose($file);
            }
            if (! @rename($record, $this->manifest)) {
                throw new RuntimeException('Could not activate the installation record.');
            }
        } finally {
            if (is_file($record)) {
                @unlink($record);
            }
        }
    }

    /** @return resource */
    private static function create(string $path)
    {
        $stream = @fopen($path, 'xb');
        if ($stream === false) {
            throw new RuntimeException('Cannot stage a file in the database directory.');
        }

        return $stream;
    }

    private function hasManifest(): bool
    {
        return file_exists($this->manifest) || is_link($this->manifest);
    }

    private static function loadManifest(string $path): ?array
    {
        $manifest = $path.'.ip-lookup.json';
        if (! CountryLookup::isLocalPath($path) || is_link($manifest) || ! is_file($manifest) || filesize($manifest) >= 2048) {
            return null;
        }

        $data = json_decode((string) file_get_contents($manifest), true);

        return is_array($data) ? $data : null;
    }

    /** Select a source for status/update. The manager rechecks the full receipt before use. */
    public static function recordedProvider(string $path): ?string
    {
        $provider = self::loadManifest($path)['provider'] ?? null;

        return is_string($provider) ? $provider : null;
    }

    private function readManifest(): array
    {
        $data = self::loadManifest($this->path);
        $revisions = $data['revisions'] ?? null;
        if (($data['provider'] ?? null) !== $this->source::NAME || ! is_array($revisions) || ! in_array(count($revisions), [1, 2], true)) {
            throw new RuntimeException('Invalid installation record or different provider. Use the matching provider and path.');
        }
        foreach ($revisions as $hash => $revision) {
            if (! is_string($hash) || ! preg_match('/\A[0-9a-f]{64}\z/', $hash)
                || ! is_string($revision) || ! preg_match($this->source::REVISION, $revision)) {
                throw new RuntimeException('Malformed checksum or revision in installation record.');
            }
        }

        return $data;
    }

    private function inspect(string $path, ?string $revision): int
    {
        $localCity = $revision === null && $this->source instanceof DbIpCity;
        try {
            $reader = new Reader($path);
            if ($revision !== null) {
                $this->source->verify($reader, $revision);
            } elseif ($localCity && ! LocationLookup::supportsDatabase($reader)) {
                throw new RuntimeException;
            }

            return (int) $reader->metadata()->buildEpoch;
        } catch (Throwable) {
            if ($localCity) {
                throw new RuntimeException('Cannot verify a compatible City MMDB. Check the path, format and sample coverage.');
            }
            throw new RuntimeException('The MMDB is unreadable or has an unexpected provider format or release.');
        } finally {
            if (isset($reader)) {
                $reader->close();
            }
        }
    }
}
