# Content and rendering

The editor supports text, date/time, shapes, images, Lucide icons, QR codes,
and barcodes. Weather, calendar, and news elements currently render
placeholders. The display API still serves example images rather than editor
layouts; see [Display API](display-api.md).

## Preview and rendering

Content previews and the example display API use the project-owned
`RasterPainter` and `RasterImage` contracts, implemented with Intervention
Image and GD. GD with FreeType is required. Managed fonts under
`resources/fonts/` include Lato, Tinos, and Cousine, with regular, bold,
italic, and bold-italic variants and their SIL Open Font Licenses.

In the layout editor, Preview renders without element borders; Preview with
border adds solid black 2-pixel element bounds. Circles, polygons, and stars
also show a red 2-pixel circumellipse; stars show their inner-radius ellipse in
green. For non-square elements these guides are ellipses. They appear only in
bordered previews, not final output.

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
