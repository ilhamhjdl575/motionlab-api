<?php
declare(strict_types=1);

namespace MotionLab\Database;

use Aws\DynamoDb\DynamoDbClient;

final class DynamoDbClientFactory
{
    public static function createFromEnv(): DynamoDbClient
    {
        return new DynamoDbClient([
            'region' => $_ENV['AWS_REGION'] ?? 'ap-southeast-1',
            'version' => 'latest',
            'endpoint' => $_ENV['DYNAMODB_ENDPOINT'] ?? 'http://127.0.0.1:8000',
            'credentials' => [
                'key' => $_ENV['AWS_ACCESS_KEY_ID'] ?? 'local',
                'secret' => $_ENV['AWS_SECRET_ACCESS_KEY'] ?? 'local',
            ],
        ]);
    }
}
