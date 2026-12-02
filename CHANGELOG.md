# Changelog

## 0.2.0 (2026-12-02)

- With `legacy_marker` set, every event id is the former writer's, derived from the key alone, also for a key that does
  not begin with its owner; before, such a key's id was derived from `<owner>|<key>`, so taking over a former writer's
  calendar wrote those events anew and left the former ones foreign. Without the marker the ids are unchanged. The way
  back: 0.1.0 (an event this version took over keeps its id and its properties).
- The host trial also syncs a teacher's and a booking label's calendar through the same installed adapter, each under
  its own binding instance (`host-trial/instances.php`).

## 0.1.0 (2026-12-02)

- The `google_workspace.calendar` provider of `core.calendar` 1.0 on Google Calendar: managed events in shared and
  personal calendars (`personal`, `attendees`, `notify`, `versions`), ids derived from the owner and key, the takeover
  of a former writer's events by its marker, and the host's token grant for the service account. One installed adapter
  serves every bound instance of `core.calendar`: the host builds it for the instance it calls (the module API's
  `BoundInstance`), with no setting naming the instance.
- The calendar's changes after a cursor (`changes`, Google's sync tokens) and a recurring series read as one event
  (`series`).
- The host trial (`bin/host-integration.sh`): the package in a pinned School OS host, its porter calendar sync against a
  sample Google Calendar API and token endpoint over TLS, and the changes and a series read through the host's adapters.
  The host is a host artifact pinned by its sha256 (`.github/host-artifact`, `bin/fetch-host.sh`), in its own workflow
  apart from the check.
- Built on the released module API and test kit 2.2 (`composer.lock`); released by its own workflow with the package
  and its `SHA256SUMS`.
- The `google_workspace.directory` provider of `core.directory` 1.0 on the Admin SDK Directory API and the Groups
  Settings API: accounts (create, suspend, reactivate, a password, delete), search, groups and their direct members,
  each call in the binding instance of its scope (`read`, `write`, `credentials`), only the domains of
  `directory_domains`, writes by the account's id, administrators and guests never written, and Google's faults mapped
  to transient, uncertain or permanent.
- The directory host trial (`bin/host-integration-directory.sh`): the host's directory gate, its teacher group and its
  read-only diff against a sample Directory API and token endpoint over TLS, with three bindings and their scopes.
