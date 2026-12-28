<?php

declare(strict_types=1);

namespace Tests;

use Amyla\IpLookup\CountryLookup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\CountryDatabase;

final class CountryLookupTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'ip-lookup-');
        file_put_contents($this->path, CountryDatabase::bytes());
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    public function test_a_single_reader_serves_both_families_and_mapped_addresses(): void
    {
        $lookup = new CountryLookup($this->path);
        self::assertSame('CL', $lookup->country('1.1.1.1'));
        self::assertSame('JP', $lookup->country('2001:4860:4860::8888'));
        self::assertSame('CL', $lookup->country('::ffff:1.1.1.1'));
        self::assertSame('JP', $lookup->country('0:0:0:0:0:ffff:0808:0808'));
        self::assertNull($lookup->country('::ffff:127.0.0.1'));
        self::assertSame('CL', $lookup->country('1.1.1.1'));
    }

    #[DataProvider('ignoredAddresses')]
    public function test_ignores_invalid_and_special_addresses(?string $address): void
    {
        self::assertNull((new CountryLookup($this->path))->country($address));
    }

    public static function ignoredAddresses(): iterable
    {
        foreach ([
            null, '', 'not-an-ip', 'example.com', '8.8.8.8:53', '8.8.8.8/32', ' 8.8.8.8',
            "8.8.8.8\0", '8.8.8.8, 1.1.1.1', '999.999.999.999', str_repeat('1', 512),
            '0.0.0.0', '10.0.0.1', '100.64.0.1', '127.0.0.1', '169.254.1.1', '172.16.0.1',
            '192.168.1.1', '192.0.2.1', '198.51.100.1', '203.0.113.1', '224.0.0.1', '255.255.255.255',
            '::', '::1', '::ffff:10.0.0.1', '::ffff:c0a8:101', 'fc00::1', 'fe80::1', 'ff02::1',
            '2001:db8::1', 'fe80::1%eth0', '[2001:4860:4860::8888]', '::8.8.8.8',
        ] as $address) {
            yield [$address];
        }
    }

    public function test_missing_invalid_or_non_file_data_returns_null(): void
    {
        foreach ([__DIR__.'/missing.mmdb', __FILE__, __DIR__, 'file://'.$this->path, 'php://memory', '//server/database.mmdb', 'https://example.org/country.mmdb'] as $path) {
            self::assertNull((new CountryLookup($path))->country('8.8.8.8'));
        }
    }

    public function test_an_application_can_supply_its_own_local_file(): void
    {
        file_put_contents($this->path, CountryDatabase::bytes(nested: true));
        $lookup = new CountryLookup($this->path);
        self::assertSame('JP', $lookup->country('8.8.8.8'));
    }

    public function test_a_missing_database_can_appear_after_the_first_lookup(): void
    {
        unlink($this->path);
        $lookup = new CountryLookup($this->path);
        self::assertNull($lookup->country('8.8.8.8'));
        file_put_contents($this->path, CountryDatabase::bytes());
        self::assertSame('JP', $lookup->country('8.8.8.8'));
    }

    public function test_invalid_or_placeholder_codes_are_not_reported(): void
    {
        foreach (['XX', 'ZZ', 'T1', 'USA', 'us'] as $code) {
            file_put_contents($this->path, CountryDatabase::bytes($code));
            self::assertNull((new CountryLookup($this->path))->country('8.8.8.8'));
        }
    }
}
