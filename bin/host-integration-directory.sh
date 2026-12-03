#!/usr/bin/env bash
# The directory host trial: this package installed by Composer into a School OS host (a disposable copy of the host
# artifact of .github/host-artifact, its dependencies installed, its database reachable), the host's directory gate, its
# teacher group and its read-only status and diff against the sample Directory API and its token endpoint
# (host-trial/directory-mock-server.php) over TLS with the bindings' pin: three bindings (read, write, credentials), each
# with its own sample service-account key and its own Google scopes.
#   MOCK_DIRECTORY_ADDRESS=10.200.0.1:8444 MOCK_DIRECTORY_SHARED=<the sample API's directory> bin/host-integration-directory.sh <host directory>
# DIGISZTER_CONFIG and DIGISZTER_SECRETS_DIR name the host's settings (the secrets directory is written: the keys).
# Exit code 0: every step passed. It changes the host's Composer files and database.
set -uo pipefail
adapter="$(cd "$(dirname "$0")/.." && pwd)"
host="$(cd "${1:?usage: bin/host-integration-directory.sh <host directory>}" && pwd)"
: "${MOCK_DIRECTORY_ADDRESS:?}" "${MOCK_DIRECTORY_SHARED:?}" "${DIGISZTER_CONFIG:?}" "${DIGISZTER_SECRETS_DIR:?}"
export MOCK_ADDRESS="$MOCK_DIRECTORY_ADDRESS" MOCK_SHARED="$MOCK_DIRECTORY_SHARED"
cd "$host"
status=0
fail() { echo "  FAIL: $*"; status=1; }
step() { printf '\n==== %s ====\n' "$*"; }
check() { php "$adapter/host-trial/directory-check.php" "$@"; }
fresh() { : > "$MOCK_SHARED/calls.log"; }
base="$DIGISZTER_CONFIG"
# the working copy has no version of its own (a release's version is its tag): it is installed as 0.0.0
version=0.0.0
work="$(mktemp -d)"
scope='https://www.googleapis.com/auth/'
# a sample service-account key of a binding: its JSON file the binding's secret, its public half a key of its issuer
new_key() {   # $1: the binding, $2: the key's name
    local issuer="directory-$1@example-project.example.org"
    mkdir -p "$MOCK_SHARED/keys/$issuer"
    php -r '$k = openssl_pkey_new(["private_key_bits" => 2048, "private_key_type" => OPENSSL_KEYTYPE_RSA]); openssl_pkey_export($k, $pem);
        file_put_contents($argv[1], json_encode(["type" => "service_account", "client_email" => $argv[3], "private_key" => $pem]));
        file_put_contents($argv[2], openssl_pkey_get_details($k)["key"]);' "$work/directory_$1.$2.json" "$MOCK_SHARED/keys/$issuer/$2.pem" "$issuer"
}
use_key() {   # $1: the binding, $2: the key's name: the binding's secret
    cp "$work/directory_$1.$2.json" "$DIGISZTER_SECRETS_DIR/directory_$1" && chmod 0600 "$DIGISZTER_SECRETS_DIR/directory_$1"
}
for binding in read write credentials; do new_key "$binding" first; use_key "$binding" first; done

step "1. the adapter $version installed from its checkout"
composer config repositories.adapter-google-workspace "{\"type\": \"path\", \"url\": \"$adapter\", \"options\": {\"symlink\": false, \"versions\": {\"digiszter/adapter-google-workspace\": \"$version\"}}}"
composer require "digiszter/adapter-google-workspace:$version" --no-interaction --no-progress --quiet || { fail 'composer require'; exit 1; }
php bin/modules.php check > "$work/modules-check.txt" 2>&1 || { cat "$work/modules-check.txt"; fail 'modules.php check'; }
grep -E "^google_workspace: digiszter/adapter-google-workspace $version" "$work/modules-check.txt" || { cat "$work/modules-check.txt"; fail 'the check does not list the module'; }

