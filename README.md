# Amyla IP Lookup

Resolve public IPv4 and IPv6 addresses to countries, regions and cities with
PHP 8.3+ and Composer 2.2+. Supply a local MMDB file or use the deployment
CLI to install one. The package ships without location data.
Composer install, PHP lookups and status checks never fetch a database.

## Use a local database

Install the library with `composer require amyla/ip-lookup`.

```php
use Amyla\IpLookup\CountryLookup;

$lookup = new CountryLookup('/srv/app/shared/country.mmdb');
$country = $lookup->country($address); // two uppercase letters or null
```

A file may contain `country.iso_code` or `country_code`. Pass a trusted local
path, never a request parameter. Reuse one instance per process. The reader opens
lazily, keeps its file handle and stores no addresses or results. Missing data,
unreadable files, invalid addresses, private ranges and multicast return `null`.
IPv4-mapped IPv6 addresses follow the IPv4 rules. Use the application's trusted
proxy configuration to determine the client address. Never use a raw forwarding
header. A VPN or shared network can affect the estimate.

## Look up a region and city (v0.2.0)

City support requires `amyla/ip-lookup` version `^0.2.0`. One City MMDB supplies
all three fields. Review the [DB-IP City Lite terms
and attribution](DATA_SOURCES.md#city-databases) before installing it.
Run these commands from the application root with PHP cURL and zlib.

```sh
vendor/bin/ip-lookup license dbip-city
vendor/bin/ip-lookup install dbip-city
vendor/bin/ip-lookup status dbip-city
```

The CLI and `new LocationLookup()` use `IP_LOOKUP_CITY_DATABASE` or
`storage/app/private/ip-lookup/city.mmdb` relative to the working directory.
Alternatively, pass your own City MMDB path to the constructor. The reader
never opens a separate country database.

```php
use Amyla\IpLookup\LocationLookup;

$lookup = new LocationLookup();
$place = $lookup->lookup($address, 'de');

$country = $place?->countryCode;
$region = $place?->regionName;
$city = $place?->cityName;
```

The result is a read-only `Location`. Invalid or non-public addresses,
unavailable files, missing records and unusable countries return `null`.
`hasDatabase()` checks file availability only. During deployment, run
`vendor/bin/ip-lookup status dbip-city` to catch a country-only file at the
City path. An individual address can still have a country without a city.

| Property | Meaning |
|---|---|
| `countryCode` | Required two-letter code from `country.iso_code` |
| `regionCode` | Optional code for the first, largest subdivision, scoped to the country |
| `regionName` | Optional name of that subdivision |
| `cityGeonameId` | Optional numeric GeoNames ID for the city |
| `cityName` | Optional city name |

Each name uses the exact locale key requested, then English, then `null`.
English is the default. A missing ID leaves the name available. Different
cities can share a name and a translation can change between updates.
Treat the result as an estimate of network location. The reader omits
coordinates, postal codes, the queried address and the raw record.

### Update City Lite

Schedule `vendor/bin/ip-lookup update dbip-city` to check for monthly releases.
The CLI checks the MMDB link and checksum on the DB-IP download page and skips
an unchanged file. It downloads only from `download.db-ip.com` and checks
the gzip stream, the published SHA-1 of the unpacked file, the database type,
build month and sample IPv4 and IPv6 records before replacing the active file.
If the page format changes, automatic discovery fails closed. Allow space for
the archive in the system temporary directory and the staged MMDB alongside
the active one. The limits are 192 MiB compressed and 512 MiB unpacked.

To pin a specific month, supply both its `YYYY-MM` revision and the independently
verified SHA-256 of the **uncompressed** MMDB. A pinned run skips the download
page and can reuse a matching installation offline. Availability of older
archives depends on the publisher.

```sh
vendor/bin/ip-lookup install dbip-city \
  --revision="$DBIP_MONTH" --sha256="$DBIP_SHA256"
```

## Automate country-only deployment

The first managed source is [IPLocate's free IP to Country database](DATA_SOURCES.md).
Review its license, attribution and distribution terms first. The installer
is non-interactive. It does not accept a license for you.

```sh
vendor/bin/ip-lookup license iplocate
```

After reviewing those terms, run the following from the application root during
deployment. PHP cURL is needed only for downloads.

```sh
set -eu
composer install --no-dev --prefer-dist --no-interaction
vendor/bin/ip-lookup install iplocate
vendor/bin/ip-lookup status
```

`install iplocate` installs the latest mirror revision or refreshes an existing
managed file. It skips downloading identical database bytes. An optional
scheduled `vendor/bin/ip-lookup update` refreshes an existing installation.
It fails if there is no managed file. Neither command replaces a custom file.
`status` checks the local file, reports its build time, size and digest, and
verifies the installation record for managed files. Custom files have no
publisher checksum to compare. Exit codes are 0 for success, 1 for an
operational error and 2 for invalid arguments.

### Reproducible country builds

For a reproducible build, pin the approved Git commit and SHA-256 printed by
`status` on **each** deployment. An unpinned update follows the latest mirror.

```sh
vendor/bin/ip-lookup install iplocate \
  --revision="$IPLOCATE_COMMIT" --sha256="$IPLOCATE_SHA256"
```

A matching installed revision can be reused offline. An unpinned run needs
access to GitHub's API. The CLI downloads only from fixed HTTPS hosts and
checks the Git LFS size, digest, MMDB metadata and sample IPv4 and IPv6 records.
A failed transfer or validation leaves the active file intact. The digest and
file come from the same upstream publisher. Use an independently reviewed pin
when that trust boundary matters.

## Managing local installations

### Paths for deployment and runtime

Use the **same absolute paths** in deployment jobs, scheduled tasks, web
processes and workers. Relative paths depend on each process's working
directory. The standalone CLI reads exported variables and does not load
Laravel's `.env`. Keep databases outside the public directory and Git.

```sh
export IP_LOOKUP_CITY_DATABASE=/srv/app/shared/ip-lookup/city.mmdb
export IP_LOOKUP_DATABASE=/srv/app/shared/ip-lookup/country.mmdb

# Run the checks for the databases you use.
vendor/bin/ip-lookup status dbip-city
vendor/bin/ip-lookup status iplocate
```

Set these variables in the application environment as well, or pass the
same paths explicitly. CLI `--path` and constructor arguments take precedence
over the environment.

```sh
vendor/bin/ip-lookup status dbip-city --path=/srv/app/shared/ip-lookup/city.mmdb
vendor/bin/ip-lookup status iplocate --path=/srv/app/shared/ip-lookup/country.mmdb
```

```php
$places = new Amyla\IpLookup\LocationLookup('/srv/app/shared/ip-lookup/city.mmdb');
$countries = new Amyla\IpLookup\CountryLookup('/srv/app/shared/ip-lookup/country.mmdb');
```

Without an override, the country reader and CLI use
`storage/app/private/ip-lookup/country.mmdb`. City uses
`storage/app/private/ip-lookup/city.mmdb`. A City lookup needs only the City file.

### Status and updates

Use separate paths for City and Country. With both installed, use explicit
`update dbip-city` and `update iplocate` jobs. Bare `update` and `status` keep
the country default unless only a managed City file is configured. An exported
`IP_LOOKUP_DATABASE` takes precedence for those bare commands. With `--path`,
the installation record selects the provider. The CLI never switches the
provider of a managed file or overwrites a custom MMDB.

For an operator-supplied file, use `status dbip-city --path=...` to check
City compatibility offline. The check looks for a usable `country.iso_code`
and either a city name in any language or a city GeoNames ID on the same
record. For standard DB-IP and MaxMind City types, the country plus a
subdivision code, name, GeoNames ID or a populated location field also
suffices. Empty fields are ignored. If none of the sample networks are
mapped, only these known City types pass based on MMDB metadata.
The samples are `1.1.1.1`, `8.8.8.8` and, for IPv6 files, `2001:4860:4860::8888`.
A custom extract with limited coverage can fail this check. Managed City Lite
files retain the stricter release and checksum checks described above.

`status`, `install` and `update` warn on standard error when a database was
built more than 60 days ago. The age comes from the MMDB build timestamp,
so copying a file leaves its age unchanged. A warning preserves exit code 0
and never triggers a download.

Use a trusted writable directory for the deploy user and read access for the
runtime user. Installations use an advisory lock, same-directory staging and an
atomic rename. Keep the adjacent `.ip-lookup.json` receipt with its MMDB and
leave the lock file in place. The receipt recognizes the previous and incoming
checksums so an interruption before the final rename keeps the old file valid.
If an update replaces the MMDB during a status check, the CLI retries up to
twice to read the checksum and metadata from the same file.
If a checksum fails, inspect the files and restore a verified pair or install
to a new empty path. Restart long-running workers after replacing a database.
On ephemeral systems provision the file per release or use persistent storage.

## Privacy and licensing

The library processes addresses in memory on the application server without
logging or forwarding them. Review your own application, proxy, telemetry
and privacy requirements. The [MIT license](LICENSE) covers this project's
code. Your chosen database has separate [terms and notices](DATA_SOURCES.md).
Include them when sharing images or other artifacts containing the data.

## Development

From a source checkout run `composer install`, `composer test`, `composer lint`
and `bash tests/check-distribution.sh`. Tests generate synthetic records locally.
The archive check compares committed Git and Composer exports.

The separate **DB-IP City Lite discovery** workflow runs every Monday at
06:17 UTC and can also be started manually. To run it from a source checkout
with PHP cURL, use `php scripts/check-dbip-city.php` after Composer setup.
It reads only the publisher's page and fails if the installer cannot identify
a unique monthly MMDB link and checksum. It never installs or updates data.

When discovery fails on `main` in `amyla-net/ip-lookup`, a separate job opens
one GitHub issue assigned to `nsabosch` with a link to the failed run. Further
failures reuse the open issue. The next successful scheduled or manual
check on `main` closes it. Canceled runs and checks on other branches leave
issues unchanged. A skipped schedule cannot report a failure.
