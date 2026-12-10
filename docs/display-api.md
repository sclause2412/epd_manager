# Display API

EPD Manager is an independent backend for displays from
[Auto E-Paper Display](https://github.com/sclause2412/auto_epaper_display).
Display communication and image transfer follow its
[HTTP interface](https://github.com/sclause2412/auto_epaper_display/blob/main/docs/EPD2-HTTP-INTERFACE.md)
and [EPD2 specifications](https://github.com/sclause2412/auto_epaper_display/blob/main/docs/EPD2-SPECIFICATION.md);
its [backend documentation](https://github.com/sclause2412/auto_epaper_display/blob/main/docs/BACKEND.md)
also describes independent backends. Internal API-key management, caching and
hashing follow EPD Manager's own requirements.

This page describes the [project specification](../AI-INSTRUCTIONS.md).
**TODO** marks behavior not yet implemented.

The API serves active managed content. Each content has a permanent numeric
content ID, visible in the content and setup overviews. Its internal
ULID remains the primary key. Identifiers remain reserved after deletion;
preserve the `content_identifiers` table when backing up or restoring the
application.

## Connecting a test display

**Temporary testing only:** The only currently accepted API key is
`00000000000000000000000000000000` (32 zeros). It is publicly known and is
not a security measure. Anyone with this key can access every active content;
database keys and content assignments are not checked. **TODO:** remove this
test authentication and restore database-backed authentication and content
authorization before deployment. Do not expose a test instance to untrusted
networks.

After running the migrations, configure the display with the test key, numeric
content ID and server HTTPS base URL. Create and save a layout first. For the
reference display, the dimensions are 800 × 480 with `black|red` planes. There
is not yet a web interface for key management. The scheduler and persistent
queue connection are needed for retries and cache cleanup; see
[installation and operations](installation.md#scheduler).

## Requests

Both endpoints accept GET and POST. Authenticate with `X-API-Key`, or with an
`API_KEY`/`api_key` POST field. Do not put keys in URLs or logs; use HTTPS.
These stateless API routes do not require a CSRF token for POST requests.

- `GET|POST /api/display/current` accepts `CONTENT_ID`/`content_id`,
  `WIDTH`/`width`/`display_width`, `HEIGHT`/`height`/`display_height`, and
  `COLORS`/`colors`/`color_config`/`display_colors`, plus optional
  `VERSION`/`version`. Color-plane names are ordered and separated by `|`.
  `VERSION` accepts `1` or `2` and defaults to `1`. The response contains
  `hash`, `response_id`, `width`, `height`, `format`, `version`, `size`, and
  `url`.
- `GET|POST /api/display/image` accepts `RESPONSE_ID`/`response_id` and
  returns the corresponding EPD2 body as `application/octet-stream`. It
  supports `If-None-Match` and can return `304 Not Modified`.

Display dimensions must exactly match the content dimensions in
content orientation: swap physical width and height at 90° or 270°. The
display must request every selected content color by name; white is implicit.
Map colors by name into the requested plane order. Additional planes are
allowed and remain empty. Reject incompatible dimensions or missing colors.
For content colors `black, red`, `red|black` and `black|red|yellow` are
compatible; `black|yellow` and `black` are not.

Missing or invalid keys return `403`; malformed or incompatible
parameters return `400`; unknown or inactive content and unknown response IDs
return `404`. Return `404` also when no finished render compatible
with the display request is available after rendering. Invalid attempts are
counted up to 20 per IP per minute; excess
attempts still return `403`, and a burst is logged. The valid test key remains
usable. Per-key limits and key usage tracking are disabled while database
authentication is bypassed. These counters do not protect the network from
request flooding.

## EPD2 body

V1 starts with a five-byte header containing unsigned big-endian width and
height (two bytes each), followed by the number of color planes (one byte).
Each ordered color plane is one bit per pixel, row-major and LSB-first. Its
body length is `5 + ceil(width * height / 8) * colorCount` bytes.

V2 starts with `EPD2`, a version byte `02`, unsigned big-endian width and
height, and the number of color planes. It is followed by one independently
block-encoded plane record per color. Each record contains a four-byte
big-endian payload length and a payload decoded to
`ceil(width * height / 8)` plane bytes. V2 supports literal, repeat, copy and
zero-run blocks and must not be decoded using the V1 size formula. White is
represented by an unset bit in every plane.

Both `hash` and `response_id` are SHA-256 of the entire EPD2 body, including
its header. Byte-identical bodies share one stored file. A changed body gets a
new response ID; previously issued IDs keep delivering their original bytes
until normal expiry, deactivation or deletion.

## Rendering and cache lifecycle

A single finished, unrotated content image includes all elements and
uses the fixed content palette. Display requests encode it in the requested
plane order and EPD2 version, rotating during encoding. Scheduled rendering
does not pre-generate EPD2.

On a display request:

1. Check freshness according to live or scheduled mode. In live mode, changed
   effective inputs require a new finished render. Scheduled content uses the
   last successful render until its update is due; if none exists, render it.
2. Reuse a valid finished image. If it is missing or stale, render it.
   if rendering fails, immediately use the last-good image if its dimensions,
   rotation and palette make it compatible with the request; return `404`
   if no compatible finished image exists. Do not treat failed inputs as
   successfully rendered.
3. Reuse a valid EPD2 transfer for the finished render, plane mapping/order and
   format version. If it is missing or stale, encode the finished image.
   A different plane order or EPD2 version does not rerender or
   redither the image. For a last-good fallback, encode or reuse the transfer
   using that image's own settings.

Requests for the same missing variant wait up to 30 seconds; a timeout does not
cancel ongoing generation. EPD2 variants expire after 10 days without access,
on deactivation or on deletion. A new successful render selects new variants
but does not delete previously issued transfers. Byte-identical EPD2 bodies
are stored once and deleted only when unreferenced. Failed renders retain the
last successful render and transfers.
Log, retry and notify for render failures even if last-good delivery succeeds;
no separate log entry for fallback delivery is needed.

Image computation runs outside database row locks. A display calculation
freezes its settings and resolved data; concurrent edits do not cancel it or
let it overwrite newer metadata. Deactivation and deletion prevent publication
and delivery. Layout saving does not wait for image computation. Requests use
existing webserver workers and wait synchronously; retries use the high queue.

See [Content and rendering](content-rendering.md) and the
[pipeline diagrams](display-rendering-pipeline.md).
