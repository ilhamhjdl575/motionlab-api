<?php
declare(strict_types=1);

namespace MotionLab\Controllers;

use MotionLab\Auth\FirebaseTokenVerifier;
use MotionLab\Repositories\ProgressRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ProgressController
{
    /** หัวข้อ 1-6 เรียงตามหลักสูตร ว 2.2 (แรงลัพธ์, การเคลื่อนที่/สเกลาร์-เวกเตอร์, เสียดทาน, โมเมนต์, ความดัน/แรงพยุง, งาน) */
    private const STAGES = [1, 2, 3, 4, 5, 6];
    /** จำนวนด่านย่อยสูงสุดต่อหัวข้อ (นับจาก 0) — ปัจจุบันหัวข้อ 1,2,3,5 มี 8 ด่าน หัวข้อ 4,6 มี 5 ด่าน */
    private const LEVELS_PER_STAGE = 8;
    /** รหัสภารกิจ เช่น nf-balance, fr-static, bu-p20 (ภารกิจเพิ่มบ่อย จึงตรวจรูปแบบแทนรายการตายตัว) */
    private const QUEST_ID_RE = '/^[a-z]{2,4}-[a-z0-9]+(-[a-z0-9]+)*$/';
    private const BOSS_ID_RE = '/^([1-6]|final)$/';
    private const DATE_RE = '/^\d{4}-\d{2}-\d{2}$/';
    private const UUID_RE = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
    private const TRANSFER_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
    private const TRANSFER_CODE_RE = '/^[23456789ABCDEFGHJKMNPQRSTUVWXYZ]{8}$/';

    public function __construct(
        private readonly ProgressRepository $repo,
        private readonly ?FirebaseTokenVerifier $verifier = null,
    ) {
    }

    public function createPlayer(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? $this->decode($request));
        $nickname = isset($body['nickname']) ? mb_substr(trim((string) $body['nickname']), 0, 40) : null;
        $playerId = $this->uuid();
        $this->repo->createPlayer($playerId, $nickname === '' ? null : $nickname);
        return $this->json($response, ['playerId' => $playerId], 201);
    }

    public function getProgress(Request $request, Response $response, array $args): Response
    {
        if (!$this->validPlayer($args['playerId'])) {
            return $this->error($response, 'Invalid playerId', 400);
        }
        return $this->json($response, [
            'completedStages' => $this->repo->getCompletedStages($args['playerId']),
            'round' => $this->repo->getRound($args['playerId']),
        ]);
    }

    public function completeStage(Request $request, Response $response, array $args): Response
    {
        $stage = (int) $args['stageId'];
        if (!$this->validPlayer($args['playerId']) || !in_array($stage, self::STAGES, true)) {
            return $this->error($response, 'Invalid playerId or stageId', 400);
        }
        $this->repo->markStageCompleted($args['playerId'], $stage);
        return $this->json($response, ['completedStages' => $this->repo->getCompletedStages($args['playerId'])]);
    }

    public function resetProgress(Request $request, Response $response, array $args): Response
    {
        if (!$this->validPlayer($args['playerId'])) {
            return $this->error($response, 'Invalid playerId', 400);
        }
        $this->repo->reset($args['playerId']);
        $round = $this->repo->bumpRound($args['playerId']);
        return $this->json($response, ['completedStages' => [], 'doneQuestIds' => [], 'round' => $round]);
    }

    public function getLevels(Request $request, Response $response, array $args): Response
    {
        if (!$this->validPlayer($args['playerId'])) {
            return $this->error($response, 'Invalid playerId', 400);
        }
        return $this->json($response, ['completedLevels' => $this->repo->getCompletedLevels($args['playerId'])]);
    }

    public function completeLevel(Request $request, Response $response, array $args): Response
    {
        $stage = (int) $args['stageId'];
        $level = (int) $args['levelIndex'];
        if (!$this->validPlayer($args['playerId']) || !in_array($stage, self::STAGES, true)
            || $level < 0 || $level >= self::LEVELS_PER_STAGE) {
            return $this->error($response, 'Invalid playerId, stageId or levelIndex', 400);
        }
        $this->repo->markLevelCompleted($args['playerId'], $stage, $level);
        return $this->json($response, ['completedLevels' => $this->repo->getCompletedLevels($args['playerId'])]);
    }

    public function getQuests(Request $request, Response $response, array $args): Response
    {
        if (!$this->validPlayer($args['playerId'])) {
            return $this->error($response, 'Invalid playerId', 400);
        }
        return $this->json($response, ['doneQuestIds' => $this->repo->getDoneQuestIds($args['playerId'])]);
    }

    public function completeQuest(Request $request, Response $response, array $args): Response
    {
        if (!$this->validPlayer($args['playerId']) || preg_match(self::QUEST_ID_RE, $args['questId']) !== 1
            || strlen($args['questId']) > 40) {
            return $this->error($response, 'Invalid playerId or questId', 400);
        }
        $this->repo->completeQuest($args['playerId'], $args['questId']);
        return $this->json($response, ['doneQuestIds' => $this->repo->getDoneQuestIds($args['playerId'])]);
    }

    public function getRewards(Request $request, Response $response, array $args): Response
    {
        if (!$this->validPlayer($args['playerId'])) {
            return $this->error($response, 'Invalid playerId', 400);
        }
        return $this->json($response, $this->rewards($args['playerId']));
    }

    public function putStars(Request $request, Response $response, array $args): Response
    {
        $stage = (int) $args['stageId'];
        $level = (int) $args['levelIndex'];
        $body = (array) ($request->getParsedBody() ?? $this->decode($request));
        $stars = (int) ($body['stars'] ?? 0);
        if (!$this->validPlayer($args['playerId']) || !in_array($stage, self::STAGES, true)
            || $level < 0 || $level >= self::LEVELS_PER_STAGE || $stars < 1 || $stars > 3) {
            return $this->error($response, 'Invalid playerId, stageId, levelIndex or stars', 400);
        }
        $this->repo->setStars($args['playerId'], $stage, $level, $stars);
        return $this->json($response, $this->rewards($args['playerId']));
    }

    public function putBoss(Request $request, Response $response, array $args): Response
    {
        $bossId = (string) $args['bossId'];
        if (!$this->validPlayer($args['playerId']) || preg_match(self::BOSS_ID_RE, $bossId) !== 1) {
            return $this->error($response, 'Invalid playerId or bossId', 400);
        }
        $this->repo->markBossDefeated($args['playerId'], $bossId);
        return $this->json($response, $this->rewards($args['playerId']));
    }

    public function putStreak(Request $request, Response $response, array $args): Response
    {
        $body = (array) ($request->getParsedBody() ?? $this->decode($request));
        $last = (string) ($body['last'] ?? '');
        $count = (int) ($body['count'] ?? 0);
        if (!$this->validPlayer($args['playerId']) || preg_match(self::DATE_RE, $last) !== 1
            || $count < 1 || $count > 3650) {
            return $this->error($response, 'Invalid playerId, last or count', 400);
        }
        $this->repo->setStreak($args['playerId'], $last, $count);
        return $this->json($response, $this->rewards($args['playerId']));
    }

    /** @return array{stars:array<string,int>, bosses:string[], streak:array{last:string,count:int}|null} */
    private function rewards(string $playerId): array
    {
        // (object) เพื่อให้ stars ว่างถูกส่งเป็น {} ไม่ใช่ []
        return [
            'stars' => (object) $this->repo->getStars($playerId),
            'bosses' => $this->repo->getBosses($playerId),
            'streak' => $this->repo->getStreak($playerId),
        ];
    }

    public function addQuizAttempt(Request $request, Response $response, array $args): Response
    {
        $body = (array) ($request->getParsedBody() ?? $this->decode($request));
        $stage = (int) ($body['stage'] ?? 0);
        $level = isset($body['level']) ? (int) $body['level'] : null;
        if ($level !== null && ($level < 0 || $level >= self::LEVELS_PER_STAGE)) {
            return $this->error($response, 'Invalid level', 400);
        }
        if (!$this->validPlayer($args['playerId']) || !in_array($stage, self::STAGES, true)) {
            return $this->error($response, 'Invalid playerId or stage', 400);
        }
        if (isset($body['score'])) {
            // New format: one record per finished quiz (5-8 questions)
            $score = (int) $body['score'];
            $total = (int) ($body['total'] ?? 0);
            if ($total < 1 || $total > 8 || $score < 0 || $score > $total) {
                return $this->error($response, 'Invalid score or total', 400);
            }
            $attempt = max(1, min(1000, (int) ($body['attempt'] ?? 1)));
            $this->repo->addQuizResult($args['playerId'], $stage, $level, $score, $total, (bool) ($body['passed'] ?? false), $attempt);
            return $this->json($response, ['ok' => true], 201);
        }
        // Legacy format: single multiple-choice answer A/B/C
        $choice = (string) ($body['choice'] ?? '');
        if (!in_array($choice, ['A', 'B', 'C'], true)) {
            return $this->error($response, 'Invalid choice', 400);
        }
        $this->repo->addQuizAttempt($args['playerId'], $stage, $level, $choice, (bool) ($body['correct'] ?? false));
        return $this->json($response, ['ok' => true], 201);
    }

    public function stats(Request $request, Response $response): Response
    {
        return $this->json($response, $this->repo->stats());
    }

    public function createTransferCode(Request $request, Response $response, array $args): Response
    {
        if (!$this->validPlayer($args['playerId'])) {
            return $this->error($response, 'Invalid playerId', 400);
        }
        $alphabet = self::TRANSFER_ALPHABET;
        $maxIdx = strlen($alphabet) - 1;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= $alphabet[random_int(0, $maxIdx)];
            }
            $expiresAt = $this->repo->createTransferCode($args['playerId'], $code, 86400);
            if ($expiresAt !== null) {
                return $this->json($response, [
                    'code' => $code,
                    'expiresAt' => gmdate('c', $expiresAt),
                ], 201);
            }
        }
        return $this->error($response, 'Could not generate transfer code', 500);
    }

    public function resolveTransferCode(Request $request, Response $response, array $args): Response
    {
        $raw = (string) ($args['code'] ?? '');
        $code = strtoupper((string) preg_replace('/[\s-]+/', '', $raw));
        if (preg_match(self::TRANSFER_CODE_RE, $code) !== 1) {
            return $this->error($response, 'Invalid transfer code format', 400);
        }
        $playerId = $this->repo->resolveTransferCode($code);
        if ($playerId === null) {
            return $this->error($response, 'Transfer code not found or expired', 404);
        }
        return $this->json($response, ['playerId' => $playerId]);
    }

    public function getProfile(Request $request, Response $response, array $args): Response
    {
        if (!$this->validPlayer($args['playerId'])) {
            return $this->error($response, 'Invalid playerId', 400);
        }
        $profile = $this->repo->getProfile($args['playerId']);
        return $this->json($response, [
            'playerId' => $args['playerId'],
            'fullName' => $profile['fullName'] ?? null,
            'authType' => $profile['authType'] ?? 'guest',
            'email' => $profile['email'] ?? null,
        ]);
    }

    public function updateProfile(Request $request, Response $response, array $args): Response
    {
        if (!$this->validPlayer($args['playerId'])) {
            return $this->error($response, 'Invalid playerId', 400);
        }
        $body = (array) ($request->getParsedBody() ?? $this->decode($request));
        $fullName = mb_substr(trim((string) ($body['fullName'] ?? '')), 0, 100);
        if ($fullName === '') {
            return $this->error($response, 'fullName is required', 400);
        }
        $authType = isset($body['authType']) && in_array($body['authType'], ['guest', 'google'], true)
            ? (string) $body['authType']
            : null;
        $this->repo->updateProfile($args['playerId'], $fullName, $authType);
        return $this->json($response, [
            'playerId' => $args['playerId'],
            'fullName' => $fullName,
        ]);
    }

    public function authGoogle(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? $this->decode($request));
        $idToken = trim((string) ($body['idToken'] ?? ''));
        if ($idToken === '' || $this->verifier === null) {
            return $this->error($response, 'Missing idToken or verifier not configured', 400);
        }
        $claims = $this->verifier->verify($idToken);
        if ($claims === null) {
            return $this->error($response, 'Invalid or expired Google ID token', 401);
        }
        $result = $this->repo->findOrCreateGooglePlayer(
            $claims['uid'],
            $claims['email'],
            fn(): string => $this->uuid()
        );
        $pid = $result['playerId'];
        $result['completedStages'] = $result['isNew'] ? [] : $this->repo->getCompletedStages($pid);
        $result['completedLevels'] = $result['isNew'] ? [] : $this->repo->getCompletedLevels($pid);
        $result['doneQuestIds'] = $result['isNew'] ? [] : $this->repo->getDoneQuestIds($pid);
        $rewards = $result['isNew'] ? ['stars' => (object) [], 'bosses' => [], 'streak' => null] : $this->rewards($pid);
        $result['stars'] = $rewards['stars'];
        $result['bosses'] = $rewards['bosses'];
        $result['streak'] = $rewards['streak'];
        return $this->json($response, $result);
    }

    private function validPlayer(string $id): bool
    {
        return preg_match(self::UUID_RE, $id) === 1;
    }

    private function decode(Request $request): array
    {
        $data = json_decode((string) $request->getBody(), true);
        return is_array($data) ? $data : [];
    }

    private function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    private function error(Response $response, string $message, int $status): Response
    {
        return $this->json($response, ['status' => 'error', 'message' => $message], $status);
    }

    private function json(Response $response, array $payload, int $status = 200): Response
    {
        $response->getBody()->write((string) json_encode($payload));
        return $response->withStatus($status)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
