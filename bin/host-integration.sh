#!/usr/bin/env bash
# The host trial: this package installed by Composer into a School OS host (a disposable copy of the host artifact of
# .github/host-artifact, its dependencies installed, its database reachable), the host's porter calendar sync against the
# sample Google Calendar API and its token endpoint (host-trial/mock-server.php) over TLS with the binding's pin, its
# token grant and a fresh sample service-account key; the calendar's changes and a series read through the host's
# adapters (host-trial/changes.php); the teacher's and a booking label's calendar through the same installed adapter
# under their own binding instances (host-trial/instances.php).
#   MOCK_ADDRESS=10.200.0.1:8443 MOCK_SHARED=<the sample API's directory> bin/host-integration.sh <host directory>
# DIGISZTER_CONFIG and DIGISZTER_SECRETS_DIR name the host's settings (the secrets directory is written: the key).
# Exit code 0: every step passed. It changes the host's Composer files and database.
set -uo pipefail
adapter="$(cd "$(dirname "$0")/.." && pwd)"
host="$(cd "${1:?usage: bin/host-integration.sh <host directory>}" && pwd)"
: "${MOCK_ADDRESS:?}" "${MOCK_SHARED:?}" "${DIGISZTER_CONFIG:?}" "${DIGISZTER_SECRETS_DIR:?}"
export MOCK_ADDRESS MOCK_SHARED
cd "$host"
status=0
fail() { echo "  FAIL: $*"; status=1; }
step() { printf '\n==== %s ====\n' "$*"; }
check() { php "$adapter/host-trial/check.php" "$@"; }
sync() { : > "$MOCK_SHARED/calls.log"; php bin/utemezo.php --futtat naptarszinkron; echo "  exit $?"; }
base="$DIGISZTER_CONFIG"
# the working copy has no version of its own (a release's version is its tag): it is installed as 0.0.0
version=0.0.0
work="$(mktemp -d)"
# a fresh sample service-account key: its JSON file is the binding's secret, its public half the token endpoint's
php -r '$k = openssl_pkey_new(["private_key_bits" => 2048, "private_key_type" => OPENSSL_KEYTYPE_RSA]); openssl_pkey_export($k, $pem);
    file_put_contents($argv[1], json_encode(["type" => "service_account", "client_email" => "calendar-sync@example-project.example.org", "private_key" => $pem]));
    file_put_contents($argv[2], openssl_pkey_get_details($k)["key"]);' "$DIGISZTER_SECRETS_DIR/calendar_service_account" "$MOCK_SHARED/sa-public.pem"
chmod 0600 "$DIGISZTER_SECRETS_DIR/calendar_service_account"

step "1. the adapter $version installed from its checkout"
composer config repositories.adapter-google-workspace "{\"type\": \"path\", \"url\": \"$adapter\", \"options\": {\"symlink\": false, \"versions\": {\"digiszter/adapter-google-workspace\": \"$version\"}}}"
composer require "digiszter/adapter-google-workspace:$version" --no-interaction --no-progress --quiet || { fail 'composer require'; exit 1; }
php bin/modules.php check > "$work/modules-check.txt" 2>&1 || { cat "$work/modules-check.txt"; fail 'modules.php check'; }
grep -E "^google_workspace: digiszter/adapter-google-workspace $version" "$work/modules-check.txt" || { cat "$work/modules-check.txt"; fail 'the check does not list the module'; }

pin="$(cat "$MOCK_SHARED/pin")"
overlay() {   # $1: the porter's binding switched on, $2: writable, $3: the acting account
    binding() {   # $1: the instance, $2: switched on, $3: the token grant's subjects
        cat <<YAML
      $1:
        enabled: $2
        transport: in_process
        provider: google_workspace.calendar
        credentials: [{secret: calendar_service_account}]
        endpoints:
          - {url: 'https://${MOCK_ADDRESS}/calendar/v3/', lan: true, tls_pin: '$pin'}
          - {url: 'https://${MOCK_ADDRESS}/token', lan: true, tls_pin: '$pin'}
        timeout: 10
        auth:
          kind: jwt_bearer
          token_url: 'https://${MOCK_ADDRESS}/token'
          issuer: calendar-sync@example-project.example.org
          scope: 'https://www.googleapis.com/auth/calendar.events'
          subjects: $3
YAML
    }
    cat > "$work/overlay.yaml" <<YAML
integrations:
  calendar: {enabled: true}
  google_calendar: {enabled: false, porter_calendar: 'porter@group.calendar.example.test'}
modules:
  google_workspace:
    enabled: true
    api_url: 'https://${MOCK_ADDRESS}/calendar/v3/'
    shared_account: '$3'
    writable: $2
    zone: Europe/Budapest
    legacy_marker: digiszter
adapters:
  core:
    calendar:
$(binding porter "$1" '[robot@example.org]')
$(binding teacher true "['@staff.example.test']")
$(binding label true '[robot@example.org]')
YAML
    export DIGISZTER_CONFIG="$base:$work/overlay.yaml"
}
overlay true "['porter@group.calendar.example.test']" robot@example.org
php bin/config.php validate > "$work/config-validate.txt" 2>&1 || { cat "$work/config-validate.txt"; fail 'the settings with the binding are refused'; }

step '2. sample bookings, and the built-in writer'"'"'s events in the calendar'
php "$adapter/host-trial/seed.php" || fail 'seed'

step '3. the porter calendar sync: the built-in writer'"'"'s event taken over, the new one created'
sync
check first || fail 'after the first round'

step '4. the sync again: nothing written'
sync
check quiet || fail 'the second round wrote'

step '5. a change by hand is restored, in the fields the host owns'
check byhand || fail 'by hand'
sync
check restored || fail 'not restored'

step '6. a booking leaves the desk: its event is deleted'
check cancel
sync
check cancelled || fail 'not deleted'

step '7. the calendar'"'"'s changes and a series, read through the host'"'"'s adapters'
php "$adapter/host-trial/changes.php" || fail 'changes'

step '8. the teacher'"'"'s and a booking label'"'"'s calendar, each under its own binding instance'
overlay true "['porter@group.calendar.example.test', 'label@group.calendar.example.test', '@staff.example.test']" robot@example.org
instances() { : > "$MOCK_SHARED/calls.log"; php "$adapter/host-trial/instances.php" "$@"; }
instances seed || fail 'the label and the built-in writer events'
instances teacher || fail 'the teacher calendar'
instances teacher-again || fail 'the teacher calendar wrote again'
instances label || fail 'the label calendar'
instances label-again || fail 'the label calendar wrote again'
instances linked || fail 'the bound event'
instances linked-again || fail 'the bound event written again'
instances watched || fail 'an event made in the label calendar brought in by the watcher'
instances linked-gone || fail 'the bound event of a cancelled booking'
overlay true "['porter@group.calendar.example.test']" robot@example.org

step '9. read only: a change by hand is not written back'
check byhand || fail 'by hand'
overlay true "[]" robot@example.org
sync
check nowrite || fail 'read only wrote'

step '10. an acting account the token grant does not allow: refused before any request'
overlay true "['porter@group.calendar.example.test']" someone@example.org
sync
check notoken || fail 'a request went out'

step '11. the binding switched off: the calendar goes back to the built-in writer'
overlay false "['porter@group.calendar.example.test']" robot@example.org
check handback || fail 'no way back'

step '12. clean up'
php "$adapter/host-trial/instances.php" clean || fail 'clean up'
php "$adapter/host-trial/seed.php" clean || fail 'clean up'
rm -rf "$work"
[ "$status" = 0 ] && echo 'host trial: every step passed' || echo 'host trial: FAILED'
exit $status
