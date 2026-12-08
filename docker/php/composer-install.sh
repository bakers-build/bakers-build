#!/bin/sh
# `composer install` with up to 3 attempts. Dist hosts (git.drupalcode.org) throttle shared CI
# runners with HTTP 429, which Composer treats as final; the cache keeps what earlier tries fetched.
for wait in 30 60 0; do
  composer install "$@" && exit 0
  status=$?
  [ "$wait" = 0 ] || sleep "$wait"
done
exit "$status"
