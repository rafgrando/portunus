# Hardware findings: Comm5 MA-5100-2

## Firmware

The tested MA-5100 runs **firmware 1.30**. The version cannot be read over this protocol on
that firmware (`FWVERSION` is missing). Its `help` lists these commands:

`QUERY`, `OUT`, `OUTPUTS`, `RESET`, `SET`, `WAIT`, `PING`, `QUIT`

`HOSTNAME`, `MACADDRESS`, `INPUTCOUNT`, `OUTPUTCOUNT`, `FWVERSION` and `COUNTER` are not listed
and get no reply. The 2017 programming manual refers to firmware 1.80/1.81.

## Setup

Tested on one unit with 8 inputs and 8 relay outputs, loopback output 8 → input 8, no loads.
Recordings are in [`tests/fixtures/recordings/comm5/`](../tests/fixtures/recordings/comm5/):
the final suite run at the top level, the first (failing) run in `before-fix/`, and manual
probes in `probes/`.

## Greeting

Exact bytes, received on all 157 connections of the final run that were served:

```
200 Bem vindo ao modulo io. Digite help para obter ajuda.\r\n
```

It ends with a period. A connection that is not served (see "Reconnecting") gets no greeting at all.

## Line terminator

Every line received ends with `\r\n` (all 430 reads of the final run). The module also accepted
a request terminated by `\n` only (manual check, not recorded); the driver keeps sending `\r\n`.

## Commands

| Command | Reply | Notes |
|---|---|---|
| `PING` | `210 OK` | |
| `SET n`, `RESET n` (1-8) | `210 OK` | |
| `SET 9`, `RESET 9` | `410 Bad pin` | Outputs unchanged (`probes/bad-pin.jsonl`) |
| `OUT hhhh` | `210 OK` | Tried `0000`, `00FF`, `0055`, `00AA`; read back identically |
| `OUTPUTS` | `211 hhhh` | 4 hex digits on this 8-channel model; bit 0 = output 1 (`0001` … `0080`) |
| `QUERY` | `210 hhhh` | 4 hex digits; input 8 active = `0080` |
| `help` / `HELP` | `400 List of commands follows`, one `name<TAB>description` line each, then `.` | `probes/help.jsonl` |
| `OUTPUTCOUNT`, `INPUTCOUNT`, `FWVERSION`, `HOSTNAME`, `MACADDRESS`, `COUNTER 8` | **no reply** | `probes/manual-commands.jsonl`. The session stays usable: a following `PING` is answered |

`help` lists only `query`, `out`, `outputs`, `reset`, `set`, `wait`, `ping` and `quit`.
Lower-case `fwversion` and `outputcount` also got no reply.

### Invalid command

`FOO` gets no reply at all, not an error code (`probes/invalid-command.jsonl`). Recorded as an
observation only.

## Timing and connections

* A command on a fresh connection takes about 9 ms (about 4 ms to the greeting, 5 ms to the reply).
* With the driver's 20 ms pause, 20 consecutive `ping()` calls averaged 28.9 ms (28.8-29.1 ms).
* `pulse(1)`: `RESET` was sent 1.000 s after the `SET` reply, on the same connection.
* Loopback: the first `QUERY` after `SET 8` already reported `0080`.

### Reconnecting

Connecting again immediately after closing is not served: TCP connects, but no greeting arrives.

| Pause between close and next connect | Failures |
|---|---|
| 0 ms | 19 of 20 |
| 1 ms | 19 of 20 (9 of 10 in another run) |
| 2, 3, 5, 10, 20 ms | 0 of 100 each |

Further immediate retries kept failing, even though each waited several seconds for its read
timeout, because the retry again followed a close with no pause. A pause restored service.
The counts come from manual probe scripts; `probes/back-to-back.jsonl` records the failure.

### One client at a time

While one client is connected, a second connection is refused (`ECONNREFUSED`, after about 1 s).
The first session is unaffected (`probes/concurrent-client-*.jsonl`).

### Persistent connections

20 consecutive `ping()` calls, three runs of the hardware suite:

| Mode | Total | Per command |
|---|---|---|
| One connection each (default, includes the 20 ms pause) | 578-579 ms | about 29 ms |
| One `session()` (includes connect, greeting and one final pause) | 109-110 ms | about 5.5 ms |

The multi-line `help` reply is consumed completely on a reused connection, loopback works over
`open()`, and a second TCP connection is refused while the first is open. Recovery after a dropped
link is covered only by unit tests; it was not provoked on the hardware.

## First run

In `before-fix/`, 12 of 13 tests failed with read timeouts. Two causes: no pause before
reconnecting, and commands this firmware does not implement. No `SET` or `OUT` was sent in that run.

## Divergences from the driver and unit tests

| Assumption | Device | Action |
|---|---|---|
| The next connection can be opened right away | Not served | **Driver fixed**: `MaModule` waits 20 ms after each session |
| Identification, channel count and `COUNTER` commands exist | No reply on this unit | The driver checks `help` first and throws `UnsupportedCommandException`. Hardware tests skip them |
| Greeting without final period (unit test constant) | Ends with `.` | Unit test updated |
| `FakeTransport` "no data" message | Real transport reports a timeout | Fake updated |

Reply codes and formats of `SET`, `RESET`, `OUT`, `OUTPUTS`, `QUERY`, `PING` and `410` match the driver.

## Still open

* `COUNTER` (code `220`), `getPulseCount()` and the five identification/count methods are
  unverified on hardware.
* The automated `410` test is skipped on this unit; `410` was confirmed with the manual probe only.
* Only `open()` mode retries, and the driver never locks. Concurrent processes can be refused, including for the whole
  duration of a `pulse()`. Two processes can also still reconnect within the critical window.
* The 20 ms pause was measured on one unit and one network.
* Only `MaModule` applies the pause; code using `TcpTransport` directly must do it itself.
