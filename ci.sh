#!/bin/sh
# The repository's whole check, the same locally and in CI: the pinned candidates of the module API, the Composer
# install, the tests, PHPStan at its strictest and the module boundary (only the module API, Psr\, PHP and its own
# classes). Usage: ./ci.sh
set -eu
cd "$(dirname "$0")"
(cd candidates && sha256sum -c --quiet SHA256SUMS)
composer validate --no-check-publish --no-check-lock
composer install --no-interaction --no-progress
vendor/bin/phpunit
vendor/bin/phpstan analyse --no-progress -c phpstan.neon.dist
vendor/bin/module-boundary
