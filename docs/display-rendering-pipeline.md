# Display Rendering Pipeline

The **target pipeline** according to the
[specification](../AI-INSTRUCTIONS.md#11-rendering-architecture-pipeline-caching-and-errors).
**Orange / TODO** marks steps that are not yet implemented; external images
and display-resolution barcodes are already supported.

The pipeline is split into six diagrams for readability in print and PDF.
Numbered continuation nodes refer to the sections below; diagram 3 is a
subroutine of diagram 2, and diagram 6 is a subroutine of diagram 5.

## 1. Entry points

```mermaid
flowchart TD
    REQ(["Display request"])
    CHECK["Validate request and access"]
    MODE{"Live mode or<br/>no valid base render?"}
    TIMER(["Scheduled interval reached · TODO"])
    DUE{"Content active and<br/>rendering due?"}
    DATA(["Continue in 2 · Resolve data"])
    VARIANT(["Continue in 5 · Display variant"])
    STOP(["End"])

    REQ --> CHECK --> MODE
    MODE -->|Yes| DATA
    MODE -->|No · Scheduled with existing base| VARIANT
    TIMER --> DUE
    DUE -->|Yes| DATA
    DUE -->|No| STOP

    classDef pending fill:#fff3cd,stroke:#b7791f,color:#663c00
    class TIMER pending
```

Request validation includes access, active content and compatible display
parameters. Scheduled rendering updates only the base render, not display
variants.

## 2. Resolve layout and effective data

```mermaid
flowchart TD
    START(["From 1 · Base render needs checking"])
    LOAD["Load layout and active elements"]
    INTERNAL["Internal elements:<br/>resolve local content and date/time"]
    EXTERNAL[["External-data elements:<br/>resolve through diagram 3"]]
    CODES["QR/barcodes:<br/>retain data and placement for cache identity;<br/>changes trigger rendering"]
    INPUT["Combine all effective inputs"]
    BASE(["Continue in 4 · Base-render cache"])

    START --> LOAD
    LOAD --> INTERNAL --> INPUT
    LOAD --> EXTERNAL --> INPUT
    LOAD --> CODES --> INPUT
    INPUT --> BASE
```

The branches represent element categories, not mutually exclusive choices.
Combine the results of all active elements. Effective inputs include layout,
resolved values, image contents, rotation and code data. QR/barcodes are not
painted into the normal base image.

**QR/barcode data and placement are cache-relevant even before codes are
placed.** Changing only these inputs triggers base rendering and changes the
internal content hash even if the base pixels stay identical. After successful
rendering, derived variants are invalidated and regenerated on demand.

## 3. Shared external-data cache

```mermaid
flowchart TD
    START(["Called from 2 · External data needed"])
    VALID{"Source cache valid?"}
    FETCH["Refresh source under a lock"]
    OK{"Fetch successful?"}
    UPDATE["Update source cache"]
    FALLBACK["Use last-good data or<br/>source-specific empty values;<br/>log the error"]
    RETURN(["Return resolved data to 2"])

    START --> VALID
    VALID -->|Hit| RETURN
    VALID -->|Miss / expired| FETCH --> OK
    OK -->|Yes| UPDATE --> RETURN
    OK -->|No| FALLBACK --> RETURN
```

Sources are fetched lazily when base rendering needs their data, not by a
dedicated fetch timer. Refresh failure does not block the rest of the content.
External images are implemented; other external-data elements remain pending.

## 4. Base-render cache and invalidation

```mermaid
flowchart TD
    START(["From 2 · Effective inputs resolved"])
    SAME{"Inputs unchanged and<br/>base render available?"}
    RENDER["Render normal elements without QR/barcodes<br/>at logical base resolution"]
    OK{"Rendering successful?"}
    HASH{"Internal content<br/>hash changed?"}
    KEEP["Keep base render and variants"]
    PUBLISH["Publish base render;<br/>invalidate all derived variants/EPD files"]
    PREVIEW["Update overview preview<br/>with QR/barcodes · TODO"]
    FAILED["Keep last-good base and variants;<br/>log error, retry and notify"]
    REQUEST{"Display request pending?"}
    NEXT(["Continue in 5 · Display variant"])
    STOP(["End"])

    START --> SAME
    SAME -->|Yes · Cache hit| KEEP
    SAME -->|No| RENDER --> OK
    OK -->|Yes| HASH
    OK -->|No| FAILED --> STOP
    HASH -->|No| KEEP
    HASH -->|Yes| PUBLISH
    KEEP --> REQUEST
    PUBLISH --> PREVIEW --> REQUEST
    REQUEST -->|Yes| NEXT
    REQUEST -->|No · Scheduled rendering| STOP

    classDef pending fill:#fff3cd,stroke:#b7791f,color:#663c00
    class PREVIEW pending
```

The internal content hash covers base pixels, content rotation, normal layer
composition around barcodes, and separately retained QR/barcode data and placement. Only a changed hash after
successful rendering invalidates derived output. A failed render retains the
last-good base, preview and variants.

**The base render contains no QR/barcodes; the target overview preview does.**
The overview preview is a separate, unrotated composition of the last
successful base render and its QR/barcodes. It must not replace the code-free
base image used by the display pipeline. The editor preview already includes
codes; adding them to the overview preview is not yet implemented.
Successful base renders also publish a private `.layers.json` companion
containing transparent element layers, per-element color policies and barcode
configuration. Display
variants use this snapshot, not a newer layout or freshly resolved external
data. The companion is replaced and removed with its base render.

## 5. Display-variant cache and delivery

```mermaid
flowchart TD
    START(["From 1 or 4 · Display request"])
    KEY["Determine variant identity"]
    HIT{"Valid variant cached?"}
    GENERATE[["Generate or wait under a lock:<br/>output pipeline in diagram 6"]]
    META["Return body hash as hash and response_id;<br/>update cache access timestamp"]
    IMAGE{"Display needs image?"}
    BODY["Serve cached EPD2 by body-hash response_id;<br/>304 if If-None-Match matches"]
    STOP(["End"])

    START --> KEY --> HIT
    HIT -->|Hit| META
    HIT -->|Miss| GENERATE
    GENERATE -->|Variant ready| META
    META --> IMAGE
    IMAGE -->|Yes · Image request| BODY
    IMAGE -->|No · Hash unchanged| STOP
```

Variant identity includes content hash, dimensions, rotation, palette, scaling,
element dithering policies and output format. Identical effective inputs share one variant
across displays. Byte-identical EPD2 bodies are also stored once and referenced
by their body hash, including when different content records produce the same
bytes.

Only one request generates a missing variant; concurrent requests wait and
reuse its result. A wait exceeding 30 seconds returns a temporary error without
cancelling ongoing generation. Generation failures return a temporary error,
use High-queue retries and retain the base render.

## 6. Generate display output

```mermaid
flowchart TD
    START(["Called from 5 · Generate missing variant"])
    SCALE["Transform dimensions to content orientation;<br/>scale proportionally and center"]
    PALETTE["Composite transparency;<br/>reduce palette and apply dithering"]
    BARCODE["Insert barcodes at display resolution;<br/>preserve normal foreground layers"]
    QR["Insert QR codes<br/>at display resolution"]
    ENCODE["Rotate during EPD2 encoding;<br/>generate header and color planes"]
    STORE["Store EPD2 once by body hash;<br/>use hash as response_id"]
    RETURN(["Return cached variant to 5"])

    START --> SCALE --> PALETTE --> BARCODE --> QR --> ENCODE --> STORE --> RETURN

```

Transparency is composited before palette reduction, using the visible
element's dithering policy. Text, date/time and icons default to Off and retain
an exactly available foreground color; shape outlines and lines always use
the nearest color without dithering. Fills and images default to Blue Noise;
other selectable methods are Off, Floyd–Steinberg, 4×4 Bayer, Atkinson,
Jarvis and Stucki. Images may be limited to a chosen nearest display color plus
the display background. The old content-wide setting is ignored.

Barcodes use integer module sizes without interpolation or dithering.
Their colors map to the display palette, and composition preserves the
original element stacking order. Content rotation applies only during EPD2
encoding. The API image hash is **SHA-256 of the entire EPD2 body**, including
the header, not the internal content hash. Output errors, including size-limit
failures, follow the error handling described in section 5.

## Final-preview inspection

Final preview exposes the original image with codes, the code-free base image,
the scaled normal image, its palette/dithering reduction, and the final
composite. The five sections are initially expanded; their visibility is
remembered only in the current login session.

An editor selects exactly one admin-managed display profile (physical
dimensions and ordered logical colors, background first), then explicitly
starts simulation. The same scaler, palette mapping/dithering and sharp
QR/barcode composer used for EPD2 output produce the preview pixels. The
simulation remains in content orientation; rotation is still an encoding step.
For interleaved codes and normal layers, composition preserves the saved layer
order; the code-free reduction is shown separately for comparison.

The original and base images share frozen resolved inputs from the saved layout
or unsaved draft. These images, transparent layers/code configuration, and
simulation PNGs are kept privately in the user-bound preview cache for 10 minutes.
There are no persistent resize/reduction/composite PNG files. Simulation neither
publishes base/variant files nor acquires display/base rendering locks.
See [Final preview and display simulation](content-rendering.md#final-preview-and-display-simulation).

## Cache rules

- **Source cache:** refreshed lazily, not by a dedicated fetch timer.
  Default TTL: weather/images 60 min, news 15 min, calendars/charts 30 min.
- **Base-render cache:** changed inputs trigger evaluation of a new result;
  only a **changed content hash after successful rendering** invalidates
  variants.
- **Variant/EPD cache:** reusable across displays; removed after
  **10 days without access**, on deactivation or when the content hash changes.

## Current implementation gaps

Automatic scheduled rendering, QR/barcode composition in overview previews,
and external elements other than images are not yet
implemented.

For details on the current implementation, see
[Display API](display-api.md) and [Content and rendering](content-rendering.md).