pin="$(cat "$MOCK_SHARED/pin")"
binding() {   # $1: the binding, $2: switched on, $3: its Google scopes
    cat <<YAML
      $1:
        enabled: $2
        transport: in_process
        provider: google_workspace.directory
        credentials: [{secret: directory_$1}]
        endpoints:
          - {url: 'https://${MOCK_ADDRESS}/admin/directory/v1/', lan: true, tls_pin: '$pin'}
          - {url: 'https://${MOCK_ADDRESS}/groups/v1/groups/', lan: true, tls_pin: '$pin'}
          - {url: 'https://${MOCK_ADDRESS}/token', lan: true, tls_pin: '$pin'}
        timeout: 10
        auth:
          kind: jwt_bearer
          token_url: 'https://${MOCK_ADDRESS}/token'
          issuer: directory-$1@example-project.example.org
          scope: '$3'
          subjects: [directory-admin@example.org]
YAML
}
read_scopes="${scope}admin.directory.user.readonly ${scope}admin.directory.group.readonly ${scope}apps.groups.settings"
write_scopes="${scope}admin.directory.user ${scope}admin.directory.group ${scope}apps.groups.settings"
overlay() {   # $1: read on, $2: writable, $3: the write binding's scopes
    {
        cat <<YAML
school:
  staff_domain: example.org
  student_domain: students.example.org
  teacher_group: teachers@example.org
integrations:
  directory: {enabled: true, writable: $2, protected_accounts: [protected.robot@example.org]}
modules:
  google_workspace:
    enabled: true
    directory_api_url: 'https://${MOCK_ADDRESS}/admin/directory/v1/'
    groups_settings_api_url: 'https://${MOCK_ADDRESS}/groups/v1/groups/'
    directory_admin: directory-admin@example.org
    directory_domains: [example.org, students.example.org]
adapters:
  core:
    directory:
YAML
        binding read "$1" "$read_scopes"
        binding write true "$3"
        binding credentials true "${scope}admin.directory.user"
    } > "$work/overlay.yaml"
    export DIGISZTER_CONFIG="$base:$work/overlay.yaml"
}
overlay true "'*'" "$write_scopes"
php bin/config.php validate > "$work/config-validate.txt" 2>&1 || { cat "$work/config-validate.txt"; fail 'the settings with the bindings are refused'; }
php bin/directory.php status | tee "$work/status.txt"
[ "$(grep -c 'elérhető (google_workspace.directory)' "$work/status.txt")" = 3 ] || fail 'the three bindings are not available'

step '2. the sample organisation and the host'"'"'s accounts'
fresh
check seed || fail 'seed'

step '3. read only: status and diff after a restore, with the read binding alone'
fresh
php bin/directory.php diff | tee "$work/diff.txt"
grep -q 'nincs a címtárban' "$work/diff.txt" && grep -q 'a címtárban felfüggesztve' "$work/diff.txt" && grep -q '^2 eltérés' "$work/diff.txt" \
    || fail 'the diff: one missing, one suspended'
check readonly || fail 'not read only'

step '4. the teacher group at a login'
fresh
check teachers || fail 'teacher group'

step '5. the writes, each with its own binding'
fresh
check writes || fail 'writes'

step '6. refused before a write: protected, an administrator, another domain, an outside address'
fresh
check refused || fail 'refused'

step '7. the write lock: writable: []'
overlay true '[]' "$write_scopes"
fresh
check locked || fail 'locked'

step '8. least privilege: a write binding holding only read-only scopes'
overlay true "'*'" "$read_scopes"
fresh
check leastprivilege || fail 'least privilege'
overlay true "'*'" "$write_scopes"

step '9. a rate limit is waited out; a password whose answer was lost is never sent again'
fresh
check retry || fail 'retry'
fresh
check lost || fail 'lost answer'

step '10. the read key rotated: the new key added, the secret replaced, the old key revoked'
new_key read second
use_key read second
fresh
check works || fail 'the new key'
rm "$MOCK_SHARED/keys/directory-read@example-project.example.org/first.pem"
fresh
check works || fail 'the new key alone'
use_key read first
fresh
check unavailable || fail 'the revoked key'
use_key read second

step '11. the read binding switched off: the built-in reader takes over again'
overlay false "'*'" "$write_scopes"
fresh
check handback || fail 'no way back'
php bin/directory.php status | grep '^read' | grep -vq 'elérhető (' || fail 'status still shows the read binding'

step '12. clean up'
check clean || fail 'clean up'
rm -rf "$work"
[ "$status" = 0 ] && echo 'directory host trial: every step passed' || echo 'directory host trial: FAILED'
exit $status
