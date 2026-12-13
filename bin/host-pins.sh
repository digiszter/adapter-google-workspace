#!/usr/bin/env bash
# The module's School OS pin, dev/host.lock: one School OS release and its public development image (school-os-dev) by
# digest, which bin/dev runs locally and the host trial (.github/workflows/host-trial.yml) runs in CI. Written from what
# the registry has released, never by hand; read anonymously: no login, no token, no access to School OS's source.
#
#   bin/host-pins.sh follow [--channel stable|fast]
#       the newest release of the channel, when it is newer than the pinned one (.github/workflows/school-os.yml); the
#       channel is kept in the lock (default stable: the releases X.Y.Z; fast: also X.Y.Z-fast.N). Until a stable
#       release exists, a stable pin stays where it is. With SCHOOL_OS_DEV_IMAGE (the image moved) the pin always moves
#       to the new place: the channel's newest release there, else the pinned version, else the newest release there
#   bin/host-pins.sh pin VERSION [--channel stable|fast]
#       one release by its version (e.g. back to an older one; the next follow moves it on again)
#
# dev/host.lock: comment lines (the version and the channel), then the image by digest:
#   # School OS 1.2.3: its development image, by digest. Channel: stable.
#   ghcr.io/<owner>/school-os-dev@sha256:<64 hex>
# The image's repository is the lock's, or SCHOOL_OS_DEV_IMAGE (<registry>/<owner>/school-os-dev: where the image moved).
# A digest is taken only when the manifest's own bytes hash to it. A registry on localhost is read over plain HTTP.
# Environment: GITHUB_OUTPUT (version=, moved=yes|no). Needs curl, jq, sha256sum. Exit code: 0 done (also: nothing to
# move), 1 a failure, 2 usage.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd -P)"
lock_file="$root/dev/host.lock"
work="$(mktemp -d "${TMPDIR:-/tmp}/host-pins.XXXXXX")"
trap 'rm -rf "$work"' EXIT
fail() { echo "bin/host-pins.sh: $*" >&2; exit 1; }
usage() { sed -n '6,13p' "$0" | sed 's/^# \{0,1\}//' >&2; exit 2; }
out() { [ -z "${GITHUB_OUTPUT:-}" ] || printf '%s=%s\n' "$1" "$2" >> "$GITHUB_OUTPUT"; }
VERSION_RE='^[0-9]+\.[0-9]+\.[0-9]+(-fast\.[0-9]+)?$'
IMAGE_RE='^[a-z0-9.:-]+(/[a-z0-9._-]+)+$'
MANIFESTS='application/vnd.oci.image.index.v1+json,application/vnd.docker.distribution.manifest.list.v2+json,application/vnd.oci.image.manifest.v1+json,application/vnd.docker.distribution.manifest.v2+json'

command="${1:-}"
[ $# -gt 0 ] && shift
want='' channel=''
case "$command" in
    follow) ;;
    pin) [ $# -ge 1 ] || usage; want="$1"; shift; [[ "$want" =~ $VERSION_RE ]] || fail "not a School OS version: $want" ;;
    *) usage ;;
esac
while [ $# -gt 0 ]; do
    case "$1" in
        --channel) channel="${2:-}"; shift 2 || usage; [[ "$channel" =~ ^(stable|fast)$ ]] || usage ;;
        *) usage ;;
    esac
done

# the pin as it is: its image line, its version and channel (empty when the lock has none)
line="$(grep -svE '^\s*(#|$)' "$lock_file" | head -1 || :)"
current="$(sed -nE 's/^# School OS ([0-9]+\.[0-9]+\.[0-9]+(-fast\.[0-9]+)?): .*/\1/p' "$lock_file" 2> /dev/null | head -1 || :)"
channel="${channel:-$(sed -nE 's/.* Channel: (stable|fast)\..*/\1/p' "$lock_file" 2> /dev/null | head -1 || :)}"
channel="${channel:-stable}"
image="${SCHOOL_OS_DEV_IMAGE:-${line%@*}}"
[[ "$image" =~ $IMAGE_RE ]] || fail "no image repository (dev/host.lock names none: SCHOOL_OS_DEV_IMAGE=<registry>/<owner>/school-os-dev)"
registry="${image%%/*}" path="${image#*/}"
scheme=https
case "$registry" in localhost | localhost:* | 127.0.0.1 | 127.0.0.1:*) scheme=http ;; esac
base="$scheme://$registry/v2/$path"

# an anonymous pull token, when the registry asks for one (its WWW-Authenticate challenge names where)
auth=()
challenge="$(curl -sS -o /dev/null -D - "$base/tags/list" | tr -d '\r' | sed -nE 's/^[Ww][Ww][Ww]-[Aa]uthenticate: Bearer (.*)/\1/p' || :)"
if [ -n "$challenge" ]; then
    field() { sed -nE "s/.*$1=\"([^\"]*)\".*/\1/p" <<< "$challenge"; }
    realm="$(field realm)"
    [ -n "$realm" ] || fail "$registry: no token service named"
    token="$(curl -fsS -G "$realm" --data-urlencode "service=$(field service)" --data-urlencode "scope=repository:$path:pull" \
        | jq -er .token)" || fail "$registry: no anonymous pull token for $path (is the package public?)"
    auth=(-H "Authorization: Bearer $token")
