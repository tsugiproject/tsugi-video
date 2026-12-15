# Checks

Run the analyzer from the repository root. It uses whatever PHP is installed on that machine.

```sh
composer install
composer phpstan
```

`composer phpstan` runs PHPStan level 6 with `ci/phpstan.neon`. A clean run prints `No errors`. The run takes a few seconds once PHPStan is installed.

## Unit tests

`composer test` runs PHPUnit. The suite needs MySQL. It creates `tsugi_video_test` on the server named in `config.php` when that account is allowed to, and it does not open the database named there. Each test rolls its rows back.

Set `VIDEO_TEST_MYSQL_DSN`, `VIDEO_TEST_MYSQL_USER`, and `VIDEO_TEST_MYSQL_PASSWORD` to use a different server. That DSN has to name `tsugi_video_test` and no other database. A database whose name merely contains `_test` is left alone.

## What CI runs

`.github/workflows/ci.yml` starts on every push and every pull request. It runs PHPStan and PHPUnit on PHP 8.4 and PHP 8.5. A failure in one job does not cancel the other.

Each PHPStan job installs that PHP version, runs `composer install`, and runs `composer phpstan`. `ci/phpstan.neon` does not pin a PHP version, so the job analyzes the code as the version it just installed. An 8.5-only function fails the 8.4 job. The config reads `bin/`, `public/`, `src/`, and `config.example.php`. Those paths are written relative to this folder. `composer.json` stays in the repository root because Composer only treats a directory as the project when that file is there. `vendor/` is not committed. The cache is `var/phpstan`, which is gitignored.

Each PHPUnit job starts MySQL 8.4, installs that PHP version, and runs `composer test` against `tsugi_video_test`.

## Baseline

`ci/phpstan-baseline.neon` is the list of findings already in the tree. CI fails when a change adds a finding that is not on that list. It also fails when a listed finding no longer matches, so a fixed finding has to come off the list.

Regenerate it from the repository root after a finding is fixed, or when a current finding is accepted on purpose:

```sh
vendor/bin/phpstan analyse --memory-limit=512M -c ci/phpstan.neon --generate-baseline ci/phpstan-baseline.neon
```

Paths in the new file are relative to `ci/`, such as `../src/bootstrap.php`. Commit the updated baseline with the change that caused it.
