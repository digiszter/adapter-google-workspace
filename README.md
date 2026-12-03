# adapter-google-workspace

The Google Workspace adapters of School OS, in one module package (`school-os-module`, module `google_workspace`):

- `google_workspace.calendar` of the `core.calendar` function: Google Calendar behind the host's calendar sync;
- `google_workspace.directory` of the `core.directory` function: the Admin SDK Directory API (accounts, groups,
  members) and the Groups Settings API behind the host's directory gate (see „Directory”).

Each is bound on its own; an installation may bind either, both or none. They hold no secret and no state: the
installation's bindings hold the service accounts' keys, and the host trades them for short access tokens (the
binding's token grant); the adapter only names the account a call acts as.

## What it does: calendar

| Capability | How |
|---|---|
| (base) | the events School OS manages in a calendar, foreign events read-only, create, update and delete with read-back |
| `personal` | a person's own calendar (`CalendarRef::personal`): its id is the address, the token acts as that person |
| `attendees` | guests with their answer (`accepted`, `declined`, `tentative`, `needsAction`) |
| `notify` | Google sends the invitations (`sendUpdates=all`) only when School OS asks and the event has guests |
| `versions` | an event's version is its etag: a write against an older one is a conflict, never an overwrite |
| `changes` | the first call lists the live events from a day on, its cursor is Google's sync token; a later call lists what changed since (a deleted event cancelled); an expired token (410) is `cursor_expired`, and the host lists again |
| `series` | a recurring series as one event: its `RRULE` and its removed occurrences (`EXDATE`); every listing gives the occurrences, each naming its series and original start. A series with an `RDATE` or an `EXRULE` cannot be carried by the port and is a permanent failure. School OS writes single events only |
| `bound` | (`core.calendar` 1.1) an event School OS bound to one of its records, by its id, its own or not: read as stored (a deleted occurrence too, naming its series and original start, from its id when Google keeps no more of it), written in the named fields and School OS's `sos_p_*` properties only (`PATCH`, `If-Match`; the rest of the event stays, a cancelled one is confirmed again; `sendUpdates=all` only with guests written and asked for), deleted without a notice (an event already gone is no fault), and a series' `instances` with the deleted ones |

**Ownership.** An event School OS manages carries private extended properties: `sos_owner` (its owner), `sos_key` (its
key), and `sos_p_<name>` for the owner's own properties. Its id is derived from the owner and the key
(`dg` + SHA-1, a valid Google event id; with `legacy_marker`, from the key alone, as the former writer did), so a lost
answer never creates a second event: the retried insert finds the first one (409). Every other event is foreign: it is listed for the host to read (with School OS's `sos_p_*` properties, if it has any), and written or deleted only as a bound event, by its id.
`id_namespace` mixes the installation into the new ids where two installations write one calendar.

**Writes.** An update or a delete reads the event first, checks that it is the owner's (and the version the host
read), and writes with `If-Match`; a stale version is a conflict. A delete keeps Google's cancelled copy, so a later
create of the same key revives it (without invitations). An event moved to another calendar by hand is `MOVED` when
found and `GONE` when written. Only the calendars `writable` names are written; any other write is refused before a
request (`FORBIDDEN`).

**Faults.** 429, 401 and a rate-limit 403 are transient (with `Retry-After` when Google sends one); a 5xx is transient
on a read and *uncertain* on a write, so the host reads back before retrying; 400 and other answers are permanent. The
host bounds the retries; the adapter never loops by itself (except over pages, at most 40 × 250 events).

**Fields.** title ↔ `summary`, place ↔ `location`, text ↔ `description`, busy ↔ `transparency`, tone ↔ `colorId`
(`muted_color`, `strong_color`), timed events as local `dateTime` with `timeZone`, all-day events as `date` (end
exclusive). A foreign event's texts are cut to the port's limits; an event without a time is skipped. No Google field
reaches the host: it gets the port's own value objects.

## Calendar settings

The module's settings (`modules.google_workspace` in the installation's `config.yaml`, next to its `enabled` switch):

