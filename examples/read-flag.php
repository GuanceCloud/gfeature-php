<?php

use GFeature\Config;
use GFeature\GFeatureProvider;
use OpenFeature\implementation\flags\EvaluationContext;
use OpenFeature\OpenFeatureAPI;
use OpenTelemetry\API\Globals;

require dirname(__DIR__) . '/vendor/autoload.php';

$flagKey = getenv('FLAG_KEY');
$targetingKey = getenv('TARGETING_KEY');
if ($flagKey === false || trim($flagKey) === '') {
    throw new InvalidArgumentException('Set FLAG_KEY to your published Boolean flag key');
}
if ($targetingKey === false || trim($targetingKey) === '') {
    throw new InvalidArgumentException("Set TARGETING_KEY to the subject's stable ID");
}

$provider = new GFeatureProvider(Config::fromEnvironment());
try {
    $api = OpenFeatureAPI::getInstance();
    $api->setProvider($provider);
    $context = new EvaluationContext($targetingKey);
    foreach (array_slice($argv, 1) ?: ['1'] as $window) {
        $count = filter_var($window, FILTER_VALIDATE_INT);
        if ($count === false || $count < 1) {
            throw new InvalidArgumentException('expected a positive evaluation count');
        }
        for ($i = 0; $i < $count; $i++) {
            $result = $api->getClient()->getBooleanDetails($flagKey, false, $context);
            if ($result->getError() !== null) {
                throw new RuntimeException((string) $result->getError()->getResolutionErrorMessage());
            }
            printf("%s / %s / %s\n", json_encode($result->getValue()), $result->getVariant(), $result->getReason());
        }
        $provider->flushMetrics();
        $meters = Globals::meterProvider();
        if (is_callable([$meters, 'forceFlush']) && !$meters->forceFlush()) {
            error_log('OTLP Metrics flush failed');
        }
    }
} finally {
    $provider->shutdown();
}
