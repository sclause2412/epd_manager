# Display API

EPD Manager is an independent backend for displays from
[Auto E-Paper Display](https://github.com/sclause2412/auto_epaper_display).
Display communication and image transfer must follow the original project's
[HTTP interface](https://github.com/sclause2412/auto_epaper_display/blob/main/docs/EPD2-HTTP-INTERFACE.md)
and [EPD2 format specifications](https://github.com/sclause2412/auto_epaper_display/blob/main/docs/EPD2-SPECIFICATION.md);
its [backend documentation](https://github.com/sclause2412/auto_epaper_display/blob/main/docs/BACKEND.md)
also describes requirements for independent backends. The original backend is
only a display-testing example, not a complete or fully specification-compliant
implementation. EPD Manager does not adopt its implementation or its internal
API-key management, caching, or hash calculation. Those are governed by
EPD Manager's own requirements.

This page describes the current EPD Manager implementation and its limitations;
the protocol requirements describe the intended integration, not a claim that
all requirements are already implemented.

The API serves active managed content. Each content
has a permanent numeric content ID, visible on its detail page and in the setup
overview. The internal ULID remains the primary key. Identifiers remain reserved
after deletion; preserve the
`content_identifiers` table when backing up or restoring the application.
The identifier migration cannot be rolled back because that would discard
the reservation history.

## Connecting a test display

**Temporary testing only:** The only accepted API key is
`00000000000000000000000000000000` (32 zeros). It is publicly known and is
not a security measure. Anyone with this key can access every active content;
database keys and content assignments are not checked. Remove this test
authentication and restore database-backed authentication and content
authorization before final deployment. Do not expose a test instance to
untrusted networks.

After running the migrations, configure the display with the test key, the
numeric content ID, and the server's HTTPS base URL. Create and save a layout
first, and ensure the content's allowed dimensions match the display. For the
reference display, these are 800 × 480 with `black|red` planes. There is not
yet a web interface for key management.

The scheduler and persistent queue connection are needed for retries and cache
cleanup; see [installation and operations](installation.md#scheduler).

## Requests

Both endpoints accept GET and POST. Authenticate with `X-API-Key`, or with an
`API_KEY`/`api_key` POST field. Do not put keys in URLs or logs; use HTTPS.
These stateless API routes do not require a CSRF token for POST requests.

- `GET|POST /api/display/current` accepts `CONTENT_ID`/`content_id`,
  `WIDTH`/`width`/`display_width`, `HEIGHT`/`height`/`display_height`, and
  `COLORS`/`colors`/`color_config`/`display_colors`, plus optional
  `VERSION`/`version`. Colors are ordered and separated by `|`. `VERSION`
  accepts `1` or `2` and defaults to `1`. It returns JSON containing `hash`,
  `response_id`, `width`, `height`, `format`, `version`, `size`, and `url`.
- `GET|POST /api/display/image` accepts `RESPONSE_ID`/`response_id` and
  returns the corresponding EPD2 body as `application/octet-stream`. It
  supports `If-None-Match` and can return `304 Not Modified`.

Dimensions must be positive, no larger than 4000 × 4000, and compatible with
the content's configured ranges and rotation. Recognized logical colors are
`white`, `black`, `red`, and `yellow`. Unknown names retain an empty plane and
are logged without the secret key. Missing or invalid keys return `403`;
malformed or incompatible parameters return `400`; unknown or inactive
content and unknown response IDs return `404`. Invalid attempts are counted up
to 20 per IP per minute; excess attempts still return `403`, and a burst is
logged. The valid test key remains usable. Per-key limits and key usage
tracking are disabled while database authentication is bypassed. These
counters do not protect the network from request flooding.

## EPD2 body

V1 starts with a five-byte header containing unsigned big-endian width and
height (two bytes each), followed by the number of color planes (one byte).
Each ordered color plane is one bit per pixel, row-major and LSB-first. Its
body length is `5 + ceil(width * height / 8) * colorCount` bytes.

V2 starts with `EPD2`, a version byte `02`, unsigned big-endian width and
height, and the number of color planes. It is followed by one independently
block-encoded plane record per color. Each record contains a four-byte
big-endian payload length and a payload decoded to
`ceil(width * height / 8)` plane bytes. V2 supports literal, repeat, copy,
and zero-run blocks and must not be decoded using the V1 size formula.

Both `hash` and `response_id` are SHA-256 of the entire EPD2 body, including
its header. Byte-identical EPD2 bodies have the same response ID and share one
stored file, even when requested by different contents. A changed body gets a
new response ID. Previously issued IDs keep delivering their original bytes
until normal expiry, deactivation, or deletion; they never deliver a newer body.

Display variants are rendered on demand and shared when all effective inputs
match. Requests for the same missing variant wait up to 30 seconds; a timeout
does not cancel the rendering already in progress. Variants are removed after
10 days without access, on deactivation, or on deletion.
Failed renders retain the last successful base and variants.
Image computation runs outside database transactions. Each display calculation
freezes stand X, including settings, resolved data, and layers. Concurrent edits
do not cancel it: it finishes and publishes its own immutable transfer without
overwriting newer base metadata. New requests use the newer saved stand.
Short publication transactions still reject inactive or deleted content.
Layout saving does not wait for image computation.
The variant is cached only after successful publication, not when rendering starts.
Base renders are serialized by a per-content cache lock; identical display requests
continue to share the existing per-variant cache lock.
Display requests use the existing webserver workers and wait synchronously for
their image; no separate server-side worker pool is required.

Code 128, EAN-8, and EAN-13 barcodes are generated at the actual display
resolution, with integer module widths, proportional labels, white quiet zones,
and nearest-palette colors without dithering or interpolation. Their positions,
anchors, rotations, visibility, and front/back ordering are preserved. Normal
layers are scaled and palette-reduced before the next barcode is inserted;
foreground normal layers can still cover a barcode.
Already palette-mapped barcode layers are composited directly, without another
full-display palette pass per code. Normal layers retain their compositing and
dithering behavior.
Labels at one-pixel module width retain the 5-by-8 bitmap font. At module widths
of two pixels or more, labels use the bundled Cousine monospace font.
Label size depends only on module width, with glyphs fitted to their digit slots,
never on element height. Insufficient height can leave no room for data bars or
clip the label; increase element height or hide the text in that case.
A neutral black-on-white text mask is thresholded at
50% coverage before drawing solid foreground pixels; no antialiasing shades reach
the output. Bars and labels
use the same foreground color, mapped once to the nearest display color before
rendering; palette reduction cannot introduce a different label color.
Barcode variants have a separate composition cache identity, so transfers
cached before display-resolution composition or hybrid labels are not reused.

Successful base renders also store a private `.layers.json` snapshot beside
the code-free PNG. It contains barcode configuration and transparent normal
layers, so scheduled content does not mix a saved base render with newer layout
or external data. Missing snapshots are rebuilt on the next display request;
invalid snapshots fail explicitly. These files are published and removed with
their base render. Barcode-only changes select new version-keyed variants after
a successful base render; previously issued transfers remain available.

QR codes also use sharp display-resolution composition and preserve element
ordering. The editor's Final preview can simulate one admin-managed display
profile without an API request or a physical display; see
[display simulation](content-rendering.md#final-preview-and-display-simulation).
Weather, calendar, news, and chart elements are not available for base rendering.
Automatic scheduled rendering is not implemented: scheduled content uses its
last successful base rendering, or renders once on its first request if none
exists. A manual base render can update it.
