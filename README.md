# EPD Manager

> [!IMPORTANT]
> Development takes place on the `development` branch. Contributions are
> welcome via pull requests based on that branch.

EPD Manager is an independent CMS and backend for displays using
[Auto E-Paper Display](https://github.com/sclause2412/auto_epaper_display).
Its display integration must follow the original project's
[HTTP interface](https://github.com/sclause2412/auto_epaper_display/blob/main/docs/EPD2-HTTP-INTERFACE.md)
and [EPD2 format specifications](https://github.com/sclause2412/auto_epaper_display/blob/main/docs/EPD2-SPECIFICATION.md);
see also its [requirements for independent backends](https://github.com/sclause2412/auto_epaper_display/blob/main/docs/BACKEND.md).
The original backend is only a display-testing example, not the basis for
EPD Manager's implementation. API-key management and internal caching and
hashing are governed by this project's own requirements.

## Features

- Create, duplicate, and manage content and layouts.
- Edit and preview text, date/time, shapes, images, icons, QR codes, and
  barcodes.
- Configure dithering per element: text and icons default to Off; shape fills
  and images default to Blue Noise. Outlines and codes remain undithered.
- Select fixed content dimensions and colors from the global palette when
  creating content; adjust them in settings. Editor elements select from
  that palette.
- Admins can add and edit logical colors and delete unassigned ones; white is
  protected.
- Render a finished image for display output, including sharp QR codes and
  barcodes. Save an independent, reduced overview preview with the layout.
- Show true-color and display-color previews in the editor with original-size inspection.
- Automatically render scheduled content with effective-data caching and
  render-failure email notifications.
- Assign each content a permanent numeric content ID, visible in the content
  and setup overviews.
- Sort the content overview by its data columns.
- Serve managed content through EPD2 with on-demand, shared display variants.
- Keep layout saving responsive while display images are being computed.
- Complete display requests from a frozen snapshot despite concurrent edits;
  retain immutable transfers until normal expiry.
- Render Code 128, EAN-8, and EAN-13 barcodes with sharp modules and labels.
- Passwordless sign-in with passkeys.
- TOTP-based session elevation for Admin and Setup users; logical color
  administration requires elevation.
- View assigned content in the setup overview.

The project is under development. **TODO:** weather, calendar, news and chart
elements, and an administration interface for manual rendering. Unimplemented
elements render labeled placeholders with a white and dark checkerboard and
white text on a solid dark background. The dark color is the assigned color
closest to black.
See the [rendering pipeline](docs/display-rendering-pipeline.md).

**TODO:** complete the associated rendering tests before deploying it.

## Installation

Requirements: PHP 8.4 with GD and FreeType, PHP cURL for external images,
Composer, Node.js 22+ and npm for building assets, and a database with its PHP
driver. MySQL or MariaDB is recommended for production; SQLite is also
supported.

```bash
git clone https://github.com/sclause2412/epd_manager.git
cd epd_manager
cp .env.example .env
```

Set `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL`, database, and mail
settings in `.env`. Configure `DB_CONNECTION` and the `DB_*` settings for your
MySQL or MariaDB database before running the following commands:

```bash
composer install --no-dev --optimize-autoloader
npm ci
npm run build
php artisan key:generate
php artisan migrate --force
php artisan optimize
```

Point the web server to `public/` and ensure `storage/` and `bootstrap/cache/`
are writable. The first registered user becomes an administrator: register and
verify that account before allowing untrusted users access. Do not seed a
production database; the current seeder creates predictable example accounts.
Configure the scheduler cron entry described in the installation guide to
process queued jobs without a persistent queue worker.

See [installation and operations](docs/installation.md) for deployment,
scheduler, configuration details, and SQLite setup. The example configuration
uses SQLite unless you change it.

For cold-start display performance checks, see the
[development commands](docs/development.md#display-performance-checks).

## Display API

Displays authenticate with an API key through stateless API routes, request
metadata from `/api/display/current`, and fetch the corresponding EPD2 body from
`/api/display/image`. **For testing only**, the API currently accepts a fixed,
publicly known key and does not check content assignments. Restore proper
authentication and authorization before any final deployment.

See the [display API documentation](docs/display-api.md) for parameters,
format, and current limitations.

## Documentation and contributions

The [documentation index](docs/README.md) links to technical details,
development, and testing. See [CONTRIBUTING.md](CONTRIBUTING.md) for
contribution guidelines and [SECURITY.md](SECURITY.md) for security reports.
