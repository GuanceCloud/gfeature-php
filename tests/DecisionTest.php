<?php

declare(strict_types=1);

namespace GFeature\Tests;

use GFeature\Decision;
use GFeature\GFeatureProvider;
use GFeature\Mode;
use OpenFeature\implementation\flags\Attributes;
use OpenFeature\implementation\flags\EvaluationContext;
use OpenFeature\interfaces\hooks\Hook;
use OpenFeature\OpenFeatureAPI;
use PHPUnit\Framework\TestCase;

final class DecisionTest extends TestCase
{
    public function testDecisionsThroughClient(): void
    {
        foreach ([Mode::LOCAL_SNAPSHOT, Mode::REMOTE_OFREP] as $mode) {
            $endpoint = getenv('GFEATURE_TEST_OFREP_ENDPOINT');
            if ($mode === Mode::REMOTE_OFREP && !$endpoint) continue;
            $source = $mode === Mode::LOCAL_SNAPSHOT
                ? ['initialSnapshot' => file_get_contents(dirname(__DIR__) . '/testdata/evaluator-rollout/snapshot.json')]
                : ['endpoint' => $endpoint];
            $provider = new GFeatureProvider(MetricsFixture::config('rollout', 'test', ...['mode' => $mode, ...$source]));
            $api = OpenFeatureAPI::getInstance();
            $api->setProvider($provider);
            $client = $api->getClient();
            $user = new EvaluationContext('user-3');
            try {
                $ok = Decision::getStringDecision($client, 'version-targeting', 'fallback', $user, branch: 'safe');
                self::assertSame(['old', 'control', 'control', 'evaluation'], [$ok->value, $ok->variant, $ok->branchKey, $ok->branchSource]);
                foreach (['safe', null] as $branch) {
                    $d = Decision::getBooleanDecision($client, 'version-targeting', false, $user, $branch);
                    self::assertSame([false, null, 'ERROR', 'TYPE_MISMATCH', $branch, $branch === null ? 'none' : 'caller'],
                        [$d->value, $d->variant, $d->reason, $d->errorCode, $d->branchKey, $d->branchSource]);
                }
                if ($mode === Mode::LOCAL_SNAPSHOT) {
                    $bad = new EvaluationContext('user-3', new Attributes(['invalid' => INF]));
                    $d = Decision::getStringDecision($client, 'version-targeting', 'old', $bad);
                    self::assertSame(['INVALID_CONTEXT', 'control', 'snapshot'], [$d->errorCode, $d->branchKey, $d->branchSource]);
                }
                $hook = $this->createStub(Hook::class);
                $hook->method('supportsFlagValueType')->willReturn(true);
                $hook->method('after')->willThrowException(new \RuntimeException('application rejected result'));
                $client->addHooks($hook);
                $rejected = Decision::getStringDecision($client, 'version-targeting', 'fallback', $user, 'safe');
                self::assertSame(['fallback', 'GENERAL', null, 'safe', 'caller'],
                    [$rejected->value, $rejected->errorCode, $rejected->variant, $rejected->branchKey, $rejected->branchSource]);
            } finally { $provider->shutdown(); }
        }
    }
}
