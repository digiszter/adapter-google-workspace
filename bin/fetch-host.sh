#!/usr/bin/env bash
# The School OS host for this package's host trial: the pinned host artifact, downloaded from the host repository's
# Actions artifacts, checked against the pin before anything in it is unpacked or run, and unpacked.
#
#   bin/fetch-host.sh get PIN DIR [--artifact NAME] [--from FILE]
#       PIN: the pin file (.github/host-artifact), one line `<sha256>  school-os-host-<commit>.tar.gz`. DIR: new or
#       empty, gets the host's tree. --artifact: another artifact's name (default school-os-host-<commit>). --from: a
#       downloaded archive or artifact directory instead of the download.
#   bin/fetch-host.sh pin [--artifact NAME]
#       prints the pin line of the newest host artifact (or of NAME): check its host.json, then commit it as the pin.
#
# Environment: SCHOOL_OS_HOST_REPOSITORY (owner/name of the host repository), GH_TOKEN (a token that may read its
# Actions artifacts: `actions: read`; nothing else is needed), GITHUB_API_URL (default https://api.github.com).
# Needs curl, jq, unzip, sha256sum, tar. Exit code: 0 done, 1 a failure (no artifact, a different digest), 2 usage.
set -euo pipefail
usage() { sed -n '5,10p' "$0" | sed 's/^# \{0,1\}//' >&2; exit 2; }

command="${1:-}"
[ $# -gt 0 ] && shift
pin='' dest='' artifact='' from=''
case "$command" in
    get) [ $# -ge 2 ] || usage; pin="$1" dest="$2"; shift 2 ;;
    pin) ;;
    *) usage ;;
esac
while [ $# -gt 0 ]; do
    case "$1" in
        --artifact) artifact="${2:?}"; shift 2 ;;
        --from) [ "$command" = get ] || usage; from="${2:?}"; shift 2 ;;
        *) usage ;;
    esac
done

api="${GITHUB_API_URL:-https://api.github.com}"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

# the host repository's artifacts of a name (or every host artifact), newest first, never an expired one
artifacts() {
    : "${SCHOOL_OS_HOST_REPOSITORY:?SCHOOL_OS_HOST_REPOSITORY: owner/name of the host repository}"
    : "${GH_TOKEN:?GH_TOKEN: a token that may read the Actions artifacts of the host repository}"
    local page=1 query list='[]' more
    while [ "$page" -le 10 ]; do
        query="per_page=100&page=$page"
        [ -z "$1" ] || query+="&name=$1"
        more="$(curl -fsS -H "Authorization: Bearer $GH_TOKEN" -H 'Accept: application/vnd.github+json' \
            "$api/repos/$SCHOOL_OS_HOST_REPOSITORY/actions/artifacts?$query" | jq -c .artifacts)"
        list="$(jq -c --argjson more "$more" '. + $more' <<< "$list")"
        [ "$(jq length <<< "$more")" = 100 ] || break
        page=$((page + 1))
    done
    jq -r 'map(select((.expired | not) and (.name | test("^school-os-host-(pr-)?[0-9a-f]{40}$"))))
        | sort_by(.created_at) | reverse | .[] | "\(.id) \(.name)"' <<< "$list"
}
# one artifact's files into a directory (the zip's redirect goes to storage without the token: curl drops it)
download() {
    rm -rf "$2" && mkdir -p "$2"
    curl -fsSL -H "Authorization: Bearer $GH_TOKEN" -o "$work/artifact.zip" \
        "$api/repos/$SCHOOL_OS_HOST_REPOSITORY/actions/artifacts/$1/zip"
    unzip -q -o "$work/artifact.zip" -d "$2"
    rm -f "$work/artifact.zip"
}

if [ "$command" = pin ]; then
    if [ -n "$artifact" ]; then
        found="$(artifacts "$artifact" | head -1)"
    else
        found="$(artifacts '' | grep -v ' school-os-host-pr-' | head -1 || :)"
    fi
    [ -n "$found" ] || { echo "No host artifact${artifact:+ $artifact} in $SCHOOL_OS_HOST_REPOSITORY." >&2; exit 1; }
    download "${found%% *}" "$work/new"
    (cd "$work/new" && sha256sum -c --quiet SHA256SUMS) || { echo "${found#* }: its SHA256SUMS does not hold." >&2; exit 1; }
    jq . "$work/new/host.json" >&2
    grep -E '  school-os-host-[0-9a-f]{40}\.tar\.gz$' "$work/new/SHA256SUMS"
    exit 0
fi

line="$(grep -vE '^\s*(#|$)' "$pin" || :)"
[[ "$line" =~ ^([0-9a-f]{64})\ \ (school-os-host-([0-9a-f]{40})\.tar\.gz)$ ]] \
    || { echo "$pin: one line \`<sha256>  school-os-host-<commit>.tar.gz\`" >&2; exit 2; }
archive="${BASH_REMATCH[2]}" commit="${BASH_REMATCH[3]}"
mkdir -p "$dest"
[ -z "$(ls -A "$dest")" ] || { echo "$dest is not empty" >&2; exit 2; }
printf '%s\n' "$line" > "$work/pin"

checked=''
if [ -n "$from" ]; then
    if [ -d "$from" ]; then cp "$from/$archive" "$work/"; else cp "$from" "$work/$archive"; fi
    (cd "$work" && sha256sum -c --quiet pin) && checked="$work/$archive"
else
    name="${artifact:-school-os-host-$commit}"
    ids="$(artifacts "$name" | cut -d' ' -f1)"
    [ -n "$ids" ] || { echo "No artifact $name in $SCHOOL_OS_HOST_REPOSITORY: it expired (move the pin: bin/fetch-host.sh pin) or was never made." >&2; exit 1; }
    for id in $ids; do
        download "$id" "$work/$id"
        if [ -f "$work/$id/$archive" ] && (cd "$work/$id" && sha256sum -c --quiet "$work/pin"); then
            checked="$work/$id/$archive"
            break
        fi
    done
fi
[ -n "$checked" ] || { echo "$archive: no copy with the pinned sha256." >&2; exit 1; }
tar -xzf "$checked" --no-same-owner -C "$dest"
echo "The School OS host $commit (sha256 ${line%% *}) is in $dest."
