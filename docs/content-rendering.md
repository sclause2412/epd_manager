# Content and rendering

The editor supports text, date/time, shapes, images, Lucide icons, QR codes,
and barcodes. Weather, calendar, and news elements currently render
placeholders. The display API serves managed layouts; see
[Display API](display-api.md) for current limitations.

## Preview and rendering

Content previews use the project-owned
`RasterPainter` and `RasterImage` contracts, implemented with Intervention
Image and GD. GD with FreeType is required. Managed fonts under
`resources/fonts/` include Lato, Tinos, and Cousine, with regular, bold,
italic, and bold-italic variants and their SIL Open Font Licenses.

The services are grouped by responsibility: `app/Services/Elements` contains
element-specific helpers; `Fonts` manages font resources; `Images` handles
uploaded and external images; `Rendering` contains the rendering pipeline,
including raster and color services; `Display` manages cached display
variants; and `Epd2` contains EPD2 encoding and processing.

On the content detail page, assigned editors and administrators can manually
render the saved layout at its logical base resolution. The last successful
PNG and its shared content hash are stored privately; a failure leaves that
render intact. The hash covers the base pixels, element layers and their color
policies, content rotation, and the data and placement of separately rendered
QR codes and barcodes. Manual requests
run on the normal-priority queue. The page shows queued, running, completed,
or failed status and checks running jobs every 60 seconds. A failed render
keeps the previous successful image and hash. The display pipeline uses this
render and hash. Weather, calendar, news and chart elements
are not yet available for base rendering.

Base rendering uses a per-content cache lock rather than holding a database row
lock during image generation or external image resolution. Publication briefly
locks the content and checks that render inputs have not changed. Concurrent
metadata edits are preserved. A manual base render whose inputs changed cannot
replace the previous successful output. Display calculations instead keep their
frozen snapshot and finish it, even when its base render can no longer become
current. The resulting immutable transfer remains fetchable until normal expiry;
it never replaces newer base metadata. Deactivation and deletion still prevent
publication and delivery.

Platform saves and editor previews do not wait for display rendering locks.
Display requests share the existing webserver workers; foreground capacity is
not reserved by a separate pool.

The saved base render excludes QR codes and barcodes. The editor preview
includes them; small barcode labels use a sharp 5-by-8 bitmap font, while larger
labels use Cousine monospace rasterized to solid foreground pixels without
antialiasing shades. Label size depends only on module width, not element height;
overly short elements require increasing height or hiding text to preserve bars.
A successful base render also saves transparent normal layers
and barcode data in a private `.layers.json` companion file for display
composition. Layer changes that affect barcode ordering are part of the shared
content hash even when the flattened base pixels remain identical.
The overview preview currently shows only the code-free
base render. The target specification requires a separate overview preview
that composites QR/barcodes onto the base render without changing the base
image used by the display pipeline; this composition is not yet implemented.
See the [rendering pipeline diagrams](display-rendering-pipeline.md).

The editor, previews and base rendering use the unrotated configured
dimensions. Rotation changes pixel order and dimensions when EPD2 output is
encoded. The display pipeline supports proportional
centering, CIEDE2000 palette matching, per-element dithering, and EPD2
rotation. Missing variants are rendered directly and shared by concurrent
requests with identical effective inputs. Failures are retried on the high
queue. QR codes and barcodes are inserted at display resolution in their original stacking
order, with integer modules, nearest-palette colors, and no dithering or
interpolation. The API image hash covers the complete EPD2 body
rather than the internal shared content hash.
The renderer resolves dates and images on each live or manual request and reuses the
saved render when their effective values and the layout are unchanged.
External images still follow their 60-minute cache and last-good fallback.

Text, date/time and icons default to dithering Off; an exactly available
foreground color is preserved even if dithering is enabled. Shape outlines and
lines always use the nearest palette color without dithering. Shape fills,
gradients and images default to Blue Noise. Select Off, Blue Noise,
Floyd–Steinberg, 4×4 Bayer, Atkinson, Jarvis or Stucki for each applicable
element. Without dithering, unavailable colors map to the nearest display
color, which may be the background. Images can use all display colors or a
chosen logical/HEX color mapped to the nearest display color plus the display
background. The former content-wide dithering setting is not used.

Normal render failures notify active administrators and assigned editors
after retries are exhausted. A base or display render over 50 MiB is critical and
notifies them immediately. Unresolved failures are repeated at the configured
interval and recovery is sent to prior recipients who still have access.
Queued failure emails are suppressed if the render has already recovered;
recovery emails target recipients whose failure emails were delivered.
Users can disable non-critical rendering emails in their profile; critical
alerts remain enabled. The global `RENDER_FAILURE_EMAILS` setting controls
non-critical emails. See [installation and operations](installation.md) for
queue workers and retry settings.

