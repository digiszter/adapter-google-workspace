#!/bin/sh
# The repository's whole check, the same locally and in CI: the Composer install (the released module API and test kit,
# from the lock), the tests, PHPStan at its strictest and the module boundary (only the module API, Psr\, PHP and its own
# classes). Usage: ./ci.sh
set -eu
cd "$(dirname "$0")"
composer validate --no-check-publish
composer install --no-interaction --no-progress
vendor/bin/phpunit
vendor/bin/phpstan analyse --no-progress -c phpstan.neon.dist
vendor/bin/module-boundary
