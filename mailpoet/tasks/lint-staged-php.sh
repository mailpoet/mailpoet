#!/bin/sh

set -e

. "$PWD/.env"

if [ "$MP_GIT_HOOKS_ENABLE" != "true" ]; then
  echo "MP_GIT_HOOKS_ENABLE is not set to 'true'. Skipping lint-staged-php."
  exit 0
fi

if [ "$MP_GIT_HOOKS_PHPLINT" = "true" ]; then
  for file in "$@"; do
    out=$(php -d display_errors=1 -l "$file" 2>&1) || { printf '%s\n' "$out" >&2; exit 1; }
  done
else
  echo "MP_GIT_HOOKS_PHPLINT not set to 'true', skipping PHP syntax check"
fi

if [ "$MP_GIT_HOOKS_CODE_SNIFFER" = "true" ]; then
  ./do qa:code-sniffer "$@"
else
  echo "MP_GIT_HOOKS_CODE_SNIFFER not set to 'true', skipping code sniffer"
fi

if [ "$MP_GIT_HOOKS_PHPSTAN" = "true" ]; then
  bash -c './do qa:phpstan' "$@"
else
  echo "MP_GIT_HOOKS_PHPSTAN not set to 'true', skipping PHPStan"
fi

