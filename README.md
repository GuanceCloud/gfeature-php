# GFeature PHP Provider

`gfeature/openfeature-provider` is the PHP OpenFeature Provider for GFeature's
snapshot and OFREP contracts. It requires PHP 8.1 or later.

Enable the PHP `mbstring` and `sodium` extensions. In your application directory, register its repository with Composer.

```sh
composer config repositories.gfeature git https://github.com/GuanceCloud/gfeature-php.git
composer require gfeature/openfeature-provider:0.6.0
```

For OTel export, enable the OpenTelemetry SDK through Composer autoload before registering
GFeature. The Metrics exporter sends evaluation counts and latency. The
Trace exporter sends evaluation spans. [Beacon](#use-beacon-to-initialize-opentelemetry)
can also prepare this setup in Composer project mode.

- [Install and configure Beacon or OpenTelemetry](#beacon-and-opentelemetry)
- [Register the Provider and read a flag](#read-your-first-flag)
- [Verify in Guance](#verify-the-evaluation)

## Connect to DataWay

Replace each placeholder, including the angle brackets, with your own value. In the application shell, set the DataWay base URL, the workspace Client Token and the key of the environment where the flag is published.

```sh
export GFEATURE_ENDPOINT='<DATAWAY_URL>'
export GFEATURE_CLIENT_TOKEN='<CLIENT_TOKEN>'
export GFEATURE_ENVIRONMENT='<ENVIRONMENT_KEY>'
```

For your first read, copy the key of a published **Boolean** flag from Feature Flags and use the stable identifier of the user or subject you want to evaluate.

```sh
export FLAG_KEY='<FLAG_KEY>'
export TARGETING_KEY='<YOUR_TARGETING_KEY>'
```

The read program uses these last two values for the call. In your application, pass the current subject's ID at evaluation time. If a targeting rule uses other attributes, add the corresponding values from your application to the evaluation context.

For rules targeting an application version, pass the version as a string under the attribute key configured in Studio. [Application version targeting](docs/sdk-setup.md#target-users-by-application-version)

Choose the setup that matches your service:

- **New OTel exporter or Beacon agent.** Copy the [DataWay exporter settings](docs/sdk-setup.md#send-telemetry-to-guance) before startup. The commands reuse the URL and token above.
- **Existing metrics pipeline.** Keep a working DataWay OTLP configuration. If your application configures its own exporter or uses a Collector, pass its configured meter provider via the `meterProvider` option in `TelemetryConfig`.
- **Local DataKit.** Follow the [direct metrics setup](docs/sdk-setup.md#datakit-direct-writes).

## Beacon and OpenTelemetry

### Install the OpenTelemetry SDK

In the same application, add the OpenTelemetry SDK, OTLP exporters and HTTP
transport used by the example. The OTLP exporters send metrics, traces and logs to the configured DataWay gateway.

```bash
composer require open-telemetry/sdk open-telemetry/exporter-otlp php-http/guzzle7-adapter
```

[OpenTelemetry PHP SDK](https://opentelemetry.io/docs/languages/php/sdk/)
· [OTLP exporter dependencies](https://opentelemetry.io/docs/languages/php/exporters/#otlp)

### Configure the service

For an agent sending to DataWay, apply the [DataWay exporter settings](docs/sdk-setup.md#send-telemetry-to-guance) before startup. Optionally set `OTEL_SERVICE_NAME` to identify the application. Enable the Composer OTel bootstrap in the same shell:

```sh
export OTEL_PHP_AUTOLOAD_ENABLED=true
```

### Read your first flag

Save this as `read-flag.php` next to your application's `composer.json`. The OpenTelemetry SDK uses the `OTEL_*` settings
above to initialize the OTLP exporters for traces, metrics and logs before GFeature reads
the first flag.

```php
<?php

use GFeature\Config;
use GFeature\GFeatureProvider;
use OpenFeature\implementation\flags\EvaluationContext;
use OpenFeature\OpenFeatureAPI;
use OpenTelemetry\API\Globals;

// Composer loads the OpenTelemetry SDK when OTEL_PHP_AUTOLOAD_ENABLED=true.
require_once __DIR__ . '/vendor/autoload.php';

$flagKey = getenv('FLAG_KEY');
$targetingKey = getenv('TARGETING_KEY');
if ($flagKey === false || trim($flagKey) === '') {
    throw new InvalidArgumentException('Set FLAG_KEY to your published Boolean flag key');
}
if ($targetingKey === false || trim($targetingKey) === '') {
    throw new InvalidArgumentException('Set TARGETING_KEY to the current subject ID');
}

// Initialize the SDK's configured tracer and meter before creating GFeature.
Globals::tracerProvider();
Globals::meterProvider();

$provider = new GFeatureProvider(Config::fromEnvironment());
$api = OpenFeatureAPI::getInstance();
try {
    $api->setProvider($provider);
    $details = $api->getClient()->getBooleanDetails(
        $flagKey,
        false,
        new EvaluationContext($targetingKey),
    );
    if ($details->getError() !== null) {
        throw new RuntimeException((string) $details->getError()->getResolutionErrorMessage());
    }
    printf(
        "%s / %s / %s\n",
        json_encode($details->getValue(), JSON_THROW_ON_ERROR),
        $details->getVariant(),
        $details->getReason(),
    );
} finally {
    $provider->shutdown();
}
```

Run `php read-flag.php` from the application directory. The SDK flushes its exporters at process exit.

### Verify the evaluation

1. Check that the read completed without an evaluation error. Compare the returned value, variant and reason with the published rules for your subject. A successful Boolean result can be `false`.
2. In Metrics, select `otel_service` and inspect `gfeature.evaluations` and `gfeature.evaluation.duration_count`. For delta data, sum points by outcome across the selected interval. Use per-series increases for cumulative data.
3. In Logs, find `gfeature.evaluate` for the same service and flag. Match its trace and span IDs to the evaluation span in APM. Select an always-on sampler for this verification.


### Use Beacon to initialize OpenTelemetry

Use the installer in **project mode** so Beacon and application code share
the OpenTelemetry SDK. The default standalone installation uses a private SDK.
In that mode, configure the application's own SDK as shown above to export
GFeature signals. See the [Beacon PHP deployment guide](https://github.com/beacon-observability/beacon-php/blob/HEAD/docs/standalone.md#advanced-composer-project-integration).

Beacon's installer supports PHP 8.2–8.4. Project mode requires Composer, PHP's
ZIP extension, and write access to the target INI and extension directories.
From the application directory, download the installer and target the PHP binary
used to run the quickstart. Project mode updates this project's Composer files.

```bash
curl --fail --location --output /tmp/beacon-setup.php \
  https://github.com/beacon-observability/beacon-php/releases/latest/download/beacon-setup.php
php /tmp/beacon-setup.php --mode=project --project="$PWD" \
  --php-bin="$(command -v php)" --components=auto
php /tmp/beacon-setup.php doctor --mode=project --project="$PWD" \
  --php-bin="$(command -v php)"
```

Run the same read program after configuring the DataWay exporter:

```bash
php read-flag.php
```

Composer initializes the shared OpenTelemetry SDK before GFeature. See
[Beacon PHP runtime setup](https://docs.guance.com/beacon/php/).

### Runtime integration

For PHP-FPM, pass the `OTEL_*` variables to the worker pool, restart it, and
send a request that evaluates a flag. Application-owned SDK setups can supply
tracer and meter providers through GFeature's `TelemetryConfig` and manage
their own export and shutdown.
[OpenTelemetry PHP SDK configuration](https://opentelemetry.io/docs/languages/php/sdk/)

### OpenTelemetry fields

The instrumentation scope is `gfeature-php`. GFeature attaches
`gfeature.project`, `gfeature.environment`, `gfeature.mode`, and
`feature_flag.provider.name` to its metrics and spans. Your application
sets the resource attribute `service.name`, for example via `OTEL_SERVICE_NAME`.

| Signal | OTLP metrics and type | Span, span event or log | Additional metric attributes |
| --- | --- | --- | --- |
| Flag evaluation | `gfeature.evaluations` counter, `gfeature.evaluation.duration` histogram (ms) | `gfeature.evaluate` span and correlated log | All flag evaluation attributes listed below |
| Snapshot refresh | `gfeature.snapshot.refreshes` counter, `gfeature.snapshot.refresh.duration` histogram (ms) | `gfeature.snapshot.refresh` span | `gfeature.outcome` |
| Center health check | `gfeature.center.health_checks` counter, `gfeature.center.health_check.duration` histogram (ms) | `gfeature.center.health_check` span | `gfeature.outcome` |
| SSE connection | `gfeature.sse.connections` counter | `gfeature.sse.connect` span | `gfeature.outcome` |
| SSE event | `gfeature.sse.events` counter | — | `gfeature.sse.event_type` |
| OpenFeature hook | `gfeature.hook.invocations` counter | — | `gfeature.hook.stage`, `gfeature.flag_key` |
| `track()` | `gfeature.tracking.events` counter | — | `gfeature.tracking.name`, `gfeature.outcome` |

For A/B reporting, repeated evaluations by the same user each increment
`gfeature.evaluations`. Each `track` call that reaches the provider increments
`gfeature.tracking.events` by one with its tracking name and outcome. To count
payments by group or sum revenue, pass the evaluated variant and payment
value to your business analytics through the tracking handler.
Call `$provider->track('<EVENT_NAME>', $context, $eventValue, $attributes)`
to pass a payment value and attributes to the PHP handler.

SDK 0.6.0 adds result metadata to evaluation logs and spans. Metrics can be grouped by flag version and snapshot revision. [Metadata fields and additional metric dimensions](docs/sdk-setup.md#evaluation-metadata)

**Flag evaluation attributes** are present on both evaluation metrics and
the `gfeature.evaluate` span when a resolution is recorded.

| OTLP attributes | Meaning |
| --- | --- |
| `feature_flag.key`, `gfeature.flag_key` | The requested `<FLAG_KEY>` |
| `feature_flag.result.variant` | The returned variant key, or an empty string when unavailable |
| `feature_flag.result.reason`, `gfeature.reason` | The reason reported for this evaluation |
| `gfeature.outcome` | `success` or `error` |
| `gfeature.error_code`, `error.type` | `FLAG_NOT_FOUND` on an applicable error, or an empty string on success |

The snapshot refresh, health check, and SSE connection spans carry the
common attributes. Their outcome is on the metrics. Failed operations set
the span error status and record an exception.
SSE events, hooks, and tracking calls contribute counters in PHP.

The OTLP receiver stores `gfeature.evaluations` with its metric temporality.
Group by `feature_flag_key` and `feature_flag_result_variant` for evaluation counts.
Dotted attribute names become underscore-separated tags. Instrument names retain
their dots, as in `gfeature.evaluation.duration_count`.

## Local and remote evaluation

Use the [connection settings](#connect-to-dataway) and the same Flag Key and targeting key for both modes.

For a runnable example, save the [first flag example](#read-your-first-flag) as `read-flag.php` in your application. Install the telemetry dependencies and apply the [DataWay exporter settings](docs/sdk-setup.md#send-telemetry-to-guance), then run either mode.

```sh
GFEATURE_MODE=local_snapshot OTEL_PHP_AUTOLOAD_ENABLED=true php read-flag.php
GFEATURE_MODE=remote_ofrep OTEL_PHP_AUTOLOAD_ENABLED=true php read-flag.php
```

A successful read prints the value, variant and reason for this subject. Both `true` and `false` are valid Boolean results.

## Evaluation modes and advanced configuration

`Mode::LOCAL_SNAPSHOT` validates and evaluates snapshots in-process. It
supports segments, prerequisites, time windows, percentage allocation, ETag,
atomic disk cache, stale/max-stale handling, and monotonic revisions. The local
Provider verifies RFC 8785 JCS/SHA-256 on network and cache reads. The SDK accepts checksum-only delivery. Signed snapshots, nonempty trust bundles and attempts to enable Ed25519 verification are rejected.
Use `Snapshot::fromJson()` for wire data with integrity so empty objects remain
distinct from empty arrays. Polling is cooperative. A due
refresh runs before an evaluation. For realtime updates in a long-running PHP
process, run the blocking SSE worker explicitly. Capture the stop flag by
reference so the worker sees changes made by the application's signal handler.

```php
$stopping = false;
// The application's signal handler sets $stopping to true.
$provider->runSseWorker(function () use (&$stopping): bool {
    return $stopping;
});
```

For an `initialSnapshot` carrying a checksum, pass the original JSON string or a
`Snapshot::fromJson(...)` instance. A PHP associative array cannot preserve the
difference between an empty JSON object and array, so pass the wire representation to preserve the checksum.

For rollback protection outside the replaceable cache, pass an implementation
of `SnapshotRevisionGuard` as `snapshotRevisionGuard`. Its
`checkAndAdvance(SnapshotCheckpoint)` method must atomically persist the
per-scope high-water mark; errors prevent installation. The option is
local-snapshot only.

`Mode::REMOTE_OFREP` performs a startup center health check and resolves flags
through OFREP. Set `disableRemoteHealthCheck` only when another startup gate
already proves center availability.

Every top-level context, object value, and programmatic snapshot JSON graph is
limited to 100,000 logical value nodes and 128 levels. Validation happens before
normalization or serialization, including PHP arrays whose shared storage has no
stable user-visible identity.

The upstream PHP SDK provides Provider resolution and hooks, but not a Provider
shutdown lifecycle or complete eventing API. GFeature therefore initializes in
the constructor and exposes `shutdown()`, `addEventListener()`, `track()`,
`diagnostics()`, `refresh()`, `checkHealth()`, and `resolveWithMetadata()` as direct extensions.
Use a single evaluation to read the selected variant and its revision in either mode.

```php
$result = $provider->resolveWithMetadata('<FLAG_KEY>', false, $context);
$revision = $result->metadata['gfeature.snapshot_revision'] ?? null;
```

Local evaluations use the evaluated snapshot's revision. Remote evaluations expose the metadata supplied by OFREP. A missing revision stays absent.
Shutdown is idempotent and terminal; construct a new Provider to initialize
again.

Run `composer verify` before packaging.

## Guance DataWay

Set `GFEATURE_ENDPOINT` to the site URL and `GFEATURE_CLIENT_TOKEN` to the workspace
Client Token. Set `GFEATURE_ENVIRONMENT` to the published environment key.
`GFEATURE_PROJECT` is optional on DataWay.
See [SDK setup and the local mock](docs/sdk-setup.md#connect-through-guance-dataway).

When a snapshot request is refused or a published view is explicitly empty, the
provider stops evaluating the previous snapshot. The built-in cache records the
invalidation for the same endpoint and credential scope, so a restart cannot
restore the invalidated data. Temporary network or service failures can still
use an eligible cached snapshot within the configured max-stale period.
