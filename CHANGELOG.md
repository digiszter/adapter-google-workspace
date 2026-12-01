# Changelog

## 0.1.0 (unreleased)

- The `google_workspace.calendar` provider of `core.calendar` 1.0 on Google Calendar: managed events in shared and
  personal calendars (`personal`, `attendees`, `notify`, `versions`), ids derived from the owner and key, the takeover
  of a former writer's events by its marker, and the host's token grant for the service account.
- The host trial (`bin/host-integration.sh`): the package in a pinned School OS host, its porter calendar sync against a
  sample Google Calendar API and token endpoint over TLS.
