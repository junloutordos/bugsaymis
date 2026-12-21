#!/usr/bin/env bash
# Usage: make-shard-config.sh <shard-index 1..N> <total-shards>
# Writes phpunit.shard.xml: the normal phpunit.xml with <testsuites> replaced by
# every Nth *Test.php file (round-robin over the sorted list). The full suite does
# not fit in one PHP process (~9,300 tests), so CI runs it as several shards.
set -euo pipefail

index="${1:?shard index (1-based)}"
total="${2:?total shards}"

files=$(find tests/Unit tests/Feature -name '*Test.php' | LC_ALL=C sort \
  | awk -v i="$index" -v n="$total" '((NR - 1) % n) + 1 == i')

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
