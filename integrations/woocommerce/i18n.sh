#!/usr/bin/env bash
# After changing a text: writes languages/trik-woocommerce.pot again, brings the Arabic up to date with it (new texts are left
# empty: translate them), and compiles the .mo. Needs WP-CLI (`wp`), and gettext for the merge.
set -euo pipefail
cd "$(dirname "$0")/trik-woocommerce"
wp i18n make-pot . languages/trik-woocommerce.pot --headers='{"Report-Msgid-Bugs-To":"https://trik.chat/help","POT-Creation-Date":""}'
msgmerge --quiet --update --backup=none --no-fuzzy-matching --no-wrap languages/trik-woocommerce-ar.po languages/trik-woocommerce.pot
wp i18n make-mo languages/trik-woocommerce-ar.po
