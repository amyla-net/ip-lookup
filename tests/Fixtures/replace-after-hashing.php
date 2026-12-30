<?php

declare(strict_types=1);

namespace Amyla\IpLookup;

// Only loaded in an isolated test process. Publish the next MMDB between the
// checksum read and the reader opening the path, without relying on timing.
function hash_file(string $algorithm, string $path): string|false
{
    $digest = \hash_file($algorithm, $path);
    if (is_file($path.'.next')) {
        rename($path.'.next', $path);
    }

    return $digest;
}
