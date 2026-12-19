<?php
declare(strict_types=1);

namespace MotionLab\Auth;

use GuzzleHttp\Client;

final class FirebaseTokenVerifier
{
    private const CERTS_URL = 'https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com';

    public function __construct(private readonly string $projectId)
    {
    }

    /** @return array{uid:string, email:?string}|null */
    public function verify(string $idToken): ?array
    {
        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            return null;
        }
        [$headB64, $bodyB64, $sigB64] = $parts;
        $header = json_decode((string) $this->b64Decode($headB64), true);
        $claims = json_decode((string) $this->b64Decode($bodyB64), true);
        $sig = $this->b64Decode($sigB64);

        if (!is_array($header) || !is_array($claims) || $sig === false) {
            return null;
        }
        if (($header['alg'] ?? '') !== 'RS256' || empty($header['kid'])) {
            return null;
        }

        $now = time();
        $aud = (string) ($claims['aud'] ?? '');
        $iss = (string) ($claims['iss'] ?? '');
        $sub = (string) ($claims['sub'] ?? '');
        $exp = (int) ($claims['exp'] ?? 0);

        if ($aud !== $this->projectId || $iss !== "https://securetoken.google.com/{$this->projectId}") {
            return null;
        }
        if ($sub === '' || $exp <= $now) {
            return null;
        }

        $certs = $this->fetchCerts();
        $kid = (string) $header['kid'];
        if (!isset($certs[$kid])) {
            return null;
        }

        $pubKey = openssl_pkey_get_public($certs[$kid]);
        if ($pubKey === false) {
            return null;
        }
        $ok = openssl_verify("{$headB64}.{$bodyB64}", $sig, $pubKey, OPENSSL_ALGO_SHA256);
        if ($ok !== 1) {
            return null;
        }

        $email = isset($claims['email']) && is_string($claims['email']) ? $claims['email'] : null;
        return ['uid' => $sub, 'email' => $email];
    }

    /** @return array<string, string> */
    private function fetchCerts(): array
    {
        $cacheFile = sys_get_temp_dir() . '/motionlab_firebase_certs.json';
        if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < 3600) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached)) {
                return $cached;
            }
        }
        try {
            $client = new Client(['timeout' => 5.0]);
            $res = $client->get(self::CERTS_URL);
            $data = json_decode((string) $res->getBody(), true);
            if (is_array($data)) {
                @file_put_contents($cacheFile, json_encode($data));
                return $data;
            }
        } catch (\Throwable) {
            // fallback to stale cache if available
            if (is_file($cacheFile)) {
                $cached = json_decode((string) file_get_contents($cacheFile), true);
                if (is_array($cached)) {
                    return $cached;
                }
            }
        }
        return [];
    }

    private function b64Decode(string $data): string|false
    {
        $padded = strtr($data, '-_', '+/');
        $rem = strlen($padded) % 4;
        if ($rem > 0) {
            $padded .= str_repeat('=', 4 - $rem);
        }
        return base64_decode($padded, true);
    }
}
