<p align="center">
  <a href="https://perfbase.com">
    <img src="https://cdn.perfbase.com/img/logo-full.svg" alt="Perfbase" width="300">
  </a>
</p>

<h3 align="center">Perfbase for Yii 1.1</h3>
<p align="center">
  Yii 1.1 integration for <a href="https://perfbase.com">Perfbase</a>.
</p>

<p align="center">
  <a href="https://packagist.org/packages/perfbase/yii1"><img src="https://img.shields.io/packagist/v/perfbase/yii1" alt="Packagist Version"></a>
  <a href="https://github.com/perfbaseorg/yii1/blob/main/LICENSE.txt"><img src="https://img.shields.io/packagist/l/perfbase/yii1" alt="License"></a>
  <a href="https://github.com/perfbaseorg/yii1/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/perfbaseorg/yii1/ci.yml?branch=main" alt="CI"></a>
  <img src="https://img.shields.io/badge/php-7.4%2B-blue" alt="PHP Version">
  <img src="https://img.shields.io/badge/yii-1.1.x-blue" alt="Yii Version">
</p>

This package is a thin adapter over [`perfbase/php-sdk`](https://packagist.org/packages/perfbase/php-sdk). It keeps the framework layer thin, delegates transport and extension access to the shared SDK, fails open in production, and keeps action naming low-cardinality.

## Scope

v1 supports:

- HTTP request profiling
- Console command profiling
- Cron profiling as a classified console sub-context
- Sending each trace at once, or in bulk through the database or files

v1 does not support:

- Queue workers
- Yii-specific profiler UI or debug panels

This package is positioned as a legacy-support adapter for real Yii 1.1 applications.

## Requirements

- PHP `>=7.4 <8.7`
- Yii `1.1.x`
- `perfbase/php-sdk` `^1.11`
- The native Perfbase PHP extension available to the target PHP runtime

On PHP 8.5+, Yii 1.1.32 itself still uses casts that PHP reports as `E_DEPRECATED`
(for example `(double)` in `CHttpRequest`), and Yii's error handler ends the request
on any reported error. Exclude `E_DEPRECATED` from `error_reporting` in Yii 1.1 apps
running on PHP 8.5+. This package does not raise deprecations of its own.

## Installation

```bash
composer require perfbase/yii1
```

Register the component as a preloaded application component in both your web and console configs:

```php
return [
    'preload' => ['perfbase'],
    'components' => [
        'perfbase' => [
            'class' => \Perfbase\Yii1\PerfbaseComponent::class,
            'enabled' => true,
            'api_key' => getenv('PERFBASE_API_KEY') ?: '',
            'sample_rate' => 0.1,
            'app_version' => '1.0.0',
        ],
    ],
];
```

Composer-based installation is required. Non-Composer Yii 1.1 applications are out of scope.

## Configuration

The adapter exposes this config contract:

```php
[
    'enabled' => false,
    'debug' => false,
    'log_errors' => true,
    'api_key' => '',
    'api_url' => 'https://ingress.perfbase.cloud',
    'sample_rate' => 0.1,
    'profile_http_status_codes' => [...range(200, 299), ...range(500, 599)],
    'timeout' => 10,
    'proxy' => null,
    'flags' => \Perfbase\SDK\FeatureFlags::DefaultFlags,
    'app_version' => '',
    'sending' => [
        'mode' => 'sync', // sync, database or file
        'max_megabytes' => 100,
        'max_age_hours' => 24,
        'database' => ['connection' => 'db', 'table' => '{{perfbase_traces}}'],
        'file' => ['path' => null], // null: protected/runtime/perfbase
    ],
    'include' => [
        'http' => ['*'],
        'console' => ['*'],
        'cron' => [],
    ],
    'exclude' => [
        'http' => [],
        'console' => ['shell'],
        'cron' => [],
    ],
]
```

Config notes:

- Values may be strings, as read from environment variables: `'true'` / `'false'` /
  `'1'` / `'0'` for booleans, digit strings for `timeout` and `flags`, and empty
  strings for "not set" (`proxy`, `api_url`, `app_version`).

- `enabled` controls Perfbase profiling, not Yii component loading.
- `include.cron` is empty by default. That means console commands profile as `source=console` unless you explicitly classify them as cron.
- `sample_rate` must be numeric and between `0.0` and `1.0`.
- `profile_http_status_codes` defaults to `[...range(200, 299), ...range(500, 599)]`. Add codes such as `404` if you want to keep them, or set it to `[]` to disable HTTP trace submission entirely.
- `app_version` is application-defined.
- `environment` is derived from `YII_ENV` when available, otherwise `production`.
- If `exclude` is set without a `console` key, the default console excludes still apply.

## Sending

| `sending.mode` | What happens | Choose it when |
| --- | --- | --- |
| `sync` (default) | Each trace is sent when its request or command ends | You want no setup and can spare the upload time |
| `database` | The trace is saved as one row; `yiic perfbase sync` sends rows in bulk | Requests should wait for one database insert, not for an upload, or you have several servers |
| `file` | The trace is saved as one file in `protected/runtime/perfbase`; `yiic perfbase sync` sends them | Requests should wait for one local file write only, and you want no database writes |

```php
'perfbase' => [
    // ...
    'sending' => ['mode' => getenv('PERFBASE_SENDING') ?: 'sync'],
],
```

Settings you leave out keep their defaults. The console application needs the
component too, preloaded and with the same `sending` settings as the web
application, because the command and the migration run there.

For `database`, create the table (the console application needs its `db`
component):

```bash
./protected/yiic migrate --migrationPath=perfbase.migrations --migrationTable=perfbase_migration
```

The component defines the path alias `perfbase` in console applications. The
history table of its own keeps your `yiic migrate down` to your migrations. The
table is `{{perfbase_traces}}` (your connection's `tablePrefix` applies) on
`sending.database.connection`, `db` unless you name another.

With PostgreSQL 12 or newer, `yiic migrate` needs Yii 1.1.22 or newer: older Yii
cannot read a table there.

Then send from cron, every minute:

```cron
* * * * * php /path/to/your/app/protected/yiic.php perfbase sync > /dev/null 2>&1
```

Use whatever file your application starts `yiic` with.

- `yiic perfbase sync --dryRun` shows how much is waiting, and where.
- `yiic perfbase clear` deletes what is waiting. It asks first; `--force` does not, and without an answer nothing is deleted.
- `yiic perfbase show` prints the newest waiting trace. See [Show what is sent](#show-what-is-sent).
- With `file`, only the owner can read the folder, so run cron as the same user as your app. Each server has its own folder and needs its own cron entry.
- With `file`, the web and console applications must use the same folder. That is so when they share `basePath` and `runtimePath`; otherwise set `sending.file.path` (a path or a path alias) in both.
- The folder must not be served by your web server. `protected/` should not be in any case; the package also writes a `.htaccess` there for Apache.
- With `database`, a connection of its own (a second `CDbConnection` component) keeps traces out of your app's transactions. In a transaction of your app's, a trace is committed or rolled back with it.
- `sync` never touches the database, the cache or the file system.

### Limits

- Buffer full (100 MB): new traces are dropped, with at most one log line per hour. The size is kept in your `cache` component for 10 seconds, so it can run slightly over.
- Trace older than 24 hours: deleted unsent, and the number is logged.
- Ingest unreachable, key refused or monthly limit reached: everything waits for the next run, and `perfbase sync` exits with 1.
- A trace the ingest will never accept (too large or malformed): deleted and logged.
- One upload may take 60 seconds; `timeout` only limits how long connecting may take.
- A run sends at most 100 traces or 16 MB per request and stops after 50 seconds. Two runs at once do not send a trace twice.
- A run that is killed loses nothing; its traces are free again after 2 minutes. A trace the ingest had already accepted may then be sent twice.
- A trace that cannot be saved is dropped and logged; your request is not affected.

Messages of this part are logged with the category `perfbase`, level `warning`.
If a statement fails, Yii itself also logs it (category `system.db.CDbCommand`),
with placeholders in place of the trace; the package switches
`enableParamLogging` off while it stores.

## Show what is sent

`yiic perfbase show` prints a trace in readable form and sends nothing: its attributes, calls, queries, messages and server details.

```bash
php protected/yiic.php perfbase show --run="orders import --limit=5"   # run a command and print its trace
php protected/yiic.php perfbase show   # the newest trace that waits (database or file)
```

`--run` really runs the command. It ignores the sample rate, but not your `include` and `exclude` lists. It needs an extension that has `perfbase_decode()`.

## Feature Flags

`flags` is passed to the Perfbase extension. The default,
`FeatureFlags::DefaultFlags`, enables everything except per-function CPU time,
memory allocation tracking and the list of running programs
(`TrackProcessList`).
`TrackHost`, a description of the server, is on. `0` (`FeatureFlags::AllFlags`)
enables every feature except the opt-in flags `UsePreciseClock`, `TrackCpuTime`
and `TrackProcessList`.

Available flags (combine with `|`): `UsePreciseClock`, `TrackCpuTime`,
`TrackMemoryAllocation`, `TrackExceptions`, `TrackFileCompilation`, `TrackPdo`,
`TrackMongodb`, `TrackElasticsearch`, `TrackCaches`, `TrackHttp`, `TrackMail`,
`TrackFileOperations`, `TrackProc`, `TrackProcessList`, `TrackErrors`,
`TrackMagicMethods`, `TrackOpcache`, `TrackStreams` (PHP 8.6+), `TrackHost`.

```php
'flags' => \Perfbase\SDK\FeatureFlags::DefaultFlags | \Perfbase\SDK\FeatureFlags::TrackCpuTime,
```

## HTTP Profiling

HTTP profiling is attached through Yii 1.1 application events:

- `onBeginRequest` starts the HTTP lifecycle
- `onException` and `onError` record the exception class (see `exception` below)
- `onEndRequest` finalizes and submits

Attributes include:

- `source=http`
- `action`
- `http_method`
- `http_url`
- `http_status_code`
- `user_ip`
- `user_agent`
- `user_id` when the application loaded the `user` component during the request and the user is authenticated
- `hostname`
- `environment`
- `app_version`
- `php_version`
- `exception` when something failed: the class name only (`ErrorException` for a PHP error), never the message

Behavior details:

- `action` prefers a stable Yii route and never contains the query string
- `http_url` is the full request URL including the query string (see below)
- HTTP traces are only submitted when the response status code is in `profile_http_status_codes`
- response status defaults to `200` when Yii has not set a more specific status
- the profiler never loads the `user` component itself, because loading `CWebUser` opens the PHP session

## URL and Privacy Behavior

`http_url` keeps the query string, because it often identifies the operation
(`/index.php?r=site/page`), but the values of credential-looking parameters are
replaced with `REDACTED` by the PHP SDK's `UrlSanitizer`: names such as `token`,
`access_token`, `password`, `api_key`, `signature`, `nonce`, `PHPSESSID` and
`email`. User info and fragments are dropped.

```text
https://example.com/ajax.php?method=example&token=secret
```

becomes:

```text
https://example.com/ajax.php?method=example&token=REDACTED
```

## Console and Cron Profiling

Console profiling also uses application lifecycle hooks:

- `onBeginRequest` resolves the console command from `$_SERVER['argv']`
- `onException` and `onError` mark failures and record the exception class, never the message
- `onEndRequest` finalizes and submits

Console behavior:

- normal console commands use `source=console`
- commands matching `include.cron` and not matching `exclude.cron` use `source=cron`
- the span name is `cli` for console commands and `cron` for cron commands; the command (`command/action`) is in the `action` attribute. Earlier releases named this span `artisan`.
- the interactive `shell` command is excluded by default, because it would keep one trace open for the whole session; Yii 1.1 has no built-in queue worker, so add any long-running worker or daemon commands of your own to `exclude.console`
- exit code handling is best-effort and intentionally thin:
  - `0` on normal completion
  - `1` on uncaught exception or error paths

Cron is just a classification of console commands. There is no scheduler-specific integration in v1.

## Filters

Each context supports include/exclude filters:

- `http`
- `console`
- `cron`

Supported filter styles:

- `*`
- `.*`
- glob patterns such as `cache/*`
- regex patterns such as `/^GET \/users/`

Examples:

```php
'include' => [
    'http' => ['site/*', '/^GET \\/api\\//'],
    'console' => ['cache/*', 'migrate'],
    'cron' => ['schedule/*', 'jobs/run'],
],
'exclude' => [
    'http' => ['debug/*'],
    'console' => ['shell', 'help'],
    'cron' => ['schedule/test'],
],
```

## Error Handling

The adapter is designed to fail open:

- if SDK construction fails, profiling becomes a no-op
- if the extension is unavailable, profiling becomes a no-op
- if submission fails, or the SDK throws while submitting, the application continues
- a trace that could not be sent is discarded, so it never ends up in the next one

Error mode behavior:

- `debug=false`: swallow errors and optionally log them
- `debug=true`: rethrow Perfbase adapter/runtime errors

## Runtime Architecture

The package stays intentionally thin:

- [`PerfbaseComponent.php`](src/PerfbaseComponent.php) owns config and lazy service creation
- [`PerfbaseBootstrap.php`](src/PerfbaseBootstrap.php) wires Yii application events
- lifecycle classes under [`src/Lifecycle`](src/Lifecycle) set context-specific attributes
- [`PerfbaseClientProvider.php`](src/Support/PerfbaseClientProvider.php) lazily builds the SDK client

Single traces are sent by the SDK; [`src/Buffer`](src/Buffer) keeps traces and sends them in bulk.

## Development

Install and verify with:

```bash
composer install
composer run test
composer run phpstan
```

## Documentation

Full documentation is available at [perfbase.com/docs](https://perfbase.com/docs).

- **Docs**: [perfbase.com/docs](https://perfbase.com/docs)
- **Issues**: [github.com/perfbaseorg/yii1/issues](https://github.com/perfbaseorg/yii1/issues)
- **Support**: [support@perfbase.com](mailto:support@perfbase.com)

## License

Apache-2.0. See [LICENSE.txt](LICENSE.txt).
