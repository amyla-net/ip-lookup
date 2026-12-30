<?php

declare(strict_types=1);

namespace Tests\Fixtures;

final class CountryDatabase
{
    public static function bytes(string $code = 'JP', bool $nested = false): string
    {
        $row = static fn (string $value): array => $nested
            ? ['country' => ['iso_code' => $value]]
            : ['country_code' => $value];

        return Database::bytes($row('CL'), $row($code), $nested ? 'Example' : 'iplocate ip-to-country-20260101.mmdb');
    }
}
