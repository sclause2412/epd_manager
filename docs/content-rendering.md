# Content and rendering

This page describes the
[specification](../AI-INSTRUCTIONS.md#10-content-elements-and-formatting).
**TODO** marks behavior that is not yet implemented.

The editor supports text, date/time, shapes, images, Lucide icons, QR codes and
barcodes. **TODO:** weather, calendar, news and chart elements.
Until implemented, these elements render a labeled placeholder in all previews
and display output. Its checkerboard background alternates white and the
assigned non-white color closest to black; white text appears on a solid area
of that dark color.
**TODO:** Remove the placeholder implementation once all four elements are
implemented to keep the codebase lean.

## Content dimensions and colors

The migrations define a logical-color table, content-color assignments
and storage for finished-render metadata. The development seeders add black,
white and red. **TODO:** cover the integrated behavior and MariaDB migration
path with tests.

Content creation requires fixed unrotated width and height and a selection of
non-white colors from the global logical color table; these can be adjusted in
content settings. White is
implicit. Editor element color selectors offer only the content's colors and
white. The background is always white. Global colors have protocol names and reference HEX
values; changing a reference value must affect subsequent rendering and cache
identity. Preserve logical color identity even if two colors have identical
reference values.

Displays must match the content dimensions after accounting for
rotation and must request every content color by name. Additional display
planes are allowed and remain empty. White is implicit in EPD2 and is not
counted as a content color plane. See [Display API](display-api.md#requests).

## Finished rendering

Resolve the layout and effective data, then render all enabled
elements directly at the fixed content resolution in front/back order. Reduce
and dither applicable elements against the content palette as they are drawn.
Draw QR/barcodes sharply in the same pass, without dithering. A single finished
unrotated image includes all elements and is used for EPD2 encoding.

Element image fitting, cropping, resizing and rotation remain supported. Use
binary transparency: fully transparent source pixels remain transparent; pixels
with less than 100% transparency become opaque. There is no partial element
opacity.

Saving a layout queues a separate display preview, including codes, for the
overview. The preview is proportionally resized to at most 100 × 100 pixels;
interpolation may introduce additional colors. It is not used for EPD2.
Until generation succeeds, the overview keeps its previous image or a
placeholder. Scheduled and display renders do not update this preview.

Scheduled rendering creates the finished image automatically when due.
EPD2 transfers are generated only on display requests. **TODO:** add manual
rendering to the administration interface.

Live content checks effective inputs before reusing a render. Scheduled content
uses the last successful render until its scheduled update is due; a display
request renders it if none exists. External images use a 60-minute cache and
last-good fallback.

The internal content hash covers finished pixels, dimensions, palette
and rotation. A code change that changes pixels changes the hash. A failed
render retains the last successful image and its transfers. New renders select
new transfers without deleting previously issued immutable transfers; those
expire after 10 days without access or on content deactivation/deletion.
If rendering fails on a display request, immediately use a
compatible last-good image. Return 404 if no finished image compatible with
the request exists. Failures remain logged, retryable and subject to
notifications; fallback delivery needs no separate log entry.

Rendering and encoding run outside content database row locks. A display
calculation freezes its inputs, can complete despite later edits, and must not
replace newer content metadata. Platform saves and editor previews do not wait
for display rendering locks. Display requests use existing webserver workers;
there is no separate worker pool.

See the [pipeline diagrams](display-rendering-pipeline.md).

Content rendering uses project-owned `RasterPainter` and `RasterImage`
contracts, Intervention Image and GD. GD with FreeType is required. Managed
fonts include Lato, Tinos and Cousine, with regular, bold, italic and
bold-italic variants and SIL Open Font Licenses.

## Element colors and dithering

Text, date/time and icons default to dithering Off; an available foreground
color is preserved even if dithering is enabled. Shape outlines and lines do
not dither. Shape fills, gradients and images default to Blue Noise. Applicable
elements can select Off, Blue Noise, Floyd–Steinberg, 4×4 Bayer, Atkinson,
Jarvis or Stucki.

Image colors and generated intermediate colors such as gradients
are reduced against the content palette and white using CIELAB and Delta E
2000. Images may instead use one selected content color or white together
with white. Element-level color settings are restricted to content colors and
white; free source-image colors remain valid inputs to reduction.

## Editor previews

The editor provides three explicit actions in the same view:

- **Preview:** true-color layout without borders.
- **Preview with border:** true-color layout with borders.
- **Display Preview:** simulated display output using the fixed content palette
  and per-element dithering, including QR/barcodes.

All three render at full, unrotated content resolution and may be displayed
smaller in the browser. Clicking a preview opens it at original pixel size in a
modal. They use current editor inputs, including unsaved edits, and do not
publish a saved render or EPD2 transfer. Preview generation remains explicit;
stale previews require another action. Saving an existing layout does not
require a current preview; when saving encounters a conflict, the dialog offers
Save as New to users with Create permission and requires a current successful
preview.

Preview with border adds black 2-pixel element bounds. Circles, polygons and
stars also show a red circumellipse; stars show their inner-radius ellipse in
green. These guides do not appear in the display output.

## Shapes

Lines, rectangles, ellipses, regular polygons and stars support configurable
outlines. Closed shapes can be unfilled, solid, or use a two-color linear or
radial gradient. A zero-width outline is removed, making a line invisible.
Linear gradients use an angle; radial gradients use a center as percentages of
the element dimensions. Polygon corners, star points and the star's
inner-to-outer radius ratio are configurable. Lines have round caps and joins;
strokes fit within element bounds.

Select outline, fill and gradient endpoint colors only from the
content palette and white.

## Images

Image elements accept an upload or a direct public HTTP(S) image URL. Choose
fill, contain, cover or none, and set alignment except for fill. Uploads are
stored privately for their content; content copies receive independent files.
External images use the last successful image with a warning if refresh fails.
Missing images have a placeholder and warning in the editor preview but are
omitted from display output.

Selecting a file uploads it to the draft; save the layout to apply it. Delete
removes the image from the draft, and saving applies that removal. Unused files
remain in storage. Animated images are rejected. Embedded color profiles are
ignored and removed, not converted; adjust uploaded images beforehand if
needed. Keep source image data before element-specific color reduction so later
resizing and dithering do not use already reduced pixels.

Upload normalization preserves aspect ratio, never upscales and uses
`MIN(1, MAX(content_width / image_width, content_height / image_height))`
for both dimensions.

For resource limits and required extensions, see
[installation and operations](installation.md#image-limits).

## Icons, codes and date/time

Lucide icons use the font and catalog from `lucide-static` and render offline
with FreeType antialiasing. Choose an icon from [Lucide](https://lucide.dev/icons/),
its pixel size, color and alignment. The frontend build generates the
deployable font, catalog and license.

QR codes support text, HTTP(S) URLs, vCards, phone calls, coordinates, events
and Wi-Fi networks. Event times are local, without a timezone. Wi-Fi
credentials are stored in the layout and embedded in the code, so anyone who
can view or scan it can read the password. Payloads are limited to 2,000 UTF-8
bytes; increase element dimensions if the code does not fit.

Barcodes use integer module widths without interpolation or dithering. Small
labels use a sharp 5-by-8 bitmap font; larger labels use Cousine monospace
rasterized without antialiasing shades. Label size depends on module width, not
element height; increase height or hide text if there is not enough room for
bars. Label text masks are thresholded at 50% coverage to produce solid pixels.
Draw QR/barcodes directly in the finished image while preserving element
order.

Date/time elements use the application timezone. Choose a preset or enter a
custom [PHP date format](https://www.php.net/manual/en/datetime.format.php).
Prefixes and suffixes include their own separating spaces. Weekday and month
name tokens (`l`, `D`, `F`, `M`) follow the content language (English or
German); Individual permits a choice per language-dependent element.

## Rendering failures

Normal render failures notify active administrators and assigned editors after
retries are exhausted. A render or EPD output over 50 MiB is critical and
notifies them immediately. Unresolved failures are repeated at the configured
interval; recovery is sent to prior recipients who still have access. Queued
failure emails are suppressed if the render has recovered; recovery emails
target recipients whose failure emails were delivered. Users can disable
non-critical rendering emails; critical alerts remain enabled. The global
`RENDER_FAILURE_EMAILS` setting controls non-critical emails. See
[installation and operations](installation.md) for workers and retry settings.