fi
get() { curl -fsS "${auth[@]}" "$@"; }

# the release tags (cosign's sha256-* and other tags left out), oldest first by School OS's order: X.Y.Z-fast.N before X.Y.Z
releases() {
    local url="$base/tags/list?n=1000" next
    : > "$work/tags"
    while [ -n "$url" ]; do
        get -D "$work/headers" "$url" | jq -r '.tags // [] | .[]' >> "$work/tags" || fail "$image: its tags cannot be read"
        next="$(tr -d '\r' < "$work/headers" | sed -nE 's/^[Ll]ink: <([^>]*)>; rel="next".*/\1/p')"
        url="${next:+$scheme://$registry$next}"
    done
    grep -E "$VERSION_RE" "$work/tags" | awk -F'[.-]' '{ print $1, $2, $3, ($4 == "" ? 1 : 0), ($5 == "" ? 0 : $5), $0 }' \
        | sort -n -k1,1 -k2,2 -k3,3 -k4,4 -k5,5 | awk '{ print $6 }' || :
}
# a release's place in that order (0: not a release of the image)
rank() { grep -nxF "$1" "$work/releases" | cut -d: -f1 | grep . || echo 0; }
# a release's image by digest, the digest checked against the manifest's own bytes
resolve() {
    local digest
    get -o "$work/manifest" -D "$work/headers" -H "Accept: $MANIFESTS" "$base/manifests/$1" || fail "$image:$1 cannot be read"
    digest="sha256:$(sha256sum < "$work/manifest" | cut -c1-64)"
    grep -qixF "docker-content-digest: $digest" <(tr -d '\r' < "$work/headers") \
        || fail "$image:$1: the registry's digest is not its manifest's ($digest)"
    echo "$image@$digest"
}
write() {
    local version="$1" pinned="$2"
    mkdir -p "$root/dev"
    cat > "$lock_file" <<EOF
# School OS $version: its development image, by digest. Channel: $channel.
# Written by bin/host-pins.sh (follow, pin), never by hand; bin/dev pin REF is a local override that follow replaces.
$pinned
EOF
}

releases > "$work/releases"
[ -s "$work/releases" ] || fail "$image has no School OS release"
case "$command" in
    follow)
        if [ "$channel" = stable ]; then
            target="$(grep -E '^[0-9]+\.[0-9]+\.[0-9]+$' "$work/releases" | tail -1 || :)"
        else
            target="$(tail -1 "$work/releases")"
        fi
        # a new place of the image (SCHOOL_OS_DEV_IMAGE): the pin always moves there, to the channel's newest release,
        # or the pinned version when it is newer or the channel has none yet, or else the newest release there
        if [ -n "$line" ] && [ "${line%@*}" != "$image" ]; then
            if [ -n "$current" ] && grep -qxF "$current" "$work/releases" \
                && { [ -z "$target" ] || [ "$(rank "$current")" -gt "$(rank "$target")" ]; }; then
                target="$current"
            fi
            target="${target:-$(tail -1 "$work/releases")}"
            out version "$target"
            pinned="$(resolve "$target")"
            write "$target" "$pinned"
            echo "dev/host.lock: School OS ${current:-(none)} -> $target ($channel; ${line%@*} -> $pinned)"
            out moved yes
            exit 0
        fi
        if [ -z "$target" ]; then
            echo "$image has no stable release yet: the pin stays at School OS ${current:-(none)} (bin/host-pins.sh follow --channel fast follows the fast ones)"
            [ -z "$current" ] || grep -qF " Channel: $channel." "$lock_file" || write "$current" "$line"
            out moved no
            exit 0
        fi
        out version "$target"
        if [ -n "$current" ] && [ "$(rank "$current")" -gt "$(rank "$target")" ]; then
            echo "dev/host.lock pins School OS $current, newer than the newest $channel release ($target): nothing to move"
            # a changed channel is kept all the same (it moves on with the channel's next release)
            grep -qF " Channel: $channel." "$lock_file" || write "$current" "$line"
            out moved no
            exit 0
        fi
        pinned="$(resolve "$target")"
        if [ "$current" = "$target" ] && [ "$pinned" = "$line" ] && grep -qF " Channel: $channel." "$lock_file"; then
            echo "dev/host.lock pins School OS $current, the newest $channel release: nothing to move"
            out moved no
            exit 0
        fi
        write "$target" "$pinned"
        echo "dev/host.lock: School OS ${current:-(none)} -> $target ($channel; $pinned)"
        out moved yes
        ;;
    pin)
        grep -qxF "$want" "$work/releases" || fail "$image has no release $want"
        pinned="$(resolve "$want")"
        write "$want" "$pinned"
        echo "dev/host.lock: School OS $want ($channel; $pinned)"
        ;;
esac
