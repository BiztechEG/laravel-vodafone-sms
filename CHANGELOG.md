# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- Submit SMS through Vodafone E'len's notification and campaign interfaces (interface document V5.0), with a
  SecureHash verified against the document's worked examples (`key_mode` raw, with hex as a switch).
- Several accounts from config, from a runtime resolver, or built inline with `using()`. Each has its own sender list
  with aliases and a default sender, and a sender not in the list is refused.
- `send()`, `sendMany()` (notification, capped by `notification.max_messages`), `campaign()` (chunked at 1000, with
  dedupe and invalid-number reporting), `submit()` and `prepare()`.
- Egyptian number normalization, Arabic-Indic digits included; international numbers when allowed.
- GSM 03.38 / UCS-2 segment counting (`TextInfo`) and a `max_segments` guard.
- Results with per-message statuses, exceptions by kind, and an `ErrorCode` enum with descriptions, hints and
  categories.
- Events: `SmsSubmitted`, `SmsRequestRejected`, `AccountSuspended`.
- The `vodafone-sms` notification channel and `VodafoneSmsMessage`.
- `VodafoneSms::fake()` with assertions and scripted answers.
- The `log` driver for machines outside Vodafone's IP whitelist.
- `vodafone-sms:doctor` and `vodafone-sms:send` (with `--dry-run`).
- A metadata-only logger, a private HTTP client and redacted credentials.
