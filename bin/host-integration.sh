#!/usr/bin/env bash
# The host trial: this working copy attached to the School OS developer host (bin/dev up: the released School OS
# development image of dev/host.lock), the host's porter calendar sync against the sample Google Calendar API and its
# token endpoint (host-trial/mock-server.php) over TLS with the binding's pin, its token grant and a fresh sample
# service-account key; the calendar's changes and a series read through the host's adapters (host-trial/changes.php); the
# teacher's and a booking label's calendar through the same attached adapter under their own binding instances
# (host-trial/instances.php).
#   bin/dev up && bin/host-integration.sh
# Run on the machine, it goes into the running host (host-trial/host.sh). Exit code 0: every step passed; 3: no host is
# running. It changes the host's database (its sample data is removed at the end).
set -uo pipefail
adapter="$(cd "$(dirname "$0")/.." && pwd)"
# shellcheck source=host-trial/host.sh
. "$adapter/host-trial/host.sh"
trial_into_host bin/host-integration.sh "$@"
cd "$host" || exit 1
status=0
fail() { echo "  FAIL: $*"; status=1; }
step() { printf '\n==== %s ====\n' "$*"; }
check() { php "$adapter/host-trial/check.php" "$@"; }
sync() { : > "$MOCK_SHARED/calls.log"; php bin/utemezo.php --futtat naptarszinkron; echo "  exit $?"; }
base="$DIGISZTER_CONFIG"
trial_start host-trial/mock-server.php 8443
# the attached working copy's version (the developer host takes it from CHANGELOG.md)
version="$(cut -d' ' -f3 .dev-host-attached)"
# a fresh sample service-account key: its JSON file is the binding's secret, its public half the token endpoint's
php -r '$k = openssl_pkey_new(["private_key_bits" => 2048, "private_key_type" => OPENSSL_KEYTYPE_RSA]); openssl_pkey_export($k, $pem);
    file_put_contents($argv[1], json_encode(["type" => "service_account", "client_email" => "calendar-sync@example-project.example.org", "private_key" => $pem]));
    file_put_contents($argv[2], openssl_pkey_get_details($k)["key"]);' "$DIGISZTER_SECRETS_DIR/calendar_service_account" "$MOCK_SHARED/sa-public.pem"
chmod 0600 "$DIGISZTER_SECRETS_DIR/calendar_service_account"

step "1. the adapter $version attached from the working copy"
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
[ "$status" = 0 ] && echo 'host trial: every step passed' || echo 'host trial: FAILED'
exit $status
