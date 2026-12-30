# Changelog

All notable changes to the Paymos for Easy Digital Downloads plugin are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and
this project uses [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

The public release history also lives at [paymos.io/changelog](https://paymos.io/changelog).

## [Unreleased]

## [1.9.11] - 2026-12-30

- fix(edd): set ReflectionMethod accessible for PHP 7.4 CI

## [1.9.10] - 2026-12-30

- fix(cms-plugins): align php-sdk floor to ^1.14.2 and add standalone CI to all 11 Tier-1 CMS repos
- chore: rebuild canonical CMS package

## [1.9.9] - 2026-12-30

- fix(plugins,sdks): harden webhook env parity, retry storms, SSRF, redirects & release scripts (Waves 3-10)
- chore: bundle Paymos PHP SDK v1.14.2
- chore: rebuild canonical CMS package

## [1.9.8] - 2026-12-28

- security(plugins): enforce active-environment isolation and strict boolean is_test across 26 packages
- chore: bundle Paymos PHP SDK v1.14.1

## [1.9.7] - 2026-12-27

- chore: bundle Paymos PHP SDK v1.14.0

## [1.9.6] - 2026-12-26

- chore: bundle Paymos PHP SDK v1.13.4

## [1.9.5] - 2026-12-16

- fix(plugins): sanitize raw exception messages in legacy CMS HTTP controllers and promote addons.ddev.com LIVE

## [1.9.4] - 2026-12-08

- fix(wave4b1): connect poll recovery, SDK redirect/HTTPS/cursor-cycle guards, release provenance & ops docs (BUG-1180, BUG-1215, BUG-1216, BUG-1226)
- chore: bundle Paymos PHP SDK v1.13.3
- chore: rebuild canonical CMS package

## [1.9.3] - 2026-11-30

- chore: rebuild canonical CMS package

## [1.9.2] - 2026-11-30

- chore: bundle Paymos PHP SDK v1.13.2
- chore: rebuild canonical CMS package

## [1.9.1] - 2026-11-29

- fix(edd): guard Reflection::setAccessible in tests for PHP 8.5/8.6
- fix(wordpress): harden WooCommerce 11.3, EDD 3.7.3, GiveWP 4.20, and PHP SDK for WP 7.2 and PHP 8.6
- chore: bundle Paymos PHP SDK v1.13.1
- chore: rebuild canonical CMS package

## [1.9.0] - 2026-11-29

- feat(wordpress): prepare WooCommerce, EDD, and GiveWP plugins for WordPress 7.2 and PHP 8.6

## [1.8.10] - 2026-11-28

- fix(edd): require php-sdk ^1.12.0 for the refund re-read store

### Fixed
- **PHP SDK floor:** `composer.json` now requires `paymos/php-sdk` `^1.12.0`, the first release with `RefundCandidateStoreInterface`; a Composer install can no longer resolve a 1.11.x SDK that lacks it.

## [1.8.9] - 2026-11-28

- fix(edd): definitive Connect refusals, exact item prices, refund re-read

### Fixed
- **Connect hid a definitive refusal behind "retry" (`ConnectController`):** Any error while polling Paymos Connect, including the server's own refusal (for example the limit of 10 webhook endpoints) or a success without a usable configuration, was answered as `retry`, so the page polled until the request expired and the reason was lost. Only network failures, 408, 429 and 5xx are retried now; any other answer ends the request and shows its reason.
- **Item price with a long tail on some hosts (`Gateway`):** A float item price was formatted with `json_encode()`, which follows `serialize_precision`; on hosts that keep the legacy value 17, `19.99` reached checkout as `19.989999999999998`. The price is now formatted to its shortest exact decimal regardless of that setting and the locale.
- **Accepted refund stuck after a temporary read failure (`RefundIntentStore`):** When the server accepted the refund but the read right after it answered a temporary 401/403/404, the refund stayed in `refund_read_unavailable` for good. The store now keeps the unverified withdrawal id (`RefundCandidateStoreInterface`), so the next check reads it again and records the refund in EDD.

## [1.8.8] - 2026-11-27

- chore: rebuild canonical CMS package

## [1.8.7] - 2026-11-26

- docs(plugins): add 6-language READMEs (EN/zh-CN/ru/es/de/tr) and YouTube walkthrough previews across all 25 Paymos-labs repos
- chore: bundle Paymos PHP SDK v1.13.0

## [1.8.6] - 2026-11-25

- chore: rebuild canonical CMS package

## [1.8.5] - 2026-11-25

- chore: bundle Paymos PHP SDK v1.13.0
- chore: rebuild canonical CMS package

## [1.8.4] - 2026-11-22

- fix(plugins,sdk,ci): fix PrestaShop/Shopware6/CMS locale & scalar bugs, Python webhook digits, atomic mirror pushes, token redaction, and release CI reliability (BUG-1434..1437, BUG-1461..1467, BUG-1478..1481)
- chore: rebuild canonical CMS package

## [1.8.3] - 2026-11-21

- chore: rebuild canonical CMS package

## [1.8.2] - 2026-11-20

- chore: rebuild canonical CMS package

## [1.8.1] - 2026-11-20

- fix(checkout): enforce PHP SDK compatibility across CMS packages
- refactor(checkout): remove product images from invoice products
- chore: bundle Paymos PHP SDK v1.11.1
- chore: rebuild canonical CMS package

## [1.8.0] - 2026-11-16

- feat(plugins): add products[] to WooCommerce and EDD (9.1)
- chore: bundle Paymos PHP SDK v1.11.0
- chore: rebuild canonical CMS package

## [1.7.9] - 2026-11-16

- chore: rebuild canonical CMS package

## [1.7.8] - 2026-11-15

- chore: rebuild canonical CMS package

## [1.7.7] - 2026-11-15

- fix(plugins): guard PHP 8.5 setAccessible deprecations and Drupal SDK path in tests
- fix(refunds): decouple refund RBAC from Withdraw and unify 12 CMS refund adapters
- chore: rebuild canonical CMS package

## [1.7.6] - 2026-11-14

- fix(woocommerce,edd): a network error during Connect keeps the flow alive

## [1.7.5] - 2026-11-14

- chore: rebuild canonical CMS package

## [1.7.4] - 2026-11-14

- chore: rebuild canonical CMS package

## [1.7.3] - 2026-11-13

- merge: integrate Windows WIP onto origin/main (CMS binding, SDK preview, dashboard, plugins, specs)
- chore: bundle Paymos PHP SDK v1.10.2

## [1.7.2] - 2026-11-13

- chore: rebuild canonical CMS package

## [1.7.1] - 2026-11-13

- chore: bundle Paymos PHP SDK v1.10.1
- chore: rebuild canonical CMS package

## [1.7.0] - 2026-11-13

- fix(plugins): unblock WordPress checks and align native recovery tests
- feat(notifications): rewrite all 71 email and 52 Telegram RU templates, lifecycle series, and R01-R34 audit fixes
- chore: bundle Paymos PHP SDK v1.10.0
- chore: rebuild canonical CMS package

## [1.6.5] - 2026-11-08

- chore: rebuild canonical CMS package

## [1.6.4] - 2026-11-08

- chore: rebuild canonical CMS package

## [1.6.3] - 2026-11-07

- chore: rebuild canonical CMS package

## [1.6.2] - 2026-11-06

- fix(cms): align marketplace manifests, refund copy, store links, and release guards
- chore: bundle Paymos PHP SDK v1.9.1
- chore: rebuild canonical CMS package

## [1.6.1] - 2026-11-03

- fix(plugins): use wp_add_inline_script, sanitize nonces before wp_verify_nonce, and guard curl_close on PHP 8+
- chore: bundle Paymos PHP SDK v1.9.1

- Moved optional Paymos diagnostics from PHP error_log to the EDD debug log, with masking for supported key patterns. Logging remains off by default.

- Compare amounts as exact decimals and require complete invoice snapshots plus API confirmation before changing payment state.
- Serialize order updates and recover when native payment completion returns `false` from save or status updates.
- Check ownership when updating event reservations, and purge at most 100 expired records per reservation.

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.6.0] - 2026-11-03

- feat(refunds): finalize clean merchant refunds spec, SDKs, CMS plugins, and targeted test scripts
- wip: snapshot shared working tree before merging main
- wip(refunds): merchant refund plugin work (CMS adapters, PHP SDK, tests) - unverified WIP snapshot
- chore: bundle Paymos PHP SDK v1.9.0
- chore: rebuild canonical CMS package

- Moved optional Paymos diagnostics from PHP error_log to the EDD debug log, with masking for supported key patterns. Logging remains off by default.

- Compare amounts as exact decimals and require complete invoice snapshots plus API confirmation before changing payment state.
- Serialize order updates and recover when native payment completion returns `false` from save or status updates.
- Check ownership when updating event reservations, and purge at most 100 expired records per reservation.

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.5.4] - 2026-11-01

