<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Tests\Fixtures\CountryDatabase;
use Tests\Fixtures\Database;

final class CommandTest extends TestCase
{
    /** @return array{int,string,string} */
    private function runCommand(array $arguments, ?string $path, ?string $cityPath = null, ?string $directory = null): array
    {
        $command = [PHP_BINARY, '-d', 'disable_functions=curl_init', __DIR__.'/../bin/ip-lookup', ...$arguments];
        $env = array_filter(['IP_LOOKUP_DATABASE' => $path, 'IP_LOOKUP_CITY_DATABASE' => $cityPath], fn ($value) => $value !== null);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory, $env);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }

    public function test_help_and_license_are_available_offline(): void
    {
        [$exit, $text] = $this->runCommand(['--help'], '');
        self::assertSame(0, $exit);
        self::assertStringContainsString('install iplocate', $text);
        [$exit, $text] = $this->runCommand(['license', 'iplocate'], '');
        self::assertSame(0, $exit);
        self::assertStringContainsString('CC BY-SA 4.0', $text);
        self::assertStringContainsString('https://www.iplocate.io/', $text);
        [$exit, $text] = $this->runCommand(['license', 'dbip-city'], '');
        self::assertSame(0, $exit);
        self::assertStringContainsString('CC BY 4.0', $text);
        self::assertStringContainsString('https://db-ip.com/', $text);
    }

    public function test_city_only_and_coexisting_installations_are_selected_offline(): void
    {
        $directory = sys_get_temp_dir().'/amyla-cli-'.bin2hex(random_bytes(8));
        mkdir($directory);
        $path = $directory.'/city.mmdb';
        $country = $directory.'/country.mmdb';
        $record = ['country' => ['iso_code' => 'DE'], 'city' => ['names' => ['en' => 'Berlin']]];
        $bytes = Database::bytes($record, $record, 'DBIP-City-Lite');
        $digest = hash('sha256', $bytes);
        file_put_contents($path, $bytes);
        file_put_contents($path.'.ip-lookup.json', json_encode(['provider' => 'dbip-city', 'revisions' => [$digest => '2026-01']]));
        try {
            [$exit, $out] = $this->runCommand(['update', '--revision=2026-01', '--sha256='.$digest], null, $path, $directory);
            self::assertSame(0, $exit);
            self::assertStringContainsString('Already current', $out);
            self::assertStringContainsString('provider: dbip-city', $out);
            file_put_contents($country, CountryDatabase::bytes());
            self::assertStringContainsString('Path: '.$country, $this->runCommand(['status'], $country, $path)[1]);
            self::assertStringContainsString('Path: '.$path, $this->runCommand(['status', 'dbip-city'], $country, $path)[1]);
            self::assertStringContainsString('provider: dbip-city', $this->runCommand(['status', '--path='.$path], $country)[1]);
            self::assertSame(1, $this->runCommand(['install', 'dbip-city', '--path='.$country], $country, $path)[0]);
            self::assertSame(CountryDatabase::bytes(), file_get_contents($country));
        } finally {
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    public function test_status_honours_the_override_and_has_useful_exit_codes(): void
    {
        $path = sys_get_temp_dir().'/amyla-test-'.bin2hex(random_bytes(8)).'.mmdb';
        self::assertSame(1, $this->runCommand(['status'], $path)[0]);
        file_put_contents($path, CountryDatabase::bytes());
        try {
            [$exit, $text] = $this->runCommand(['status'], $path);
            self::assertSame(0, $exit);
            self::assertStringContainsString('provider: local', $text);
            self::assertStringContainsString(hash_file('sha256', $path), $text);
            self::assertSame(0, $this->runCommand(['status', '--path='.$path], '/missing.mmdb')[0]);
            self::assertSame(1, $this->runCommand(['status'], 'https://example.org/country.mmdb')[0]);
        } finally {
            unlink($path);
        }
    }

    public function test_city_status_rejects_flat_and_nested_country_files_without_a_receipt(): void
    {
        $path = sys_get_temp_dir().'/amyla-country-'.bin2hex(random_bytes(8)).'.mmdb';
        try {
            foreach ([CountryDatabase::bytes(), CountryDatabase::bytes(nested: true)] as $bytes) {
                file_put_contents($path, $bytes);
                [$exit, $out, $error] = $this->runCommand(['status', 'dbip-city', '--path='.$path], null);
                self::assertSame(1, $exit);
                self::assertSame('', $out);
                self::assertStringContainsString('City MMDB', $error);
                self::assertSame(0, $this->runCommand(['status'], $path)[0]);
                self::assertSame($bytes, file_get_contents($path));
                self::assertFileDoesNotExist($path.'.ip-lookup.json');
            }
        } finally {
            unlink($path);
        }
    }

    public function test_local_city_status_uses_the_absolute_path_across_working_directories(): void
    {
        $path = sys_get_temp_dir().'/amyla-local-'.bin2hex(random_bytes(8)).'.mmdb';
        $country = ['country' => ['iso_code' => 'DE']];
        $place = $country + ['city' => ['names' => ['de' => 'München']]];
        file_put_contents($path, Database::bytes($place, $country, builtAt: time()));
        try {
            [$exit, $out, $error] = $this->runCommand(['status', 'dbip-city'], null, $path, sys_get_temp_dir());
            self::assertSame(0, $exit);
            self::assertStringContainsString('Path: '.$path, $out);
            self::assertStringContainsString('provider: local', $out);
            self::assertSame('', $error);
            self::assertFileDoesNotExist($path.'.ip-lookup.json');
        } finally {
            unlink($path);
        }
    }

    public function test_old_builds_warn_on_stderr_without_changing_the_status_exit_code(): void
    {
        $path = sys_get_temp_dir().'/amyla-old-'.bin2hex(random_bytes(8)).'.mmdb';
        $place = ['country' => ['iso_code' => 'DE'], 'city' => ['geoname_id' => 2950159]];
        try {
            foreach (['iplocate', 'dbip-city'] as $provider) {
                $record = $provider === 'iplocate' ? ['country_code' => 'DE'] : $place;
                file_put_contents($path, Database::bytes($record, null, builtAt: time() - 60 * 86400 - 1));
                [$exit, $out, $error] = $this->runCommand(['status', $provider, '--path='.$path], null);
                self::assertSame(0, $exit);
                self::assertStringContainsString('built_at:', $out);
                self::assertStringNotContainsString('Warning', $out);
                self::assertStringContainsString('older than 60 days', $error);
            }
        } finally {
            unlink($path);
        }
    }

    public function test_update_of_a_missing_database_names_the_selected_installer(): void
    {
        $directory = sys_get_temp_dir().'/amyla-missing-'.bin2hex(random_bytes(8));
        foreach (['dbip-city', 'iplocate'] as $provider) {
            [$exit, $out, $error] = $this->runCommand(['update', $provider, '--path='.$directory.'/missing.mmdb'], null);
            self::assertSame(1, $exit);
            self::assertSame('', $out);
            self::assertStringContainsString('install '.$provider, $error);
            self::assertDirectoryDoesNotExist($directory);
        }
    }

    public function test_unknown_sources_and_bad_pins_fail_before_downloading(): void
    {
        foreach ([
            ['install'], ['install', 'https://example.org'], ['refresh'],
            ['install', 'iplocate', '--revision=main'], ['update', '--sha256=oops'],
            ['install', 'dbip-city', '--revision=2026-12'], ['license', 'dbip-city', '--path=x'],
            ['update', 'dbip-city', '--revision=2026-13', '--sha256='.str_repeat('a', 64)],
            ['status', '--revision='.str_repeat('a', 40)], ['update', '--unknown'],
            ['status', '--path=one.mmdb', '--path=two.mmdb'],
        ] as $arguments) {
            self::assertSame(2, $this->runCommand($arguments, '')[0]);
        }
    }
}
