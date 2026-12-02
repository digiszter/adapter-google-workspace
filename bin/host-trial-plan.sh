#!/usr/bin/env bash
# The plan of the host trial (.github/workflows/host-trial.yml): whether it runs, on which host, or why not. Its result
# is one of four, never mixed up: passed and failed (the trial ran), skipped (nothing the trial checks changed since a
# passed trial: that run is named; a skip is no pass) and not available (no host to run on: the reason and the fix are
# named).
#
#   bin/host-trial-plan.sh plan      writes state, source, reason, host to $GITHUB_OUTPUT (and says them)
#   bin/host-trial-plan.sh result STATE TRIAL_RESULT REASON HOST
#                                    the final result: a check run "Host trial: <result>" on the commit (conclusion
#                                    success, failure, skipped or neutral) and the job summary; exit 1 when it failed
#
# What the trial checks: every file of the repository but the documentation and the other workflows (IGNORE below). A
# pull request or push runs it when such a file changed, and not when a passed trial of this workflow already ran on the
# same content of these files (its commit's tree, through the API: the same component on the same pinned host).
# The host, in this order: the dev host image of dev/host.lock (the released, digest-pinned dev host: it does not
# expire), when the repository has an image trial (IMAGE_TRIAL=1) and the run's token may pull it; else the host
# artifact of .github/host-artifact, read with the read-only GitHub App (HAVE_APP=1) and found by the step before
# (ARTIFACT_FOUND=yes; no: it expired or was never made); else not available.
#
# Environment: GITHUB_* of the run, GH_TOKEN (the run's token: actions: read and checks: read for `plan`, checks: write
# for `result`), BASE (the pull request's base or the push's previous commit), HEAD_SHA (the commit the result belongs
# to), IMAGE_TRIAL, HAVE_APP, ARTIFACT_FOUND.
# Needs git (a full clone), jq, curl, docker, sha256sum. Exit code: 0 done, 1 a failed trial or a failure, 2 usage.
set -euo pipefail

IGNORE='^(README\.md|CHANGELOG\.md|LICENSE|NOTICE|AGENTS\.md|CONTRIBUTING\.md|\.gitignore|renovate\.json|docs/.*|\.github/workflows/(ci|release|template)\.yml)$'
api="${GITHUB_API_URL:-https://api.github.com}"
gh_api() { curl -fsS -H 'Accept: application/vnd.github+json' -H "Authorization: Bearer $GH_TOKEN" "$@"; }
out() { printf '%s=%s\n' "$1" "$2" >> "${GITHUB_OUTPUT:-/dev/stdout}"; }

# the fingerprint of what the trial checks in a commit: its files' blob ids, the ignored ones left out
fingerprint_local() { git ls-tree -r "$1" | awk '$2 == "blob" {print $3 "\t" $4}' | grep -vP "\t(${IGNORE:1:-1})$" | sha256sum | cut -c1-64; }
fingerprint_remote() {
    gh_api "$api/repos/$GITHUB_REPOSITORY/git/trees/$1?recursive=1" \
        | jq -r 'if .truncated then error("truncated") else .tree[] | select(.type == "blob") | "\(.sha)\t\(.path)" end' \
        | grep -vP "\t(${IGNORE:1:-1})$" | sha256sum | cut -c1-64
}

