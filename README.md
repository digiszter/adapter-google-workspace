# adapter-google-workspace

The Google Workspace adapter of School OS's `core.calendar` function: Google Calendar behind the host's calendar sync. It
runs inside School OS as a module package (`school-os-module`, module `google_workspace`, provider
`google_workspace.calendar`). It holds no secret and no state: the installation's binding holds the service account's
key, and the host trades it for short access tokens (the binding's token grant); the adapter only names the account a
call acts as.

## What it does

| Capability | How |
|---|---|
| (base) | the events School OS manages in a calendar, foreign events read-only, create, update and delete with read-back |
| `personal` | a person's own calendar (`CalendarRef::personal`): its id is the address, the token acts as that person |
| `attendees` | guests with their answer (`accepted`, `declined`, `tentative`, `needsAction`) |
| `notify` | Google sends the invitations (`sendUpdates=all`) only when School OS asks and the event has guests |
| `versions` | an event's version is its etag: a write against an older one is a conflict, never an overwrite |
| `changes` | the first call lists the live events from a day on, its cursor is Google's sync token; a later call lists what changed since (a deleted event cancelled); an expired token (410) is `cursor_expired`, and the host lists again |
| `series` | a recurring series as one event: its `RRULE` and its removed occurrences (`EXDATE`); every listing gives the occurrences, each naming its series and original start. A series with an `RDATE` or an `EXRULE` cannot be carried by the port and is a permanent failure. School OS writes single events only |

**Ownership.** An event School OS manages carries private extended properties: `sos_owner` (its owner), `sos_key` (its
key), and `sos_p_<name>` for the owner's own properties. Its id is derived from the owner and the key
(`dg` + SHA-1, a valid Google event id), so a lost answer never creates a second event: the retried insert finds the
first one (409). Every other event is foreign: it is listed for the host to read, and never written or deleted.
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

## Settings

The module's settings (`modules.google_workspace` in the installation's `config.yaml`, next to its `enabled` switch):

| Key | Meaning |
|---|---|
| `api_url` | the Calendar API's base address (default `https://www.googleapis.com/calendar/v3/`) |
| `instance` | the `core.calendar` instance it serves (`adapters.core.calendar.<instance>`); one installed adapter serves one instance |
| `shared_account` | the account it acts as on shared calendars (the token grant must allow it); empty: the service account itself |
| `writable` | the calendars it may write: a shared calendar's id, a person's address, or `@<domain>` for every person of a domain; empty: it only reads |
| `zone` | the time zone of a read timed event that names none (default `UTC`) |
| `id_namespace` | mixed into the ids of new events; empty: the former writer's ids |
| `legacy_marker` | the private property a former writer marked its events with (see „Taking over”) |
| `muted_color`, `strong_color` | the event colours of the two tones (default 8 and 6) |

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
    instance: porter
    shared_account: calendar-robot@example.org
    writable: ['porter@group.calendar.example.org']
    zone: Europe/Budapest
```

**Google's side, least privilege.** A service account of its own for the calendar sync, with domain-wide delegation of
the one scope `https://www.googleapis.com/auth/calendar.events` (events only: no calendar list, no settings, no ACL). The
grant's `subjects` list only the accounts the installation writes as (the shared calendars' robot account; `@<domain>`
only when personal calendars are written), and `writable` only the calendars. Rotating the key: add the new key to
Google, replace the secret file, remove the old key.

## Install, upgrade, roll back

**Install.** Add the package to the installation's Composer files (its releases are tags of this repository) and run
`php bin/modules.php check`:

```sh
composer config repositories.adapter-google-workspace vcs https://github.com/digiszter/adapter-google-workspace
composer require digiszter/adapter-google-workspace:^0.1
```

Set the module
and the binding above with `writable: []` first: the sync only reads, and every write is refused before a request.
Compare what School OS would manage with the calendar, then name the calendar in `writable`.

**Taking over from a former writer.** Where the institution's former built-in writer kept the calendar, set
`legacy_marker` to its marker and leave `id_namespace` empty. An event at a key's id that carries the marker with the
owner's name, and no `sos_owner`, is the same event: the first round takes it over in one write (no second event, no
invitation). New events carry the marker too, at the ids the former writer derives. Let the former writer run its last
round right before the binding is switched on: an event of a booking it already gave up stays foreign, and is left
alone.

**Upgrade.** A new version of the package; nothing is stored outside the calendar. A version that changes the id
scheme or the properties says so in its changelog, with its way back.

**Roll back.** Switch the binding off (`enabled: false`). The host's former writer is the calendar's writer again, finds
the events by the marker and their ids, and rewrites them in its own form; the adapter's properties stay on the events
and are harmless. Nothing is deleted and nothing is renamed by the switch.

## Compatibility

| adapter-google-workspace | core.calendar | module API | School OS host |
|---|---|---|---|
| 0.1 | 1.0 | ^2.2 | with the token grant and the bound instance: the host of `.github/host-artifact` or later |

The module API (`school-os/module-api`) and its test kit (`school-os/module-testkit`, a development dependency only) are
their released versions, from their own repositories; `composer.lock` names the ones the CI tests. A new release of
them changes nothing here: they are raised by hand, when the package needs a newer contract.

## Development

`./ci.sh` runs the whole check, without a School OS host: the Composer install from the lock, PHPUnit, PHPStan at its
strictest and the module boundary. The tests run against a sample Google Calendar API in memory
(`tests/Support/FakeGoogleCalendarApi.php`: etags, 409 on a taken id, cancelled copies, pages, `If-Match`, moved events);
no Google account is needed. `tests/RepositoryContentTest.php` keeps the repository generic.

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
host's adapters (`host-trial/changes.php`: no host job reads them yet); read only (`writable: []`: refused, nothing
written); an account the grant does not allow (no request at all); the binding switched off (the calendar back to the
former writer).

CI runs it in its own workflow, `.github/workflows/host-trial.yml`, apart from the check and not a required one. It
reads the host's artifacts with a short-lived token of a read-only GitHub App (variable `SOS_READ_APP_ID`, secret
`SOS_READ_APP_PRIVATE_KEY`; `Actions: Read-only` on the host repository); without them the job is skipped. By hand, with
a token that may read those artifacts, a database for the host and its dependencies installed:

```sh
SCHOOL_OS_HOST_REPOSITORY=<owner/name> GH_TOKEN=<token> bin/fetch-host.sh get .github/host-artifact <empty directory>
php host-trial/mock-server.php . <host directory> /tmp/mock <private address> 8443 &   # not a loopback address
MOCK_ADDRESS=<private address>:8443 MOCK_SHARED=/tmp/mock bin/host-integration.sh <host directory>
```

## Releases

A merged pull request that bumps `version` in `composer.json` and dates its `CHANGELOG.md` entry
(`## X.Y.Z (YYYY-MM-DD)`; an `(unreleased)` entry is not released) is released by
`.github/workflows/release.yml`, in the same run and with the workflow's own token: the check once more, the tag
`vX.Y.Z` and a GitHub Release with the package (`git archive` of that commit) and its `SHA256SUMS`. A version is
released once: a run whose version has a release already, or whose entry is not dated, does nothing, and the tags
`v*` can be neither moved nor deleted. A failed run is simply run again.

## License

Apache-2.0, see `LICENSE`.
