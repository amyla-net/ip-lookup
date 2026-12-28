<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Tests\Fixtures\CountryDatabase;

final class CommandTest extends TestCase
{
    /** @return array{int,string,string} */
    private function runCommand(array $arguments, string $path): array
    {
        $command = [PHP_BINARY, '-d', 'disable_functions=curl_init', __DIR__.'/../bin/ip-lookup', ...$arguments];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['IP_LOOKUP_DATABASE' => $path]);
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

    public function test_unknown_sources_and_bad_pins_fail_before_downloading(): void
    {
        foreach ([
            ['install'], ['install', 'https://example.org'], ['refresh'],
            ['install', 'iplocate', '--revision=main'], ['update', '--sha256=oops'],
            ['status', '--revision='.str_repeat('a', 40)], ['update', '--unknown'],
            ['status', '--path=one.mmdb', '--path=two.mmdb'],
        ] as $arguments) {
            self::assertSame(2, $this->runCommand($arguments, '')[0]);
        }
    }
}
