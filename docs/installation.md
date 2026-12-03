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

## Rendering queues

Use a persistent queue connection such as `database`. The scheduler starts
background workers every minute for the `high`, `normal`, and `low` queues.
Each worker exits once its queue has no available jobs, or after 60 seconds
between jobs. A running job is not interrupted by the 60-second worker
lifetime and may run longer. Remaining or delayed jobs are picked up by a
subsequent scheduler run, so jobs can wait until the next run. Manual base
renders and their emails use `normal`; display retries use `high`, while
repeated failure checks and expired display-variant cleanup use `low`.

`QUEUE_SCHEDULE_WORKERS_HIGH`, `QUEUE_SCHEDULE_WORKERS_NORMAL`, and
`QUEUE_SCHEDULE_WORKERS_LOW` independently configure worker counts and default
to one each. Set a count to zero to disable the scheduled workers for that
priority. The sum limits scheduled parallel jobs, not jobs run by separately
started workers. Configure a shared cache supporting atomic locks when running
multiple scheduler servers. Overlap locks prevent another run of the same
worker while it is still processing jobs. After an abnormal termination, a
stale lock expires after 24 hours or can be removed with
`php artisan schedule:clear-cache` after checking that no scheduled tasks are
still running. Wait for running workers to finish before reducing their
configured counts; otherwise their completion may not release the lock.
Job timeouts must remain well below the 24-hour lock lifetime.
Worker output is appended
to `storage/logs/scheduled-queue-workers.log`; failures are also logged through
Laravel's configured log channel. Ensure the log is rotated.

The CLI PHP installation must support PCNTL to enforce job timeouts.
`RENDER_TRIES` defaults
to 3, `RENDER_BACKOFF_SECONDS` to 60 (subsequent retry delay: 120 seconds),
and `RENDER_TIMEOUT_SECONDS` to 80. The queue connection's `retry_after` must
exceed the longest job timeout; the database connection defaults to 90
seconds. Job-specific timeouts take precedence over the worker timeout.
Refresh cached configuration after changing settings.

`RENDER_FAILURE_EMAILS` controls non-critical rendering emails globally.
`RENDER_CRITICAL_REMINDER_SECONDS` defaults to 14400 and
`RENDER_REMINDER_SECONDS` to 86400. Configure an actual mail transport:
the example `log` mailer does not deliver messages.

## Image limits

`IMAGE_MAX_BYTES` defaults to 10 MiB and `IMAGE_MAX_PIXELS` to 40 million
decoded pixels. PHP cURL is needed for external images; GD with FreeType is
needed for rendering. See [content and rendering](content-rendering.md).
