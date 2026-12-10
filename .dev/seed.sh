#!/bin/bash
# Seed test posts from tests/Fixtures. Prints post IDs.
set -euo pipefail
cd "$(dirname "$0")/.."
F=/var/www/geoinspector/wp-content/plugins/geo-inspector/tests/Fixtures
W() { .dev/wp "$@"; }
G=$(W post create "$F/gutenberg-article.html" --post_title='Heat pumps explained: how they work and what they cost' --post_status=publish --porcelain)
C=$(W post create "$F/classic-article.html" --post_title='Sourdough basics (classic HTML)' --post_status=draft --porcelain)
echo "gutenberg=$G classic=$C"
