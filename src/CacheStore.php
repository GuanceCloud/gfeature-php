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
    /**
     * @param array<string, string> $trustedKeys
     * @return array{Snapshot, DateTimeImmutable}|null
     */
    public static function load(Config $config, array $trustedKeys): ?array
    {
        if ($config->cacheDir === '') {
            return null;
        }
        $path = self::path($config);
        clearstatcache(true, $path);
        if (!is_file($path)) {
            $name = self::safe($config->project) . '-' . self::safe($config->environment) . '.json';
            $path = $config->cacheDir . DIRECTORY_SEPARATOR . $name;
            if (strlen($name) > 255 || !is_file($path)) return null;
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
            $snapshot->verify($trustedKeys, $config->requireSignedSnapshots);
            if ($snapshot->project() !== $config->project || $snapshot->environment() !== $config->environment) {
                throw new InvalidArgumentException('cache snapshot scope mismatch');
            }
        } catch (JsonException|InvalidArgumentException $error) {
            throw new RejectedCacheException($error->getMessage(), 0, $error);
        }
        $modifiedAt = (new DateTimeImmutable('@' . $stat['mtime']))->setTimezone(new DateTimeZone('UTC'));
        $generatedAt = $snapshot->generatedAt();

        return [$snapshot, $generatedAt !== null && $generatedAt < $modifiedAt ? $generatedAt : $modifiedAt];
    }

    /** @param array<string, string> $trustedKeys */
    public static function save(Config $config, Snapshot $snapshot, array $trustedKeys): void
    {
        if ($config->cacheDir === '') {
            return;
        }
        $snapshot->verify($trustedKeys, $config->requireSignedSnapshots);
        if ($snapshot->project() !== $config->project || $snapshot->environment() !== $config->environment) {
            throw new InvalidArgumentException('snapshot cache scope mismatch');
        }
        if (!is_dir($config->cacheDir) && !mkdir($config->cacheDir, 0750, true) && !is_dir($config->cacheDir)) {
            throw new RuntimeException('failed to create cache directory');
        }
        $payload = $snapshot->toJson();
        if (strlen($payload) > $config->maxPayloadBytes) {
            throw new RuntimeException("snapshot exceeds {$config->maxPayloadBytes} bytes");
        }
        $lock = fopen(self::lockPath($config), 'c+b');
        if ($lock === false) {
            throw new RuntimeException('failed to open cache lock');
        }
        chmod(self::lockPath($config), 0640);
        $locked = false;
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('failed to lock cache');
            }
            $locked = true;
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
        } finally {
            try {
                if ($locked) {
                    flock($lock, LOCK_UN);
                }
            } finally {
                fclose($lock);
            }
        }
    }

    private static function writeAtomically(Config $config, string $payload, ?int $storedAt): void
    {
        $temporary = tempnam($config->cacheDir, '.gfeature-');
        if ($temporary === false) {
            throw new RuntimeException('failed to create cache temporary file');
        }
        try {
            $stream = fopen($temporary, 'wb');
            if ($stream === false) {
                throw new RuntimeException('failed to open cache temporary file');
            }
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
            if (!rename($temporary, self::path($config))) {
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
