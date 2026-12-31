# Changelog

## 0.3.1 - 2026-12-31

### Fixed

- `start()`, `update()` and `end()` complete when the platform call fails. The PHP side decoded
  the failure message as a wire map before looking at the status, so the callback never ran and
  the app got a "Wire payload is truncated." error instead. A failure now completes with no
  identifier and the platform's message, as the callback's signature always said.

## 0.3.0 - 2026-12-15

### Changed

- `NSSupportsLiveActivitiesFrequentUpdates` is the `frequentUpdates` option, off by default
  (push-in/pam-team#741). Every app with the plugin declared it; App Review expects it only from apps
  whose activities update every few seconds. Requires PAM Native 1.57.0 or later (plugin options).

### Upgrading

An app that sends frequent ActivityKit push updates adds the option to its `pam-native.json`:

```json
{
    "plugins": {
        "liveActivities": {
            "frequentUpdates": true
        }
    }
}
```

## 0.1.2 - 2026-08-24

- Expand the plugin contract through the complete pre-1.0 PAM Native line.

## 0.1.1 - 2026-08-24

- Certify PAM Native 0.9.1 while preserving the supported 0.8 line.

## 0.1.0 - 2026-08-01

- Initial public release of the documented PAM Native package contract.
- Add bounded input validation, sequential integer protocol enums, automated
  package tests, and PHP 8.4/8.5 continuous integration.
