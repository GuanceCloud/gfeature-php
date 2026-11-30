<?php

declare(strict_types=1);

namespace GFeature;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class CacheStore
{
    /** @return array{epoch: string, emptyRevision: int, blocked: bool} */
    public static function invalidation(Config $config): array
    {
        $empty = ['epoch' => '', 'emptyRevision' => 0, 'blocked' => false];
        if ($config->cacheDir === '') return $empty;
        $path = self::path($config) . '.invalidation';
        clearstatcache(true, $path);
        if (!is_file($path)) return $empty;
        $raw = file_get_contents($path, false, null, 0, 512);
        $record = $raw === false ? null : json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        if (!is_array($record) || !is_string($record['epoch'] ?? null) || $record['epoch'] === ''
            || !is_int($record['emptyRevision'] ?? null) || $record['emptyRevision'] < 0
            || !is_bool($record['blocked'] ?? null)) {
            throw new RuntimeException('snapshot cache invalidation is invalid');
        }
        return ['epoch' => $record['epoch'], 'emptyRevision' => $record['emptyRevision'], 'blocked' => $record['blocked']];
    }

    public static function invalidate(Config $config, ?int $emptyRevision = null): string
    {
        if ($config->cacheDir === '') return '';
        return self::withLock($config, static function () use ($config, $emptyRevision): string {
            $epoch = bin2hex(random_bytes(16));
            $record = [
                'epoch' => $epoch,
                'emptyRevision' => max(self::invalidation($config)['emptyRevision'], $emptyRevision ?? 0),
                'blocked' => $emptyRevision === null,
            ];
            self::writeAtomically($config, json_encode($record, JSON_THROW_ON_ERROR), null, self::path($config) . '.invalidation');
            return $epoch;
        });
    }

