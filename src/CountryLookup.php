<?php

declare(strict_types=1);

namespace Amyla\IpLookup;

use MaxMind\Db\Reader;
use SensitiveParameter;
use Throwable;

final class CountryLookup
{
    private ?Reader $reader = null;

    public const DEFAULT_PATH = 'storage/app/private/ip-lookup/country.mmdb';

    private readonly string $database;

    public function __construct(?string $database = null)
    {
        $this->database = $database ?? self::defaultPath();
    }

    public static function defaultPath(): string
    {
        $path = getenv('IP_LOOKUP_DATABASE');

        return $path === false ? self::DEFAULT_PATH : $path;
    }

    /** @internal Use only trusted filesystem paths supplied by the operator. */
    public static function isLocalPath(string $path): bool
    {
        return $path !== '' && ! preg_match('/[\x00-\x1f]/', $path)
            && ! str_contains($path, '://')
            && ! str_starts_with(str_replace('\\', '/', $path), '//');
    }

    /** Check for a readable local file before requesting an address from the application. */
    public function hasDatabase(): bool
    {
        return $this->reader !== null || (self::isLocalPath($this->database)
            && is_file($this->database) && is_readable($this->database));
    }

    /** Return a two-letter code, or null when no country can be determined. */
    public function country(#[SensitiveParameter] ?string $ip): ?string
    {
        if ($ip === null || strlen($ip) > 45 || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        // Apply the same range checks to IPv4-mapped IPv6 addresses as to native IPv4.
        $bytes = inet_pton($ip);
        if ($bytes === false) {
            return null;
        }

        if (str_starts_with($bytes, str_repeat("\0", 10)."\xff\xff")) {
            $bytes = substr($bytes, 12);
            $ip = inet_ntop($bytes);
        }

        // PHP's global range flag alone accepts multicast addresses.
        $multicast = strlen($bytes) === 4 ? ord($bytes[0]) >= 224 : $bytes[0] === "\xff";
        if ($multicast || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return null;
        }

        try {
            if ($this->reader === null) {
                if (! $this->hasDatabase()) {
                    return null;
                }
                $this->reader = new Reader($this->database);
            }
            $record = $this->reader->get($ip);
        } catch (Throwable) {
            // A missing or unreadable database must not interrupt a request or expose lookup inputs.
            return null;
        }

        $code = $record['country']['iso_code'] ?? $record['country_code'] ?? null;

        return is_string($code) && preg_match('/\A[A-Z]{2}\z/', $code) && ! in_array($code, ['XX', 'ZZ'], true)
            ? $code : null;
    }
}
