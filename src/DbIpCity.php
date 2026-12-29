<?php

declare(strict_types=1);

namespace Amyla\IpLookup;

use MaxMind\Db\Reader;
use RuntimeException;

/** @internal DB-IP City Lite, published as a monthly gzip file. */
final class DbIpCity
{
    use DownloadsFiles;

    public const NAME = 'dbip-city';

    public const REVISION = '/\A[0-9]{4}-(0[1-9]|1[0-2])\z/';

    public const NOTICE = "IP Geolocation by DB-IP — https://db-ip.com/\n"
        ."CC BY 4.0 — https://creativecommons.org/licenses/by/4.0/\n"
        ."Link to DB-IP on pages using or displaying these results.\n"
        .'Review https://db-ip.com/db/download/ip-to-city-lite before use.';

    private const PAGE = 'https://db-ip.com/db/download/ip-to-city-lite';

    public function snapshot(?string $revision, ?string $expectedHash): DatabaseRelease
    {
        if ($revision !== null) {
            if (! preg_match(self::REVISION, $revision) || $expectedHash === null) {
                throw new RuntimeException('Pin a DB-IP month with --revision=YYYY-MM and --sha256.');
            }

            return new DatabaseRelease($revision, $expectedHash);
        }

        // The CSV has its own checksum. Only accept the digest immediately before
        // the MMDB link. Rebuild the download URL from the validated month.
        $page = $this->read(self::PAGE, 1024 * 1024);
        $pattern = <<<'REGEX'
~<dt>\s*SHA1SUM\s*</dt>\s*<dd\b[^>]*>\s*([a-f0-9]{40})\s*</dd>\s*</dl>
\s*<div\b[^>]*>\s*<a\s+href=["']https://download\.db-ip\.com/free/dbip-city-lite-([0-9]{4}-(?:0[1-9]|1[0-2]))\.mmdb\.gz["']~x
REGEX;
        if (preg_match_all($pattern, $page, $matches, PREG_SET_ORDER) !== 1) {
            throw new RuntimeException('Cannot identify a unique DB-IP City Lite MMDB release and checksum.');
        }

        return new DatabaseRelease($matches[0][2], $expectedHash, sha1: $matches[0][1]);
    }

    /** @param  resource  $destination */
    public function download(DatabaseRelease $snapshot, $destination): void
    {
        if (! function_exists('inflate_init')) {
            throw new RuntimeException('Install ext-zlib to decompress DB-IP City Lite.');
        }
        $archive = tmpfile();
        if ($archive === false) {
            throw new RuntimeException('Cannot create a temporary City archive.');
        }

        try {
            $url = 'https://download.db-ip.com/free/dbip-city-lite-'.$snapshot->revision.'.mmdb.gz';
            $this->transfer($url, $archive, 192 * 1024 * 1024);
            $size = ftell($archive);
            rewind($archive);

            // Limit both compressed and expanded bytes, even for an invalid archive.
            $gzip = inflate_init(ZLIB_ENCODING_GZIP);
            $remaining = 512 * 1024 * 1024;
            while (inflate_get_status($gzip) !== ZLIB_STREAM_END) {
                $chunk = fread($archive, 8192);
                if ($chunk === false || $chunk === '') {
                    throw new RuntimeException('Incomplete DB-IP archive.');
                }
                $data = @inflate_add($gzip, $chunk, ZLIB_NO_FLUSH);
                if ($data === false || strlen($data) > $remaining || fwrite($destination, $data) !== strlen($data)) {
                    throw new RuntimeException('Cannot unpack DB-IP City Lite within the size limit.');
                }
                $remaining -= strlen($data);
            }
            if (inflate_get_read_len($gzip) !== $size) {
                throw new RuntimeException('Unexpected data after the DB-IP archive.');
            }
        } finally {
            fclose($archive);
        }
    }

    public function verify(Reader $reader, string $revision): void
    {
        $metadata = $reader->metadata();
        if ($metadata->ipVersion !== 6 || $metadata->databaseType !== 'DBIP-City-Lite'
            || gmdate('Y-m', (int) $metadata->buildEpoch) !== $revision) {
            throw new RuntimeException;
        }

        $hasCity = false;
        foreach (['8.8.8.8', '2001:4860:4860::8888'] as $address) {
            $record = $reader->get($address);
            $code = $record['country']['iso_code'] ?? null;
            if (! is_string($code) || ! preg_match('/\A[A-Z]{2}\z/', $code) || in_array($code, ['XX', 'ZZ'], true)) {
                throw new RuntimeException;
            }
            $name = $record['city']['names']['en'] ?? null;
            $hasCity = $hasCity || (is_string($name) && trim($name) !== '');
        }
        if (! $hasCity) {
            throw new RuntimeException;
        }
    }
}