| Key | Meaning |
|---|---|
| `api_url` | the Calendar API's base address (default `https://www.googleapis.com/calendar/v3/`) |
| `shared_account` | the account it acts as on shared calendars (the token grant must allow it); empty: the service account itself |
| `writable` | the calendars it may write: a shared calendar's id, a person's address, `@<domain>` for every person of a domain, or `*` for every calendar the token grant's accounts may write; empty: it only reads |
| `zone` | the time zone of a read timed event that names none (default `UTC`) |
| `id_namespace` | mixed into the ids of new events; empty: the former writer's ids |
| `legacy_marker` | the private property a former writer marked its events with (see „Taking over”) |
| `muted_color`, `strong_color` | the event colours of the two tones (default 8 and 6) |

One installed adapter serves every `core.calendar` instance the installation binds to it
(`adapters.core.calendar.<instance>`, e.g. a porter's, a teacher's and a booking label's calendar): School OS builds it
for the instance it is called for, and its calls go out under that instance's binding (its key, endpoints and token
grant). No setting names the instance.

The binding holds what the adapter never sees: the service account's JSON key (a secret file), the allowed addresses
and the token grant. The adapter sends `Authorization: Bearer {token}` (or `{token:<account>}` for a person's calendar
and a `shared_account`); School OS signs the grant, fetches the token, keeps it until shortly before it expires and puts
it in. An account the grant's `subjects` do not allow is refused by the host before any request.

```yaml
adapters:
  core:
    calendar:
      porter:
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
    writable: ['porter@group.calendar.example.org']
    zone: Europe/Budapest
```

**Google's side, least privilege.** A service account of its own for the calendar sync, with domain-wide delegation of
the one scope `https://www.googleapis.com/auth/calendar.events` (events only: no calendar list, no settings, no ACL). The
grant's `subjects` list only the accounts the installation writes as (the shared calendars' robot account; `@<domain>`
only when personal calendars are written), and `writable` only the calendars. Rotating the key: add the new key to
Google, replace the secret file, remove the old key.

## Calendar: install, upgrade, roll back

**Install.** Add the package to the installation's Composer files (its releases are tags of this repository) and run
`php bin/modules.php check`:

```sh
composer config repositories.adapter-google-workspace vcs https://github.com/digiszter/adapter-google-workspace
composer require digiszter/adapter-google-workspace:^0.2
```

Set the module
and the binding above with `writable: []` first: the sync only reads, and every write is refused before a request.
Compare what School OS would manage with the calendar, then name the calendar in `writable`.

**Taking over from a former writer.** Where the institution's former built-in writer kept the calendar, set
`legacy_marker` to its marker and leave `id_namespace` empty. An event at a key's id that carries the marker with the
owner's name, and no `sos_owner`, is the same event: the first round takes it over in one write (no second event, no
invitation; the guests added in the calendar stay, with their answers). With the marker set, every id is the former writer's, derived from the key alone, whatever the key begins
with (a key need not name its owner). New events carry the marker too, at the ids the former writer derives. Let the former writer run its last
round right before the binding is switched on: an event of a booking it already gave up stays foreign, and is left
alone.

**Upgrade.** A new version of the package; nothing is stored outside the calendar. A version that changes the id
scheme or the properties is a breaking one (its commit's `!`): its release notes name it, and its pull request says
its way back.

**Roll back.** Switch the binding off (`enabled: false`). The host's former writer is the calendar's writer again, finds
the events by the marker and their ids, and rewrites them in its own form; the adapter's properties stay on the events
and are harmless. Nothing is deleted and nothing is renamed by the switch.

## Directory

`google_workspace.directory` offers every capability of `core.directory` 1.0: `search`, `accounts` (create, suspend,
reactivate), `credentials` (a password), `delete`, `groups` (a group and its direct members read) and `group_write` (a
group's create and change, a member's add and remove). The host's gate keeps the institution's policy (its write lock,
its protected accounts, the account binding); the adapter keeps Google's side of the same rules on its own, fail closed.

**Three bindings, three credentials.** The host binds `core.directory` per scope: `read`, `write` and `credentials`.
The adapter sends each call in the binding instance of its scope: a read (`account`, `accountById`, `search`, `group`,
`members`) in `read`, an account's or a group's write in `write`, a password in `credentials`. A write first reads the
account by its id in its own instance, so neither `write` nor `credentials` needs the `read` binding's token. Give each
binding a service account (and key) of its own, with only its scopes:

| Binding | Google scopes (domain-wide delegation) |
|---|---|
| `read` | `admin.directory.user.readonly`, `admin.directory.group.readonly`, `apps.groups.settings` |
| `write` | `admin.directory.user`, `admin.directory.group`, `apps.groups.settings` |
| `credentials` | `admin.directory.user` |

(each `https://www.googleapis.com/auth/…`). The Groups Settings API has no read-only scope: the `read` binding needs
`apps.groups.settings` to read whether a group allows outside members. A key of the calendar's service account is never
a directory binding's credential. The calls act as one administrator account (`directory_admin`, in every binding's
`subjects`), with an administrator role that allows only what the installation does: Google applies the role as well as
the scope, so a role without the right to reset passwords stops a misbound `write` key too.

