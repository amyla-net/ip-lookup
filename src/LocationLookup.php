<?php

declare(strict_types=1);

namespace Amyla\IpLookup;

use SensitiveParameter;

final class LocationLookup
{
    use ReadsLocalDatabase;

    public const DEFAULT_PATH = 'storage/app/private/ip-lookup/city.mmdb';

    public function __construct(?string $database = null)
    {
        $this->database = $database ?? self::defaultPath();
    }

    public static function defaultPath(): string
    {
        $path = getenv('IP_LOOKUP_CITY_DATABASE');

        return $path === false ? self::DEFAULT_PATH : $path;
    }

    public function lookup(#[SensitiveParameter] ?string $ip, string $locale = 'en'): ?Location
    {
        $record = $this->readRecord($ip);

        // A flat country_code can refer to an ASN's registration, not its location.
        $country = self::countryCode($record['country']['iso_code'] ?? null);
        if ($country === null) {
            return null;
        }

        // City MMDBs list subdivisions from largest to smallest.
        $region = $record['subdivisions'][0] ?? null;
        $code = $region['iso_code'] ?? null;
        $city = $record['city'] ?? null;
        $id = $city['geoname_id'] ?? null;

        return new Location(
            countryCode: $country,
            regionCode: is_string($code) && preg_match('/\A[A-Z0-9]{1,3}\z/', $code) ? $code : null,
            regionName: self::name($region['names'] ?? null, $locale),
            cityGeonameId: is_int($id) && $id > 0 && $id <= 0xFFFFFFFF ? $id : null,
            cityName: self::name($city['names'] ?? null, $locale),
        );
    }

    private static function name(mixed $names, string $locale): ?string
    {
        if (! is_array($names)) {
            return null;
        }

        foreach ([$locale, 'en'] as $language) {
            $name = $names[$language] ?? null;
            if (is_string($name) && trim($name) !== '' && preg_match('/\A[^\p{Cc}]+\z/u', $name)) {
                return $name;
            }
        }

        return null;
    }
}
