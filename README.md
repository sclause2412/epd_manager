# EPD Manager

> [!IMPORTANT]
> Development takes place on the `development` branch. Contributions are
> welcome via pull requests based on that branch.

EPD Manager is a CMS for creating and managing content for e-paper displays.
It is based on the requirements of
[Auto E-Paper Display](https://github.com/sclause2412/auto_epaper_display).

## Current features

- Create, duplicate, and manage content and layouts.
- Edit and preview text, date/time, shapes, images, icons, QR codes, and
  barcodes.
- Passwordless sign-in with passkeys.
- TOTP-based session elevation for Admin and Setup users for future sensitive actions.
- Use an EPD2 API for example images and a setup overview for assigned content.

The project is under development. Weather, calendar, and news elements are
currently placeholders. The display API currently serves example images, not
layouts created in the CMS.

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

See [installation and operations](docs/installation.md) for deployment,
scheduler, configuration details, and SQLite setup. The example configuration
uses SQLite unless you change it.

## Display API

Displays authenticate with an API key and request metadata from
`/api/display/current`, then retrieve the matching binary image from
`/api/display/image`. EPD2 uses compact one-bit color planes suitable for
streaming on memory-constrained controllers. The current example uses content
IDs `0` and `1`; API keys must already exist in the database, and key
management is not yet available in the UI.

See the [display API documentation](docs/display-api.md) for parameters,
format, and current limitations.

## Documentation and contributions

The [documentation index](docs/README.md) links to technical details,
development, and testing. See [CONTRIBUTING.md](CONTRIBUTING.md) for
contribution guidelines and [SECURITY.md](SECURITY.md) for security reports.
