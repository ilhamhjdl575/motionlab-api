<?php
declare(strict_types=1);

namespace MotionLab\Repositories;

use Aws\DynamoDb\DynamoDbClient;
use Aws\DynamoDb\Marshaler;

/**
 * Single-table design: PK = playerId,
 * SK = "PROFILE" | "TOPIC#n" | "LEVEL#n-i" | "QUEST#id" | "QUIZ#stage#ts"
 *
 * "TOPIC#" ใช้เลขหัวข้อตามหลักสูตร (1-6) ส่วน "STAGE#" เป็นของรุ่นเก่าที่เลขหัวข้อไม่ตรงกัน
 * จึงไม่อ่านอีก (ลบทิ้งเมื่อรีเซ็ตเท่านั้น)
 */
final class ProgressRepository
{
    private readonly Marshaler $marshaler;

    public function __construct(
        private readonly DynamoDbClient $db,
        private readonly string $table,
    ) {
        $this->marshaler = new Marshaler();
    }

    public function createPlayer(string $playerId, ?string $nickname): void
    {
        $this->put([
            'playerId' => $playerId,
            'sk' => 'PROFILE',
            'nickname' => $nickname,
            'createdAt' => gmdate('c'),
        ], onlyIfMissing: true);
    }

    /** @return int[] */
    public function getCompletedStages(string $playerId): array
    {
        $stages = array_map(
            static fn(array $i): int => (int) $i['stageId'],
            $this->queryPrefix($playerId, 'TOPIC#')
        );
        sort($stages);
        return $stages;
    }

    public function markStageCompleted(string $playerId, int $stageId): void
    {
        $this->touchPlayer($playerId);
        $this->put([
            'playerId' => $playerId,
            'sk' => "TOPIC#{$stageId}",
            'stageId' => $stageId,
            'completedAt' => gmdate('c'),
        ], onlyIfMissing: true);
    }

    /** @return string[] รูปแบบ "หัวข้อ-ด่านย่อย" เช่น "3-2" */
    public function getCompletedLevels(string $playerId): array
    {
        $keys = array_map(
            static fn(array $i): string => (string) $i['levelKey'],
            $this->queryPrefix($playerId, 'LEVEL#')
        );
        sort($keys);
        return $keys;
    }

    public function markLevelCompleted(string $playerId, int $stageId, int $levelIndex): void
    {
        $this->touchPlayer($playerId);
        $key = "{$stageId}-{$levelIndex}";
        $this->put([
            'playerId' => $playerId,
            'sk' => "LEVEL#{$key}",
            'levelKey' => $key,
            'stageId' => $stageId,
            'levelIndex' => $levelIndex,
            'completedAt' => gmdate('c'),
        ], onlyIfMissing: true);
    }

    /** @return string[] */
    public function getDoneQuestIds(string $playerId): array
    {
        return array_values(array_map(
            static fn(array $i): string => (string) $i['questId'],
            $this->queryPrefix($playerId, 'QUEST#')
        ));
    }

    public function completeQuest(string $playerId, string $questId): void
    {
        $this->touchPlayer($playerId);
        $this->put([
            'playerId' => $playerId,
            'sk' => "QUEST#{$questId}",
            'questId' => $questId,
            'completedAt' => gmdate('c'),
        ], onlyIfMissing: true);
    }

    public function addQuizAttempt(string $playerId, int $stageId, ?int $levelIndex, string $choice, bool $correct): void
    {
        $this->touchPlayer($playerId);
        $now = gmdate('c');
        $this->put([
            'playerId' => $playerId,
            'sk' => "QUIZ#{$stageId}#{$now}#" . bin2hex(random_bytes(2)),
            'stageId' => $stageId,
            'levelIndex' => $levelIndex,
            'choice' => $choice,
            'correct' => $correct,
            'createdAt' => $now,
        ]);
    }

    /** Deletes topics + levels + quests (quiz attempts are kept as history). */
    public function reset(string $playerId): void
    {
        $items = array_merge(
            $this->queryPrefix($playerId, 'STAGE#'),
            $this->queryPrefix($playerId, 'TOPIC#'),
            $this->queryPrefix($playerId, 'LEVEL#'),
            $this->queryPrefix($playerId, 'QUEST#')
        );
        foreach (array_chunk($items, 25) as $chunk) {
            $this->db->batchWriteItem([
                'RequestItems' => [
                    $this->table => array_map(fn(array $i): array => [
                        'DeleteRequest' => ['Key' => $this->marshaler->marshalItem([
                            'playerId' => $i['playerId'],
                            'sk' => $i['sk'],
                        ])],
                    ], $chunk),
                ],
            ]);
        }
    }