- chore: bundle Paymos PHP SDK v1.8.1

- Moved optional Paymos diagnostics from PHP error_log to the EDD debug log, with masking for supported key patterns. Logging remains off by default.

- Compare amounts as exact decimals and require complete invoice snapshots plus API confirmation before changing payment state.
- Serialize order updates and recover when native payment completion returns `false` from save or status updates.
- Check ownership when updating event reservations, and purge at most 100 expired records per reservation.

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.5.3] - 2026-10-30

- chore: rebuild canonical CMS package

- Moved optional Paymos diagnostics from PHP error_log to the EDD debug log, with masking for supported key patterns. Logging remains off by default.

- Compare amounts as exact decimals and require complete invoice snapshots plus API confirmation before changing payment state.
- Serialize order updates and recover when native payment completion returns `false` from save or status updates.
- Check ownership when updating event reservations, and purge at most 100 expired records per reservation.

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.5.2] - 2026-10-30

- fix(edd): validate refund controls and prepare directory database queries

- Moved optional Paymos diagnostics from PHP error_log to the EDD debug log, with masking for supported key patterns. Logging remains off by default.

- Compare amounts as exact decimals and require complete invoice snapshots plus API confirmation before changing payment state.
- Serialize order updates and recover when native payment completion returns `false` from save or status updates.
- Check ownership when updating event reservations, and purge at most 100 expired records per reservation.

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.5.1] - 2026-10-30