plan() {
    local changed='' mine runs id sha passed
    if [ -n "${BASE:-}" ] && git cat-file -e "$BASE^{commit}" 2> /dev/null; then
        changed="$(git diff --name-only "$BASE" HEAD | grep -vE "$IGNORE" || :)"
        if [ -z "$changed" ]; then
            out state skipped
            out reason "only documentation or other workflows changed since ${BASE:0:12}: nothing the host trial checks"
            return
        fi
    fi
    # a passed trial on the same content (the pull request's run before its merge, or a rerun)
    mine="$(fingerprint_local HEAD)"
    # (a failed lookup only means that no such run is found: the trial runs)
    runs="$(gh_api "$api/repos/$GITHUB_REPOSITORY/actions/workflows/host-trial.yml/runs?status=success&per_page=20" \
        | jq -r --arg me "$GITHUB_RUN_ID" '.workflow_runs[] | select((.id | tostring) != $me) | "\(.id) \(.head_sha)"' || :)"
    while read -r id sha; do
        [ -n "$id" ] || continue
        # passed: its result check run says so (a skipped or unavailable trial is no pass)
        passed="$(gh_api "$api/repos/$GITHUB_REPOSITORY/commits/$sha/check-runs?check_name=Host%20trial%20result&per_page=100" \
            | jq '[.check_runs[] | select(.conclusion == "success")] | length' || echo 0)"
        [ "$passed" != 0 ] || continue
        if [ "$(fingerprint_remote "$sha" 2> /dev/null || :)" = "$mine" ]; then
            out state skipped
            out reason "the same component on the same pinned host passed in $GITHUB_SERVER_URL/$GITHUB_REPOSITORY/actions/runs/$id (commit ${sha:0:12})"
            return
        fi
    done <<< "$runs"

    local lock='' ref='' pin=''
    lock="$(grep -svE '^\s*(#|$)' dev/host.lock || :)"
    pin="$(grep -svE '^\s*(#|$)' .github/host-artifact || :)"
    if [ "${IMAGE_TRIAL:-0}" = 1 ] && [ -n "$lock" ]; then
        ref="$lock"
        echo "$GH_TOKEN" | docker login ghcr.io -u "${GITHUB_ACTOR:-x}" --password-stdin > /dev/null 2>&1 || :
        if docker manifest inspect "$ref" > /dev/null 2>&1; then
            out state run
            out source image
            out host "the dev host image $ref (dev/host.lock)"
            return
        fi
        echo "::warning::The dev host image of dev/host.lock cannot be pulled with this run's token: grant this repository read access on the dev-host package (Package settings, Manage Actions access)."
    fi
    if [ -n "$pin" ] && [ "${HAVE_APP:-0}" = 1 ] && [ "${ARTIFACT_FOUND:-}" = yes ]; then
        [[ "$pin" =~ ^[0-9a-f]{64}\ \ school-os-host-([0-9a-f]{40})\.tar\.gz$ ]] \
            || { echo '.github/host-artifact: one line "<sha256>  school-os-host-<commit>.tar.gz"' >&2; exit 1; }
        out state run
        out source artifact
        out host "the host artifact school-os-host-${BASH_REMATCH[1]} ($(sed -nE 's/^# host: (.*)/\1/p' .github/host-artifact | head -1 || :))"
        return
    fi
    out state unavailable
    if [ "${IMAGE_TRIAL:-0}" = 1 ] && [ -n "$lock" ]; then
        out reason "the dev host image of dev/host.lock cannot be pulled with this run's token (grant this repository read access on the dev-host package)"
    elif [ -z "$pin" ]; then
        out reason "no host is pinned (.github/host-artifact)"
    elif [ "${HAVE_APP:-0}" = 1 ]; then
        out reason "the pinned host artifact is not there (a host artifact is kept for 90 days, or it was never made): move the pin (bin/fetch-host.sh pin), or use the dev host image (dev/host.lock)"
    else
        out reason "no credentials of the read-only GitHub App (variable SOS_READ_APP_ID, secret SOS_READ_APP_PRIVATE_KEY) to read the pinned host artifact"
    fi
}

result() {
    local state="${1:-}" trial="${2:-}" reason="${3:-}" host="${4:-}" conclusion title
    case "$state:$trial" in
        run:success) conclusion=success title='passed' ;;
        run:failure) conclusion=failure title='failed' ;;
        run:unavailable) conclusion=neutral title='not available' ;;
        run:*) conclusion=failure title="failed ($trial)" ;;
        skipped:*) conclusion=skipped title='skipped' ;;
        unavailable:*) conclusion=neutral title='not available' ;;
        *) echo "the plan gave no state ($state)" >&2; conclusion=failure title='failed (no plan)' ;;
    esac
    local text="**Host trial: $title**"
    [ -z "$host" ] || text+=$'\n\n'"Host: $host"
    [ -z "$reason" ] || text+=$'\n\n'"$reason"
    [ "$conclusion" != skipped ] || text+=$'\n\n''A skipped trial is no pass: it names the run that passed on the same content.'
    printf '%s\n' "$text" >> "${GITHUB_STEP_SUMMARY:-/dev/stdout}"
    jq -n --arg sha "$HEAD_SHA" --arg c "$conclusion" --arg t "Host trial: $title" --arg s "$text" \
        '{name: "Host trial result", head_sha: $sha, status: "completed", conclusion: $c, output: {title: $t, summary: $s}}' \
        | gh_api -X POST "$api/repos/$GITHUB_REPOSITORY/check-runs" --data-binary @- > /dev/null \
        || echo "::warning::The check run could not be written (checks: write): the result is in this summary."
    case "$conclusion" in
        failure) echo "::error::Host trial: $title"; return 1 ;;
        neutral) echo "::warning::Host trial: not available. $reason" ;;
        *) echo "Host trial: $title. $reason" ;;
    esac
}

case "${1:-}" in
    plan) plan ;;
    result) shift; result "$@" ;;
    *) sed -n '7,10p' "$0" | sed 's/^# \{0,1\}//' >&2; exit 2 ;;
esac