    /** @return array{players:int, stageCompletions:array<int,int>} */
    public function stats(): array
    {
        $players = 0;
        $stages = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 0];
        $params = [
            'TableName' => $this->table,
            'ProjectionExpression' => 'sk, stageId',
            'FilterExpression' => 'sk = :p OR begins_with(sk, :s)',
            'ExpressionAttributeValues' => $this->marshaler->marshalItem([':p' => 'PROFILE', ':s' => 'TOPIC#']),
        ];
        do {
            $res = $this->db->scan($params);
            foreach ($res['Items'] as $raw) {
                $item = $this->marshaler->unmarshalItem($raw);
                if ($item['sk'] === 'PROFILE') {
                    $players++;
                } elseif (isset($stages[(int) $item['stageId']])) {
                    $stages[(int) $item['stageId']]++;
                }
            }
            $params['ExclusiveStartKey'] = $res['LastEvaluatedKey'] ?? null;
        } while ($params['ExclusiveStartKey'] !== null);

        return ['players' => $players, 'stageCompletions' => $stages];
    }

    public function createTransferCode(string $playerId, string $code, int $ttlSeconds = 86400): ?int
    {
        $this->touchPlayer($playerId);
        $expiresAt = time() + $ttlSeconds;
        try {
            $this->db->putItem([
                'TableName' => $this->table,
                'Item' => $this->marshaler->marshalItem([
                    'playerId' => "CODE#{$code}",
                    'sk' => 'TRANSFER',
                    'targetPlayerId' => $playerId,
                    'expiresAt' => $expiresAt,
                    'createdAt' => gmdate('c'),
                ]),
                'ConditionExpression' => 'attribute_not_exists(playerId)',
            ]);
            return $expiresAt;
        } catch (\Aws\DynamoDb\Exception\DynamoDbException $e) {
            if ($e->getAwsErrorCode() === 'ConditionalCheckFailedException') {
                return null;
            }
            throw $e;
        }
    }

    public function resolveTransferCode(string $code): ?string
    {
        $res = $this->db->getItem([
            'TableName' => $this->table,
            'Key' => $this->marshaler->marshalItem([
                'playerId' => "CODE#{$code}",
                'sk' => 'TRANSFER',
            ]),
        ]);
        if (!isset($res['Item'])) {
            return null;
        }
        $item = $this->marshaler->unmarshalItem($res['Item']);
        if (time() > (int) ($item['expiresAt'] ?? 0)) {
            return null;
        }
        return isset($item['targetPlayerId']) ? (string) $item['targetPlayerId'] : null;
    }

    /** Ensure the PROFILE row exists so stats count players who never called POST /players. */
    private function touchPlayer(string $playerId): void
    {
        $this->createPlayer($playerId, null);
    }

    private function put(array $item, bool $onlyIfMissing = false): void
    {
        $item = array_filter($item, static fn($v) => $v !== null);
        $params = ['TableName' => $this->table, 'Item' => $this->marshaler->marshalItem($item)];
        if ($onlyIfMissing) {
            $params['ConditionExpression'] = 'attribute_not_exists(playerId)';
        }
        try {
            $this->db->putItem($params);
        } catch (\Aws\DynamoDb\Exception\DynamoDbException $e) {
            if ($e->getAwsErrorCode() !== 'ConditionalCheckFailedException') {
                throw $e;
            }
        }
    }

    /** @return array<int, array<string,mixed>> */
    private function queryPrefix(string $playerId, string $prefix): array
    {
        $out = [];
        $params = [
            'TableName' => $this->table,
            'KeyConditionExpression' => 'playerId = :p AND begins_with(sk, :s)',
            'ExpressionAttributeValues' => $this->marshaler->marshalItem([':p' => $playerId, ':s' => $prefix]),
        ];
        do {
            $res = $this->db->query($params);
            foreach ($res['Items'] as $raw) {
                $out[] = $this->marshaler->unmarshalItem($raw);
            }
            $params['ExclusiveStartKey'] = $res['LastEvaluatedKey'] ?? null;
        } while ($params['ExclusiveStartKey'] !== null);
        return $out;
    }
}
