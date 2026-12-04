<?php

declare(strict_types=1);

namespace GFeature;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Throwable;

/** @internal */
final class DataKitMetrics
{
    private const BOUNDS = [1, 5, 10, 25, 50, 100, 250, 500, 1000, 5000];
    /** @var array<string,array{name:string,tags:array<string,string>,sum:float,count:int,min:float,max:float,buckets:list<int>}> */
    private array $series = [];
    /** @var array<string,string> */
    private array $resource;

    public static function configured(?LoggerInterface $logger): ?self
    {
        $mode = getenv('GFEATURE_METRICS_EXPORTER');
        if ($mode === false || $mode === '' || $mode === 'otel') return null;
        if ($mode !== 'datakit') throw new InvalidArgumentException('GFEATURE_METRICS_EXPORTER must be otel or datakit');
        $url = (string) getenv('GFEATURE_DATAKIT_METRICS_ENDPOINT');
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['fragment'])
            || ($parts['path'] ?? '') !== '/v1/write/metric') {
            throw new InvalidArgumentException('GFEATURE_DATAKIT_METRICS_ENDPOINT must be an HTTP(S) /v1/write/metric URL');
        }
        return new self($url, new NativeHttpTransport(), $logger);
    }

    public function __construct(private readonly string $url, private readonly HttpTransport $http, private readonly ?LoggerInterface $logger)
    {
        $this->resource = ['scope_name' => 'gfeature-php', '__temporality' => 'delta',
            'service_instance_id' => gethostname() . ':' . getmypid()];
        $service = getenv('OTEL_SERVICE_NAME');
        if ($service !== false && $service !== '') $this->resource['service'] = $service;
    }

    public function createCounter(string $name): DataKitInstrument
    {
        return new DataKitInstrument($this, $name);
    }

    public function createHistogram(string $name, string $unit): DataKitInstrument
    {
        return new DataKitInstrument($this, $name);
    }

    /** @param array<string,scalar> $attributes */
    public function observe(string $name, float $value, array $attributes, bool $histogram): void
    {
        $tags = $this->resource;
        foreach ($attributes as $key => $v) {
            $label = is_bool($v) || is_float($v) ? (string) json_encode($v, JSON_THROW_ON_ERROR) : (string) $v;
            if (strlen($label) > 512) return;
            $tags[str_replace('.', '_', $key)] = $label;
        }
        if ($histogram) $tags['unit'] = 'ms';
        ksort($tags);
        $key = $name . serialize($tags);
        if (!isset($this->series[$key])) {
            if (count($this->series) >= 128) return;
            $this->series[$key] = ['name' => $name, 'tags' => $tags, 'sum' => 0.0, 'count' => 0,
                'min' => $value, 'max' => $value, 'buckets' => $histogram ? array_fill(0, count(self::BOUNDS) + 1, 0) : []];
        }
        $series = &$this->series[$key];
        $series['sum'] += $value;
        if ($histogram) {
            $series['count']++;
            $series['min'] = min($series['min'], $value);
            $series['max'] = max($series['max'], $value);
            foreach (self::BOUNDS as $i => $bound) {
                if ($value <= $bound) $series['buckets'][$i]++;
            }
            $series['buckets'][count(self::BOUNDS)]++;
        }
    }

    public function flush(): void
    {
        $batch = $this->series;
        $this->series = [];
        if ($batch === []) return;
        $stamp = (int) round(microtime(true) * 1_000_000) * 1000;
        $points = [];
        foreach ($batch as $series) {
            $name = $series['name'];
            $point = ['measurement' => 'otel_service', 'tags' => $series['tags'], 'time' => $stamp];
            if ($series['buckets'] === []) {
                $points[] = $point + ['fields' => [$name => $series['sum']]];
                continue;
            }
            $points[] = $point + ['fields' => [$name . '_sum' => $series['sum'], $name . '_count' => $series['count'],
                $name . '_min' => $series['min'], $name . '_max' => $series['max']]];
            foreach ($series['buckets'] as $i => $count) {
                $point['tags']['le'] = (string) (self::BOUNDS[$i] ?? '+Inf');
                $points[] = $point + ['fields' => [$name . '_bucket' => $count]];
            }
        }
        try {
            $response = $this->http->request('POST', $this->url, ['Content-Type' => 'application/json'],
                json_encode($points, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), 2000, 8192);
            if ($response->status < 200 || $response->status >= 300) {
                $this->logger?->warning('DataKit metric batch dropped', ['status' => $response->status]);
            }
        } catch (Throwable) {
            $this->logger?->warning('DataKit metric batch could not be delivered');
        }
    }

    public function __destruct()
    {
        $this->flush();
    }
}
