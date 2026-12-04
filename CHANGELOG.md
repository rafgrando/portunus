# Changelog

## [2.0.1] - 2026-12-04

### Changed
- Added Composer keywords and homepage.

## [2.0.0] - 2026-12-03

### Breaking changes
- Common contracts `Relay`, `SwitchableRelay` and `DigitalInput`.
- Drivers receive a `Transport` (`TcpTransport` provided) instead of host/port/timeout properties.
- `GuaritaIP` is addressed through `receiver()`, `Receiver::output()` and `Receiver::input()`; type aliases replaced by the `ReceiverType` enum.
- Errors are exceptions instead of `false`; added `PortunusExceptionInterface`, `AuthenticationException` and `InvalidArgumentException`.
- `Comm5\ModuloAcionamento` renamed to `Comm5\MaModule`; `OutputState` removed.
- Renamed `rebootGuaritaIP()` to `reboot()`, `updateReceptors()` to `updateReceivers()` and `getReceptorVersion()` to `getFirmwareVersion()`.

### Added
- Comm5: `pulse()` (blocking SET, wait, RESET), `isOn()`, inputs, `OUT`, `OUTPUTS`, `QUERY`, `PING`, `HOSTNAME`, `MACADDRESS`, `INPUTCOUNT`, `OUTPUTCOUNT`, `FWVERSION` and `COUNTER`.
- PHPUnit suite and `FakeTransport`.
- GitHub Actions workflow running the unit suite on PHP 8.1 to 8.4.
- Comm5: `supportedCommands()`, `supportsCommand()` and `UnsupportedCommandException`; firmware-dependent commands check `help` first (`detectSupportedCommands` disables it).
- Comm5: persistent connections with `session()` and `open()`/`close()`/`isOpen()`; the default stays one connection per command.
- `RecordingTransport` and a Comm5 hardware test suite (`composer test:hardware`).
- `UPGRADE.md` and `docs/KNOWN_ISSUES.md`.

### Fixed
- Comm5: if the connection fails during `pulse()`, reconnect to send `RESET`, in every connection mode.
- Comm5: wait 20 ms after each session; an MA-5100-2 stops answering when reconnected immediately.
- Comm5: success codes are now `200`, `210`, `211`, `220` (`400` removed).
- Guarita: `enableRemoteMode()` can now target all receivers.
- Guarita: `getFirmwareVersion()` returns the version instead of echoing it.
- Guarita: digital input reads no longer use an undefined variable when no input is given.
