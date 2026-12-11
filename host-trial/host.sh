# shellcheck shell=bash
# The host trials' common part (sourced by bin/host-integration.sh and bin/host-integration-directory.sh, with $adapter
# set to the working copy). A trial runs in the School OS developer host of bin/dev up (the released School OS
# development image of dev/host.lock, this working copy attached live at /workspace): started on the machine, it goes
# into the host and runs there as the web server's user. There the sample API server listens on the container's own
# private address (School OS never calls a loopback address), and the trial writes its keys into a copy of the host's
# synthetic secrets, so the running host's own settings stay as they were.
: "${adapter:?the working copy}"
# the host's application tree, in the host
host=/var/www/html

# on the machine: the same trial, in the running developer host (exit 3: no host is running)
trial_into_host() {   # $1: the trial, relative to the working copy; the rest: its arguments
    [ -d /usr/share/dev-host ] && [ -d /workspace ] && return 0
    "$adapter/bin/dev" shell true > /dev/null 2>&1 \
        || { echo 'No developer host is running: bin/dev up first (the School OS development image of dev/host.lock).' >&2; exit 3; }
    exec "$adapter/bin/dev" shell bash "/workspace/$1" "${@:2}"
}

# in the host: the trial's directory ($work), the secrets' copy (DIGISZTER_SECRETS_DIR) and the sample API server
# (MOCK_ADDRESS, MOCK_SHARED), stopped and removed when the trial ends
trial_start() {   # $1: the sample server (host-trial/…), $2: its port
    work="$(mktemp -d)"
    mkdir -m 0700 "$work/secrets" "$work/mock"
    cp "$DIGISZTER_SECRETS_DIR"/* "$work/secrets/"
    chmod 0600 "$work/secrets"/*
    export DIGISZTER_SECRETS_DIR="$work/secrets"
    local address
    address="$(hostname -i | awk '{print $1}')"
    export MOCK_ADDRESS="$address:$2" MOCK_SHARED="$work/mock"
    php "$adapter/$1" "$adapter" "$host" "$MOCK_SHARED" "$address" "$2" > "$work/mock.log" 2>&1 &
    mock=$!
    trap 'kill "$mock" 2> /dev/null; rm -rf "$work"' EXIT
    for _ in $(seq 50); do
        [ -e "$MOCK_SHARED/ready" ] && return 0
        sleep 0.2
    done
    cat "$work/mock.log"
    echo "the sample API server ($1) did not start" >&2
    exit 1
}
