# Database choices and operator responsibilities

No provider data is included in this repository branch or its distribution.
The download commands are optional and run only when invoked. Decide which
source you can use and how to meet its terms before automating a download.

## IPLocate

The command `ip-lookup install iplocate` uses the **free IP to Country** file
from [IPLocate's GitHub mirror](https://github.com/iplocate/ip-address-databases/tree/main/ip-to-country).
The [publisher's terms for free databases](https://www.iplocate.io/legal/terms)
and [repository notice](https://github.com/iplocate/ip-address-databases#license-for-free-ip-address-databases)
identify [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/).
IPLocate requests a link in the application, product or website using the data.
Provide appropriate attribution, a license link and any supplied notices.
An unchanged file could carry the following credit.

> IP address data by [IPLocate.io](https://www.iplocate.io/) ·
> [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/) ·
> [Original database](https://github.com/iplocate/ip-address-databases)

The CLI prints a reminder. It cannot place credits in your application or
review the rights to your deployment. Keep notices with any copy you distribute.
Indicate changes and apply the license's ShareAlike terms when distributing
adapted data. Review the [legal code](https://creativecommons.org/licenses/by-sa/4.0/legalcode.en)
for your use case, including database rights. Paid products and APIs have
different terms.

The manager uses the public mirror and may lag the provider's direct download.
It reads a commit ID from `api.github.com` unless one is supplied, checks the
pointer from `raw.githubusercontent.com` and streams the matching file from
`media.githubusercontent.com`. It sends no visitor data. The provider may
change its terms or format for future files. Pin and review your updates.

## City databases

Choose `ip-lookup install dbip-city` for DB-IP City Lite or supply a local
City MMDB and manage its updates separately. Use a path distinct from any
IPLocate country file. Restart long-running processes after replacing a file.

- [DB-IP City Lite](https://db-ip.com/db/download/ip-to-city-lite) publishes
  monthly updates with reduced coverage and accuracy. The provider specifies
  [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/) and requires a link to [DB-IP](https://db-ip.com/) on web pages
  that use or display the results. Its [MMDB layout](https://db-ip.com/db/format/ip-to-city-lite/mmdb.html)
  includes names. Treat subdivision codes and city IDs as optional.
- [MaxMind City files](https://dev.maxmind.com/geoip/docs/databases/city-and-country/city-binary/)
  can include multiple subdivisions and a city GeoNames ID. For GeoLite2 City,
  review [account access, license keys and update requirements](https://dev.maxmind.com/geoip/geolite2-free-geolocation-data/)
  before deployment. Review attribution and redistribution terms for your use.

For DB-IP, include a visible credit such as [IP Geolocation by DB-IP](https://db-ip.com/)
on the relevant pages. The CLI prints a reminder. It cannot place credits in
your application. Keep the source, license and any changes with redistributed
data. The [installer](README.md#update-city-lite) retrieves release information
from `db-ip.com` and the archive from `download.db-ip.com`. It sends no
visitor address. The published checksum and the archive share a publisher.
Use an independently approved SHA-256 pin for reproducible deployments.

`LocationLookup` requires `country.iso_code`. It reads `subdivisions[0]` and
`city` independently. It ignores the registration country and flat
`country_code` because the latter can describe [ASN ownership](https://www.iplocate.io/docs/data-feeds/free-ip-to-asn-database).
Use `CountryLookup` with the IPLocate IP to Country file.

Tests use synthetic records based on the documented layouts. Validate the
specific file's coverage, fields and language keys before deployment.

## Other providers

Use an existing local country MMDB in accordance with its provider's terms.
Manage its updates separately. The CLI will not take ownership of an existing
unmanaged file. A readable MMDB alone does not establish accuracy, permission
to redistribute it, or suitability for a particular purpose.
