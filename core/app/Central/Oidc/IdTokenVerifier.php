<?php
declare(strict_types=1);

namespace App\Central\Oidc;

use App\Central\CentralException;

/**
 * Verifies the signature of a compact ID token against Logto's JWKS. Logto signs with RSA (RS256, which Central's
 * own verifiers require) or EC (ES384 is Logto's default key type, ES256 also exists); EdDSA is kept for Ed25519
 * keys. The algorithm in the header must match the key type and curve of the one key selected by kid. Any other
 * algorithm, a missing or unknown key, a weak RSA key or a bad signature fails closed. The caller still runs
 * IdTokenClaims::assertValid on the returned payload.
 */
final class IdTokenVerifier
{
    private const MAX_TOKEN_BYTES = 8192;
    private const MIN_RSA_BITS = 2048;

    /** alg => [kty, crv or null, openssl digest or null for Ed25519, EC coordinate length] */
    private const ALGORITHMS = [
        'RS256' => ['RSA', null, OPENSSL_ALGO_SHA256, 0],
        'ES256' => ['EC', 'P-256', OPENSSL_ALGO_SHA256, 32],
        'ES384' => ['EC', 'P-384', OPENSSL_ALGO_SHA384, 48],
        'EdDSA' => ['OKP', 'Ed25519', null, 0],
    ];

    /** DER of the curve OIDs, by JWK curve name. */
    private const CURVE_OIDS = [
        'P-256' => "\x06\x08\x2A\x86\x48\xCE\x3D\x03\x01\x07",
        'P-384' => "\x06\x05\x2B\x81\x04\x00\x22",
    ];

    /**
     * @param array<mixed> $jwks The parsed JWKS document ({"keys": [...]}).
     * @return array<string,mixed> The verified payload.
     */
    public static function verify(string $jwt, array $jwks): array
    {
        if (strlen($jwt) > self::MAX_TOKEN_BYTES) {
            throw new CentralException('token_malformed', 'ID token is too large.');
        }
        $parts = explode('.', $jwt);
        if (count($parts) !== 3 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
            throw new CentralException('token_malformed', 'ID token is not a compact JWS.');
        }
        [$h64, $p64, $s64] = $parts;
        $header = self::decodeJson($h64);
        $payload = self::decodeJson($p64);
        $signature = self::b64urlDecode($s64);
        $alg = $header['alg'] ?? null;
        if (!is_string($alg) || !isset(self::ALGORITHMS[$alg])) {
            throw new CentralException('bad_algorithm', 'ID token algorithm is not RS256, ES256, ES384 or EdDSA.');
        }
        if (isset($header['crit']) || isset($header['jku']) || isset($header['x5u']) || isset($header['jwk'])) {
            throw new CentralException('token_malformed', 'ID token header carries a field that is not accepted.');
        }
        if ($signature === null) {
            throw new CentralException('token_malformed', 'ID token signature is not base64url.');
        }
        [$kty, $crv, $digest, $coordinate] = self::ALGORITHMS[$alg];
        $jwk = self::keyFor($jwks, $header['kid'] ?? null, $alg, $kty, $crv);
        $input = $h64.'.'.$p64;

        if ($alg === 'EdDSA') {
            if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
                throw new CentralException('token_malformed', 'ID token signature has the wrong length.');
            }
            $ok = sodium_crypto_sign_verify_detached($signature, $input, $jwk['raw']);
        } else {
            if ($kty === 'EC') {
                if (strlen($signature) !== 2 * $coordinate) {
                    throw new CentralException('token_malformed', 'ID token signature has the wrong length.');
                }
                $signature = self::ecdsaDer(substr($signature, 0, $coordinate), substr($signature, $coordinate));
            }
            $key = openssl_pkey_get_public($jwk['pem']);
            if ($key === false) {
                throw new CentralException('unknown_key', 'Signing key could not be loaded.');
            }
            $ok = openssl_verify($input, $signature, $key, $digest) === 1;
        }
        if (!$ok) {
            throw new CentralException('bad_signature', 'ID token signature did not verify.');
        }

