# Changelog

## 1.1.0 - Unreleased

### Added

- The driver `messenger`, which sends jobs through Symfony Messenger. See the README.
- `Job::fromPayload()`.

### Fixed

- `queue:consume` ignored its option `--connection` and always used the default connection.
- A job without arguments could not be dispatched.
