<?php

declare(strict_types=1);

namespace GFeature\Tests;

use GFeature\CacheStore;
use GFeature\Config;
use GFeature\Integrity;
use GFeature\Snapshot;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CacheStoreTest extends TestCase
{
    public function testVerifiedCandidateRepairsRejectedCache(): void
    {
        $directory = self::directory();
        $config = new Config('conformance', 'test', cacheDir: $directory);
        $path = $directory . '/conformance-test.json';
        file_put_contents($path, '{not-json');
        $rejected = file_get_contents($path);

        try {
            CacheStore::load($config, []);
            self::fail('invalid cache was loaded');
        } catch (RuntimeException) {
        }
        $wrong = new Snapshot([...self::snapshot(4, 4)->data(), 'project' => 'other']);
        $this->expectCandidateRejection($config, $wrong);
        self::assertSame($rejected, file_get_contents($path));

        CacheStore::save($config, self::snapshot(4, 4), []);
        self::assertSame(4, CacheStore::load($config, [])[0]->revision());
        self::removeDirectory($directory);
    }

    public function testNewlyTrustedSignedCandidateRepairsUntrustedCache(): void
    {
        $directory = self::directory();
        $config = new Config('conformance', 'test', cacheDir: $directory, requireSignedSnapshots: true);
        $path = $directory . '/conformance-test.json';
        file_put_contents($path, self::snapshot(3, 3)->toJson());
        $keyPair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keyPair);
        $publicKey = sodium_crypto_sign_publickey($keyPair);
        $signed = new Snapshot(Integrity::seal(self::snapshot(4, 4)->data(), 'primary', $secretKey));

        try {
            CacheStore::load($config, ['primary' => $publicKey]);
            self::fail('unsigned cache was loaded');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('signature is required', $error->getMessage());
        }
        CacheStore::save($config, $signed, ['primary' => $publicKey]);

        self::assertSame(4, CacheStore::load($config, ['primary' => $publicKey])[0]->revision());
        self::removeDirectory($directory);
    }

    public function testOlderAndIdenticalRevisionsDoNotReplaceCache(): void
    {
        $directory = self::directory();
        $config = new Config('conformance', 'test', cacheDir: $directory);
        CacheStore::save($config, self::snapshot(3, 3), []);

        $path = $directory . '/conformance-test.json';
        $marker = 1_704_067_200;
        touch($path, $marker);
        $expected = file_get_contents($path);
        self::assertIsString($expected);

        CacheStore::save($config, self::snapshot(2, 2), []);
        CacheStore::save($config, self::snapshot(3, 3), []);
        clearstatcache(true, $path);

        self::assertSame($expected, file_get_contents($path));
        self::assertSame($marker, filemtime($path));
        self::assertSame(3, CacheStore::load($config, [])[0]->revision());

        try {
            CacheStore::save($config, self::snapshot(3, 30), []);
            self::fail('same revision conflict was accepted');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('changed immutable content', $error->getMessage());
        }
        self::assertSame($expected, file_get_contents($path));

        self::removeDirectory($directory);
    }

    public function testScopesWithIdenticalLegacyNamesRetainIndependentRevisions(): void
    {
        $directory = self::directory();
        $first = new Config('sales-eu', 'prod', cacheDir: $directory);
        $second = new Config('sales', 'eu-prod', cacheDir: $directory);
        try {
            foreach ([$first, $second] as $i => $config) {
                $data = self::snapshot($i + 1, 1)->data();
                $data['project'] = $config->project;
                $data['environment'] = $config->environment;
                CacheStore::save($config, new Snapshot($data), []);
            }
            self::assertSame(1, CacheStore::load($first, [])[0]->revision());
            self::assertSame(2, CacheStore::load($second, [])[0]->revision());
        } finally {
            self::removeDirectory($directory);
        }
    }

    private static function snapshot(int $revision, int $value): Snapshot
    {
        $data = ConformanceTest::json('/testdata/evaluator-v1/vectors.json')['snapshot'];
        $data['revision'] = $revision;
        $data['etag'] = "snapshot-{$revision}";
        $data['flags']['disabled']['offVariant'] = 'one';
        $data['flags']['disabled']['variants']['one'] = $value;

        return new Snapshot($data);
    }

    private function expectCandidateRejection(Config $config, Snapshot $snapshot): void
    {
        try {
            CacheStore::save($config, $snapshot, []);
            self::fail('wrong-scope candidate was saved');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('scope mismatch', $error->getMessage());
        }
    }

    private static function directory(): string
    {
        $directory = sys_get_temp_dir() . '/gfeature-php-cache-' . bin2hex(random_bytes(8));
        mkdir($directory, 0750, true);

        return $directory;
    }

    private static function removeDirectory(string $directory): void
    {
        foreach (glob($directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($directory);
    }
}
