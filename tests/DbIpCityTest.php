<?php

declare(strict_types=1);

namespace Tests;

use Amyla\IpLookup\DatabaseManager;
use Amyla\IpLookup\DbIpCity;
use Amyla\IpLookup\LocationLookup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Fixtures\CountryDatabase;
use Tests\Fixtures\Database;

final class DbIpCityTest extends TestCase
{
    private const PAGE = 'https://db-ip.com/db/download/ip-to-city-lite';

    private const BASE = 'https://download.db-ip.com/free/dbip-city-lite-';

    private string $path;

    private string $page;

    private string $archive;

    private array $requests = [];

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/amyla-city-'.bin2hex(random_bytes(8)).'/city.mmdb';
        $this->release('2026-01', 'Munich');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->path.'*') as $file) {
            unlink($file);
        }
        if (is_dir(dirname($this->path))) {
            rmdir(dirname($this->path));
        }
    }

    private function release(string $month, string $city): string
    {
        $record = ['country' => ['iso_code' => 'DE'], 'city' => ['names' => ['en' => $city]]];
        $bytes = Database::bytes($record, $record, 'DBIP-City-Lite', strtotime($month.'-01 UTC'));
        $this->publish($month, $bytes);

        return $bytes;
    }

    private function publish(string $month, string $bytes): void
    {
        $card = static fn (string $suffix, string $sha1): string => '<dl><dt>SHA1SUM</dt>'
            .'<dd class="small">'.$sha1.'</dd></dl><div class="px-1">'
            .'<a href="'.self::BASE.$month.'.'.$suffix.'.gz">Download</a></div>';
        $this->page = $card('csv', sha1('csv')).$card('mmdb', sha1($bytes));
        $this->archive = gzencode($bytes);
    }

    private function source(): DbIpCity
    {
        return new DbIpCity(function ($url, $destination, $limit) {
            $this->requests[] = $url;
            $contents = $url === self::PAGE ? $this->page : $this->archive;
            self::assertLessThanOrEqual($limit, strlen($contents));
            fwrite($destination, $contents);
        });
    }

    private function manager(): DatabaseManager
    {
        return new DatabaseManager($this->path, $this->source());
    }

    public function test_release_discovery_reads_only_the_page_and_selects_the_mmdb_checksum(): void
    {
        $release = $this->source()->snapshot(null, null);
        self::assertSame('2026-01', $release->revision);
        self::assertSame(sha1(gzdecode($this->archive)), $release->sha1);
        self::assertSame([self::PAGE], $this->requests);
        self::assertDirectoryDoesNotExist(dirname($this->path));
    }

    public function test_local_city_products_can_have_partial_records_on_the_sample_networks(): void
    {
        mkdir(dirname($this->path));
        $region = ['country' => ['iso_code' => 'DE'], 'subdivisions' => [['iso_code' => 'BY']]];
        foreach (['DBIP-City-Lite', 'GeoLite2-City', 'GeoIP2-City'] as $type) {
            file_put_contents($this->path, Database::bytes($region, null, $type));
            self::assertSame('local', $this->manager()->status()['provider']);
        }
        $country = ['country' => ['iso_code' => 'DE']];
        foreach ([
            ['subdivisions' => [['names' => ['de' => 'Bayern']]]],
            ['location' => ['time_zone' => 'Europe/Berlin']],
            ['location' => ['latitude' => 0, 'longitude' => 0]],
        ] as $details) {
            file_put_contents($this->path, Database::bytes($country + $details, null, 'GeoLite2-City'));
            self::assertSame('local', $this->manager()->status()['provider']);
        }
        self::assertSame([], $this->requests);
    }

    public static function incompatibleLocalFiles(): iterable
    {
        $country = ['country' => ['iso_code' => 'DE']];
        $city = ['city' => ['names' => ['en' => 'Munich']]];
        yield 'MaxMind Country' => [$country, $country, 'GeoLite2-Country'];
        yield 'only countries despite a City label' => [$country, $country, 'DBIP-City-Lite'];
        yield 'flat country in a mislabeled file' => [['country_code' => 'DE'] + $city, null, 'GeoLite2-City'];
        yield 'country and city on different records' => [$country, $city, 'Example'];
        yield 'invalid city values' => [$country + ['city' => ['names' => ['en' => ' '], 'geoname_id' => 0]], null, 'Example'];
        yield 'empty location' => [$country + ['location' => []], null, 'GeoLite2-City'];
        yield 'empty subdivision' => [$country + ['subdivisions' => [[]]], null, 'GeoLite2-City'];
        yield 'empty region names' => [$country + ['subdivisions' => [['names' => ['en' => ' ']]]], null, 'GeoLite2-City'];
        yield 'blank time zone' => [$country + ['location' => ['time_zone' => ' ']], null, 'GeoLite2-City'];
    }

    #[DataProvider('incompatibleLocalFiles')]
    public function test_incompatible_local_city_files_fail_offline(array $first, ?array $second, string $type): void
    {
        mkdir(dirname($this->path));
        file_put_contents($this->path, Database::bytes($first, $second, $type));
        $this->expectExceptionMessage('City MMDB');
        $this->manager()->status();
    }

    public function test_install_and_update_verify_the_uncompressed_file_and_skip_unchanged_archives(): void
    {
        $manager = $this->manager();
        self::assertTrue($manager->sync(false, null, null));
        self::assertSame([self::PAGE, self::BASE.'2026-01.mmdb.gz'], $this->requests);
        self::assertSame('Munich', (new LocationLookup($this->path))->lookup('1.1.1.1')?->cityName);
        $this->requests = [];
        self::assertFalse($manager->sync(true, null, null));
        self::assertSame([self::PAGE], $this->requests);

        $bytes = $this->release('2026-02', 'Berlin');
        self::assertTrue($manager->sync(true, null, null));
        $status = $manager->status();
        self::assertSame('dbip-city', $status['provider']);
        self::assertSame('2026-02', $status['revision']);
        self::assertSame(hash('sha256', $bytes), $status['sha256']);
        self::assertSame(strlen($bytes), $status['bytes']);
        self::assertSame('Berlin', (new LocationLookup($this->path))->lookup('2001:4860:4860::8888')?->cityName);
        self::assertSame([self::PAGE, self::PAGE, self::BASE.'2026-02.mmdb.gz'], $this->requests);
    }

    public function test_pinned_month_skips_discovery_and_is_reusable_offline(): void
    {
        $manager = $this->manager();
        $digest = hash('sha256', $this->release('2026-01', 'Berlin'));
        self::assertTrue($manager->sync(false, '2026-01', $digest));
        self::assertFalse($manager->sync(true, '2026-01', $digest));
        self::assertSame([self::BASE.'2026-01.mmdb.gz'], $this->requests);
    }

    public static function failures(): iterable
    {
        foreach (['csv only', 'ambiguous', 'foreign link', 'missing checksum', 'gzip', 'truncated', 'trailing', 'digest', 'pin',
            'type', 'month', 'older release', 'no city', 'unusable city name', 'missing IPv6'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('failures')]
    public function test_failed_update_keeps_the_last_working_database_and_receipt(string $case): void
    {
        $manager = $this->manager();
        $manager->sync(false, null, null);
        $before = $manager->status();
        $receipt = file_get_contents($this->path.'.ip-lookup.json');
        $this->requests = [];
        $this->release('2026-02', 'Berlin');
        $country = ['country' => ['iso_code' => 'DE']];
        $pin = null;
        match ($case) {
            'csv only' => $this->page = str_replace('.mmdb.gz', '.csv.gz', $this->page),
            'ambiguous' => $this->page .= $this->page,
            'foreign link' => $this->page = str_replace('download.db-ip.com', 'example.org', $this->page),
            'missing checksum' => $this->page = str_replace(sha1(gzdecode($this->archive)), '', $this->page),
            'gzip' => $this->archive = 'not gzip',
            'truncated' => $this->archive = substr($this->archive, 0, -1),
            'trailing' => $this->archive .= 'extra',
            'digest' => $this->archive = gzencode('wrong contents'),
            'pin' => $pin = str_repeat('0', 64),
            'type' => $this->publish('2026-02', CountryDatabase::bytes()),
            'month' => $this->page = str_replace('2026-02', '2026-03', $this->page),
            'older release' => $this->release('2025-12', 'Munich'),
            'no city' => $this->publish('2026-01', Database::bytes($country, $country, 'DBIP-City-Lite')),
            'unusable city name' => $this->release('2026-02', "bad\nname"),
            'missing IPv6' => $this->publish('2026-01', Database::bytes(
                $country + ['city' => ['names' => ['en' => 'Berlin']]], null, 'DBIP-City-Lite', prefixLength: 96,
            )),
        };
        if ($case === 'missing IPv6') {
            $sample = $this->path.'.sample';
            file_put_contents($sample, gzdecode($this->archive));
            $lookup = new LocationLookup($sample);
            self::assertSame('Berlin', $lookup->lookup('8.8.8.8')?->cityName);
            self::assertNull($lookup->lookup('2001:4860:4860::8888'));
            unset($lookup);
            unlink($sample);
        }
        try {
            $manager->sync(true, null, $pin);
        } catch (RuntimeException) {
            self::assertSame($before, $manager->status());
            self::assertSame($receipt, file_get_contents($this->path.'.ip-lookup.json'));
            self::assertCount(3, glob($this->path.'*'));
            if (in_array($case, ['csv only', 'ambiguous', 'foreign link', 'missing checksum', 'older release'], true)) {
                self::assertSame([self::PAGE], $this->requests);
            }

            return;
        }
        self::fail('Accepted an invalid City update');
    }

    #[RunInSeparateProcess]
    public function test_status_retries_if_the_file_changes_after_hashing(): void
    {
        require __DIR__.'/Fixtures/replace-after-hashing.php';

        mkdir(dirname($this->path));
        $current = $this->release('2026-01', 'Munich');
        foreach (['2026-02' => 'Hamburg', '2026-01' => 'Berlin'] as $month => $city) {
            $next = $this->release($month, $city);
            file_put_contents($this->path, $current);
            file_put_contents($this->path.'.next', $next);
            file_put_contents($this->path.'.ip-lookup.json', json_encode([
                'provider' => 'dbip-city',
                'revisions' => [hash('sha256', $current) => '2026-01', hash('sha256', $next) => $month],
            ], JSON_THROW_ON_ERROR));

            $status = $this->manager()->status();
            self::assertFileDoesNotExist($this->path.'.next');
            self::assertSame($month, $status['revision']);
            self::assertSame(hash('sha256', $next), $status['sha256']);
            self::assertSame(strlen($next), $status['bytes']);
            self::assertSame($month.'-01T00:00:00Z', $status['built_at']);
        }
        self::assertSame([], $this->requests);
    }

    public function test_install_rejects_a_different_managed_provider_even_on_an_explicit_path(): void
    {
        $manager = $this->manager();
        $manager->sync(false, null, null);
        $before = $manager->status();
        $this->expectExceptionMessage('different provider');
        try {
            (new DatabaseManager($this->path))->sync(false, null, null);
        } finally {
            self::assertSame($before, $manager->status());
        }
    }
}
