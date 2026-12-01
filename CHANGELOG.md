# Changelog

## 0.1.0 (unreleased)

- The `google_workspace.calendar` provider of `core.calendar` 1.0 on Google Calendar: managed events in shared and
  personal calendars (`personal`, `attendees`, `notify`, `versions`), ids derived from the owner and key, the takeover
  of a former writer's events by its marker, and the host's token grant for the service account.
- The calendar's changes after a cursor (`changes`, Google's sync tokens) and a recurring series read as one event
  (`series`).
- The host trial (`bin/host-integration.sh`): the package in a pinned School OS host, its porter calendar sync against a
  sample Google Calendar API and token endpoint over TLS, and the changes and a series read through the host's adapters.
  The host is a host artifact pinned by its sha256 (`.github/host-artifact`, `bin/fetch-host.sh`), in its own workflow
  apart from the check.
- Built on the released module API and test kit 2.2 (`composer.lock`); released by its own workflow with the package
  and its `SHA256SUMS`.
