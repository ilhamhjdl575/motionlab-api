<?php
declare(strict_types=1);

use Aws\DynamoDb\DynamoDbClient;
use MotionLab\Auth\FirebaseTokenVerifier;
use MotionLab\Controllers\HealthController;
use MotionLab\Controllers\ProgressController;
use MotionLab\Controllers\TeacherController;
use MotionLab\Repositories\ProgressRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\App;
use Slim\Exception\HttpNotFoundException;

return function (App $app, DynamoDbClient $dynamoDb): void {
    $healthController = new HealthController($dynamoDb);
    $table = $_ENV['DYNAMODB_TABLE'] ?? $_SERVER['DYNAMODB_TABLE'] ?? 'MotionLabProgress';
    $firebaseProjectId = (string) ($_ENV['FIREBASE_PROJECT_ID'] ?? $_SERVER['FIREBASE_PROJECT_ID'] ?? 'motionlab-game');
    $progress = new ProgressController(
        new ProgressRepository($dynamoDb, (string) $table),
        new FirebaseTokenVerifier($firebaseProjectId)
    );

    $teacher = new TeacherController((string) ($_ENV['TEACHER_PIN'] ?? $_SERVER['TEACHER_PIN'] ?? getenv('TEACHER_PIN') ?: ''));

    $app->options('/{routes:.+}', function (Request $request, Response $response): Response {
        return $response->withStatus(204);
    });

    $app->get('/', [$healthController, 'health']);
    $app->get('/api/health', [$healthController, 'health']);
    $app->get('/api/health/db', [$healthController, 'healthDb']);

    $app->post('/api/teacher/verify', [$teacher, 'verify']);
    $app->post('/api/players', [$progress, 'createPlayer']);
    $app->post('/api/auth/google', [$progress, 'authGoogle']);
    $app->get('/api/players/{playerId}/profile', [$progress, 'getProfile']);
    $app->put('/api/players/{playerId}/profile', [$progress, 'updateProfile']);
    $app->get('/api/players/{playerId}/progress', [$progress, 'getProgress']);
    $app->put('/api/players/{playerId}/progress/stages/{stageId}', [$progress, 'completeStage']);
    $app->get('/api/players/{playerId}/levels', [$progress, 'getLevels']);
    $app->put('/api/players/{playerId}/levels/{stageId}/{levelIndex}', [$progress, 'completeLevel']);
    $app->get('/api/players/{playerId}/rewards', [$progress, 'getRewards']);
    $app->put('/api/players/{playerId}/stars/{stageId}/{levelIndex}', [$progress, 'putStars']);
    $app->put('/api/players/{playerId}/bosses/{bossId}', [$progress, 'putBoss']);
    $app->put('/api/players/{playerId}/streak', [$progress, 'putStreak']);
    $app->delete('/api/players/{playerId}/progress', [$progress, 'resetProgress']);
    $app->get('/api/players/{playerId}/quests', [$progress, 'getQuests']);
    $app->put('/api/players/{playerId}/quests/{questId}', [$progress, 'completeQuest']);
    $app->post('/api/players/{playerId}/quiz-attempts', [$progress, 'addQuizAttempt']);
    $app->post('/api/players/{playerId}/transfer-code', [$progress, 'createTransferCode']);
    $app->get('/api/transfer-codes/{code}', [$progress, 'resolveTransferCode']);
    $app->get('/api/stats', [$progress, 'stats']);

    $app->map(['GET', 'POST', 'PUT', 'DELETE', 'PATCH'], '/{routes:.+}', function (Request $request, Response $response): Response {
        throw new HttpNotFoundException($request);
    });
};
