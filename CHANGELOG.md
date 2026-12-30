# Changelog

## v0.2.0

- Add opt-in `LocationLookup` for country, region and city data from a local City MMDB.
  Names use the requested language with an English fallback. The country API,
  default path and IPLocate installation commands stay unchanged.
- Install and update DB-IP City Lite with `ip-lookup install dbip-city` and
  `ip-lookup update dbip-city`. Use `IP_LOOKUP_CITY_DATABASE` to override the
  default City path. Each managed file has its own provider and checksum record.
- Check operator-supplied City files with `ip-lookup status dbip-city` and
  report incompatible country-only files. All providers warn on standard
  error when a database build is more than 60 days old.

## v0.1.0

- Resolve IPv4 and IPv6 country codes from a local MMDB with no bundled data.
- Add an optional deployment CLI for verified IPLocate installs, updates and offline status checks.
