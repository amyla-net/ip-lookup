<?php

declare(strict_types=1);

namespace Tests;

use Amyla\IpLookup\CountryLookup;
use Amyla\IpLookup\Location;
use Amyla\IpLookup\LocationLookup;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\CountryDatabase;
use Tests\Fixtures\Database;

final class LocationLookupTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'amyla-city-');
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    private function database(array $first, ?array $second = null): LocationLookup
    {
        file_put_contents($this->path, Database::bytes($first, $second));

        return new LocationLookup($this->path);
    }

    public function test_one_reader_resolves_both_families_and_localizes_each_field_independently(): void
    {
        $lookup = $this->database([
            'country' => ['iso_code' => 'DE'],
            'subdivisions' => [
                ['iso_code' => 'BY', 'names' => ['de' => 'Bayern', 'en' => 'Bavaria']],
                ['iso_code' => '99', 'names' => ['de' => 'Bezirk']],
            ],
            'city' => ['geoname_id' => 1234567, 'names' => ['de' => 'München', 'en' => 'Munich']],
            'postal' => ['code' => 'private'],
            'location' => ['latitude' => 48, 'longitude' => 11],
        ], [
            'country' => ['iso_code' => 'JP'],
            'subdivisions' => [['iso_code' => '13', 'names' => ['en' => 'Tokyo']]],
            'city' => ['names' => ['ja' => '東京']],
        ]);

        self::assertTrue($lookup->hasDatabase());
        $place = $lookup->lookup('1.1.1.1', 'de');
        self::assertInstanceOf(Location::class, $place);
        self::assertSame([
            'countryCode' => 'DE', 'regionCode' => 'BY', 'regionName' => 'Bayern',
            'cityGeonameId' => 1234567, 'cityName' => 'München',
        ], (array) $place);
        self::assertEquals($place, $lookup->lookup('::ffff:1.1.1.1', 'de'));
        self::assertSame('Munich', $lookup->lookup('1.1.1.1')?->cityName);
        self::assertSame('Bavaria', $lookup->lookup('1.1.1.1', 'fr')?->regionName);
        self::assertEquals(new Location('JP', '13', 'Tokyo', null, '東京'), $lookup->lookup('2001:4860:4860::8888', 'ja'));
        self::assertNull($lookup->lookup('2001:4860:4860::8888')?->cityName);
    }

    public function test_city_names_do_not_require_identifiers_or_identify_a_region(): void
    {
        $data = ['country' => ['iso_code' => 'US'], 'city' => ['names' => ['en' => 'Springfield']]];
        $lookup = $this->database(
            $data + ['subdivisions' => [['names' => ['en' => 'Illinois']]]],
            $data + ['subdivisions' => [['names' => ['en' => 'Missouri']]]],
        );

        self::assertEquals(new Location('US', null, 'Illinois', null, 'Springfield'), $lookup->lookup('1.1.1.1'));
        self::assertEquals(new Location('US', null, 'Missouri', null, 'Springfield'), $lookup->lookup('8.8.8.8'));
    }

    public function test_malformed_optional_values_do_not_hide_valid_data(): void
    {
        $lookup = $this->database([
            'country' => ['iso_code' => 'FR'],
            'subdivisions' => [['iso_code' => 'FR-IDF', 'names' => ['fr' => ' ', 'en' => 'Paris Region']]],
            'city' => ['geoname_id' => 42, 'names' => ['fr' => "bad\nname", 'en' => "\xff"]],
        ], [
            'country' => ['iso_code' => 'DE'],
            'subdivisions' => ['malformed', ['iso_code' => 'BY']],
            'city' => ['geoname_id' => '42', 'names' => ['en' => 'Berlin']],
        ]);

        self::assertEquals(new Location('FR', null, 'Paris Region', 42, null), $lookup->lookup('1.1.1.1', 'fr'));
        self::assertEquals(new Location('DE', null, null, null, 'Berlin'), $lookup->lookup('8.8.8.8'));
    }

    public function test_missing_record_and_country_only_record_are_distinct(): void
    {
        $lookup = $this->database(['country' => ['iso_code' => 'ES']]);
        self::assertEquals(new Location('ES', null, null, null, null), $lookup->lookup('1.1.1.1'));
        self::assertNull($lookup->lookup('8.8.8.8'));
    }

    public function test_default_city_path_is_separate_from_country_configuration(): void
    {
        $previous = getenv('IP_LOOKUP_CITY_DATABASE');
        $countryPath = CountryLookup::defaultPath();
        try {
            putenv('IP_LOOKUP_CITY_DATABASE');
            self::assertSame('storage/app/private/ip-lookup/city.mmdb', LocationLookup::defaultPath());
            putenv('IP_LOOKUP_CITY_DATABASE='.$this->path);
            $this->database(['country' => ['iso_code' => 'DE'], 'city' => ['names' => ['en' => 'Berlin']]]);
            self::assertSame('Berlin', (new LocationLookup)->lookup('1.1.1.1')?->cityName);
            self::assertNull((new LocationLookup(''))->lookup('1.1.1.1'));
            self::assertSame($countryPath, CountryLookup::defaultPath());
        } finally {
            putenv($previous === false ? 'IP_LOOKUP_CITY_DATABASE' : 'IP_LOOKUP_CITY_DATABASE='.$previous);
        }
    }

    public function test_an_open_reader_keeps_its_file_until_replaced_by_a_new_reader(): void
    {
        $lookup = $this->database(
            ['country' => ['iso_code' => 'FR']],
            ['country' => ['iso_code' => 'DE']],
        );
        self::assertSame('FR', $lookup->lookup('1.1.1.1')?->countryCode);

        $replacement = tempnam(sys_get_temp_dir(), 'amyla-city-');
        file_put_contents($replacement, CountryDatabase::bytes(nested: true));
        rename($replacement, $this->path);

        self::assertSame('DE', $lookup->lookup('8.8.8.8')?->countryCode);
        self::assertSame('JP', (new LocationLookup($this->path))->lookup('8.8.8.8')?->countryCode);
    }

    public function test_only_nested_location_countries_are_accepted(): void
    {
        foreach ([
            ['country_code' => 'US', 'asn' => 1234],
            ['registered_country' => ['iso_code' => 'US']],
            ['country' => ['iso_code' => 'XX']],
            ['country' => ['iso_code' => 'ZZ']],
            ['country' => ['iso_code' => 'us']],
            ['country' => ['iso_code' => 12]],
        ] as $record) {
            $lookup = $this->database($record + ['city' => ['names' => ['en' => 'Example']]]);
            self::assertNull($lookup->lookup('1.1.1.1'));
        }

        file_put_contents($this->path, CountryDatabase::bytes());
        self::assertNull((new LocationLookup($this->path))->lookup('8.8.8.8'));
        self::assertSame('JP', (new CountryLookup($this->path))->country('8.8.8.8'));
    }

    #[DataProviderExternal(CountryLookupTest::class, 'ignoredAddresses')]
    public function test_uses_the_same_address_rules_as_country_lookup(?string $ip): void
    {
        $record = ['country' => ['iso_code' => 'ES']];
        self::assertNull($this->database($record, $record)->lookup($ip));
    }

    public function test_only_readable_local_files_are_used_and_a_failed_open_can_be_retried(): void
    {
        foreach (['', __DIR__, 'file://'.$this->path, 'https://example.org/city.mmdb', '//server/city.mmdb'] as $path) {
            $lookup = new LocationLookup($path);
            self::assertFalse($lookup->hasDatabase());
            self::assertNull($lookup->lookup('1.1.1.1'));
        }

        unlink($this->path);
        $lookup = new LocationLookup($this->path);
        self::assertFalse($lookup->hasDatabase());
        self::assertNull($lookup->lookup('1.1.1.1'));
        file_put_contents($this->path, 'broken');
        self::assertNull($lookup->lookup('1.1.1.1'));
        file_put_contents($this->path, CountryDatabase::bytes(nested: true));
        self::assertSame('CL', $lookup->lookup('1.1.1.1')?->countryCode);
    }
}
