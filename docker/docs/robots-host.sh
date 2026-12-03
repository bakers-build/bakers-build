#!/bin/sh
# Keep every docs host but prod out of the search index: one image serves bakers.build and the
# develop host, and only bakers.build keeps the built robots.txt (docs/public/robots.txt).
set -eu
: "${DOCS_DOMAIN:?DOCS_DOMAIN is not set}"
[ "$DOCS_DOMAIN" = bakers.build ] && exit 0
printf 'User-agent: *\nDisallow: /\n' > "${ROBOTS_TXT:-/usr/share/nginx/html/robots.txt}"
