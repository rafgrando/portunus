# Upgrading from v1 to v2

v2 is a breaking release. Construction now goes through a `Transport`, errors
are exceptions instead of `false`, and addresses are objects.

## Construction

```php
// v1
$g = new GuaritaIP();
$g->deviceIpAddress = '192.168.0.10';
$g->deviceAccessCode = '';

// v2
$g = new GuaritaIP(new TcpTransport('192.168.0.10', 9000, timeout: 4), accessCode: '');
```

## Guarita (`Nice\GuaritaIP`)

| v1 | v2 |
|---|---|
| `setDeviceOutput($type, $can, $out, $event)` | `$g->receiver(ReceiverType::X, $can)->output($out)->pulse()` |
| `setDeviceOutputTimed($type, $can, $out, $secs, $event)` | `…->output($out)->pulse($secs)` |
| `getDigitalInputAdvanced($type, $can, $reader, 'E1')` | `…->input($reader, 1)->isActive()` (returns `bool`) |
| `getDigitalInput($type, $can)` | `$g->receiver(…)->getDigitalInput()` (always a hex string) |
| `getReceptorVersion($type, $can)` (echoed) | `$g->receiver(…)->getFirmwareVersion()` (returns the string) |
| `enableRemoteMode($type, $can, $secs)` | `enableRemoteMode(ReceiverType, ?int $canNumber, int $seconds)`; `null` = all |
| `rebootGuaritaIP()` | `reboot()` |
| `updateReceptors()` | `updateReceivers()` |
| `getIdentification()`, `getDateTime()`, `pressResetButton()` | same names, typed returns |
| public `$deviceIpAddress`, `$deviceTcpPort`, `$deviceAccessCode`, `$timeout` | `TcpTransport` arguments and `accessCode:` |

- Type strings (`'CT'`, `'ctw'`, `'3'`, …) are replaced by `ReceiverType`: `TX`, `ActiveTag`, `CT`, `Biometric`, `PassiveTag`, `Password`.
- The "event" flag is now `GuaritaOutput::$generateEvent` (default `true`); create it with `new GuaritaOutput($g, $receiver, $n, generateEvent: false)`.
- `false` returns became exceptions (see below). Methods that returned `true` now return `void`.

## Comm5

| v1 | v2 |
|---|---|
| `Comm5\ModuloAcionamento` | `Comm5\MaModule` |
| `new ModuloAcionamento($protocol, $ip, $port, $timeout)` | `new MaModule(new TcpTransport($ip, 5000, $timeout))` |
| `setOutputState($n, OutputState::ON)` | `$module->output($n)->turnOn()` |
| `setOutputState($n, OutputState::OFF)` | `$module->output($n)->turnOff()` |
| `Enums\OutputState` | removed |

`Comm5Protocol::SUCCESS_CODES` now holds `200`, `210`, `211` and `220`; `400` was removed.

## Errors

| Situation | Exception |
|---|---|
| Connection failure | `DeviceConnectionException` |
| Invalid response or device error | `DeviceCommandException` (`InvalidPinException` for Comm5 `410`) |
| Access code refused | `AuthenticationException` |
| Argument out of range | `InvalidArgumentException` (extends `\InvalidArgumentException`) |

All of them implement `Rafgrando\Portunus\Exceptions\PortunusExceptionInterface`.
