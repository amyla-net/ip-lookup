<?php

declare(strict_types=1);

namespace Amyla\IpLookup;

use Closure;
use RuntimeException;

/** @internal Only used by deployment commands with fixed publisher URLs. */
trait DownloadsFiles
{
    /** @param  null|Closure(string, resource, int): void  $fetch */
    public function __construct(private readonly ?Closure $fetch = null) {}

    private function read(string $url, int $limit = 1024): string
    {
        $stream = fopen('php://memory', 'w+b');
        try {
            $this->transfer($url, $stream, $limit);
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

        if (! function_exists('curl_init')) {
            throw new RuntimeException('Install ext-curl to download a database.');
        }

        $curl = curl_init($url);
        $remaining = $limit;
        curl_setopt_array($curl, [
            CURLOPT_USERAGENT => 'amyla-ip-lookup',
            CURLOPT_HTTPHEADER => str_starts_with($url, 'https://api.github.com/') ? ['Accept: application/vnd.github.sha'] : [],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 300,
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
            throw new RuntimeException("Database download failed (HTTP $status, cURL ".curl_errno($curl).').');
        }
    }
}
