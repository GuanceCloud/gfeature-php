# GFeature PHP Provider

`gfeature/openfeature-provider` is the PHP OpenFeature Provider for GFeature's
snapshot and OFREP contracts. It requires PHP 8.1 or later.

To add the published provider to your application, register its repository with Composer.

```sh
composer config repositories.gfeature git https://github.com/GuanceCloud/gfeature-php.git
composer require gfeature/openfeature-provider
```

**For the default OTel metrics path and for tracing, configure OpenTelemetry.**
Enable the OpenTelemetry SDK through Composer autoload before registering
GFeature. The Metrics exporter sends evaluation counts and latency. The
Trace exporter sends evaluation spans. [Beacon](#use-beacon-to-initialize-opentelemetry)
can also prepare this setup in Composer project mode.

- [Install and configure Beacon or OpenTelemetry](#beacon-and-opentelemetry)
- [Register the Provider and read a flag](#read-your-first-flag)
- [Verify in Guance](#verify-the-evaluation)

## Send metrics to the gfeature measurement

For local snapshot or remote OFREP evaluation, select the DataKit exporter and
set the URL of your DataKit HTTP metric writer before starting the application.

```sh
export GFEATURE_METRICS_EXPORTER=datakit
export GFEATURE_DATAKIT_METRICS_ENDPOINT='<YOUR_DATAKIT_BASE_URL>/v1/write/metric'
# export OTEL_SERVICE_NAME=checkout-api  # Optional service label for filtering metrics.
```

`OTEL_SERVICE_NAME` is optional. When it is unset or empty, metrics still go to
`gfeature` and the writer omits the `service` tag. Set it to your application's
service name to filter by service.

Set the [flag connection variables](#local-and-remote-evaluation) for your flag service or the local mock. The example reads the Boolean flag `demo.enabled` and flushes metrics on shutdown.

From the PHP SDK directory containing `composer.json`, install the dependencies for the [PHP example](examples/read-flag.php).

```sh
composer install
```

```sh
GFEATURE_MODE=local_snapshot php examples/read-flag.php
GFEATURE_MODE=remote_ofrep php examples/read-flag.php
```

Group the evaluation count by `gfeature_mode` to see `local_snapshot` and `remote_ofrep` separately.

In Guance Metrics, select **gfeature** and sum **gfeature.evaluations** over the
time window. Filter on `gfeature_outcome=success`, then group by
`feature_flag_result_variant`. Each point contains the increment for that
interval. Duration fields use milliseconds and include cumulative buckets.

PHP flushes at provider shutdown or request teardown. For a long-running worker,
call `$provider->flushMetrics()` from its timer (for example, every ten seconds).

Tracing uses the application's OpenTelemetry tracer. To return metric export to the
application's meter, set `GFEATURE_METRICS_EXPORTER=otel`.

## Local and remote evaluation

[Start the local mock](docs/sdk-setup.md#start-the-local-mock) and export its
`GFEATURE_*` connection settings. For a published flag, set the following in your application
shell and substitute its Boolean flag key in the example.

```sh
export GFEATURE_ENDPOINT='<YOUR_DATAWAY_BASE_URL>'
export GFEATURE_CLIENT_TOKEN='<YOUR_WORKSPACE_CLIENT_TOKEN>'
export GFEATURE_ENVIRONMENT='<YOUR_ENVIRONMENT_KEY>'
# export GFEATURE_PROJECT=checkout  # Optional business name.
```

Choose a name such as `checkout` or
`growth-experiment` if you want to label SDK telemetry. The SDK sends
`project` only when configured. Kodo uses the Client Token to select the
workspace, so both settings read the same flags for the same environment and context.

For a direct-center connection, use the project in that center’s snapshot.
The bundled mock uses `demo`.

To run this example with the accompanying SDK source, run `composer install` in the PHP SDK directory and save `read-flag.php` next to its `composer.json`.

```php
<?php

use GFeature\Config;
use GFeature\GFeatureProvider;
use OpenFeature\implementation\flags\Attributes;
use OpenFeature\implementation\flags\EvaluationContext;
use OpenFeature\OpenFeatureAPI;

require __DIR__ . '/vendor/autoload.php';

$provider = new GFeatureProvider(Config::fromEnvironment());
try {
    $api = OpenFeatureAPI::getInstance();
    $api->setProvider($provider);
    $context = new EvaluationContext('user-42', new Attributes(['plan' => 'pro']));
    $result = $api->getClient()->getBooleanDetails('demo.enabled', false, $context);
    printf("%s / %s / %s\n", json_encode($result->getValue()), $result->getVariant(), $result->getReason());
} finally {
    $provider->shutdown();
}
```

**Local snapshot.** The provider downloads the snapshot and evaluates the rule in your process.

```sh
GFEATURE_MODE=local_snapshot php read-flag.php
```

**Remote OFREP.** The provider sends the flag key and evaluation context to the endpoint for each read.

```sh
GFEATURE_MODE=remote_ofrep php read-flag.php
```

With the bundled mock, both runs print `true / on / TARGETING_MATCH`.

## Beacon and OpenTelemetry

### 1. Install GFeature and OpenTelemetry

In the same application, add the OpenTelemetry SDK, OTLP exporters and HTTP
transport used by the example. GFeature sends its own metric deltas directly
to DataKit. The OTLP exporters handle traces and other application metrics.

```bash
composer require open-telemetry/sdk open-telemetry/exporter-otlp php-http/guzzle7-adapter
```

[OpenTelemetry PHP SDK](https://opentelemetry.io/docs/languages/php/sdk/)
· [OTLP exporter dependencies](https://opentelemetry.io/docs/languages/php/exporters/#otlp)

### 2. Configure DataKit and the PHP runtime

In the target Guance workspace, open **Integrations → DataKit** for the
installation command. On an existing DataKit host, edit its OpenTelemetry
input configuration. With the default Linux installation, copy the sample
only if an OpenTelemetry input is not already configured:

```bash
sudo cp /usr/local/datakit/conf.d/samples/opentelemetry.conf.sample \
  /usr/local/datakit/conf.d/opentelemetry.conf
```

In that input, update the existing HTTP block to receive both signals:

```toml
[[inputs.opentelemetry]]
  [inputs.opentelemetry.http]
    http_status_ok = 200
    trace_api = "/otel/v1/traces"
    metric_api = "/otel/v1/metrics"
```

Restart DataKit on its host, then check connectivity from the PHP runtime's
host or container:

```bash
sudo datakit service restart   # on the DataKit host
curl -fsS http://127.0.0.1:9529/v1/ping
```

Use `127.0.0.1` when PHP and DataKit share a network namespace. Otherwise
use DataKit's reachable private address in the ping and OTLP endpoint.
[DataKit OpenTelemetry input](https://docs.guance.com/integrations/opentelemetry/)

[Start the local mock](docs/sdk-setup.md#start-the-local-mock) for the example.
Set its flag configuration and both OTLP exporters in the application shell:

```bash
export GFEATURE_ENDPOINT='<YOUR_LOCAL_MOCK_ORIGIN>'
export GFEATURE_CLIENT_TOKEN=local-example
export GFEATURE_PROJECT=demo
export GFEATURE_ENVIRONMENT=development

export OTEL_PHP_AUTOLOAD_ENABLED=true
export OTEL_SERVICE_NAME=gfeature-php-demo  # Optional. The APM example below filters by this name.
export GFEATURE_METRICS_EXPORTER=datakit
export GFEATURE_DATAKIT_METRICS_ENDPOINT=http://127.0.0.1:9529/v1/write/metric
export OTEL_TRACES_EXPORTER=otlp
export OTEL_METRICS_EXPORTER=otlp
export OTEL_LOGS_EXPORTER=none
export OTEL_EXPORTER_OTLP_PROTOCOL=http/protobuf
export OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:9529/otel
```

`GFEATURE_ENDPOINT` points to the flag mock or your configuration service.
`OTEL_EXPORTER_OTLP_ENDPOINT` points to DataKit. With `http/protobuf`, the
exporter appends `/v1/traces` and `/v1/metrics` to the shared `/otel` base path.

### Read your first flag

Save this as `demo.php` next to your application's `composer.json`. The OpenTelemetry SDK uses the `OTEL_*` settings
above to initialize the OTLP trace and metric exporters before GFeature reads
the first flag.

```php
<?php

use GFeature\Config;
use GFeature\GFeatureProvider;
use OpenFeature\implementation\flags\Attributes;
use OpenFeature\implementation\flags\EvaluationContext;
use OpenFeature\OpenFeatureAPI;
use OpenTelemetry\API\Globals;

// Composer loads the OpenTelemetry SDK when OTEL_PHP_AUTOLOAD_ENABLED=true.
require_once __DIR__ . '/vendor/autoload.php';

// Initialize the SDK's configured tracer and meter before creating GFeature.
Globals::tracerProvider();
Globals::meterProvider();

$provider = new GFeatureProvider(Config::fromEnvironment());
$api = OpenFeatureAPI::getInstance();
try {
    $api->setProvider($provider);
    $details = $api->getClient()->getBooleanDetails(
        'demo.enabled',
        false,
        new EvaluationContext('user-42', new Attributes(['plan' => 'pro'])),
    );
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

Run `php demo.php` from the application directory. The SDK flushes its exporters at process exit.

### Verify the evaluation

1. Confirm the output is `true / on / TARGETING_MATCH`.
2. In Guance **APM → Traces**, select the last 15 minutes, filter by service
   `gfeature-php-demo`, and open a `gfeature.evaluate` span. Check
   `feature_flag.key=demo.enabled` and `feature_flag.result.variant=on`.
3. In Guance **Metrics**, select the `gfeature` measurement and filter by
   `gfeature_outcome=success`. Sum `gfeature.evaluations`
   over the run and group by `feature_flag_result_variant`. One successful read
   of the demo flag adds one to `on`. For latency, inspect
   the number of timed reads in `gfeature.evaluation.duration_count` and their
   total milliseconds in `gfeature.evaluation.duration_sum`.

If traces arrive but counts are missing, confirm the running service has
`GFEATURE_METRICS_EXPORTER=datakit` and that its DataKit HTTP writer accepts
`POST /v1/write/metric`. Close the GFeature provider before the process exits.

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

Run the same demo with the `OTEL_*` settings above:

```bash
php demo.php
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

| Signal | OTLP metrics and type | OTLP span or span event | Additional metric attributes |
| --- | --- | --- | --- |
| Flag evaluation | `gfeature.evaluations` counter, `gfeature.evaluation.duration` histogram (ms) | `gfeature.evaluate` span | All flag evaluation attributes listed below |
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
Call `$provider->track('checkout_completed', $context, 19.0, ['currency' => 'EUR'])`
to pass a payment value and attributes to the PHP handler.

**Flag evaluation attributes** are present on both evaluation metrics and
the `gfeature.evaluate` span when a resolution is recorded.

| OTLP attributes | Example value |
| --- | --- |
| `feature_flag.key`, `gfeature.flag_key` | `demo.enabled` |
| `feature_flag.result.variant` | `on`, or an empty string if no variant was returned |
| `feature_flag.result.reason`, `gfeature.reason` | `TARGETING_MATCH` |
| `gfeature.outcome` | `success` or `error` |
| `gfeature.error_code`, `error.type` | `FLAG_NOT_FOUND` on an applicable error, or an empty string on success |

The snapshot refresh, health check, and SSE connection spans carry the
common attributes. Their outcome is on the metrics. Failed operations set
the span error status and record an exception.
SSE events, hooks, and tracking calls contribute counters in PHP.

The direct writer stores `gfeature.evaluations` in the `gfeature` measurement.
Group by `feature_flag_key` and `feature_flag_result_variant` for evaluation counts.
Dotted attribute names become underscore-separated tags. Instrument names retain
their dots, as in `gfeature.evaluation.duration_count`.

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
$result = $provider->resolveWithMetadata('demo.enabled', false, $context);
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
