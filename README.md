# Amyla IP Lookup

Resolve public IPv4 and IPv6 addresses to two-letter country codes with PHP 8.3+
and Composer 2.2+. Applications supply a local MMDB file. The optional CLI can
install and update one during deployment. The package ships without location data.
Composer install, PHP lookups and status checks never fetch a database.

## Use a local database

Once published, install the library with `composer require amyla/ip-lookup`.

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

## Automate deployment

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

### Paths and reproducible builds

The CLI and `new CountryLookup()` use the exported `IP_LOOKUP_DATABASE`
environment variable or `storage/app/private/ip-lookup/country.mmdb` relative to
the current working directory. The CLI also accepts `--path=/absolute/file.mmdb`.
An explicit argument wins. The standalone CLI does not read Laravel's `.env`.
Use the same absolute path at deploy time and runtime if they have different
working directories. Keep the file outside the public directory and Git.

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

Use a trusted writable directory for the deploy user and read access for the
runtime user. Installations use an advisory lock, same-directory staging and an
atomic rename. Keep the adjacent `.ip-lookup.json` receipt with its MMDB and
leave the lock file in place. The receipt recognizes the previous and incoming
checksums so an interruption before the final rename keeps the old file valid.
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
