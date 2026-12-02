# Display API

The current Laravel API is an **example implementation**: it renders weekday
and date examples for content IDs `0` and `1`, not layouts created in the CMS.
Display API keys must exist and be active in the application database; there is
currently no UI for creating or managing them. Full integration with managed
content and key lifecycle management is not yet available.

## Requests

Both endpoints accept GET and POST. Authenticate with `X-API-Key`, or with an
`API_KEY`/`api_key` POST field. Do not put keys in URLs or logs; use HTTPS.

- `GET|POST /api/display/current` accepts `CONTENT_ID`/`content_id`,
  `WIDTH`/`width`/`display_width`, `HEIGHT`/`height`/`display_height`, and
  `COLORS`/`colors`/`color_config`/`display_colors`. Colors are ordered and
  separated by `|`. It returns JSON containing `hash`, `response_id`, `width`,
  `height`, `format`, `size`, and `url`.
- `GET|POST /api/display/image` accepts `RESPONSE_ID`/`response_id` and
  returns the corresponding EPD2 body as `application/octet-stream`. It
  supports `If-None-Match` and can return `304 Not Modified`.

The example accepts dimensions up to 4000 × 4000 and the logical color names
`white`, `black`, `red`, and `yellow`; a single-color request must use `black`
or `red`. The display determines plane order. Missing or invalid keys return
`403`; malformed parameters return `400`; unknown content or response IDs
return `404`.

## EPD2 body

The five-byte header consists of unsigned big-endian width and height
(two bytes each), followed by the number of color planes (one byte). Each
ordered color plane is one bit per pixel, row-major and LSB-first. The body
length is `5 + ceil(width * height / 8) * colorCount` bytes. The format is
designed for streaming on memory-constrained display controllers.

The current example's `hash` is SHA-256 of the entire EPD2 body;
`response_id` identifies the requested example configuration. The approved
[project specification](../AI-INSTRUCTIONS.md) instead requires the future
managed-content integration to use a shared base-render hash across displays.
Do not treat the example's internal hash behavior as that final design.
