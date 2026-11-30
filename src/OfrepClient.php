<?php

declare(strict_types=1);

namespace GFeature;

final class OfrepClient
{
    public function __construct(
        private readonly Config $config,
        private readonly Transport $transport,
        private readonly Telemetry $telemetry,
    ) {
    }

    public function checkHealth(): void
    {
        $this->telemetry->operation('gfeature.center.health_check', function (): void {
            $response = $this->transport->request('GET', $this->config->runtimeUrl('/healthz'));
            if ($response->status < 200 || $response->status >= 300) {
                throw new \RuntimeException("health endpoint returned HTTP {$response->status}");
            }
        });
    }

    /** @param array<string, mixed> $context */
    public function evaluate(string $flagKey, mixed $defaultValue, array $context): Resolution
    {
        if ($flagKey === '' || $flagKey === '.' || $flagKey === '..' || strpbrk($flagKey, "\r\n\0") !== false) {
            return Resolution::error($defaultValue, 'FLAG_NOT_FOUND', 'invalid flag key');
        }
        try {
            $response = $this->transport->request(
                'POST',
                $this->config->runtimeUrl('/ofrep/v1/evaluate/flags/') . rawurlencode($flagKey),
                ['context' => $context],
            );
        } catch (\Throwable $error) {
            return Resolution::error($defaultValue, 'GENERAL', $error->getMessage());
        }
        try {
            $result = Transport::parseObject($response);
        } catch (\Throwable $error) {
            return Resolution::error($defaultValue, $response->status === 404 ? 'FLAG_NOT_FOUND' : 'PARSE_ERROR', $error->getMessage());
        }
        $errorCode = null;
        if (array_key_exists('errorCode', $result)) {
            if (!is_string($result['errorCode']) || $result['errorCode'] === '') {
                return Resolution::error($defaultValue, 'PARSE_ERROR', 'remote evaluation returned an invalid errorCode');
            }
            $errorCode = $result['errorCode'];
        }
        if ($response->status < 200 || $response->status >= 300 || $errorCode !== null) {
            $details = $result['errorDetails'] ?? "remote evaluation returned HTTP {$response->status}";
            if (!is_string($details)) {
                return Resolution::error($defaultValue, 'PARSE_ERROR', 'remote evaluation returned invalid errorDetails');
            }
            return Resolution::error($defaultValue, $errorCode ?? 'GENERAL', $details);
        }
        if (($result['key'] ?? null) !== $flagKey) {
            return Resolution::error($defaultValue, 'PARSE_ERROR', 'remote evaluation returned an invalid flag key');
        }
        if (!array_key_exists('value', $result) && (isset($result['variant']) || !in_array($result['reason'] ?? '', ['', 'DEFAULT', 'UNKNOWN'], true))) {
            return Resolution::error($defaultValue, 'PARSE_ERROR', 'remote evaluation selected a result without a value');
        }
        if (array_key_exists('value', $result) && !SnapshotValidator::validJson($result['value'])) {
            return Resolution::error($defaultValue, 'PARSE_ERROR', 'remote value is not interoperable JSON');
        }
        $metadataValue = $result['metadata'] ?? [];
        if (!is_array($metadataValue)) {
            return Resolution::error($defaultValue, 'PARSE_ERROR', 'remote evaluation returned invalid metadata');
        }
        $metadata = [];
        foreach ($metadataValue as $key => $value) {
            if (is_bool($value) || is_string($value) || SnapshotValidator::isNumber($value)) {
                $metadata[(string) $key] = $value;
            }
        }

        return new Resolution(
            array_key_exists('value', $result) ? $result['value'] : $defaultValue,
            isset($result['variant']) && is_string($result['variant']) ? $result['variant'] : null,
            isset($result['reason']) && is_string($result['reason']) ? $result['reason'] : 'UNKNOWN',
            metadata: $metadata,
        );
    }
}