        return $payload;
    }

    /**
     * @param array<mixed> $jwks
     * @return array{raw?:string, pem?:string}
     */
    private static function keyFor(array $jwks, mixed $kid, string $alg, string $kty, ?string $crv): array
    {
        $keys = $jwks['keys'] ?? null;
        if (!is_array($keys)) {
            throw new CentralException('unknown_key', 'JWKS has no keys.');
        }
        $matches = [];
        foreach ($keys as $jwk) {
            if (!is_array($jwk) || ($jwk['kty'] ?? null) !== $kty) {
                continue;
            }
            if ($kid !== null && ($jwk['kid'] ?? null) !== $kid) {
                continue;
            }
            if (isset($jwk['alg']) && $jwk['alg'] !== $alg) {
                continue;
            }
            if (isset($jwk['use']) && $jwk['use'] !== 'sig') {
                continue;
            }
            $key = self::material($jwk, $kty, $crv);
            if ($key !== null) {
                $matches[] = $key;
            }
        }
        if (count($matches) !== 1) {
            throw new CentralException('unknown_key', 'No single signing key matches this ID token.');
        }

        return $matches[0];
    }

    /**
     * @param array<mixed> $jwk
     * @return null|array{raw?:string, pem?:string}
     */
    private static function material(array $jwk, string $kty, ?string $crv): ?array
    {
        if ($kty === 'OKP') {
            $raw = ($jwk['crv'] ?? null) === 'Ed25519' && is_string($jwk['x'] ?? null) ? self::b64urlDecode($jwk['x']) : null;

            return $raw !== null && strlen($raw) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? ['raw' => $raw] : null;
        }
        if ($kty === 'RSA') {
            $n = is_string($jwk['n'] ?? null) ? self::b64urlDecode($jwk['n']) : null;
            $e = is_string($jwk['e'] ?? null) ? self::b64urlDecode($jwk['e']) : null;
            if ($n === null || $e === null || $e === '' || strlen(ltrim($n, "\0")) * 8 < self::MIN_RSA_BITS) {
                return null;
            }
            $rsa = self::seq(self::int($n).self::int($e));
            $algorithm = self::seq("\x06\x09\x2A\x86\x48\x86\xF7\x0D\x01\x01\x01\x05\x00");

            return ['pem' => self::pem(self::seq($algorithm.self::bitString($rsa)))];
        }
        // EC
        if (($jwk['crv'] ?? null) !== $crv || !isset(self::CURVE_OIDS[$crv])) {
            return null;
        }
        $size = $crv === 'P-256' ? 32 : 48;
        $x = is_string($jwk['x'] ?? null) ? self::b64urlDecode($jwk['x']) : null;
        $y = is_string($jwk['y'] ?? null) ? self::b64urlDecode($jwk['y']) : null;
        if ($x === null || $y === null || strlen($x) !== $size || strlen($y) !== $size) {
            return null;
        }
        $algorithm = self::seq("\x06\x07\x2A\x86\x48\xCE\x3D\x02\x01".self::CURVE_OIDS[$crv]);

        return ['pem' => self::pem(self::seq($algorithm.self::bitString("\x04".$x.$y)))];
    }

    /** JWS ECDSA signatures are r||s; OpenSSL wants DER SEQUENCE { INTEGER r, INTEGER s }. */
    private static function ecdsaDer(string $r, string $s): string
    {
        return self::seq(self::int($r).self::int($s));
    }

    private static function int(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '' || (ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\0".$bytes;
        }

        return "\x02".self::length(strlen($bytes)).$bytes;
    }

    private static function seq(string $body): string
    {
        return "\x30".self::length(strlen($body)).$body;
    }

    private static function bitString(string $body): string
    {
        return "\x03".self::length(strlen($body) + 1)."\0".$body;
    }

    private static function length(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = ltrim(pack('N', $length), "\0");

        return chr(0x80 | strlen($bytes)).$bytes;
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    /** @return array<string,mixed> */
    private static function decodeJson(string $segment): array
    {
        $raw = self::b64urlDecode($segment);
        $data = $raw === null ? null : json_decode($raw, true);
        if (!is_array($data)) {
            throw new CentralException('token_malformed', 'ID token segment is not a JSON object.');
        }

        return $data;
    }

    private static function b64urlDecode(string $value): ?string
    {
        if (!preg_match('/\A[A-Za-z0-9\-_]*\z/', $value)) {
            return null;
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
