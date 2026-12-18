<?php
// Usage: php scripts/create-table.php
declare(strict_types=1);

use Aws\DynamoDb\Exception\DynamoDbException;

require __DIR__ . '/../src/bootstrap.php';
/** @var \Aws\DynamoDb\DynamoDbClient $dynamoDb */
$table = $_ENV['DYNAMODB_TABLE'] ?? 'MotionLabProgress';

try {
    $dynamoDb->describeTable(['TableName' => $table]);
    echo "Table $table already exists\n";
    exit(0);
} catch (DynamoDbException $e) {
    if ($e->getAwsErrorCode() !== 'ResourceNotFoundException') {
        throw $e;
    }
}

$dynamoDb->createTable([
    'TableName' => $table,
    'BillingMode' => 'PAY_PER_REQUEST',
    'AttributeDefinitions' => [
        ['AttributeName' => 'playerId', 'AttributeType' => 'S'],
        ['AttributeName' => 'sk', 'AttributeType' => 'S'],
    ],
    'KeySchema' => [
        ['AttributeName' => 'playerId', 'KeyType' => 'HASH'],
        ['AttributeName' => 'sk', 'KeyType' => 'RANGE'],
    ],
]);
$dynamoDb->waitUntil('TableExists', ['TableName' => $table]);
echo "Created table $table\n";
