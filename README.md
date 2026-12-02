# EPD Manager

> [!IMPORTANT]
> All development is done in the development branch. The information in CONTRIBUTING.md is already for the final version. Contribution is possible via PRs based on the development branch.

EPD Manager is a CMS application for e-paper displays. This tool provides:
- Easy management of different content for different displays.
- Automatic conversion to ideal output for the display metrics.
- Use own file format for streaming data to support low-memory controllers.

This tool is based on the requirements of the [Auto E-Paper Display](https://github.com/sclause2412/auto_epaper_display) project.

## Tech Stack

- PHP 8.4
- Laravel 13
- Livewire 4
- Flux UI
- Tailwind CSS 4 + Vite
- Pest 5 for testing
- SQLite by default (configurable)

## Requirements

- PHP 8.4+
- Composer
- Node.js 22+ and npm
- SQLite (default) or another supported Laravel database

## Quick Start

1. Install dependencies:

```bash
composer install
npm ci
```

2. Create your environment file:

```bash
cp .env.example .env
```

3. Generate the application key and prepare the database:

```bash
php artisan key:generate
php artisan migrate --seed
```

4. Start development services:

```bash
composer run dev
```

This starts the Laravel application server and Vite development server.

Alternatively, start services in separate terminals:

```bash
php artisan serve
npm run dev
php artisan schedule:work
```

## Environment Variables

Minimum required values:

```dotenv
APP_NAME="Example app"
APP_ENV=local
APP_URL=http://127.0.0.1:8000

DB_CONNECTION=sqlite
```

See `.env.example` for the complete list of environment variables.

## Web Routes

- `/` — welcome page
- `/dashboard` — authenticated, verified dashboard
- `/login` — sign in
- `/register` — create an account
- `/settings/profile` — authenticated profile settings
- `/settings/appearance` — appearance preferences
- `/settings/security` — authenticated security, passkey, and two-factor settings
- `/contents` — content overview for authorized users
- `/contents/{content}/editor` — edit content elements
- `/contents/{content}/settings` — content settings
- `/setup` — setup overview for assigned contents

## EPD2 Display API

Create and manage display API keys in the application database. The key may be sent
through the `X-API-Key` header or in `API_KEY`/`api_key` for POST requests.

- `GET|POST /api/display/current` — return EPD2 metadata and a response ID
- `GET|POST /api/display/image` — return the matching binary EPD2 body

Display profiles and logical colors are stored in the database. Supported example
logical colors are `white`, `black`, `red`, and `yellow`.

Managed text fonts are bundled under `resources/fonts/` (Lato, Tinos, and
Cousine, including regular, bold, italic, and bold-italic variants). Each
family directory includes its SIL Open Font License.

Content previews and the example display API use the project-owned
`RasterPainter` and `RasterImage` contracts, implemented with Intervention
Image and its GD driver. GD with FreeType support is required for the current
implementation; rendering backends can be replaced behind these contracts.
In the layout editor, Preview renders without element borders; Preview with
border adds solid black 2-pixel element bounds. Circles, polygons, and stars
also show a red 2-pixel circumellipse; stars show their inner-radius ellipse in
green. These guides are limited to bordered previews and do not appear in final
output. For non-square elements the guides are ellipses.

Shape elements support lines, rectangles, ellipses, regular polygons and stars.
Their outlines have configurable colors and widths; closed shapes can be
unfilled, solid, or filled with a two-color linear or radial gradient. An
outline width of zero removes the outline (and makes a line invisible).
Linear gradients use an angle (0 degrees runs left to right); radial gradients use a
center specified as percentages of the element dimensions. Polygon corners,
star points, and the star's inner-to-outer radius ratio are configurable. Colors
accept six-digit HEX values and the supported logical colors.
Shape lines have round caps and joins, with a radius of half the stroke width.
Strokes fit within the element bounds; if necessary, their width is limited by
the smaller element dimension.

Image elements accept an upload or a direct public HTTP(S) image URL. Choose
fill, contain, cover, or none, and set alignment for all modes except fill.
Uploads are stored privately for their content; content copies receive independent
files. External images are cached for 60 minutes and use the last successful image
with a warning if a refresh fails. Missing images have a placeholder and warning
in the editor preview, but are omitted from the final rendering. Selecting a file
uploads it to the draft; save the layout to apply it. Delete removes the image from
the draft, and saving applies that removal. Unused
files remain available for administrator cleanup. Animated images are rejected.

The default image input limit is 10 MiB and the decoded-pixel limit is 40 million;
set `IMAGE_MAX_BYTES` and `IMAGE_MAX_PIXELS` to change them. Embedded color
profiles are ignored and removed, not converted; adjust uploaded images beforehand
if needed. External images are used with the colors supplied by their source.
Fetching external images requires PHP cURL.

Lucide icon elements use the font and catalog from the `lucide-static` npm
package and render offline with FreeType antialiasing. Choose an icon name from
[Lucide](https://lucide.dev/icons/), a size in pixels, color, and alignment
within the element bounds. Locally, the files are read directly from the installed
package. `npm run build` copies the matching font, catalog, and license to
`resources/fonts/lucide-generated/`. Deploy this generated directory with the
application; Node.js and `node_modules` are not needed at runtime.

QR code elements support text, HTTP(S) URLs, vCards, phone calls, coordinates,
events, and Wi-Fi networks. Event times are local (without a timezone). Wi-Fi
credentials are stored in the layout and embedded in the QR code, so anyone
who can view or scan it can read the password. QR payloads are limited to
2,000 UTF-8 bytes; increase the element dimensions if the code does not fit.

Date/time elements render the current time in the application timezone. Choose
from preset weekday, date, time, or combined format examples, or enter a custom
[PHP date format](https://www.php.net/manual/en/datetime.format.php). Add
prefixes and suffixes directly, including any separating spaces. The weekday
and month name tokens (`l`, `D`, `F`, `M`) follow the content language
(English or German). With content language set to Individual, the editor
offers an English/German choice for each language-dependent element. Weather,
calendar, and news elements currently render placeholders.

## Scheduled Tasks

To run the scheduler locally:

```bash
php artisan schedule:work
```

## Deployment

Typical production flow:

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan optimize
```

Build frontend assets during deployment:

```bash
npm ci
npm run build
```

### Install the Scheduler on Linux (Cron)

Add this cron entry for the deploy user:

```cron
* * * * * cd /var/www/site_name && php artisan schedule:run >> /dev/null 2>&1
```

Edit the user's crontab with:

```bash
crontab -e
```

### Install the Scheduler on Windows (Task Scheduler)

1. Open Task Scheduler and create a new task.
2. Set the trigger to repeat every minute indefinitely.
3. Set the action to start a program.
4. Program/script: `php`
5. Add arguments: `artisan schedule:run`
6. Set the start-in directory to the project directory, for example `C:\xampp\htdocs\site_name`.

The web server should point to the application's `public/` directory.

## Useful Commands

```bash
# Run tests
php artisan test --compact

# Run one test by filter
php artisan test --compact --filter SomeTestName

# Format PHP and Blade files
composer lint

# Run the configured quality checks and test suite
composer test
```

## Database Seed Data

`php artisan migrate --seed` creates the database schema and runs the configured seeders. Use it when the application requires seed data.

## Database Identifiers

Eloquent models use ULIDs by default, including the `User` model and the users table. Keep foreign-key column types consistent with the ULID primary keys they reference.

## Troubleshooting

- If frontend changes do not appear, run the Vite development server (`npm run dev`) or rebuild the assets (`npm run build`).
