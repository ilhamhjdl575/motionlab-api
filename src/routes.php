<?php
declare(strict_types=1);

use Aws\DynamoDb\DynamoDbClient;
use MotionLab\Controllers\HealthController;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\App;
use Slim\Exception\HttpNotFoundException;

return function (App $app, DynamoDbClient $dynamoDb): void {
    $healthController = new HealthController($dynamoDb);

    $app->options('/{routes:.+}', function (Request $request, Response $response): Response {
        return $response;
    });

    $app->get('/', [$healthController, 'health']);
    $app->get('/api/health', [$healthController, 'health']);
    $app->get('/api/health/db', [$healthController, 'healthDb']);

    $app->map(['GET', 'POST', 'PUT', 'DELETE', 'PATCH'], '/{routes:.+}', function (Request $request, Response $response): Response {
        throw new HttpNotFoundException($request);
    });
};
