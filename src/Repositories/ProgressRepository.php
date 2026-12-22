<?php
declare(strict_types=1);

namespace MotionLab\Repositories;

use Aws\DynamoDb\DynamoDbClient;
use Aws\DynamoDb\Marshaler;

/**
 * Single-table design: PK = playerId,
 * SK = "PROFILE" | "TOPIC#n" | "LEVEL#n-i" | "QUEST#id" | "STARS#n-i" | "BOSS#id" | "STREAK" | "QUIZ#stage#ts"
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

    /** @return array{fullName:?string, authType:string, email:?string}|null */
    public function getProfile(string $playerId): ?array
    {
        $res = $this->db->getItem([
            'TableName' => $this->table,
            'Key' => $this->marshaler->marshalItem([
                'playerId' => $playerId,
                'sk' => 'PROFILE',
            ]),
        ]);
        if (!isset($res['Item'])) {
            return null;
        }
        $item = $this->marshaler->unmarshalItem($res['Item']);
        $fullName = $item['fullName'] ?? $item['nickname'] ?? null;
        return [
            'fullName' => is_string($fullName) && trim($fullName) !== '' ? $fullName : null,
            'authType' => isset($item['authType']) && is_string($item['authType']) ? $item['authType'] : 'guest',
            'email' => isset($item['email']) && is_string($item['email']) ? $item['email'] : null,
        ];
    }

    public function updateProfile(string $playerId, string $fullName, ?string $authType = null): void
    {
        $existing = $this->db->getItem([
            'TableName' => $this->table,
            'Key' => $this->marshaler->marshalItem([
                'playerId' => $playerId,
                'sk' => 'PROFILE',
            ]),
        ]);
        $item = isset($existing['Item']) ? $this->marshaler->unmarshalItem($existing['Item']) : [
            'playerId' => $playerId,
            'sk' => 'PROFILE',
            'createdAt' => gmdate('c'),
        ];
        $item['fullName'] = $fullName;
        $item['nickname'] = $fullName;
        if ($authType !== null) {
            $item['authType'] = $authType;
        } elseif (!isset($item['authType'])) {
            $item['authType'] = 'guest';
        }
        $item['updatedAt'] = gmdate('c');
        $this->put($item);
    }

    /**
     * @param callable():string $uuidGen
     * @return array{playerId:string, isNew:bool, fullName:?string, authType:string, email:?string}
     */
    public function findOrCreateGooglePlayer(string $googleUid, ?string $email, callable $uuidGen): array
    {
        $res = $this->db->getItem([
            'TableName' => $this->table,
            'Key' => $this->marshaler->marshalItem([
                'playerId' => "GOOGLE#{$googleUid}",
                'sk' => 'ACCOUNT',
            ]),
        ]);
        if (isset($res['Item'])) {
            $link = $this->marshaler->unmarshalItem($res['Item']);
            $targetId = (string) $link['targetPlayerId'];
            $profile = $this->getProfile($targetId);
            return [
                'playerId' => $targetId,
                'isNew' => false,
                'fullName' => $profile['fullName'] ?? null,
                'authType' => 'google',
                'email' => $profile['email'] ?? $email,
            ];
        }

        $newId = $uuidGen();
        $this->put([
            'playerId' => "GOOGLE#{$googleUid}",
            'sk' => 'ACCOUNT',
            'targetPlayerId' => $newId,
            'createdAt' => gmdate('c'),
        ], onlyIfMissing: true);

        $this->put([
            'playerId' => $newId,
            'sk' => 'PROFILE',
            'authType' => 'google',
            'googleUid' => $googleUid,
            'email' => $email,
            'createdAt' => gmdate('c'),
        ], onlyIfMissing: true);

        return [
            'playerId' => $newId,
            'isNew' => true,
            'fullName' => null,
            'authType' => 'google',
            'email' => $email,
        ];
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

    /**
     * ดาว 1-3 ต่อด่านย่อย เก็บเฉพาะค่าที่ดีที่สุด (ไม่ลดลง)
     *
     * @return array<string,int> เช่น ["1-0" => 3]
     */
    public function getStars(string $playerId): array
    {
        $out = [];
        foreach ($this->queryPrefix($playerId, 'STARS#') as $i) {
            $out[(string) $i['levelKey']] = (int) $i['stars'];
        }
        return $out;
    }

    public function setStars(string $playerId, int $stageId, int $levelIndex, int $stars): void
    {
        $this->touchPlayer($playerId);
        $key = "{$stageId}-{$levelIndex}";
        try {
            $this->db->updateItem([
                'TableName' => $this->table,
                'Key' => $this->marshaler->marshalItem(['playerId' => $playerId, 'sk' => "STARS#{$key}"]),
                'UpdateExpression' => 'SET stars = :s, levelKey = :k, stageId = :st, levelIndex = :li, updatedAt = :t',
                'ConditionExpression' => 'attribute_not_exists(stars) OR stars < :s',
                'ExpressionAttributeValues' => $this->marshaler->marshalItem([
                    ':s' => $stars,
                    ':k' => $key,
                    ':st' => $stageId,
                    ':li' => $levelIndex,
                    ':t' => gmdate('c'),
                ]),
            ]);
        } catch (\Aws\DynamoDb\Exception\DynamoDbException $e) {
            // มีดาวเท่ากันหรือมากกว่าอยู่แล้ว = ไม่ต้องเขียนทับ
            if ($e->getAwsErrorCode() !== 'ConditionalCheckFailedException') {
                throw $e;
            }
        }
    }

    /** @return string[] รหัสบอสที่ปราบแล้ว: "1".."6" และ "final" */
    public function getBosses(string $playerId): array
    {
        $ids = array_map(
            static fn(array $i): string => (string) $i['bossId'],
            $this->queryPrefix($playerId, 'BOSS#')
        );
        sort($ids);
        return $ids;
    }

    public function markBossDefeated(string $playerId, string $bossId): void
    {
        $this->touchPlayer($playerId);
        $this->put([
            'playerId' => $playerId,
            'sk' => "BOSS#{$bossId}",
            'bossId' => $bossId,
            'defeatedAt' => gmdate('c'),
        ], onlyIfMissing: true);
    }

    /** @return array{last:string,count:int}|null */
    public function getStreak(string $playerId): ?array
    {
        $res = $this->db->getItem([
            'TableName' => $this->table,
            'Key' => $this->marshaler->marshalItem(['playerId' => $playerId, 'sk' => 'STREAK']),
        ]);
        if (!isset($res['Item'])) {
            return null;
        }
        $item = $this->marshaler->unmarshalItem($res['Item']);
        return ['last' => (string) $item['last'], 'count' => (int) $item['count']];
    }

    /** streak = เล่นต่อเนื่องกี่วัน เขียนทับเฉพาะเมื่อวันที่ใหม่กว่าหรือเท่ากับของเดิม (YYYY-MM-DD เทียบสตริงได้) */
    public function setStreak(string $playerId, string $last, int $count): void
    {
        $this->touchPlayer($playerId);
        try {
            $this->db->updateItem([
                'TableName' => $this->table,
                'Key' => $this->marshaler->marshalItem(['playerId' => $playerId, 'sk' => 'STREAK']),
                'UpdateExpression' => 'SET #last = :l, #count = :c, updatedAt = :t',
                'ConditionExpression' => 'attribute_not_exists(#last) OR #last <= :l',
                'ExpressionAttributeNames' => ['#last' => 'last', '#count' => 'count'],
                'ExpressionAttributeValues' => $this->marshaler->marshalItem([
                    ':l' => $last,
                    ':c' => $count,
                    ':t' => gmdate('c'),
                ]),
            ]);
        } catch (\Aws\DynamoDb\Exception\DynamoDbException $e) {
            if ($e->getAwsErrorCode() !== 'ConditionalCheckFailedException') {
                throw $e;
            }
        }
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

    public function addQuizResult(string $playerId, int $stageId, ?int $levelIndex, int $score, int $total, bool $passed, int $attempt): void
    {
        $this->touchPlayer($playerId);
        $now = gmdate('c');
        $this->put([
            'playerId' => $playerId,
            'sk' => "QUIZ#{$stageId}#{$now}#" . bin2hex(random_bytes(2)),
            'stageId' => $stageId,
            'levelIndex' => $levelIndex,
            'score' => $score,
            'total' => $total,
            'passed' => $passed,
            'attempt' => $attempt,
            'createdAt' => $now,
        ]);
    }

    /** รอบของการสุ่มข้อ/ตัวเลขของผู้เล่น (0 ถ้ายังไม่เคยรีเซ็ต) */
    public function getRound(string $playerId): int
    {
        $res = $this->db->getItem([
            'TableName' => $this->table,
            'Key' => $this->marshaler->marshalItem(['playerId' => $playerId, 'sk' => 'PROFILE']),
        ]);
        return isset($res['Item']['round']) ? (int) $this->marshaler->unmarshalValue($res['Item']['round']) : 0;
    }

    /** เพิ่มรอบแบบอะตอมิก (ADD) แล้วคืนค่ารอบใหม่ */
    public function bumpRound(string $playerId): int
    {
        $this->touchPlayer($playerId);
        $res = $this->db->updateItem([
            'TableName' => $this->table,
            'Key' => $this->marshaler->marshalItem(['playerId' => $playerId, 'sk' => 'PROFILE']),
            'UpdateExpression' => 'ADD #round :one',
            'ExpressionAttributeNames' => ['#round' => 'round'],
            'ExpressionAttributeValues' => $this->marshaler->marshalItem([':one' => 1]),
            'ReturnValues' => 'UPDATED_NEW',
        ]);
        return (int) $this->marshaler->unmarshalValue($res['Attributes']['round']);
    }

    /** Deletes topics + levels + quests + stars + bosses (quiz attempts and streak are kept). */
    public function reset(string $playerId): void
    {
        $items = array_merge(
            $this->queryPrefix($playerId, 'STAGE#'),
            $this->queryPrefix($playerId, 'TOPIC#'),
            $this->queryPrefix($playerId, 'LEVEL#'),
            $this->queryPrefix($playerId, 'QUEST#'),
            $this->queryPrefix($playerId, 'STARS#'),
            $this->queryPrefix($playerId, 'BOSS#')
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
