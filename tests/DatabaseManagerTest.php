<?php

declare(strict_types=1);

namespace Tests;

use Amyla\IpLookup\CountryLookup;
use Amyla\IpLookup\DatabaseManager;
use Amyla\IpLookup\IpLocate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Fixtures\CountryDatabase;

final class DatabaseManagerTest extends TestCase
{
    private string $path;

    private string $bytes;

    private string $revision;

    private array $requests = [];

    private ?string $failure = null;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/amyla-test-'.bin2hex(random_bytes(8)).'/country.mmdb';
        $this->bytes = CountryDatabase::bytes();
        $this->revision = str_repeat('a', 40);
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

    private function manager(): DatabaseManager
    {
        return new DatabaseManager($this->path, new IpLocate(function ($url, $destination, $limit) {
            $this->requests[] = $url;
            $this->assertStringStartsWith('https://', $url);
            $hash = hash('sha256', $this->bytes);
            $size = strlen($this->bytes);
            $content = match (parse_url($url, PHP_URL_HOST)) {
                'api.github.com' => $this->failure === 'revision' ? '../main' : $this->revision,
                'raw.githubusercontent.com' => $this->failure === 'pointer' ? 'invalid'
                    : "version https://git-lfs.github.com/spec/v1\noid sha256:$hash\nsize $size\n",
                'media.githubusercontent.com' => match ($this->failure) {
                    'truncated' => substr($this->bytes, 0, -1),
                    'mismatch' => str_repeat('x', $size),
                    'network' => throw new RuntimeException('Download interrupted'),
                    default => $this->bytes,
                },
            };
            $this->assertLessThanOrEqual($limit, strlen($content));
            fwrite($destination, $content);
        }));
    }

    public function test_install_is_repeatable_and_status_never_downloads(): void
    {
        $manager = $this->manager();
        $this->assertTrue($manager->sync(false, null, null));
        $this->assertCount(3, $this->requests);
        foreach (array_slice($this->requests, 1) as $url) {
            $this->assertStringContainsString('/'.$this->revision.'/ip-to-country/ip-to-country.mmdb', $url);
        }
        $this->assertSame('JP', (new CountryLookup($this->path))->country('8.8.8.8'));
        $this->assertSame(hash('sha256', $this->bytes), $manager->status()['sha256']);
        $this->assertSame($this->revision, $manager->status()['revision']);
        $this->assertCount(3, $this->requests);
        $this->assertFalse($manager->sync(false, null, null));
        $this->assertCount(5, $this->requests);
    }

    public function test_status_warns_only_after_sixty_full_days_from_the_mmdb_build_time(): void
    {
        $manager = $this->manager();
        $manager->sync(false, null, null);
        $threshold = strtotime('2026-03-02 00:00:00 UTC');
        self::assertSame('2026-01-01T00:00:00Z', $manager->status()['built_at']);
        self::assertFalse($manager->status($threshold)['stale']);
        self::assertTrue($manager->status($threshold + 1)['stale']);
        self::assertCount(3, $this->requests);
    }

    public function test_update_switches_new_readers_and_pinning_skips_branch_resolution(): void
    {
        $manager = $this->manager();
        $manager->sync(false, $this->revision, hash('sha256', $this->bytes));
        $this->assertCount(2, $this->requests);
        $this->assertFalse($manager->sync(false, $this->revision, hash('sha256', $this->bytes)));
        $this->assertCount(2, $this->requests);
        $existing = new CountryLookup($this->path);
        $this->assertSame('JP', $existing->country('8.8.8.8'));
        $this->bytes = CountryDatabase::bytes('ES');
        $this->revision = str_repeat('b', 40);
        $this->assertTrue($manager->sync(true, $this->revision, null));
        $this->assertSame($this->revision, $manager->status()['revision']);
        $this->assertSame('ES', (new CountryLookup($this->path))->country('8.8.8.8'));
        $this->assertSame('JP', $existing->country('8.8.8.8'));
    }

    public function test_new_pin_for_identical_data_is_reusable_offline(): void
    {
        $manager = $this->manager();
        $manager->sync(false, null, null);
        $revision = str_repeat('b', 40);
        $this->assertFalse($manager->sync(false, $revision, null));
        $this->assertCount(4, $this->requests);
        $this->assertSame($revision, $manager->status()['revision']);
        $this->assertFalse($manager->sync(false, $revision, hash('sha256', $this->bytes)));
        $this->assertCount(4, $this->requests);
    }

    public function test_recovery_requires_a_valid_installation_record(): void
    {
        mkdir(dirname($this->path));
        $record = $this->path.'.ip-lookup.json';
        $bytes = '{"provider":"iplocate","revisions":{"irrelevant":"unrelated"}}';
        file_put_contents($record, $bytes);
        $this->expectExceptionMessage('installation record');
        try {
            $this->manager()->sync(false, null, null);
        } finally {
            $this->assertSame($bytes, file_get_contents($record));
            $this->assertSame([], $this->requests);
        }
    }

    public static function failures(): iterable
    {
        foreach (['revision', 'pointer', 'network', 'truncated', 'mismatch', 'malformed', 'format', 'pin', 'country'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('failures')]
    public function test_bad_updates_preserve_the_previous_database_and_leave_no_staging_files(string $case): void
    {
        $manager = $this->manager();
        $manager->sync(false, null, null);
        $before = $manager->status();
        $this->failure = $case;
        $this->bytes = match ($case) {
            'malformed' => 'not a database',
            'format' => CountryDatabase::bytes(nested: true),
            'country' => CountryDatabase::bytes('XX'),
            default => CountryDatabase::bytes('ES'),
        };
        try {
            $manager->sync(true, null, $case === 'pin' ? str_repeat('0', 64) : null);
            $this->fail('Invalid update accepted');
        } catch (RuntimeException) {
            $this->assertSame($before, $manager->status());
            $this->assertCount(3, glob($this->path.'*'));
        }
    }

    public function test_an_existing_custom_database_is_read_only(): void
    {
        mkdir(dirname($this->path));
        file_put_contents($this->path, $this->bytes);
        $manager = $this->manager();
        $this->assertSame('local', $manager->status()['provider']);
        foreach ([false, true] as $update) {
            try {
                $manager->sync($update, null, null);
                $this->fail('Overwrote custom file');
            } catch (RuntimeException) {
                $this->assertSame([], $this->requests);
                $this->assertSame($this->bytes, file_get_contents($this->path));
            }
        }
    }

    public function test_second_writer_is_rejected_before_fetching_anything(): void
    {
        mkdir(dirname($this->path));
        $handle = fopen($this->path.'.ip-lookup.lock', 'c');
        $this->assertTrue(flock($handle, LOCK_EX));
        $this->expectExceptionMessage('in progress');
        try {
            $this->manager()->sync(false, null, null);
        } finally {
            fclose($handle);
            $this->assertSame([], $this->requests);
        }
    }

    public function test_tampering_is_reported_by_offline_status(): void
    {
        $manager = $this->manager();
        $manager->sync(false, null, null);
        file_put_contents($this->path, 'damaged');
        $this->expectExceptionMessage('checksum');
        $manager->status();
    }

    public function test_a_symlink_cannot_replace_the_database_target(): void
    {
        mkdir(dirname($this->path));
        symlink(__FILE__, $this->path);
        $this->expectExceptionMessage('symlink');
        $this->manager()->sync(false, null, null);
    }
}
