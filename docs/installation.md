# Installation and operations

See the [README](../README.md#installation) for the basic installation steps
and prerequisites. The following notes apply to a production deployment.

## Configuration

Copy `.env.example` to `.env` and set at least `APP_ENV=production`,
`APP_DEBUG=false`, `APP_URL` to the public application URL, and the database
connection. Configure a real mail transport and sender for email verification
and password resets; the example configuration logs mail instead of sending it.
Keep `.env` and the application key private, and use HTTPS.

MySQL or MariaDB is recommended for production. Create the database and
configure `DB_CONNECTION` as `mysql` or `mariadb`, the corresponding `DB_*`
values, and the PHP MySQL driver before running migrations.

The example configuration defaults to SQLite, which is suitable for development
and also supported in production, although not recommended there. If using
SQLite, create `database/database.sqlite` before migration and ensure the web
server can write to the file and its directory.

Passkeys use the Laravel package's auto-incrementing numeric ID; their user
foreign key remains a ULID. Databases created with the earlier ULID-based
passkey migration must be recreated before using the updated migration.

The web server must also be able to write to `storage/` and `bootstrap/cache/`.
Point its document root to `public/`, not the project root.

The first registered user becomes an administrator. Register that account
before exposing registration to untrusted users, and verify its email address.
Do not use `php artisan migrate --seed` for production: the current seeder
creates predictable example accounts and resets their passwords if rerun.

## Deployment

Install production PHP dependencies and build the frontend assets:

```bash
composer install --no-dev --optimize-autoloader
npm ci
npm run build
php artisan migrate --force
php artisan optimize
```

The frontend build also generates `resources/fonts/lucide-generated/`; deploy
that directory together with the built assets. Node.js and `node_modules` are
not needed at runtime.

## Scheduler

On Linux, add this entry to the deploy user's crontab, replacing the path:

```cron
* * * * * cd /var/www/site_name && php artisan schedule:run >> /dev/null 2>&1
```

Use `crontab -e` to edit the crontab. On Windows, create a Task Scheduler task
that repeats every minute indefinitely, runs `php` with arguments
`artisan schedule:run`, and uses the project directory as its start-in path.

## Image limits

`IMAGE_MAX_BYTES` defaults to 10 MiB and `IMAGE_MAX_PIXELS` to 40 million
decoded pixels. PHP cURL is needed for external images; GD with FreeType is
needed for rendering. See [content and rendering](content-rendering.md).
