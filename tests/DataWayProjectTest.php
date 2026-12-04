<?php

declare(strict_types=1);

namespace GFeature\Tests;

use GFeature\Config;
use GFeature\GFeatureProvider;
use GFeature\HttpResponse;
use GFeature\Mode;
use GFeature\SnapshotSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DataWayProjectTest extends TestCase
{
    public static function projects(): array
    {
        return [[''], ['checkout']];
    }

    #[DataProvider('projects')]
    public function testOptionalProjectUsesTheNormalSnapshotAndCredentialCache(string $project): void
    {
        $directory = sys_get_temp_dir() . '/gfeature-optional-project-' . bin2hex(random_bytes(8));
        $transport = new FakeHttpTransport();
        $make = static fn(string $token, string $env = 'prod'): GFeatureProvider => new GFeatureProvider(MetricsFixture::config(
            project: $project, environment: $env, endpoint: 'https://test.invalid', clientToken: $token,
            cacheDir: $directory, httpTransport: $transport, disableSse: true,
        ));
        $body = file_get_contents(dirname(__DIR__) . '/testdata/snapshot-integrity/backend-checksum.json');
        self::assertIsString($body);
        $ok = new HttpResponse(200, [], $body);
        try {
            $transport->responses[] = $ok;
            $live = $make('one');
            try {
                self::assertSame('紧凑', $live->resolveStringValue('layout', 'fallback')->getValue());
                self::assertSame(5, $live->diagnostics()->revision);
                $query = $project === '' ? [] : ['project' => $project];
                self::assertSame($query + ['environment' => 'prod', 'to_headless' => 'true'], self::lastQuery($transport));
            } finally { $live->shutdown(); }

            $transport->responses[] = $ok;
            try {
                $make('one', 'other');
                self::fail('unexpected snapshot scope');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('snapshot scope', $error->getMessage());
            }
            $transport->responses[] = new HttpResponse(503, [], '');
            $cached = $make('one');
            try {
                self::assertSame(SnapshotSource::CACHE, $cached->diagnostics()->snapshotSource);
            } finally { $cached->shutdown(); }
            foreach ([['two', 503], ['one', 403], ['one', 503]] as [$token, $status]) {
                $transport->responses[] = new HttpResponse($status, [], '');
                try {
                    $make($token);
                    self::fail('unexpected cache recovery');
                } catch (RuntimeException $error) {
                    self::assertStringContainsString((string)$status, $error->getMessage());
                }
            }
        } finally {
            if (is_dir($directory)) {
                $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($files as $file) {
                    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
                }
                rmdir($directory);
            }
        }
    }

    public function testRemoteEvaluationSendsOnlyTheConfiguredScope(): void
    {
        $transport = new FakeHttpTransport();
        $options = ['environment' => 'prod', 'endpoint' => 'https://test.invalid', 'clientToken' => 'one',
            'mode' => Mode::REMOTE_OFREP, 'disableRemoteHealthCheck' => true, 'httpTransport' => $transport];
        foreach ([[], ['project' => 'checkout']] as $scope) {
            $transport->responses[] = new HttpResponse(200, [], '{"key":"hello","value":"ok","variant":"a","reason":"STATIC"}');
            $provider = new GFeatureProvider(MetricsFixture::config(...($scope + $options)));
            try {
                self::assertSame('ok', $provider->resolveStringValue('hello', 'fallback')->getValue());
                self::assertSame($scope + ['environment' => 'prod', 'to_headless' => 'true'], self::lastQuery($transport));
            } finally { $provider->shutdown(); }
        }
        $this->expectException(\InvalidArgumentException::class);
        MetricsFixture::config(environment: 'prod', endpoint: 'https://center.invalid');
    }

    /** @return array<string, mixed> */
    private static function lastQuery(FakeHttpTransport $transport): array
    {
        $request = $transport->requests[array_key_last($transport->requests)];
        parse_str((string)parse_url($request[1], PHP_URL_QUERY), $query);
        return $query;
    }
}
