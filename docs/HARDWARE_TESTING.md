# Hardware tests (Comm5)

The `hardware` suite talks to a real Comm5 MA module. It is not part of `composer test`
(which runs only the `unit` suite and is what CI should use). There are no Guarita hardware tests.

## Safety rule

Module outputs may drive real loads (locks, gates, lighting). **No test actuates an output
that is not listed in `PORTUNUS_COMM5_TEST_OUTPUTS`.** List only outputs that are safe to switch.

- If the variable is empty or unset, tests that change outputs are skipped.
- Those tests save the output states before running and restore the listed outputs afterwards,
  also when a test fails. Killing the process (Ctrl+C, `kill`) skips the restore.
- `OUT` (`setOutputStates()`) writes all outputs at once. The test copies the current bits of
  unlisted outputs. Do not let another client change outputs while the suite runs.
- One test sends `SET` to an output number one above the module's output count, expecting
  `410 Bad pin`. It runs even without `PORTUNUS_COMM5_TEST_OUTPUTS`, but only if the module
  implements `OUTPUTCOUNT`.

Persistent-connection tests print the time of 20 commands with and without `session()`.

## Firmware differences

Tests for commands that the module's `help` does not list (`supportsCommand()`) are skipped. On the tested
MA-5100-2 these are the identification commands, the channel counts and `COUNTER`, so the
`410 Bad pin` test (which needs `OUTPUTCOUNT` to pick a nonexistent output safely) is skipped too.

The module serves one TCP client at a time: stop other clients before running the suite.

## Running

```bash
PORTUNUS_COMM5_HOST=192.168.0.103 \
PORTUNUS_COMM5_TEST_OUTPUTS=7,8 \
PORTUNUS_COMM5_LOOPBACK=8:8 \
PORTUNUS_RECORD_DIR=/tmp/comm5-recordings \
composer test:hardware
```

| Variable | Meaning |
|---|---|
| `PORTUNUS_COMM5_HOST` | Module address. All hardware tests are skipped without it. |
| `PORTUNUS_COMM5_PORT` | TCP port, default `5000`. |
| `PORTUNUS_COMM5_TEST_OUTPUTS` | Comma-separated outputs that may be actuated, e.g. `7,8`. |
| `PORTUNUS_COMM5_LOOPBACK` | Optional `output:input` pairs that are physically wired, e.g. `8:8`. The output must also be listed above. |
| `PORTUNUS_RECORD_DIR` | Optional. Each test records its traffic to `<dir>/<testName>.jsonl` (appended). |

## Loopback

A loopback is a wire that lets an output drive an input, so a test can check that switching
the relay is seen by `QUERY` and counted by `COUNTER`.

Setup used for validation on an MA-5100-2 (8 inputs, 8 relay outputs), powered from the
module's own DC terminal: DC+ → relay 8 → INPUT 8 pin, and DC− → REF 8 pin.

> Check the Comm5 installation manual for the correct wiring between a relay contact and an
> input on your model and power source before connecting anything.

### MA-5100 input DIP switches

The firmware only reads an input when **both** of its DIP switches (`5~24V` and `Ref. local`)
are ON. With `Ref. local` OFF the input LED lights up, but `QUERY` returns `0000`.
