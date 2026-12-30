<?php

declare(strict_types=1);

namespace Amyla\IpLookup;

use MaxMind\Db\Reader;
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

    /** @internal Offline deployment check for a City file supplied by the operator. */
    public static function supportsDatabase(Reader $reader): bool
    {
        $metadata = $reader->metadata();
        // Even a full City database can omit city details on public DNS networks.
        $knownCity = in_array($metadata->databaseType, [
            'DBIP-City-Lite', 'DBIP-City', 'GeoLite2-City', 'GeoIP2-City',
        ], true);
        $samples = ['1.1.1.1', '8.8.8.8'];
        if ($metadata->ipVersion === 6) {
            $samples[] = '2001:4860:4860::8888';
        }

        $mapped = false;
        foreach ($samples as $address) {
            $record = $reader->get($address);
            if ($record === null) {
                continue;
            }
            $mapped = true;
            if (self::countryCode($record['country']['iso_code'] ?? null) === null) {
                continue;
            }
            $city = $record['city'] ?? null;
            if (self::geonameId($city['geoname_id'] ?? null) !== null || self::hasName($city['names'] ?? null)) {
                return true;
            }
            if ($knownCity && self::hasLocationDetails($record)) {
                return true;
            }
        }

        // A regional extract might not cover any of the sample networks.
        return ! $mapped && $knownCity;
    }

    private static function hasLocationDetails(array $record): bool
    {
        $region = $record['subdivisions'][0] ?? null;
        if (self::regionCode($region['iso_code'] ?? null) !== null
            || self::geonameId($region['geoname_id'] ?? null) !== null
            || self::hasName($region['names'] ?? null)) {
            return true;
        }

        $location = $record['location'] ?? null;
        if (! is_array($location)) {
            return false;
        }
        // Zero is a valid coordinate.
        foreach ($location as $field => $value) {
            if (is_string($field) && (is_int($value) || is_float($value) || self::validName($value))) {
                return true;
            }
        }

        return false;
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
        $city = $record['city'] ?? null;

        return new Location(
            countryCode: $country,
            regionCode: self::regionCode($region['iso_code'] ?? null),
            regionName: self::name($region['names'] ?? null, $locale),
            cityGeonameId: self::geonameId($city['geoname_id'] ?? null),
            cityName: self::name($city['names'] ?? null, $locale),
        );
    }

    private static function regionCode(mixed $code): ?string
    {
        return is_string($code) && preg_match('/\A[A-Z0-9]{1,3}\z/', $code) ? $code : null;
    }

    private static function geonameId(mixed $id): ?int
    {
        return is_int($id) && $id > 0 && $id <= 0xFFFFFFFF ? $id : null;
    }

    private static function hasName(mixed $names): bool
    {
        return is_array($names) && ! array_is_list($names) && array_filter($names, self::validName(...));
    }

    /** @internal Shared by the installer and the runtime lookup. */
    public static function validName(mixed $name): bool
    {
        return is_string($name) && trim($name) !== '' && preg_match('/\A[^\p{Cc}]+\z/u', $name);
    }

    private static function name(mixed $names, string $locale): ?string
    {
        if (! is_array($names)) {
            return null;
        }

        foreach ([$locale, 'en'] as $language) {
            $name = $names[$language] ?? null;
            if (self::validName($name)) {
                return $name;
            }
        }

        return null;
    }
}