**Own organisation.** Only the domains of `directory_domains` are the organisation's; name the same domains as the
host's own (its staff and student domains), or the host and the adapter disagree on what is own. An address elsewhere
is never read (null) or written (`FORBIDDEN`), both before a request. Read by its id, an account is given as Google
gives it (a guest, an account of another domain of the same Google organisation), so the host can tell it from a
deleted one and refuse it itself. Nothing is own until `directory_domains` names a domain.

**Identity.** An account is its Google id: stable, never given to another account. Every write is sent to
`users/<id>`, never to an address, so an address given to someone else is never written through an old id (`GONE`). No
account is ever created, granted or bound from an address alone: that is the host's decision. A group's write (its
change, a member's add or remove) first reads the group by its id in the write's instance and writes only when the
address Google gives is own: another domain's group id next to an own address is refused (`FORBIDDEN`), not written.

**Protected.** A super administrator and a delegated administrator (`isAdmin`, `isDelegatedAdmin`) are read with
`admin` and never written (`PROTECTED`); a guest (`isGuestUser`) is read with `guest` and never written (`FORBIDDEN`).
The host's own protected accounts come on top.

**Idempotent.** A suspend of a suspended account and a reactivate of an active one send nothing; an add of a member
already there (409) and a remove of a member not there (404) are `false`; a delete of an account gone is done. A create
of a taken address (409) is `EXISTS`, the account unchanged.

**Faults.** 429, 401 and a rate-limit 403 are transient, with `Retry-After` when Google sends one; a 5xx is transient on
a read and *uncertain* on a write, and a write whose answer was lost is uncertain: the host reads back and never sends
a create, a password or a delete again. A read whose answer was lost is transient. A 401 usually means a scope or the
delegation is missing, not a glitch (the host keeps a token for its process): look at the binding before retrying by
hand. A password goes only into the request's body, never into a message, a log or an exception. A group made whose
outside-members setting could not be written (Google's settings may lag a new group for a few seconds) is uncertain:
the host reads it back; set the setting again with a change of the group.

**Search.** Google matches a query at the beginning of a word only; the port finds the text anywhere. The adapter lists
the accounts of each own domain (500 per page, at most 20 pages per domain) and filters them itself, so a search costs
a listing: fine for a person's search on a screen, not for a loop.

**Fields.** id ↔ `id`, address ↔ `primaryEmail`, names ↔ `name.givenName`, `name.familyName`, `name.fullName`,
aliases ↔ `aliases` and `nonEditableAliases`, `suspended`, `admin` ↔ `isAdmin` or `isDelegatedAdmin`, `guest` ↔
`isGuestUser`, created ↔ `creationTime`; a group's `email`, `name`, `description`, `aliases`, `id`, and outside members
↔ the settings' `allowExternalMembers`; a member's kind ↔ `type` (`GROUP`; `USER` of an own domain is an account,
anything else outside; a member without an address, such as the whole organisation, is left out). A new account must
change its password at the next login; a reset asks that unless the host says otherwise.

### Directory settings and bindings

| Key | Meaning |
|---|---|
| `directory_api_url` | the Directory API's base address (default `https://admin.googleapis.com/admin/directory/v1/`) |
| `groups_settings_api_url` | the Groups Settings API's base address (default `https://www.googleapis.com/groups/v1/groups/`) |
| `directory_admin` | the administrator account the calls act as (`{token:<account>}`); empty: the service account itself, with an administrator role of its own (`{token}`) |
| `directory_domains` | the organisation's own domains; empty: none |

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
      write:        # the same, with its own secret, issuer and the write scopes; enabled: false until writes are wanted
      credentials:  # the same, with its own secret, issuer and admin.directory.user only
modules:
  google_workspace:
    enabled: true
    directory_admin: directory-admin@example.org
    directory_domains: [example.org, students.example.org]
```

**Rotating a key.** Add the new key to the binding's service account at Google, replace the binding's secret file,
then remove the old key at Google. The host signs each new token with the file it reads, and keeps a token only until
shortly before it expires (an hour at most), so a running process picks the new key up by itself; nothing restarts.

### Directory: install, upgrade, roll back

**Install.** Add the package (or upgrade it) and run `php bin/modules.php check`. Bind `read` first, with `write` and
`credentials` switched off: the host's read-only uses (its status, its read-only diff after a restore, its lookups) go
through the adapter, and nothing can be written. Compare the host's read-only diff with the directory. Then switch on
`write` and `credentials`, with the host's write lock naming only a test account; open the lock when that works.

**Upgrade.** A new version of the package; nothing is stored. A version that changes what a call sends is a breaking one
(its commit's `!`): its release notes name it, and its pull request says its way back.

**Roll back.** Switch the bindings off (`enabled: false`): the host's uses fall back to what the host used before the
binding (or are off, fail closed). Nothing in the directory is changed, renamed or deleted by the switch, and after a
restore the host only reads and compares; it never suspends, deletes or grants anything from the directory on its own.

## Compatibility

| adapter-google-workspace | core.calendar | core.directory | module API | School OS host |
|---|---|---|---|---|
| 0.3 | 1.1 (`bound`) | 1.0 | ^2.3 | with the bound events of `core.calendar` 1.1 (module API 2.3) |
| 0.2 | 1.0 | 1.0 | ^2.2 | with the token grant, the bound instance and the directory gate: the host of `.github/host-artifact` or later |
| 0.1 | 1.0 | 1.0 | ^2.2 | the same |

The module API (`school-os/module-api`) and its test kit (`school-os/module-testkit`, a development dependency only) are
their released versions, from their own repositories; `composer.lock` names the ones the CI tests. A new release of
them changes nothing here: they are raised by hand, when the package needs a newer contract. A host whose module API is
older than 2.2 has no `core.directory`: `composer require` refuses the package there.

## Development

`./ci.sh` runs the whole check, without a School OS host: the Composer install from the lock, PHPUnit, PHPStan at its
strictest and the module boundary. The tests run against a sample Google Calendar API in memory
(`tests/Support/FakeGoogleCalendarApi.php`: etags, 409 on a taken id, cancelled copies, pages, `If-Match`, moved events)
and a sample Directory API (`tests/Support/FakeGoogleDirectoryApi.php`: users by id, address or alias, groups, members,
settings, pages, 409 and 404 as Google answers, planted faults and lost answers; a password is never kept, only that it
was set), with the module API's shared conformance checks of both ports; no Google account is needed.
`tests/RepositoryContentTest.php` keeps the repository generic.

The host trial checks what the unit tests cannot: the package installed by Composer into a real School OS host, the
host's calendar sync (its porter calendar, the `naptarszinkron` job) through the binding, with the host's outbound
port, its endpoint allowlist, the certificate pin, the token grant and a fresh sample key. The host is a host artifact,
the tree of one School OS commit, pinned by its archive's sha256 (`.github/host-artifact`, one line
`<sha256>  school-os-host-<commit>.tar.gz`): `bin/fetch-host.sh get` downloads it from the host repository's Actions
artifacts and checks it against the pin before anything in it is unpacked or run, so a change of the host never turns
this repository red unnoticed. Move the pin on purpose (`bin/fetch-host.sh pin` prints the newest one's line; read its
`host.json`), together with the compatibility table, before the artifact expires (90 days). The sample API (`host-trial/mock-server.php`, the same fake over TLS
with a self-signed certificate, and a token endpoint that verifies the signed grant) listens on a private address, as
School OS never calls a loopback one. The steps: install and `bin/modules.php check`; the first round (a former
writer's event taken over in one write, a new one created at the former writer's id with its marker, a person's event
and a former orphan left alone, one token for the run); a quiet second round; a change by hand restored in the host's
fields only; a booking leaving the desk deleted; the calendar's changes after a cursor and a series, read through the
host's adapters (`host-trial/changes.php`: no host job reads them yet); the teacher's and a booking label's calendar
through the same installed adapter under their own binding instances (`host-trial/instances.php`: the former writer's
events taken over at their ids, also for keys that do not begin with the owner, a guest invited once, a person's event
left alone, a quiet second round; then a booking bound to an event made in the calendar by hand: its fields and guest
written in place, what was added there kept, a quiet round, and the event deleted when the booking is cancelled); read only (`writable: []`: refused, nothing
written); an account the grant does not allow (no request at all); the binding switched off (the calendar back to the
former writer).

CI runs it in its own workflow, `.github/workflows/host-trial.yml`, apart from the check and not a required one. It
reads the host's artifacts with a short-lived token of a read-only GitHub App (variable `SOS_READ_APP_ID`, secret
`SOS_READ_APP_PRIVATE_KEY`; `Actions: Read-only` on the host repository); without them the job is skipped, and so is
the trial while the pinned artifact is not there (expired or never made). It gates neither a merge nor a release. By hand, with
a token that may read those artifacts, a database for the host and its dependencies installed:

```sh
SCHOOL_OS_HOST_REPOSITORY=<owner/name> GH_TOKEN=<token> bin/fetch-host.sh get .github/host-artifact <empty directory>
php host-trial/mock-server.php . <host directory> /tmp/mock <private address> 8443 &   # not a loopback address
MOCK_ADDRESS=<private address>:8443 MOCK_SHARED=/tmp/mock bin/host-integration.sh <host directory>
```

The directory host trial (`bin/host-integration-directory.sh`, the host trial workflow's second trial) does the same for the
directory: three bindings, each with its own sample key and Google scopes, against the sample Directory API over TLS
(`host-trial/directory-mock-server.php`, whose token endpoint gives each token its assertion's scopes, and answers a
call its token's scopes do not allow with Google's 403). The steps: install, the three bindings available; the host's
read-only status and diff (reads only, with the read token); its teacher group lookup; every write through the host's
gate, each with its own binding (the password only with `credentials`); refused before any write (a host-protected
account, a directory administrator, another domain's account by its id, an outside address); the write lock; a `write`
binding holding only read-only scopes (Google refuses, nothing changes); a rate limit waited out, and a password whose
answer was lost set once and never sent again; the `read` key rotated (the new key added, the secret replaced, the old
key revoked); the `read` binding switched off (the host's own reader again).

```sh
php host-trial/directory-mock-server.php . <host directory> /tmp/mock-directory <private address> 8444 &
MOCK_DIRECTORY_ADDRESS=<private address>:8444 MOCK_DIRECTORY_SHARED=/tmp/mock-directory bin/host-integration-directory.sh <host directory>
```

## Releases

A release is made by `.github/workflows/release.yml` from what is merged, with the workflow's own token: nobody writes
a version, a changelog entry, a tag or a hash. What a person decides is in the commits: the change itself, and its
Conventional Commits type, which the review checks like the rest of the change. `bin/release.php` is the module
template's (`digiszter/module-template`), unchanged.

**What needs a release.** The package is what `git archive` puts in by `.gitattributes`: what an installation runs. The
workflow compares the package's content at main's newest commit whose CI passed with the last published release's
(every file's content; `composer.json` without what Composer ignores in an installed package; the build's own inputs,
`.gitattributes` and `bin/release.php`), not file names, versions or changelog lines:

| Released | Not released |
|---|---|
| the code (`src/`), `LICENSE` | the tests, the host trial (`host-trial/`, `bin/host-*`), `README.md`, `CHANGELOG.md` |
| `composer.json`: the name, the type, `require` (the module API's range, PHP), `autoload`, `extra` (the module), the description | `composer.lock` (Renovate's updates too), `require-dev`, `autoload-dev`, `config`, `repositories` |
| how it is built: `.gitattributes` (what goes in, and how), `bin/release.php` | CI (`.github/`), `ci.sh`, the rest of `bin/`, the PHPStan and PHPUnit configuration, `renovate.json` |

The lock is CI's: it says which module API the tests ran on, an installation resolves its own. A new module API or test
kit release is a CI run here, never a release: the package asks for the API by range (`^2.3`), and only a change of
that range is a release.

**The version.** Semantic Versioning on what an installation sees. Each commit since the last release that changes the
package counts by its subject; a merge by its own subject when it has a type, or by the pull request's title under
GitHub's "Merge pull request #N from …". `type!:` (any type) or a `BREAKING CHANGE:` footer breaks (a removed or
renamed setting, a changed id scheme or event property, a raised module API major or PHP floor), `feat:` adds (a new
setting with a default, a capability, a provider), anything else fixes; a subject without a type counts as a fix, with
a warning in the run. A changed `require` is at least a feature by itself. On 0.x only a breaking change moves the
minor (`0.Y.Z` → `0.(Y+1).0`), everything else is the next patch, as Composer's `^0.Y` stops at the next minor; from
1.0.0 on a break is the next major, a feature the next minor, a fix the next patch. 1.0.0 is a decision: run the
workflow by hand (Actions → release → Run workflow) with `raise: major`; `raise: minor` makes the next 0.Y on purpose.

What the merge will release, before it (`gh` reads the releases):

```sh
php bin/release.php plan --releases <(gh release list --json tagName,isDraft,isPrerelease)
```

**Releasing.** When CI passes on a merge to `main`, the workflow takes main's newest commit whose CI passed (whatever
order the runs end in) and that commit's own `bin/release.php`: the plan (nothing to release, a green run that says so;
or the version and the notes, the subjects of the commits that changed the package); the zip
(`adapter-google-workspace-X.Y.Z.zip`, its `composer.json` carrying the version) and `SHA256SUMS`, the same bytes for
the same commit; the zip and the tag installed into an empty Composer project, as an installation takes them; a draft
release with both, read back; only then published, which makes the tag `vX.Y.Z`; and the published release verified
(its tag on the commit, its files against `SHA256SUMS` and GitHub's digests). The host trial is no gate of it. The
version is only the tag's: `composer.json` carries none (the run fails if it does: Composer skips a tag whose
`composer.json` names another version), and the host trial installs the working copy as `0.0.0`. The releases' notes
are the changelog. A joint release of several changes is one pull request with them, or their merges in a row: each
run releases what has gathered on main since the last release, so nothing waits unseen.

**When a run fails or stops.** A red release run is a change that is not released: it says why. Every stop is
completed by running it again, by the next merge's run, or by the daily run (04:23 UTC), which also covers a merge whose
CI never started (it runs `./ci.sh` itself then): a draft left behind is made again, a published release is verified
again, a commit already released releases nothing. One run releases at a time. A published version is never made again
or replaced; a tag `vX.Y.Z` on another commit without a release (made by hand) is passed, with a warning, for the next
patch.

**Protection**, once, by an owner (Settings): immutable releases (a published release's tag and files can no longer be
changed or deleted; the workflow warns while it is off), a tag ruleset for `refs/tags/v*` (no updates, no deletions,
no bypass) and the `main` ruleset (pull requests only, the `check` job required).

**The release tool's check.** A pull request that changes how a release is made (`bin/release.php`, its tests,
`.gitattributes`, the release workflows) runs `.github/workflows/release-tool.yml` beside CI: `bin/release.php`'s tests
(`vendor/bin/phpunit --testsuite release`) and analysis (`vendor/bin/phpstan analyse -c bin/phpstan-release.neon`), and
a rehearsal on this repository's own history, nothing published: what the merge would release; then a change of the
lock, CI, the tests and the README releases nothing, and a fix of the code releases the next patch, whose package holds
only what an installation needs and installs from the zip and from the tag. The package's CI (`./ci.sh`) does not run
them.

## License

Apache-2.0, see `LICENSE`.
