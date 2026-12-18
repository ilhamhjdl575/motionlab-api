<?php
declare(strict_types=1);

namespace MotionLab\Controllers;

use MotionLab\Repositories\ProgressRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ProgressController
{
    private const STAGES = [1, 2, 3];
    private const QUEST_IDS = [
        'nf-balance', 'nf-acc2', 'nf-mass',
        'map-m1', 'map-m2', 'map-m3',
        'sp-speed10', 'sp-coast', 'sp-mass',
    ];
    private const UUID_RE = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function __construct(private readonly ProgressRepository $repo)
    {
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
        return $this->json($response, ['completedStages' => [], 'doneQuestIds' => []]);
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
        if (!$this->validPlayer($args['playerId']) || !in_array($args['questId'], self::QUEST_IDS, true)) {
            return $this->error($response, 'Invalid playerId or questId', 400);
        }
        $this->repo->completeQuest($args['playerId'], $args['questId']);
        return $this->json($response, ['doneQuestIds' => $this->repo->getDoneQuestIds($args['playerId'])]);
    }

    public function addQuizAttempt(Request $request, Response $response, array $args): Response
    {
        $body = (array) ($request->getParsedBody() ?? $this->decode($request));
        $stage = (int) ($body['stage'] ?? 0);
        $choice = (string) ($body['choice'] ?? '');
        if (!$this->validPlayer($args['playerId']) || !in_array($stage, self::STAGES, true)
            || !in_array($choice, ['A', 'B', 'C'], true)) {
            return $this->error($response, 'Invalid playerId, stage or choice', 400);
        }
        $this->repo->addQuizAttempt($args['playerId'], $stage, $choice, (bool) ($body['correct'] ?? false));
        return $this->json($response, ['ok' => true], 201);
    }

    public function stats(Request $request, Response $response): Response
    {
        return $this->json($response, $this->repo->stats());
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
