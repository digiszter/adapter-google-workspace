# adapter-google-workspace

Google Workspace adapters for School OS, in one module package (type `school-os-module`, module `google_workspace`):

| Provider | Function | Google API |
|---|---|---|
| `google_workspace.calendar` | `core.calendar` 1.1 | Calendar API |
| `google_workspace.directory` | `core.directory` 1.0 | Admin SDK Directory API, Groups Settings API |

Each provider is bound on its own. The adapters keep no state and no secret: the installation's bindings hold the
service-account keys and the token grant, and the host puts a short-lived access token into each call.

## Install

```sh
composer config repositories.adapter-google-workspace vcs https://github.com/digiszter/adapter-google-workspace
composer require digiszter/adapter-google-workspace:^0.3
php bin/modules.php check
```

Then enable the module and bind the providers (below). Upgrade with `composer update`; nothing is stored outside
Google. Disable a binding (`enabled: false`) to stop the adapter; nothing in Google is changed by that.

## Calendar

Capabilities: `personal`, `attendees`, `notify`, `versions`, `changes`, `series`, `bound`.

- **Ownership.** An event the adapter manages carries the private extended properties `sos_owner`, `sos_key` and
  `sos_p_<name>`. Its id is derived from the owner and the key (`dg` + SHA-1), so a retried create finds the first
  event (409) instead of making a second one. Every other event is foreign: read-only, written only as a bound event.
- **Writes.** Updates and deletes read the event first and write with `If-Match` (the etag is the version; a stale one
  is a conflict). Only calendars listed in `writable` are written; any other write is refused before a request.
- **Faults.** 429, 401 and a rate-limit 403 are transient; a 5xx is transient on a read and uncertain on a write; other
  answers are permanent. The host owns retries.
- **Fields.** title ↔ `summary`, place ↔ `location`, text ↔ `description`, busy ↔ `transparency`, tone ↔ `colorId`;
  timed events as local `dateTime` with `timeZone`, all-day events as `date`.

### Settings (`modules.google_workspace`)

| Key | Meaning |
|---|---|
| `api_url` | Calendar API base address (default `https://www.googleapis.com/calendar/v3/`) |
| `shared_account` | account used for shared calendars; empty: the service account itself |
| `writable` | calendars it may write: a calendar id, a person's address, `@<domain>`, or `*`; empty: read only |
| `zone` | time zone of a timed event that names none (default `UTC`) |
| `id_namespace` | mixed into new event ids, when several installations write one calendar; empty: none |
| `legacy_marker` | private property another writer marks its events with; such an event at its key's id is adopted (until then its other private properties are read as `legacy_<name>`, never written), new events carry the marker too, and ids derive from the key alone; empty: none |
| `muted_color`, `strong_color` | event colours of the two tones (default 8 and 6) |

### Binding

One installed adapter serves every `core.calendar` instance bound to it; each call uses that instance's binding.

```yaml
adapters:
  core:
    calendar:
      main:
        enabled: true
        transport: in_process
        provider: google_workspace.calendar
        credentials:
          - {secret: calendar_service_account}
        endpoints:
          - {url: 'https://www.googleapis.com/calendar/v3/'}
          - {url: 'https://oauth2.googleapis.com/token'}
        auth:
          kind: jwt_bearer
          token_url: 'https://oauth2.googleapis.com/token'
          issuer: calendar-sync@example-project.iam.example.org   # the service account's client_email
          scope: 'https://www.googleapis.com/auth/calendar.events'
          subjects: [calendar-robot@example.org]                  # or '@example.org' for every person of the domain
modules:
  google_workspace:
    enabled: true
    shared_account: calendar-robot@example.org
    writable: ['main@group.calendar.example.org']
    zone: UTC
```

On Google's side: a dedicated service account with domain-wide delegation of `calendar.events` only. Start with
`writable: []` (read only), compare, then list the calendars to write.

## Directory

Capabilities: `search`, `accounts`, `credentials`, `delete`, `groups`, `group_write`.

- **Bindings.** One binding per scope, each with its own service account and key:

  | Binding | Google scopes (`https://www.googleapis.com/auth/…`) |
  |---|---|
  | `read` | `admin.directory.user.readonly`, `admin.directory.group.readonly`, `apps.groups.settings` |
  | `write` | `admin.directory.user`, `admin.directory.group`, `apps.groups.settings` |
  | `credentials` | `admin.directory.user` |

- **Own organisation.** Only addresses in `directory_domains` are read or written; anything else is refused before a
  request.
- **Identity.** Accounts are addressed by their Google id, never by address.
- **Protected.** Super and delegated administrators (`PROTECTED`) and guests (`FORBIDDEN`) are never written.
- **Idempotent.** Repeating a suspend, reactivate, member add or remove, or delete changes nothing.
- **Faults.** As for the calendar; a write whose answer was lost is uncertain. Passwords never appear in messages or logs.
- **Search.** Lists each own domain's accounts and filters locally (at most 20 pages of 500 per domain).

### Settings (`modules.google_workspace`)

| Key | Meaning |
|---|---|
| `directory_api_url` | Directory API base address (default `https://admin.googleapis.com/admin/directory/v1/`) |
| `groups_settings_api_url` | Groups Settings API base address (default `https://www.googleapis.com/groups/v1/groups/`) |
| `directory_admin` | administrator account the calls act as; empty: the service account itself |
| `directory_domains` | the organisation's own domains; empty: none |

