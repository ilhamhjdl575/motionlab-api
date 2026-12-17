<?php
declare(strict_types=1);

namespace MotionLab\Database;

use Aws\DynamoDb\DynamoDbClient;

final class DynamoDbClientFactory
{
    public static function createFromEnv(): DynamoDbClient
    {
        $mode = strtolower(self::env('DYNAMODB_MODE') ?? '');
        $endpoint = self::env('DYNAMODB_ENDPOINT');

        $useLocal = match ($mode) {
            'local' => true,
            'aws' => false,
            default => $endpoint !== null,
        };

        $config = [
            'region' => self::env('AWS_REGION') ?? 'ap-southeast-1',
            'version' => 'latest',
        ];

        $accessKey = self::env('AWS_ACCESS_KEY_ID');
        $secretKey = self::env('AWS_SECRET_ACCESS_KEY');

        if ($useLocal) {
            $config['endpoint'] = $endpoint ?? 'http://127.0.0.1:8000';
            $config['credentials'] = [
                'key' => $accessKey ?? 'local',
                'secret' => $secretKey ?? 'local',
            ];
        } elseif ($accessKey !== null && $secretKey !== null) {
            $config['credentials'] = [
                'key' => $accessKey,
                'secret' => $secretKey,
            ];
        }

        return new DynamoDbClient($config);
    }

    private static function env(string $key): ?string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        return $trimmed === '' ? null : $trimmed;
    }
}