    /**
     * @param array<string, string> $trustedKeys
     * @return array{Snapshot, DateTimeImmutable}|null
     */
    public static function load(Config $config, array $trustedKeys): ?array
    {
        if ($config->cacheDir === '') {
            return null;
        }
        $invalidation = self::invalidation($config);
        if ($invalidation['blocked']) return null;
        $path = self::path($config);
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new RuntimeException('cache path must not be a symbolic link');
        }
        if (!is_file($path)) {
            $name = self::safe($config->project) . '-' . self::safe($config->environment) . '.json';
            $path = $config->cacheDir . DIRECTORY_SEPARATOR . $name;
            clearstatcache(true, $path);
            if (strlen($name) > 255) return null;
            if (is_link($path)) {
                throw new RuntimeException('cache path must not be a symbolic link');
            }
            if (!is_file($path)) return null;
        }
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('failed to open cache');
        }
        try {
            $stat = fstat($stream);
            if ($stat === false) {
                throw new RuntimeException('failed to inspect cache');
            }
            if (($stat['mode'] & 0170000) !== 0100000) {
                throw new RuntimeException('cache path must be a regular file');
            }
            if ($stat['size'] > $config->maxPayloadBytes) {
                throw new RejectedCacheException("cache exceeds {$config->maxPayloadBytes} bytes");
            }
            $payload = stream_get_contents($stream, $config->maxPayloadBytes + 1);
            if ($payload === false) {
                throw new RuntimeException('failed to read cache');
            }
            if (strlen($payload) > $config->maxPayloadBytes) {
                throw new RejectedCacheException("cache exceeds {$config->maxPayloadBytes} bytes");
            }
        } finally {
            fclose($stream);
        }
        try {
            $snapshot = Snapshot::fromJson($payload);
            $snapshot->verifyDeliveredIntegrity($trustedKeys, $config->requireSignedSnapshots);
            if ($snapshot->project() !== $config->project || $snapshot->environment() !== $config->environment) {
                throw new InvalidArgumentException('cache snapshot scope mismatch');
            }
        } catch (JsonException|InvalidArgumentException $error) {
            throw new RejectedCacheException($error->getMessage(), 0, $error);
        }
        if ($snapshot->revision() <= $invalidation['emptyRevision'] ||
            self::invalidation($config)['epoch'] !== $invalidation['epoch']) return null;
        $modifiedAt = (new DateTimeImmutable('@' . $stat['mtime']))->setTimezone(new DateTimeZone('UTC'));
        $generatedAt = $snapshot->generatedAt();

        return [$snapshot, $generatedAt !== null && $generatedAt < $modifiedAt ? $generatedAt : $modifiedAt];
    }

    /** @param array<string, string> $trustedKeys */
    public static function save(Config $config, Snapshot $snapshot, array $trustedKeys, string $epoch = ''): void
    {
        if ($config->cacheDir === '') {
            return;
        }
        $snapshot->verifyDeliveredIntegrity($trustedKeys, $config->requireSignedSnapshots);
        if ($snapshot->project() !== $config->project || $snapshot->environment() !== $config->environment) {
            throw new InvalidArgumentException('snapshot cache scope mismatch');
        }
        $payload = $snapshot->toJson();
        if (strlen($payload) > $config->maxPayloadBytes) {
            throw new RuntimeException("snapshot exceeds {$config->maxPayloadBytes} bytes");
        }
        self::withLock($config, static function () use ($config, $snapshot, $trustedKeys, $epoch, $payload): void {
            $invalidation = self::invalidation($config);
            if ($invalidation['epoch'] !== $epoch || $snapshot->revision() <= $invalidation['emptyRevision']) {
                throw new RuntimeException('snapshot cache write was superseded by invalidation');
            }
            try {
                $current = self::load($config, $trustedKeys);
            } catch (RejectedCacheException) {
                $current = null;
            }
            $storedAt = null;
            if ($current !== null) {
                if ($current[0]->revision() === $snapshot->revision() && !Revision::same($current[0], $snapshot)) {
                    throw new RuntimeException("snapshot revision {$snapshot->revision()} changed immutable content");
                }
                if ($current[0]->revision() >= $snapshot->revision()) {
                    clearstatcache(true, self::path($config));
                    if (is_file(self::path($config))) return;
                    $payload = $current[0]->toJson();
                    $storedAt = $current[1]->getTimestamp();
                }
            }
            self::writeAtomically($config, $payload, $storedAt);
            if ($invalidation['blocked']) {
                $invalidation['blocked'] = false;
                self::writeAtomically($config, json_encode($invalidation, JSON_THROW_ON_ERROR), null, self::path($config) . '.invalidation');
            }
        });
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private static function withLock(Config $config, callable $operation): mixed
    {
        if (!is_dir($config->cacheDir) && !mkdir($config->cacheDir, 0750, true) && !is_dir($config->cacheDir)) {
            throw new RuntimeException('failed to create cache directory');
        }
        $lockPath = self::lockPath($config);
        clearstatcache(true, $lockPath);
        if (is_link($lockPath)) {
            throw new RuntimeException('cache lock path must not be a symbolic link');
        }
        $lock = fopen($lockPath, 'c+b');
        if ($lock === false) {
            throw new RuntimeException('failed to open cache lock');
        }
        $lockStat = fstat($lock);
        if ($lockStat === false || ($lockStat['mode'] & 0170000) !== 0100000) {
            fclose($lock);
            throw new RuntimeException('cache lock path must be a regular file');
        }
        chmod($lockPath, 0640);
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('failed to lock cache');
            }
            return $operation();
        } finally {
            fclose($lock);
        }
    }

    private static function writeAtomically(Config $config, string $payload, ?int $storedAt, ?string $path = null): void
    {
        $temporary = $config->cacheDir . DIRECTORY_SEPARATOR . '.gfeature-' . getmypid() . '-' . bin2hex(random_bytes(16));
        $stream = @fopen($temporary, 'xb');
        if ($stream === false) {
            throw new RuntimeException('failed to create cache temporary file');
        }
        try {
            try {
                if (fwrite($stream, $payload) !== strlen($payload) || !fflush($stream)) {
                    throw new RuntimeException('failed to write cache');
                }
                if (function_exists('fsync')) {
                    fsync($stream);
                }
            } finally {
                fclose($stream);
            }
            chmod($temporary, 0640);
            if ($storedAt !== null && !touch($temporary, $storedAt)) throw new RuntimeException('failed to retain cache age');
            if (!rename($temporary, $path ?? self::path($config))) {
                throw new RuntimeException('failed to replace cache');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private static function path(Config $config): string
    {
        if (preg_match('/^[a-z0-9]{1,80}$/D', $config->project) && preg_match('/^[a-z0-9]{1,80}$/D', $config->environment)) {
            $name = $config->project . '-' . $config->environment . '.json';
        } else {
            $scope = strlen($config->project) . ':' . $config->project . $config->environment;
            $name = 'php.' . hash('sha256', $scope) . '.json';
        }
        return $config->cacheDir . DIRECTORY_SEPARATOR . $name;
    }

    private static function lockPath(Config $config): string
    {
        return self::path($config) . '.lock';
    }

    private static function safe(string $value): string
    {
        return str_replace(['..', '/', '\\'], '_', $value);
    }
}
