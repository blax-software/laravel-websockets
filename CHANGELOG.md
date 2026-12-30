# Changelog

Releases before 3.1.0 have no entry here; their changes are in the git history.

## 3.2.0 (2026-12-30)

### Added

- `websockets.client_exceptions`: classes whose message is written for the client. With a `crash_message` set, they keep
  their own text, as `ValidationException` does. Empty by default, so nothing changes until you fill it.

## 3.1.0 (2026-12-30)

Restart the server with the update.

### Fixed

- Laravel 9 and 10: every handled message was answered a second time with an `:error` frame, and the connection's
  session was never saved.
- A malformed payload on the broadcast socket ended the whole server. It is answered with an error now.
- The first `websockets:restart` after a start did nothing when none had been sent before.
- Two servers on one Redis: the one that didn't get the clean-up lock stopped with a `TypeError`.
- A message that came while the process was out of file descriptors kept its child slot for good. Enough of them, and
  the server took no more messages.
- A failed fork is handled instead of leaving the event loop as an exception.
- `websocket:restart-hard` no longer takes its own shell for the server.
- `websocket:steer cache:clear` also forgets the `#[Websocket]` methods of HTTP controllers.
- `--loop`: timers, signals and the broadcast socket run on the loop that was handed in, not on another one.
- `sendViaWebSocket()` without the suggested package `textalk/websocket` answers `success: false` instead of crashing.
- `Controller::error()` works without a channel, and a broadcast without a sender works.

### Changed

- Requires `blax-software/websocket-ratchet` `^0.5`; `dev-master` still works.

### Known, unchanged

- 16 tests for replication over Redis are skipped: the code they tested is gone, the `redis` mode in the config and
  the docs are not.
- `sendViaWebSocket()` always connects to port 6001.
- When a fork fails, the client gets no answer to that message.
- A connection refused for capacity leaves its cache entry behind.

### Tests

- Every line of `src/` has a test. `composer test:coverage` fails below 100 %.
