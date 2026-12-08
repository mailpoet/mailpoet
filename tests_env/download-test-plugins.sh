#!/usr/bin/env bash
# Downloads the paid plugins the WooCommerce tests need into mailpoet/tests/plugins.
# .github/workflows/scripts/helpers.php updates the versions below.
# Needs GH_TOKEN with access to the private plugin repositories.

set -euo pipefail

cd "$(dirname "$0")/../mailpoet"

# With OLDEST=true, test the oldest supported plugin versions.
if [[ "${OLDEST:-}" == true ]]; then
  for key in woo_core_version woo_subscriptions_version woo_memberships_version automate_woo_version; do
    value=$(yq ".$key // \"\"" ../tests_env/oldest-versions.yml)
    if [[ -z "$value" ]]; then
      echo "::error::tests_env/oldest-versions.yml has no value for $key."
      exit 1
    fi
    export "$(echo "$key" | tr '[:lower:]' '[:upper:]')=$value"
  done
fi

# GitHub sometimes fails a download for a few minutes (HTTP 500, or a release
# it briefly can’t find), so try each one a few times.
download() {
  for attempt in 1 2 3; do
    "$@" && return
    # Once the token's hourly API limit is used up, retrying can't help.
    reset=$(gh api rate_limit --jq '.resources.core | select(.remaining == 0) | .reset' 2>/dev/null || true)
    if [[ -n "$reset" ]]; then
      reset_time=$(date -u -d "@$reset" '+%H:%M UTC' 2>/dev/null || date -u -r "$reset" '+%H:%M UTC')
      echo "::error::The GitHub token used up its hourly API limit, which resets at $reset_time. Re-run the failed jobs after that."
      return 1
    fi
    if [[ $attempt -lt 3 ]]; then
      echo "Download failed, trying again in 30 seconds."
      sleep 30
    fi
  done
  return 1
}

# A run that tests other versions sets these, and gets those instead.
download ./do download:woo-commerce-zip "${WOO_CORE_VERSION:-11.3.1}"
download ./do download:woo-commerce-subscriptions-zip "${WOO_SUBSCRIPTIONS_VERSION:-9.4.2}"
download ./do download:woo-commerce-memberships-zip "${WOO_MEMBERSHIPS_VERSION:-1.30.3}"
download ./do download:automate-woo-zip "${AUTOMATE_WOO_VERSION:-6.9.8}"