- fix(plugins): require helper-complete PHP SDK for refunds

- Moved optional Paymos diagnostics from PHP error_log to the EDD debug log, with masking for supported key patterns. Logging remains off by default.

- Compare amounts as exact decimals and require complete invoice snapshots plus API confirmation before changing payment state.
- Serialize order updates and recover when native payment completion returns `false` from save or status updates.
- Check ownership when updating event reservations, and purge at most 100 expired records per reservation.

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.5.0] - 2026-10-30

- fix(ton): return friendly addresses with existing webhook schema
- feat(edd): native refund adapter for full and overpayment refunds
- fix(edd): refuse native refunds that bypass the Paymos gateway
- fix(edd): prepare clean WordPress.org distribution
- chore: bundle Paymos PHP SDK v1.8.0
- chore: rebuild canonical CMS package

- Moved optional Paymos diagnostics from PHP error_log to the EDD debug log, with masking for supported key patterns. Logging remains off by default.

- Compare amounts as exact decimals and require complete invoice snapshots plus API confirmation before changing payment state.
- Serialize order updates and recover when native payment completion returns `false` from save or status updates.
- Check ownership when updating event reservations, and purge at most 100 expired records per reservation.

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.4.10] - 2026-10-27

- chore: rebuild canonical CMS package

- Compare amounts as exact decimals and require complete invoice snapshots plus API confirmation before changing payment state.
- Serialize order updates and recover when native payment completion returns `false` from save or status updates.
- Check ownership when updating event reservations, and purge at most 100 expired records per reservation.

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.4.9] - 2026-10-27

- chore: rebuild canonical CMS package

- Compare amounts as exact decimals and require complete invoice snapshots plus API confirmation before changing payment state.
- Serialize order updates and recover when native payment completion returns `false` from save or status updates.
- Check ownership when updating event reservations, and purge at most 100 expired records per reservation.

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.4.8] - 2026-10-27

- chore: rebuild canonical CMS package

- Compare amounts as exact decimals and require complete invoice snapshots plus API confirmation before changing payment state.
- Serialize order updates and recover when native payment completion returns `false` from save or status updates.
- Check ownership when updating event reservations, and purge at most 100 expired records per reservation.

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.4.7] - 2026-10-26

- chore: rebuild canonical CMS package

- Compare amounts as exact decimals and require complete invoice snapshots plus API confirmation before changing payment state.
- Serialize order updates and recover when native payment completion returns `false` from save or status updates.
- Check ownership when updating event reservations, and purge at most 100 expired records per reservation.

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.4.6] - 2026-10-26

