# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.0] - 2026-11-29

First release. Not yet run against Vodafone's live service: 1.0.0 follows the first real send.

### Added

- Submit SMS through Vodafone E'len's notification and campaign interfaces (interface document V5.0), with a
  SecureHash verified against the document's worked examples (`key_mode` raw, with hex as a switch).
- Several accounts from config, from a runtime resolver, or built inline with `using()`. Each has its own sender list
  with aliases and a default sender, and a sender not in the list is refused.
- `send()`, `sendMany()` (notification, capped by `notification.max_messages`), `campaign()` (chunked at 1000, with
  dedupe and invalid-number reporting), `submit()` and `prepare()`.
- A campaign stops sending after an error every later chunk would repeat (authentication, account or interface, 9001,
  an unknown code), a `SUSPENDED` answer, a chunk the rate limit refused, or a transport error.
  `CampaignResult::unsent()` lists what can be sent again.
- Egyptian number normalization, Arabic-Indic digits included; international numbers when allowed.
- GSM 03.38 / UCS-2 segment counting (`TextInfo`) and a `max_segments` guard.
- Results with per-message statuses, exceptions by kind, and an `ErrorCode` enum with descriptions, hints and
  categories. A status this version does not know, with nothing else in the answer, is an `UnknownOutcomeException`
  (a `TransportException`: it may have been sent), never a rejection.
- Events: `SmsSubmitted`, `SmsRequestRejected`, `AccountSuspended`. Queued listeners get them without SMS texts, and
  a listener that throws is reported without failing the send (a throwing log channel or exception handler cannot
  fail it either).
- The `vodafone-sms` notification channel and `VodafoneSmsMessage`. A message Vodafone did not submit throws
  `MessageNotSubmittedException`, so a queued notification is retried.
- `VodafoneSms::fake()` with assertions (on `SUBMITTED` messages), `attempted()` (every message of a request that would
  have gone to Vodafone, with `SentSms::$accepted`), scripted answers and an optional credentials check.
- The `log` driver for machines outside Vodafone's IP whitelist.
- `vodafone-sms:doctor` (accounts, senders, limits and a `log_channel` that really builds, taps and stack
  members included) and `vodafone-sms:send`
  (with `--dry-run`).
- A metadata-only logger, a private HTTP client that follows no redirects, credentials that no dump or serialization
  shows, client errors reduced to their class and libcurl code (other errors are thrown as they are), a `SubmitResult` that
  never serializes a text, and `SubmitResult` and `CampaignResult` JSON with no text and masked numbers. Messages, log
  lines and JSON quote a status and an error code only when this version knows them, never a raw value from the answer.
- Config, events, options, the log channel and the driver are read when used, not captured when the manager or a
  gateway is made.

[Unreleased]: https://github.com/BiztechEG/laravel-vodafone-sms/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/BiztechEG/laravel-vodafone-sms/releases/tag/v0.1.0
