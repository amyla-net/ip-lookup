<?php

declare(strict_types=1);

namespace Amyla\IpLookup;

use MaxMind\Db\Reader;
use RuntimeException;

/** @internal IPLocate's free, publisher-operated Git LFS mirror. */
final class IpLocate
{
    use DownloadsFiles;

    public const NAME = 'iplocate';

    public const REVISION = '/\A[0-9a-f]{40}\z/';

    public const NOTICE = "IP address data by IPLocate.io — https://www.iplocate.io/\n"
        ."CC BY-SA 4.0 — https://creativecommons.org/licenses/by-sa/4.0/\n"
        ."Credit IPLocate.io with a link in the application or website using this data.\n"
        ."Retain notices and indicate changes. Share distributed adaptations under the same license.\n"
        .'Review https://www.iplocate.io/legal/terms before use.';

    private const REPOSITORY = 'iplocate/ip-address-databases';

    private const FILE = 'ip-to-country/ip-to-country.mmdb';

    public function snapshot(?string $revision, ?string $expectedHash): DatabaseRelease
    {
        $revision ??= trim($this->read('https://api.github.com/repos/'.self::REPOSITORY.'/commits/main'));
        if (! preg_match(self::REVISION, $revision)) {
            throw new RuntimeException('Expected a full IPLocate Git commit ID.');
        }

        // Resolve both requests at one commit so a concurrent upstream update is harmless.
        $pointer = $this->read('https://raw.githubusercontent.com/'.self::REPOSITORY.'/'.$revision.'/'.self::FILE);
        if (! preg_match('~\Aversion https://git-lfs.github.com/spec/v1\noid sha256:([a-f0-9]{64})\nsize ([1-9][0-9]{0,7})\n?\z~', $pointer, $matches)
            || (int) $matches[2] > 64 * 1024 * 1024) {
            throw new RuntimeException('Invalid or oversized IPLocate Git LFS pointer.');
        }

        if ($expectedHash !== null && ! hash_equals($expectedHash, $matches[1])) {
            throw new RuntimeException('The upstream digest does not match --sha256.');
        }

        return new DatabaseRelease($revision, $matches[1], bytes: (int) $matches[2]);
    }

    /** @param  resource  $destination */
    public function download(DatabaseRelease $snapshot, $destination): void
    {
        $url = 'https://media.githubusercontent.com/media/'.self::REPOSITORY.'/'.$snapshot->revision.'/'.self::FILE;
        $this->transfer($url, $destination, $snapshot->bytes);
    }

    public function verify(Reader $reader, string $revision): void
    {
        $metadata = $reader->metadata();
        if ($metadata->ipVersion !== 6 || ! preg_match('/\Aiplocate ip-to-country-[0-9]{8}\.mmdb\z/', $metadata->databaseType)) {
            throw new RuntimeException;
        }
        foreach (['8.8.8.8', '2001:4860:4860::8888'] as $address) {
            $code = $reader->get($address)['country_code'] ?? '';
            if (! is_string($code) || ! preg_match('/\A[A-Z]{2}\z/', $code) || in_array($code, ['XX', 'ZZ'], true)) {
                throw new RuntimeException;
            }
        }
    }
}
