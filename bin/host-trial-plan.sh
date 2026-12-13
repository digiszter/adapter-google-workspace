#!/usr/bin/env bash
# The plan of the host trial (.github/workflows/host-trial.yml): whether it runs, on which host, or why not. Its result
# is one of four, never mixed up: passed and failed (the trial ran), skipped (nothing the trial checks changed since a
# passed trial: that run is named; a skip is no pass) and not available (no host to run on: the reason and the fix are
# named).
#
#   bin/host-trial-plan.sh plan      writes state, reason, host to $GITHUB_OUTPUT (and says them)
#   bin/host-trial-plan.sh result STATE TRIAL_RESULT REASON HOST
#                                    the final result: a check run "Host trial: <result>" on the commit (conclusion
#                                    success, failure, skipped or neutral, also as conclusion= in $GITHUB_OUTPUT) and the
#                                    job summary; exit 1 when it failed
#
# What the trial checks: every file of the repository but the documentation and the other workflows (IGNORE below). A
# pull request runs it when such a file changed (host-trial.yml's paths-ignore is the same list), and not when a passed
# trial of this workflow already ran on the same content of these files (its commit's tree, through the API: the same
# component on the same pinned School OS).
# The host: the School OS release of dev/host.lock, its public development image (pulled anonymously). Not available
# when nothing is pinned, the image cannot be pulled, or the image's module API is not the one composer.json requires
# (no compatible School OS release yet: the image's own check names both versions). The pin moves with School OS's
# releases (bin/host-pins.sh follow, .github/workflows/school-os.yml).
#
# Environment: GITHUB_* of the run, GH_TOKEN (the run's token: actions: read and checks: read for `plan`, checks: write
# for `result`), BASE (the pull request's base, if any), HEAD_SHA (the commit the result belongs to).
# Needs git (a full clone), jq, curl, docker, sha256sum. Exit code: 0 done, 1 a failed trial or a failure, 2 usage.
set -euo pipefail

IGNORE='^(README\.md|CHANGELOG\.md|LICENSE|NOTICE|LICENSE-APACHE|AGENTS\.md|CONTRIBUTING\.md|\.gitignore|renovate\.json|docs/.*|\.github/workflows/(ci|release|release-tool|school-os)\.yml)$'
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

    local image version check rc=0
    image="$(grep -svE '^\s*(#|$)' dev/host.lock | head -1 || :)"
    version="$(sed -nE 's/^# School OS ([^:]+): .*/\1/p' dev/host.lock 2> /dev/null | head -1 || :)"
    if [ -z "$image" ]; then
        out state unavailable
        out reason "no School OS release is pinned (dev/host.lock: bin/host-pins.sh follow writes it)"
        return
    fi
    if ! docker pull -q "$image" > /dev/null; then
        out state unavailable
        out reason "the development image of dev/host.lock cannot be pulled anonymously ($image): bin/host-pins.sh follow pins a released one"
        return
    fi
    # the module API: an image without the one composer.json requires is no compatible host (yet), not a failed trial
    check="$(mktemp)"
    docker run --rm -v "$PWD:/workspace:ro" --entrypoint php "$image" /usr/share/dev-host/check.php > "$check" || rc=$?
    cat "$check"
    if [ "$rc" = 1 ]; then
        out state unavailable
        out reason "no compatible School OS release is pinned: $(grep -F 'NOT compatible' "$check" | head -1). The trial runs again with a School OS release that has it (bin/host-pins.sh follow, or the module's requirement)"
        return
    fi
    [ "$rc" = 0 ] || { echo "the image's compatibility check did not run (exit $rc)" >&2; exit 1; }
    out state run
    out host "School OS ${version:-(no version named)}, its development image $image (dev/host.lock)"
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
    out conclusion "$conclusion"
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
    *) sed -n '7,11p' "$0" | sed 's/^# \{0,1\}//' >&2; exit 2 ;;
esac
