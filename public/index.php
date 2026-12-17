<?php
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Aws\DynamoDb\DynamoDbClient;
use Aws\Exception\AwsException;
use Dotenv\Dotenv;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;

require __DIR__ . '/../vendor/autoload.php';

$projectRoot = dirname(__DIR__);
if (file_exists($projectRoot . '/.env.local')) {
    Dotenv::createImmutable($projectRoot, '.env.local')->safeLoad();
}

$dynamoDb = new DynamoDbClient([
    'region' => $_ENV['AWS_REGION'] ?? 'ap-southeast-1',
    'version' => 'latest',
    'endpoint' => $_ENV['DYNAMODB_ENDPOINT'] ?? 'http://127.0.0.1:8000',
    'credentials' => [
        'key' => $_ENV['AWS_ACCESS_KEY_ID'] ?? 'local',
        'secret' => $_ENV['AWS_SECRET_ACCESS_KEY'] ?? 'local',
    ],
]);

$app = AppFactory::create();

$app->addRoutingMiddleware();

$errorMiddleware = $app->addErrorMiddleware(true, true, true);
$errorMiddleware->getDefaultErrorHandler()->forceContentType('application/json');

$app->add(function (Request $request, $handler): Response {
    $response = $handler->handle($request);
    return $response
        ->withHeader('Access-Control-Allow-Origin', '*')
        ->withHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization')
        ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, OPTIONS');
});

$app->options('/{routes:.+}', function (Request $request, Response $response) {
    return $response;
});

$healthCheck = function (Request $request, Response $response): Response {
    $response->getBody()->write(json_encode([
        'status' => 'ok',
        'message' => 'MotionLab API is connected',
    ]));

    return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
};

$app->get('/', $healthCheck);
$app->get('/api/health', $healthCheck);
$app->get('/api/health/db', function (Request $request, Response $response) use ($dynamoDb): Response {
    try {
        $dynamoDb->listTables(['Limit' => 1]);
    } catch (AwsException $exception) {
        error_log($exception->getMessage());
        $response->getBody()->write(json_encode([
            'status' => 'error',
            'service' => 'DynamoDB Local',
            'message' => 'Unable to connect to DynamoDB Local. Check that it is running and DYNAMODB_ENDPOINT is correct.',
        ]));

        return $response
            ->withStatus(503)
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    $response->getBody()->write(json_encode([
        'status' => 'ok',
        'service' => 'DynamoDB Local',
        'message' => 'Database connection successful',
    ]));

    return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
});

$app->map(['GET', 'POST', 'PUT', 'DELETE', 'PATCH'], '/{routes:.+}', function (Request $request, Response $response) {
    throw new HttpNotFoundException($request);
});

$app->run();
