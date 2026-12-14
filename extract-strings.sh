#!/bin/bash
# Regenerates languages/treetank-trans.pot from PHP, Twig-free PHP calls and JS, with WP-CLI's
# `wp i18n make-pot` in the wordpress:cli image (no local WP-CLI needed). Not shipped.
set -euo pipefail
cd "$(dirname "$0")"
docker run --rm --user "$(id -u):$(id -g)" -v "$PWD:/plugin" -w /plugin --entrypoint wp wordpress:cli-php8.2 \
    i18n make-pot . languages/treetank-trans.pot \
    --domain=treetank-trans \
    --exclude=vendor,node_modules,tests,docs,includes/Providers/Google \
    --headers='{"Report-Msgid-Bugs-To":"https://github.com/treetank-net/polytrans/issues"}'
echo "languages/treetank-trans.pot: $(grep -c '^msgid ' languages/treetank-trans.pot) strings"
