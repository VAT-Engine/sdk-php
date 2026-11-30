#!/usr/bin/env bash
set -euo pipefail

version=2.11.3
sha256=04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec
target="${RUNNER_TEMP:?}/vat-sdk-tools"
mkdir -p "$target"
curl --silent --show-error --fail --proto '=https' --max-time 60 \
  "https://getcomposer.org/download/$version/composer.phar" --output "$target/composer"
printf '%s  %s\n' "$sha256" "$target/composer" | sha256sum --check
chmod u+x "$target/composer"
printf '%s\n' "$target" >> "${GITHUB_PATH:?}"
