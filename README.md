# Link Distribution Management System

LDMS is a Laravel application for storing domains and sending link batches to remote websites. The same workflow covers ordinary link sites, campaigns, and WordPress sites.

Staff manage domains, categories, and hosting groups, then create a batch of links. The app splits those links into chunks and posts them to each domain in the background. A group represents shared hosting, and only a limited number of domains in one group receive links at the same time.

## Features

- Import domains from a spreadsheet and check whether each site is reachable
- Create batches for link sites, campaigns, and WordPress sites
- Distribute links in chunks, with live progress in the browser
- Pause and resume a batch, and retry domains that failed
- Delete links from remote sites, remove domains from a batch, or update selected links
- Accept domain updates through signed webhooks
- Sign in with a password and an emailed one-time code

## Stack

- PHP 8.3 or newer
- Laravel 13
- PostgreSQL
- Redis, with Laravel Horizon for queues
- Laravel Reverb for live updates
- Laravel Excel for spreadsheet import and export
- Blade, Alpine.js, Tailwind CSS, and Vite
- Laravel Echo for browser updates
- React and Recharts for dashboard charts

## Requirements

These services need to be available while the app is running:

- PHP 8.3+ with the `pgsql`, `redis`, `mbstring`, `xml`, `curl`, `zip`, `bcmath`, `intl`, and `gd` extensions
- Composer
- Node.js and npm, for building frontend assets
- PostgreSQL
- Redis
- A mail server, because login codes are sent by email

Horizon also needs the PHP `pcntl` and `posix` extensions. Those are available on Linux. On Windows, run Horizon in WSL or another Linux environment.

## Local setup

```bash
composer install
cp .env.example .env
php artisan key:generate
npm install
npm run build
php artisan migrate
```

On Windows, copy `.env.example` to `.env` instead of using `cp`.

Then set these values in `.env`:

- `APP_URL` to the local site URL
- `DB_CONNECTION=pgsql`, plus the PostgreSQL host, port, database, username, and password
- `QUEUE_CONNECTION=redis`
- `CACHE_STORE=redis`
- `BROADCAST_CONNECTION=reverb`
- `REDIS_CLIENT=phpredis`
- `REDIS_QUEUE_RETRY_AFTER=660`
- Real `MAIL_*` settings. `MAIL_MAILER=log` writes mail to the log and does not deliver login codes.
- `REVERB_APP_ID`, `REVERB_APP_KEY`, and `REVERB_APP_SECRET`
- Matching `VITE_REVERB_*` values, then run `npm run build` again

The example file still shows SQLite and log mail. This application uses PostgreSQL and Redis.

Start the site and its background services:

```bash
php artisan serve
php artisan horizon
php artisan reverb:start
php artisan schedule:work
```

For frontend work, `npm run dev` can replace the production asset build.

The scheduler must stay running. It recovers unfinished distribution work, retries partial failures, and rotates webhook secrets.

## Tests

```bash
php artisan test
```

Tests use PostgreSQL and the database name configured for the test suite.

## License

This project is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
