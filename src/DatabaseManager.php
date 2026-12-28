<?php

declare(strict_types=1);

namespace Amyla\IpLookup;

use MaxMind\Db\Reader;
use RuntimeException;
use Throwable;

/** @internal Called only by the explicit deployment command. */
final class DatabaseManager
{
    private readonly string $manifest;

    public function __construct(private readonly string $path, private readonly IpLocate $source = new IpLocate)
    {
        if (! CountryLookup::isLocalPath($path) || ! str_ends_with($path, '.mmdb')) {
            throw new RuntimeException('Use a trusted local file path ending in .mmdb.');
        }

        $this->manifest = $path.'.ip-lookup.json';
    }

    /** @return array{provider:string,revision:?string,sha256:string,bytes:int,built_at:string} */
    public function status(): array
    {
        clearstatcache(true, $this->path);
        if (! is_file($this->path) || ! is_readable($this->path)) {
            throw new RuntimeException('No readable database. Run install iplocate or configure an existing local file.');
        }

        $digest = hash_file('sha256', $this->path);
        $revision = null;
        if ($this->hasManifest()) {
            $manifest = $this->readManifest();
            $revision = $manifest['revisions'][$digest] ?? null;
            if ($revision === null) {
                throw new RuntimeException('Database checksum does not match the installation record.');
            }
        }

        return [
            'provider' => $revision === null ? 'local' : 'iplocate',
            'revision' => $revision,
            'sha256' => $digest,
            'bytes' => filesize($this->path),
            'built_at' => self::inspect($this->path, $revision !== null),
        ];
    }

    /** Returns true when the file changed. */
    public function sync(bool $update, ?string $revision, ?string $expectedHash): bool
    {
        $directory = dirname($this->path);
        if (! is_dir($directory) && ($update || (! @mkdir($directory, 0750, true) && ! is_dir($directory)))) {
            throw new RuntimeException('Missing database directory. Check permissions or run install iplocate first.');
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
            throw new RuntimeException('Run install iplocate before update.');
        } elseif ($this->hasManifest()) {
            // Recover from interruption between writing the first manifest and publishing the file.
            $this->readManifest();
        }

        if ($current !== null && $revision === $current['revision']
            && ($expectedHash === null || hash_equals($expectedHash, $current['sha256']))) {
            return false;
        }

        $snapshot = $this->source->snapshot($revision);
        if ($expectedHash !== null && ! hash_equals($expectedHash, $snapshot['sha256'])) {
            throw new RuntimeException('The upstream digest does not match --sha256.');
        }
        if ($current !== null && $current['sha256'] === $snapshot['sha256'] && $current['bytes'] === $snapshot['bytes']) {
            // Different Git revisions can point at the same bytes. Record the new pin for offline reuse.
            if ($current['revision'] !== $snapshot['revision']) {
                $this->publishManifest([$snapshot['sha256'] => $snapshot['revision']]);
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

            if (filesize($temporary) !== $snapshot['bytes'] || ! hash_equals($snapshot['sha256'], hash_file('sha256', $temporary))) {
                throw new RuntimeException('IPLocate size or SHA-256 verification failed.');
            }
            self::inspect($temporary, true);

            // Both fingerprints remain valid if interrupted between the two same-directory renames.
            $revisions = [$snapshot['sha256'] => $snapshot['revision']];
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
        $json = json_encode(['provider' => 'iplocate', 'revisions' => $revisions], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)."\n";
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

    private function readManifest(): array
    {
        if (is_file($this->manifest) && ! is_link($this->manifest) && filesize($this->manifest) < 2048) {
            $data = json_decode((string) file_get_contents($this->manifest), true);
            $revisions = $data['revisions'] ?? null;
            if (($data['provider'] ?? null) === 'iplocate' && is_array($revisions) && in_array(count($revisions), [1, 2], true)) {
                foreach ($revisions as $hash => $revision) {
                    if (! is_string($hash) || ! preg_match('/\A[0-9a-f]{64}\z/', $hash)
                        || ! is_string($revision) || ! preg_match('/\A[0-9a-f]{40}\z/', $revision)) {
                        throw new RuntimeException('Malformed checksum or revision in installation record.');
                    }
                }

                return $data;
            }
        }

        throw new RuntimeException('Invalid installation record. Refusing to replace it.');
    }

    private static function inspect(string $path, bool $managed): string
    {
        try {
            $reader = new Reader($path);
            $metadata = $reader->metadata();
            if ($managed) {
                if ($metadata->ipVersion !== 6 || ! preg_match('/\Aiplocate ip-to-country-[0-9]{8}\.mmdb\z/', $metadata->databaseType)) {
                    throw new RuntimeException;
                }
                foreach (['8.8.8.8', '2001:4860:4860::8888'] as $address) {
                    $code = $reader->get($address)['country_code'] ?? '';
                    if (! is_string($code) || ! preg_match('/\A[A-Z]{2}\z/', $code) || in_array($code, ['XX', 'ZZ'], true)) {
                        throw new RuntimeException;
                    }
                }
            }
            $reader->close();

            return gmdate('Y-m-d\TH:i:s\Z', (int) $metadata->buildEpoch);
        } catch (Throwable) {
            throw new RuntimeException('The MMDB is unreadable or has an unexpected country format.');
        }
    }
}
