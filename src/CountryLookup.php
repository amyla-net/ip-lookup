<?php

declare(strict_types=1);

namespace Amyla\IpLookup;

use SensitiveParameter;

final class CountryLookup
{
    use ReadsLocalDatabase;

    public const DEFAULT_PATH = 'storage/app/private/ip-lookup/country.mmdb';

    public function __construct(?string $database = null)
    {
        $this->database = $database ?? self::defaultPath();
    }

    public static function defaultPath(): string
    {
        $path = getenv('IP_LOOKUP_DATABASE');

        return $path === false ? self::DEFAULT_PATH : $path;
    }

    /** Return a two-letter code, or null when no country can be determined. */
    public function country(#[SensitiveParameter] ?string $ip): ?string
    {
        $record = $this->readRecord($ip);

        return self::countryCode($record['country']['iso_code'] ?? $record['country_code'] ?? null);
    }
}
