<?php

declare(strict_types=1);

use Amyla\IpLookup\DbIpCity;

require __DIR__.'/../vendor/autoload.php';

// Exercise the installer's live discovery without downloading or installing the archive.
try {
    $release = (new DbIpCity)->snapshot(null, null);
    echo "DB-IP City Lite {$release->revision} (MMDB SHA-1 {$release->sha1})\n";
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
