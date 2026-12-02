# Known issues (Guarita protocol)

These are suspected protocol-level problems carried over from v1. They were
**not** changed in v2, because the byte sequences could not be verified
against hardware. Each item says where the behavior lives.

1. **Different read lengths for the access-code reply.** PC 3, 12, 13, 18,
   24, 29, 39 and 92 read it with `fgets(…, 12)` (up to 11 bytes). PC 61, 66
   and 93 use `fgets(…, 11)` (up to 10 bytes). The reply `Autorizado` is 10
   bytes, so if the device appends a line terminator, the 11-byte read
   consumes it in one case and leaves it in the buffer in the other,
   shifting the following read. (`GuaritaIP::lenientSession()` and
   `checkedSession()`.)

2. **Blocking read without an access code.** The lenient commands (see item
   1) always perform the 11-byte read, even when no access code is set and
   the device sends no greeting. The read then waits for the socket timeout.
   PC 61, 66 and 93 skip the read in that case.

3. **`fgets` stops at `0x0A`.** The binary replies are read with `fgets`,
   which also stops after a `\n` byte. A reply that contains the byte `0x0A`
   (for example a checksum or data byte) is cut short. This affects every
   fixed-length read.

4. **Replies are not validated.** PC 13, 18, 24, 39 and 92 read 1 byte
   (`fgets(…, 2)`) and ignore it. A rejected command is indistinguishable
   from success.

5. **`removeExtraByte()` is applied to different representations.** PC 93
   applies it to the hex string, as intended. PC 61 applies it to the raw
   binary string, where it only matches when the first two bytes are the
   ASCII characters `00`, so the 2.005y workaround never takes effect there.

6. **PC 61 offsets.** The version is taken with `substr(hex, 8, 17)`. An odd
   length (17) with an even-length hex string looks like a typo for 16. In
   practice the 10-byte read caps the length, so the result is the same.

7. **PC 66 returned different formats.** v1 returned a hex string with an
   access code and raw bytes without one. v2 always returns hex, but the
   meaning of the 6 bytes is undocumented here and the read (`fgets(…, 7)`)
   is unchanged.

8. **Read timeout.** v1 never called `stream_set_timeout`, so reads waited
   for PHP's `default_socket_timeout` (60 s). `TcpTransport` now applies the
   configured timeout (4 s by default) to reads as well. Bytes on the wire
   are unaffected.

9. **Access-code denial detection.** v1 compared the reply to `Autorizado`
   only in PC 61, 66 and 93, and silently ignored it elsewhere. v2 raises
   `AuthenticationException` whenever a code is set and the reply does not
   start with `Autorizado`. A device that answers differently (for example
   with a prefix) would now be treated as denied.
