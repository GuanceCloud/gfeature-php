<?php

declare(strict_types=1);

namespace GFeature;

use InvalidArgumentException;

final class Integrity
{
    /**
     * @param array<string, mixed>|\stdClass $snapshot
     * @param array<string, string> $trustedKeys
     */
    public static function verify(array|\stdClass $snapshot, array $trustedKeys, bool $requireSignature, ?object $document = null): void
    {
        if ($document !== null) {
            if (!is_array($snapshot)) throw new InvalidArgumentException('expected an associative snapshot source');
            (new Snapshot($snapshot, $document))->verify($trustedKeys, $requireSignature);
            return;
        }
        $integrity = ((array) $snapshot)['integrity'] ?? null;
        if ($integrity === null) {
            if ($requireSignature) {
                throw new InvalidArgumentException('snapshot signature is required');
            }
            return;
        }
        $integrity = (array) $integrity;
        $digest = hash('sha256', self::canonicalPayload($snapshot), true);
        if (!hash_equals(bin2hex($digest), $integrity['checksum'])) {
            throw new InvalidArgumentException('snapshot checksum mismatch');
        }
        $signatureText = $integrity['signature'] ?? '';
        if ($signatureText === '') {
            if ($requireSignature) {
                throw new InvalidArgumentException('snapshot signature is required');
            }
            return;
        }
        $keyId = $integrity['keyId'];
        $publicKey = $trustedKeys[$keyId] ?? null;
        if (!is_string($publicKey) || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new InvalidArgumentException("snapshot signing key {$keyId} is not trusted");
        }
        $signature = base64_decode($signatureText, true);
        if ($signature === false || $signature === '' || !sodium_crypto_sign_verify_detached($signature, $digest, $publicKey)) {
            throw new InvalidArgumentException('snapshot signature verification failed');
        }
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    public static function seal(array $snapshot, string $keyId = '', ?string $privateKey = null): array
    {
        if (!SnapshotValidator::withinJsonBudget($snapshot)) {
            throw new InvalidArgumentException('snapshot exceeds JSON node or interoperability limits');
        }
        SnapshotShape::validate($snapshot);
        $result = SnapshotNormalizer::normalize($snapshot);
        unset($result['integrity']);
        if ($privateKey !== null && !isset($result['generatedAt'])) {
            $result['generatedAt'] = gmdate('Y-m-d\TH:i:s\Z');
        }
        SnapshotValidator::validate($result);
        $result = SnapshotNormalizer::withVariantObjects($result, wireMaps: true);
        $digest = hash('sha256', self::canonicalPayload($result), true);
        $integrity = [
            'algorithm' => 'sha256',
            'canonicalization' => 'JCS',
            'checksum' => bin2hex($digest),
        ];
        if ($privateKey !== null) {
            if ($keyId === '') {
                throw new InvalidArgumentException('private key requires key id');
            }
            $secretKey = self::secretKey($privateKey);
            if ($secretKey === '') {
                throw new InvalidArgumentException('Ed25519 private key must not be empty');
            }
            $integrity += [
                'keyId' => $keyId,
                'signatureAlgorithm' => 'ed25519',
                'signature' => base64_encode(sodium_crypto_sign_detached($digest, $secretKey)),
            ];
        } elseif ($keyId !== '') {
            throw new InvalidArgumentException('key id requires a private key');
        }
        $result['integrity'] = $integrity;

        return $result;
    }

    /** @param array<string, mixed>|object $snapshot */
    public static function canonicalPayload(array|object $snapshot): string
    {
        if (!SnapshotValidator::validJson($snapshot)) {
            throw new InvalidArgumentException('snapshot exceeds JSON node or interoperability limits');
        }
        if (is_object($snapshot)) {
            $snapshot = clone $snapshot;
            unset($snapshot->integrity);
        } else {
            unset($snapshot['integrity']);
        }

        return Jcs::encode($snapshot);
    }

    private static function secretKey(string $value): string
    {
        if (strlen($value) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            return $value;
        }
        if (strlen($value) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            throw new InvalidArgumentException('Ed25519 private key must be a 32-byte seed or 64-byte secret key');
        }

        return sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($value));
    }
}
