#!/usr/bin/env bash
# Copy BugSayMis source into the NavisHR project. Takes no arguments.
set -euo pipefail

SRC=/Users/junlou/bugsaymis-docker/src/bugsaymis/
DST=/Users/junlou/navishr-docker/src/navishr/

rsync -a \
  --exclude='.git' \
  --exclude='vendor/' \
  --exclude='node_modules/' \
  --exclude='storage/logs/*.log' \
  --exclude='storage/framework/cache/data/*' \
  --exclude='.env' \
  "$SRC" "$DST"