In the layout editor, Preview renders without element borders; Preview with
border adds solid black 2-pixel element bounds. Circles, polygons, and stars
also show a red 2-pixel circumellipse; stars show their inner-radius ellipse in
green. For non-square elements these guides are ellipses. They appear only in
bordered previews, not final output.

### Final preview and display simulation

Final preview shows five individually collapsible sections, initially expanded:

1. **Original / Final preview:** logical base resolution, including codes.
2. **Base rendering:** logical base resolution without QR codes or barcodes.
3. **Resize rendering:** code-free normal content scaled proportionally and
   centered within the selected display dimensions.
4. **Palette / Dithering rendering:** code-free normal content reduced to the
   selected palette, with each element's configured dithering.
5. **Composite rendering:** the final display pixels, including sharp codes and
   normal foreground layers in their original stacking order.

Administrators manage profiles under **Display profiles**, specifying physical
width/height and an ordered selection of supported logical colors. The first
color is the background. Arbitrary HEX colors are not accepted. Identical
dimensions and ordered colors cannot be saved twice; changing the order creates
a different profile. Profiles do not change real display requests.

Assigned editors and administrators select one profile and explicitly press
**Simulate display**. Profile selection alone does not render anything and
clears results from the previous profile. Content dimension/aspect-ratio rules
still apply, including the orientation swap for 90/270 degrees. Previews remain
unrotated and can be inspected at native pixel size.

The original, base image, resolved data and layers are captured together when
Final preview opens, including unsaved editor changes. Simulation uses this
private, user-bound snapshot and its captured element settings, not a later
layout or newly fetched data. It reuses the real scaler, palette/dithering and
code-composition implementations. Transparency is composited before reduction;
the visible element's policy determines the reduction at each pixel. The reduced
overview is a code-free comparison, not a replacement for the final composition.

Preview PNGs and layer snapshots expire after 10 minutes. Reopen Final preview
from the editor if the snapshot expires. Unavailable pipeline elements produce
an explicit error while retaining the original layout preview. Simulation does
not acquire base/display rendering locks, publish saved base images, generate
EPD2 transfers or modify the editor draft. Missing or incompatible profiles
cannot leave a previous display result visible.

Expanded/collapsed sections are remembered in the current login session across
navigation and profile changes; a new session starts with every section open.
Changing visibility does not regenerate images.

## Shapes

Lines, rectangles, ellipses, regular polygons, and stars support configurable
outline colors and widths. Closed shapes can be unfilled, solid, or use a
two-color linear or radial gradient. A zero-width outline is removed, making
a line invisible. Linear gradients use an angle (0 degrees runs left to
right); radial gradients use a center as percentages of the element dimensions.
Polygon corners, star points, and the star's inner-to-outer radius ratio are
configurable. Colors accept six-digit HEX values and supported logical colors.
Lines have round caps and joins with a radius of half the stroke width.
Strokes fit within element bounds; their width is limited by the smaller
element dimension when necessary.

## Images

Image elements accept an upload or a direct public HTTP(S) image URL. Choose
fill, contain, cover, or none, and set alignment except for fill. Uploads are
stored privately for their content; content copies receive independent files.
External images are cached for 60 minutes and use the last successful image
with a warning if refresh fails. Missing images have a placeholder and warning
in the editor preview but are omitted from final rendering.

Selecting a file uploads it to the draft; save the layout to apply it. Delete
removes the image from the draft, and saving applies that removal. Unused files
remain in storage. Animated images are rejected.
Embedded color profiles are ignored and removed, not converted; adjust
uploaded images beforehand if needed. External images use the colors supplied
by their source. For resource limits and required extensions, see
[installation and operations](installation.md#image-limits).

## Icons, codes, and date/time

Lucide icons use the font and catalog from `lucide-static` and render offline
with FreeType antialiasing. Choose an icon from [Lucide](https://lucide.dev/icons/),
its pixel size, color, and alignment. The frontend build generates the
deployable font, catalog, and license; locally these are read from the package.

QR codes support text, HTTP(S) URLs, vCards, phone calls, coordinates, events,
and Wi-Fi networks. Event times are local, without a timezone. Wi-Fi credentials
are stored in the layout and embedded in the code, so anyone who can view or
scan it can read the password. Payloads are limited to 2,000 UTF-8 bytes;
increase element dimensions if the code does not fit.

Date/time elements use the application timezone. Choose a preset or enter a
custom [PHP date format](https://www.php.net/manual/en/datetime.format.php).
Prefixes and suffixes include their own separating spaces. Weekday and month
name tokens (`l`, `D`, `F`, `M`) follow the content language (English or
German). With Individual content language, the editor offers an English/German
choice for each language-dependent element.
