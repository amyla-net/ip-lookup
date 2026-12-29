<?php

declare(strict_types=1);

namespace Amyla\IpLookup;

/** Estimated location of a network. Region codes are local to the country. */
final readonly class Location
{
    public function __construct(
        public string $countryCode,
        public ?string $regionCode,
        public ?string $regionName,
        public ?int $cityGeonameId,
        public ?string $cityName,
    ) {}
}
