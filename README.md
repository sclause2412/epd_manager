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

## Current features

- Create, duplicate, and manage content and layouts.
- Edit and preview text, date/time, shapes, images, icons, QR codes, and
  barcodes.
- Configure dithering per element: text and icons default to Off; shape fills
  and images default to Blue Noise. Outlines and codes remain undithered.
- Simulate one admin-managed display profile in Final preview, with five
  collapsible rendering stages and session-scoped visibility preferences.
- Queue manual base renders with effective-data caching and render-failure
  email notifications.
- Assign each content a permanent numeric content ID, visible in the content
  detail and setup overview.
- Serve managed content through EPD2 with on-demand, shared display variants.
- Keep layout saving responsive while display images are being computed.
- Complete display requests from a frozen snapshot despite concurrent edits;
  retain immutable transfers until normal expiry.
- Render Code 128, EAN-8, and EAN-13 barcodes at display resolution with sharp
  modules, sharp pixel/monospace labels, and preserved element ordering.
- Passwordless sign-in with passkeys.
- TOTP-based session elevation for Admin and Setup users for future sensitive actions.
- View assigned content in the setup overview.

The project is under development. Weather, calendar, and news elements are
currently placeholders. Automatic scheduled content rendering is not yet available.
Overview previews currently show the code-free base render; the target
specification requires separately composited QR/barcodes, which is not yet
implemented. See the [rendering pipeline diagrams](docs/display-rendering-pipeline.md).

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
