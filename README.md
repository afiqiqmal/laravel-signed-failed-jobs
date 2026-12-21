# Laravel Signed Failed Jobs

Signs Laravel's failed jobs, so a payload planted or changed in the `failed_jobs` table is never run by `queue:retry`.

## Why

A failed job's payload holds a serialized PHP object, and `queue:retry` unserializes it. So whoever can write to `failed_jobs`, for example through an SQL injection, can plant an object and wait for somebody to run `queue:retry all`. That can turn a database write into code execution on your server.

This package signs each failed job with a key derived from `APP_KEY`, which the database never holds. A row whose signature is missing or wrong is refused before anything is unserialized.

## Does it help you?

It protects the `failed_jobs` table only.

| Your setup | |
|---|---|
| Jobs in Redis, SQS or Beanstalkd, failed jobs in the database | Yes, this is what it is for |
| Jobs in the same database (`database` queue driver) | Little: an attacker can plant a job in the `jobs` table, which Laravel does not sign |
| Retrying from the Horizon dashboard | No: Horizon retries from Redis. `queue:retry` is still protected |

## Installation

```bash
composer require afiqiqmal/laravel-signed-failed-jobs
php artisan vendor:publish --tag=signed-failed-jobs-migrations
php artisan migrate
```

Requires PHP 8.2+, Laravel 11, 12 or 13, and Laravel's default `database-uuids` driver in `queue.failed`. With any other driver the package does nothing; `php artisan about` shows whether signing is on.

There is nothing else to set up. `queue:retry`, `queue:retry-batch`, `queue:failed`, `queue:forget` and `queue:flush` work as before.

## Failed jobs you already have

They have no signature, so `queue:retry` answers `Unable to find failed job`. Look at them, then sign the ones you trust:

```bash
php artisan queue:sign-failed 5f0c…  # by uuid
php artisan queue:sign-failed --all  # every one without a signature
```

The command shows each job and asks before it signs. `--force` skips the question. `--all` leaves out a row whose signature is wrong: it was changed, or its key is gone.

## What a refused job looks like

- `queue:retry` says `Unable to find failed job`, and the row stays in the table.
- `queue:failed` lists it as `refused: signature missing or wrong`.
- A warning with its uuid is written to your log.

## Changing APP_KEY

Put the old key in `APP_PREVIOUS_KEYS`, as for the rest of Laravel, and older failed jobs still verify. Otherwise sign them again by uuid.

## Good to know

- The uuid, connection, queue and payload are signed. The exception text and the date are not.
- A signature does not expire. An attacker who can read the table can put back an old row that was genuine, and it would run again if retried.
- If the package is deployed before its migration has run, failed jobs are stored without a signature and an error is logged, so none is lost.
- It does not help against somebody who has your `APP_KEY`.

## Testing

```bash
composer test
```

## License

MIT
