#!/usr/bin/env bash
set -euo pipefail

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cd "$(git rev-parse --show-toplevel)"
git archive --format=zip --output="$work/source.zip" HEAD
composer archive --format=zip --dir="$work" --file=package
unzip -q "$work/source.zip" -d "$work/source"
unzip -q "$work/package.zip" -d "$work/package"

printf '%s\n' CHANGELOG.md DATA_SOURCES.md LICENSE README.md composer.json \
  bin/ip-lookup src/CountryLookup.php src/DatabaseManager.php src/DatabaseRelease.php \
  src/DbIpCity.php src/DownloadsFiles.php src/IpLocate.php \
  src/Location.php src/LocationLookup.php src/ReadsLocalDatabase.php | LC_ALL=C sort > "$work/expected"
(cd "$work/package" && find . -type f -printf '%P\n' | LC_ALL=C sort) > "$work/actual"
diff -u "$work/expected" "$work/actual"
diff -ru "$work/source" "$work/package"
test -x "$work/source/bin/ip-lookup"
test -x "$work/package/bin/ip-lookup"
if git ls-files | grep -Ei '\.(mmdb|mmdb\.gz|csv|zip)$'; then
  echo 'Do not commit data files.' >&2
  exit 1
fi
