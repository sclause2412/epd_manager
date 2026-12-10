# Display rendering pipeline

These diagrams describe the pipeline in the
[project specification](../AI-INSTRUCTIONS.md#11-rendering-architecture-pipeline-caching-and-errors).
See
[Content and rendering](content-rendering.md) and [Display API](display-api.md)
for details.

## 1. Entry points and freshness

```mermaid
flowchart TD
    subgraph ENTRIES["Entry points"]
        direction LR
        REQUEST(["Display request"])
        TIMER(["Scheduled interval reached"])
        MANUAL(["Admin manual render · TODO"])
    end

    CHECK["Authenticate; check active content,<br/>dimensions and required colors"]
    MODE{"Live, scheduled update due,<br/>or no finished render?"}
    DUE{"Content active and due?"}
    RESOLVE(["Continue in 2 · Resolve and render"])
    OUTPUT(["Continue in 4 · Check image and deliver"])
    STOP(["End"])

    REQUEST --> CHECK --> MODE
    MODE -->|Yes| RESOLVE
    MODE -->|Scheduled, not due and render available| OUTPUT
    TIMER --> DUE
    DUE -->|Yes| RESOLVE
    DUE -->|No| STOP
    MANUAL --> RESOLVE

    classDef entry fill:#dbeafe,stroke:#1d4ed8,color:#1e3a8a
    classDef pending fill:#fff3cd,stroke:#b7791f,color:#663c00
    class REQUEST,TIMER entry
    class MANUAL pending
```

In live mode, resolve effective inputs before deciding whether a render can be
reused. Scheduled content uses its last successful render until its update is
due; if no render exists, a display request renders it. A scheduled or manual
render does not generate an EPD2 transfer. **TODO:** expose manual rendering
to administrators in the administration interface.

## 2. Resolve and render

```mermaid
flowchart TD
    START(["From 1 · Render needs checking"])
    INPUT["Load layout, fixed dimensions, palette<br/>and enabled elements"]
    DATA[["Resolve data and images<br/>using source cache · See 3"]]
    HIT{"Effective inputs unchanged<br/>and finished render available?"}
    RENDER["Draw elements in order at content resolution;<br/>reduce and dither per element;<br/>draw sharp QR/barcodes"]
    OK{"Render successful?"}
    PUBLISH["Publish finished image and content hash"]
    KEEP["Reuse finished image"]
    FAILED["Retain last-good image and transfers;<br/>log, retry and notify"]
    REQUEST{"Display request pending?"}
    NEXT(["Continue in 4 · Check image and deliver"])
    STOP(["End"])

    START --> INPUT --> DATA --> HIT
    HIT -->|Yes| KEEP
    HIT -->|No| RENDER --> OK
    OK -->|Yes| PUBLISH
    OK -->|No| FAILED --> REQUEST
    KEEP --> REQUEST
    PUBLISH --> REQUEST
    REQUEST -->|Yes| NEXT
    REQUEST -->|No| STOP
```

One unrotated, finished image includes QR/barcodes in their original
element order and uses the content's fixed palette, white background and binary
transparency. Element images may be resized or cropped before placement.
Intermediate element layers use their clipped content bounds rather than a
full-size canvas. Dithering retains content-relative coordinates; error
diffusion uses the element's opaque-pixel mask to preserve transparency and
prevent errors from crossing element boundaries. Font measurements are reused
within a render, and each display palette caches up to 32,768 RGB matches.

The full-resolution image is retained for EPD2. Failed rendering retains the
previous successful image and transfers. The internal content hash
covers finished pixels, dimensions, palette and rotation; a code change
affecting pixels changes the hash.
The indexed pixel buffer is maintained as elements are composited, so a new
render can hash the final indices without decoding and scanning the PNG again.
Display-preview cache entries retain the resulting hash alongside the PNG.

After a render failure, use the last-good image immediately if its
dimensions, rotation and palette make it compatible with the request.
Reuse or encode its EPD2 transfer using its own settings. Return 404 if no
compatible finished image exists. The failure remains logged, retryable and
subject to notifications even when fallback succeeds; fallback delivery needs
no separate log entry.

## 3. Shared external-data cache

```mermaid
flowchart TD
    START(["Called from 2 · External data needed"])
    VALID{"Source cache valid?"}
    FETCH["Refresh source under a lock"]
    OK{"Fetch successful?"}
    UPDATE["Update source cache"]
    FALLBACK["Use last-good data or source-specific<br/>empty values; log the error"]
    RETURN(["Return resolved data to 2"])

    START --> VALID
    VALID -->|Hit| RETURN
    VALID -->|Miss or expired| FETCH --> OK
    OK -->|Yes| UPDATE --> RETURN
    OK -->|No| FALLBACK --> RETURN
```

Sources are fetched lazily when rendering needs them, not by a dedicated fetch
timer. Default TTLs are 60 minutes for weather and images, 15 minutes for
news, and 30 minutes for calendars and charts. External images are implemented;
**TODO:** weather, news, calendar and chart data.

## 4. EPD2 cache and delivery

```mermaid
flowchart TD
    START(["From 1 or 2 · Compatible display request"])
    AVAILABLE{"Compatible finished image<br/>available?"}
    ERROR["Return 404"]
    MAP["Map content colors by name;<br/>leave extra display planes empty"]
    KEY["Identify transfer by finished render,<br/>plane mapping/order and format version"]
    HIT{"Valid EPD2 transfer cached?"}
    ENCODE["Encode existing finished image in requested<br/>plane order and version; rotate during encoding"]
    STORE["Store EPD2 by body hash"]
    META["Return body hash as hash and response_id"]
    IMAGE{"Display requests image?"}
    BODY["Serve immutable EPD2; 304 for matching If-None-Match"]
    STOP(["End"])

    START --> AVAILABLE
    AVAILABLE -->|Yes| MAP --> KEY --> HIT
    AVAILABLE -->|No| ERROR
    HIT -->|Yes| META
    HIT -->|No| ENCODE --> STORE --> META
    META --> IMAGE
    IMAGE -->|Yes| BODY
    IMAGE -->|No| STOP
```

Use the finished image directly for encoding. If only plane order or
EPD2 version differs, reuse the finished image and generate or reuse the
corresponding transfer without rerendering or redithering. V1 and V2 are
generated only on request, never pre-generated by scheduled or manual renders.
The encoder maps each finished PNG palette index directly to a display plane;
it does not reclassify the pixel's RGB color.

The API hash and `response_id` are SHA-256 of the entire EPD2 body, including
its header. Byte-identical bodies are stored once. New renders select transfers
by their new content hash; previously issued immutable transfers remain
fetchable until their 10-day inactivity expiry or content deactivation/deletion.
Files are deleted only when unreferenced.

One request generates a missing variant under a lock; concurrent requests wait
up to 30 seconds and reuse it. A timeout does not cancel generation. EPD2
cache hits are validated and refreshed without re-reading the same transfer.
Generation failures return a temporary error, use High-queue retries and retain
the last successful render and transfers. A failed content render instead uses
a compatible last-good result immediately as described in section 2.
Never hold a content row lock during rendering or encoding.
An in-flight frozen snapshot may finish without replacing newer content metadata;
deactivation and deletion prevent publication and delivery.

## 5. Editor previews

```mermaid
flowchart TD
    EDIT(["Editor · saved or unsaved layout"])
    PREVIEW["Preview · true color, no border"]
    BORDER["Preview with border · true color"]
    FINAL["Display Preview · fixed palette and dithering"]
    SMALL["Show preview in editor at reduced browser size"]
    MODAL["Click to view original pixel size in modal"]

    EDIT -->|Explicit action| PREVIEW
    EDIT -->|Explicit action| BORDER
    EDIT -->|Explicit action| FINAL
    PREVIEW --> SMALL
    BORDER --> SMALL
    FINAL --> SMALL
    SMALL --> MODAL
```

Display Preview stays in the editor and uses the same fixed-palette
rendering as display output. All three previews are rendered at full,
unrotated content resolution and can be opened at original size. Preview
actions are explicit, use current inputs including unsaved edits, and do not
publish a finished render or EPD2 transfer.

Saving a layout separately queues a display preview for the content overview.
It is resized proportionally to at most 100 × 100 pixels and is never used for
display output. Failed preview generation retains the previous overview image.
