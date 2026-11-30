<?php

use GFeature\Config;
use GFeature\GFeatureProvider;
use OpenFeature\implementation\flags\Attributes;
use OpenFeature\implementation\flags\EvaluationContext;
use OpenFeature\OpenFeatureAPI;

require dirname(__DIR__) . '/vendor/autoload.php';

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