- chore: rebuild canonical CMS package

- Compare amounts as exact decimals and require complete invoice snapshots plus API confirmation before changing payment state.
- Serialize order updates and recover when native payment completion returns `false` from save or status updates.
- Check ownership when updating event reservations, and purge at most 100 expired records per reservation.

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.4.5] - 2026-10-24

- chore: rebuild canonical CMS package

- Compare amounts as exact decimals and require complete invoice snapshots plus API confirmation before changing payment state.
- Serialize order updates and recover when native payment completion returns `false` from save or status updates.
- Check ownership when updating event reservations, and purge at most 100 expired records per reservation.

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.4.4] - 2026-10-24

- fix(wordpress): keep compatibility declaration in readme only

- Compare amounts as exact decimals and require complete invoice snapshots plus API confirmation before changing payment state.
- Serialize order updates and recover when native payment completion returns `false` from save or status updates.
- Check ownership when updating event reservations, and purge at most 100 expired records per reservation.

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.4.3] - 2026-10-24

- chore: rebuild canonical CMS package

- Compare amounts as exact decimals and require complete invoice snapshots plus API confirmation before changing payment state.
- Serialize order updates and recover when native payment completion returns `false` from save or status updates.
- Check ownership when updating event reservations, and purge at most 100 expired records per reservation.

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.4.2] - 2026-10-23

- fix(plugins): harden WordPress payment recovery and release packages
- chore: bundle Paymos PHP SDK v1.6.1
- chore: rebuild canonical CMS package

- Compare amounts as exact decimals and require complete invoice snapshots plus API confirmation before changing payment state.
- Serialize order updates and recover when native payment completion returns `false` from save or status updates.
- Check ownership when updating event reservations, and purge at most 100 expired records per reservation.

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.4.1] - 2026-10-14

- Fix invoice-late-payment audit findings (tasks 4.1-4.8)

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.4.0] - 2026-10-11

- feat(invoices): accept full late payments without reopening invoices
- chore: bundle Paymos PHP SDK v1.6.0

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.3.22] - 2026-10-07

- chore: rebuild canonical CMS package

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.3.21] - 2026-10-07

- chore: rebuild canonical CMS package

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.3.20] - 2026-10-07

- chore: rebuild canonical CMS package

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.3.19] - 2026-10-07

- chore: rebuild canonical CMS package

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.3.18] - 2026-09-29

- chore: bundle Paymos PHP SDK v1.5.0

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.3.17] - 2026-09-26

- chore: bundle Paymos PHP SDK v1.4.4

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.3.16] - 2026-09-25

- docs(plugins): переводы сообщения о заблокированной замене счёта и сверка минимальных версий
- chore: rebuild canonical CMS package

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.3.15] - 2026-09-25

- chore: bundle Paymos PHP SDK v1.4.3
- chore: rebuild canonical CMS package

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.3.14] - 2026-09-25

- fix(plugins): BUG-103 вебхук, который ещё обрабатывается, больше не отвечается 200 «duplicate»
- fix(plugins): BUG-090 оплата больше не ведёт на истёкший или проваленный счёт Paymos
- fix(plugins): BUG-135 поздний нефинальный вебхук больше не оживляет проваленный или отменённый заказ
- chore: bundle Paymos PHP SDK v1.4.2

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).
- A late non-final webhook could reopen a finished order. Webhooks are
  delivered at least once and in no particular order, and only paid orders were
  guarded: an `invoice.underpaid_waiting` or `invoice.confirming` arriving after
  the invoice had already ended underpaid, expired or cancelled moved the order
  back into an open state. Nothing leaves a final status on the server, so once
  one is recorded for an invoice every later event for it is ignored and the
  final status stays recorded.
- A new invoice now resets the Paymos status recorded on the payment, so an
  event for it is never taken for a stale one after an earlier final status.
- A webhook retry that arrived while the first delivery was still being
  processed was answered 200 "duplicate". Paymos gives a delivery 10 seconds and
  retries, while a slow reverse-verification call can take longer; the retry was
  acknowledged as delivered, and if the first attempt then failed the event was
  lost. An event that is only locked, not yet committed, is now answered 409 so
  Paymos tries again, and the lock the first delivery holds is left alone.

## [1.3.13] - 2026-09-23

