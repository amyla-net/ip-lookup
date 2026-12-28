<?php

declare(strict_types=1);

namespace Amyla\IpLookup;

use Closure;
use RuntimeException;

/** @internal IPLocate's free, publisher-operated Git LFS mirror. */
final class IpLocate
{
    public const NOTICE = "IP address data by IPLocate.io — https://www.iplocate.io/\n"
        ."CC BY-SA 4.0 — https://creativecommons.org/licenses/by-sa/4.0/\n"
        ."Credit IPLocate.io with a link in the application or website using this data.\n"
        ."Retain notices and indicate changes. Share distributed adaptations under the same license.\n"
        .'Review https://www.iplocate.io/legal/terms before use.';

    private const REPOSITORY = 'iplocate/ip-address-databases';

    private const FILE = 'ip-to-country/ip-to-country.mmdb';

    /** @param  null|Closure(string, resource, int): void  $fetch */
    public function __construct(private readonly ?Closure $fetch = null) {}

    /** @return array{revision:string,sha256:string,bytes:int} */
    public function snapshot(?string $revision): array
    {
        $revision ??= trim($this->read('https://api.github.com/repos/'.self::REPOSITORY.'/commits/main'));
        if (! preg_match('/\A[0-9a-f]{40}\z/', $revision)) {
            throw new RuntimeException('Expected a full IPLocate Git commit ID.');
        }

        // Resolve both requests at one commit so a concurrent upstream update is harmless.
        $pointer = $this->read('https://raw.githubusercontent.com/'.self::REPOSITORY.'/'.$revision.'/'.self::FILE);
        if (! preg_match('~\Aversion https://git-lfs.github.com/spec/v1\noid sha256:([a-f0-9]{64})\nsize ([1-9][0-9]{0,7})\n?\z~', $pointer, $matches)
            || (int) $matches[2] > 64 * 1024 * 1024) {
            throw new RuntimeException('Invalid or oversized IPLocate Git LFS pointer.');
        }

        return ['revision' => $revision, 'sha256' => $matches[1], 'bytes' => (int) $matches[2]];
    }

    /**
     * @param  array{revision:string,sha256:string,bytes:int}  $snapshot
     * @param  resource  $destination
     */
    public function download(array $snapshot, $destination): void
    {
        $url = 'https://media.githubusercontent.com/media/'.self::REPOSITORY.'/'.$snapshot['revision'].'/'.self::FILE;
        $this->transfer($url, $destination, $snapshot['bytes']);
    }

    private function read(string $url): string
    {
        $stream = fopen('php://memory', 'w+b');
        try {
            $this->transfer($url, $stream, 1024);
            rewind($stream);

            return stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }

    /** @param  resource  $destination */
    private function transfer(string $url, $destination, int $limit): void
    {
        if ($this->fetch !== null) {
            ($this->fetch)($url, $destination, $limit);

            return;
        }

        if (! extension_loaded('curl')) {
            throw new RuntimeException('Install ext-curl to download a database.');
        }

        $curl = curl_init($url);
        $remaining = $limit;
        curl_setopt_array($curl, [
            CURLOPT_USERAGENT => 'amyla-ip-lookup',
            CURLOPT_HTTPHEADER => ['Accept: application/vnd.github.sha'],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 90,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FAILONERROR => true,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($destination, &$remaining): int {
                $remaining -= strlen($chunk);

                return $remaining < 0 ? 0 : (int) fwrite($destination, $chunk);
            },
        ]);
        $ok = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (! $ok || $status !== 200) {
            throw new RuntimeException("IPLocate download failed (HTTP $status, cURL ".curl_errno($curl).').');
        }
    }
}
