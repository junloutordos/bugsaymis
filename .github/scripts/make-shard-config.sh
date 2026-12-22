#!/usr/bin/env bash
# Usage: make-shard-config.sh <shard-index 1..N> <total-shards>
# Writes phpunit.shard.xml: the normal phpunit.xml with <testsuites> replaced by
# this shard's test files. The full suite does not fit in one PHP process
# (~9,300 tests), so CI runs it as several shards, balanced by .github/test-timings.txt
# ("<seconds> <file>" per line, from a run's junit artifacts). Slowest files are
# placed first, each on the lightest shard so far; unlisted files count as 5s.
set -euo pipefail

index="${1:?shard index (1-based)}"
total="${2:?total shards}"

files=$(find tests/Unit tests/Feature -name '*Test.php' | LC_ALL=C sort \
  | awk 'FILENAME != "-" { secs[$2] = $1; next } { print (($0 in secs) ? secs[$0] : 5), $0 }' .github/test-timings.txt - \
  | LC_ALL=C sort -k1,1nr -k2,2 \
  | awk -v i="$index" -v n="$total" '
      { best = 1; for (b = 2; b <= n; b++) if (load[b] + 0 < load[best] + 0) best = b; load[best] += $1; if (best == i) print $2 }' \
  | LC_ALL=C sort)

count=$(printf '%s\n' "$files" | grep -c . || true)
echo "shard $index/$total: $count test files"

{
  echo '    <testsuites>'
  echo '        <testsuite name="Shard">'
  printf '%s\n' "$files" | while read -r f; do
    [ -n "$f" ] && echo "            <file>$f</file>"
  done
  echo '        </testsuite>'
  echo '    </testsuites>'
} > /tmp/shard-suites.xml

# Swap the <testsuites> block of phpunit.xml for the shard's file list.
awk '
  /<testsuites>/ { while ((getline line < "/tmp/shard-suites.xml") > 0) print line; skip = 1 }
  !skip { print }
  /<\/testsuites>/ { skip = 0 }
' phpunit.xml > phpunit.shard.xml