- chore: rebuild canonical CMS package

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).

## [1.3.12] - 2026-09-21

- chore: rebuild canonical CMS package

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).

## [1.3.11] - 2026-09-15

- chore: bundle Paymos PHP SDK v1.4.1

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).

## [1.3.10] - 2026-08-30

- chore: rebuild canonical CMS package

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).

## [1.3.9] - 2026-08-30

- fix(plugins): CMS marketplace readiness spec, phases 1-3
- chore: rebuild canonical CMS package

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).

## [1.3.8] - 2026-08-30

- chore: rebuild canonical CMS package

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).

## [1.3.7] - 2026-08-28

- release: the changelog rot had a cause, and it was not the one I named
- audit: the shipped plugin and SDK docs described a product we stopped shipping
- docs(plugins): eight README stubs become the front pages they already were
- fix(i18n): unblock the production build — the gate was right, the map was stale
- docs(plugins): the changelogs stopped in June and the audit never reached them
- chore: bundle Paymos PHP SDK v1.4.0
- chore: rebuild canonical CMS package

### Fixed
- Entries that were present, non-empty and still English — `Connect Paymos` in
  German and Spanish, the plugin name in Turkish and Chinese, `Webhook URL` in
  Chinese — and one string missing from every catalogue
  (`in the invoice currency`, the fallback in the underpayment notice).

## [1.3.6] - 2026-08-08

- fix(plugins): make the six shipped locales actually reach the merchant
- chore: rebuild canonical CMS package

## [1.3.5] - 2026-08-08

- chore: bundle Paymos PHP SDK v1.3.2

## [1.3.4] - 2026-08-07

- chore: rebuild canonical CMS package

## [1.3.3] - 2026-08-07

- chore: rebuild canonical CMS package

## [1.3.2] - 2026-08-07

- fix(plugins): tell the merchant an invoice was underpaid, not confirming
- fix(plugins): open the approval tab in the six remaining CMS plugins

## [1.3.1] - 2026-08-07

- chore: bundle Paymos PHP SDK v1.3.1

## [1.3.0] - 2026-08-06

- feat(locales): Spanish blog and plugin catalogs
- feat(locales): German blog corpus, plugin catalogs and bot text
- feat(locales): tr + zh-Hans platform rollout — resx, bots, plugins
- chore: bundle Paymos PHP SDK v1.3.0

## [1.2.0] - 2026-08-03

- Merge remote-tracking branch 'origin/main'
- feat: consolidate BotexV2, Rentron, and ecosystem updates
- chore: bundle Paymos PHP SDK v1.3.0
- chore: rebuild canonical CMS package

## [1.1.2] - 2026-08-02

- chore: rebuild canonical CMS package

## [1.1.1] - 2026-08-02

- fix(ecosystem): recover SDK releases
- chore: bundle Paymos PHP SDK v1.2.1
- chore: rebuild canonical CMS package

## [1.1.0] - 2026-07-21

- feat(docs): make the developer surface consumable by LLM agents
- chore: bundle Paymos PHP SDK v1.2.0
- chore: rebuild canonical CMS package

## [1.0.6] - 2026-07-19

- chore: bundle Paymos PHP SDK v1.1.1

## [1.0.5] - 2026-07-13

- chore: rebuild canonical CMS package

## [1.0.4] - 2026-07-12

- fix(plugins): align CMS guidance with secure Connect

## [1.0.3] - 2026-07-12

- chore: rebuild canonical CMS package

## [1.0.2] - 2026-07-12

- chore: rebuild canonical CMS package

## [1.0.1] - 2026-07-12

- fix(release): align package stamping and webhook fixtures
- chore: rebuild canonical CMS package

## [1.0.0] - 2026-06-22

### Added
- Initial release.
- USDT and USDC payments across 13 mainnet networks via the hosted Paymos checkout.
- Payment gateway for Easy Digital Downloads 3.x.
- Pre-registered webhook endpoint with HMAC-SHA256 (`X-Webhook-Signature`) verification and reverse-verification of terminal events.
- Idempotent webhook processing with event-id dedup and a roll-back guard that protects a completed payment from a late downgrade.
- Russian localization (35 strings, premium-fintech tone).
- API credentials and signing secret pre-injected by the dashboard ZIP generator (the merchant types nothing).
- Sandbox / Live mode switch in the EDD admin.