### Binding

```yaml
adapters:
  core:
    directory:
      read:
        enabled: true
        transport: in_process
        provider: google_workspace.directory
        credentials:
          - {secret: directory_read}
        endpoints:
          - {url: 'https://admin.googleapis.com/admin/directory/v1/'}
          - {url: 'https://www.googleapis.com/groups/v1/groups/'}
          - {url: 'https://oauth2.googleapis.com/token'}
        auth:
          kind: jwt_bearer
          token_url: 'https://oauth2.googleapis.com/token'
          issuer: directory-read@example-project.iam.example.org
          scope: 'https://www.googleapis.com/auth/admin.directory.user.readonly https://www.googleapis.com/auth/admin.directory.group.readonly https://www.googleapis.com/auth/apps.groups.settings'
          subjects: [directory-admin@example.org]
      write:        # same shape, its own secret, issuer and scopes
      credentials:  # same shape, its own secret, issuer and scope
modules:
  google_workspace:
    enabled: true
    directory_admin: directory-admin@example.org
    directory_domains: [example.org, students.example.org]
```

Bind `read` first, then `write` and `credentials`. To rotate a key: add the new key at Google, replace the secret file,
remove the old key.

## Compatibility

| Package | core.calendar | core.directory | module API |
|---|---|---|---|
| 0.3 | 1.1 | 1.0 | ^2.3 |
| 0.2 | 1.0 | 1.0 | ^2.2 |
| 0.1 | 1.0 | 1.0 | ^2.2 |

## Development

```sh
./ci.sh   # Composer install, PHPUnit, PHPStan (level max), module boundary
```

Tests run against in-memory fakes of the Google APIs (`tests/Support/`); no Google account is needed.
`tests/RepositoryContentTest.php` keeps the repository free of real addresses and domains.

**Developer host.** `bin/dev` starts a local School OS with a synthetic school from the released School OS development
image that `dev/host.lock` pins: one School OS release, by digest (Docker with Compose v2). The image is public: it is
pulled anonymously, without a login, a token or access to School OS's source. The working copy is attached live
(`/workspace` in the host, installed as a path package with a symlink; its version is the `0.0.0` heading of
`CHANGELOG.md`).

```sh
bin/dev up          # prints the addresses (the admin site with its DEV user switcher); bin/dev status, check, shell, down; bin/dev help
```

**Host trial.** `bin/host-integration.sh` (the calendar) and `bin/host-integration-directory.sh` (the directory) run the
attached adapter in the running developer host against TLS fakes of the Google APIs (`host-trial/`), on the host's own
private address; they exit 3 when no host is running. CI runs the same on the same image
(`.github/workflows/host-trial.yml`, not a required check) on a pull request that changes more than the documentation or
another workflow; not again after the merge. Its result is passed, failed, skipped (the same content passed before) or
not available (e.g. no pinned release with the module API `composer.json` requires).

```sh
bin/dev up && bin/host-integration.sh && bin/host-integration-directory.sh
```

**Following School OS.** Every Monday, and by hand, `.github/workflows/school-os.yml` looks for a stable School OS release
(`X.Y.Z`) newer than the pinned one in the image's registry, and moves the pin to it in a pull request of its own. It
starts CI and the host trial on that pull request and merges it when both passed; otherwise the pull request waits for a
person. The pin is a fast release (`X.Y.Z-fast.N`) while School OS has no stable one. By hand, in a pull request:

```sh
bin/host-pins.sh follow                  # the newest release of the pin's channel (stable), when it is newer
bin/host-pins.sh follow --channel fast   # the fast releases too; dev/host.lock keeps the channel
bin/host-pins.sh pin <version>           # a given release
SCHOOL_OS_DEV_IMAGE=<registry>/<owner>/school-os-dev bin/host-pins.sh follow   # another namespace of the image
```

**Releases.** `.github/workflows/release.yml` releases every change of the package content merged to `main`; the
version follows the Conventional Commits since the last release (`type!:` breaks, `feat:` adds, anything else
fixes). A release's tag and name are `X.Y.Z`, without a `v`; the earlier releases' `vX.Y.Z` tags stay and count as
releases. Every run, also one with nothing to release and the weekly one, verifies the last published release. Preview:

```sh
php bin/release.php plan --releases <(gh release list --json tagName,isDraft,isPrerelease)
```

Repository settings the workflows expect: immutable releases, a tag ruleset for `refs/tags/*`, a `main` ruleset requiring
the `check` job (source: GitHub Actions), and "Allow GitHub Actions to create and approve pull requests".

**The module template.** `renovate.json`, `bin/release.php`, `bin/host-pins.sh` and the workflows `ci.yml` and
`school-os.yml` are those of [module-template](https://github.com/digiszter/module-template), unchanged: fix them there
first. This repository's own differences:

- `host-trial.yml` runs the two host trials above instead of the template's `bin/dev check` and `bin/dev test-host`,
  without the host's own scheduled jobs, and prints the host's logs when a trial fails.
- `release-tool.yml` takes the place of the template's `template.yml`: on a pull request that changes how a release is
  made, the tests and the analysis of `bin/release.php`, and a rehearsal of the release on this repository's history.
  `host-trial.yml` and `bin/host-trial-plan.sh` name it in their lists of what the host trial does not check.
- `release.yml` points to this README instead of the template's guide.

## License

Apache-2.0, see `LICENSE`.
