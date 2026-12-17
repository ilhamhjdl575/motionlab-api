<?php
declare(strict_types=1);

namespace MotionLab\Controllers;

use Aws\DynamoDb\DynamoDbClient;
use Aws\Exception\AwsException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class HealthController
{
    public function __construct(
        private readonly DynamoDbClient $dynamoDb,
    ) {
    }

    public function health(Request $request, Response $response): Response
    {
        return $this->json($response, [
            'status' => 'ok',
            'message' => 'MotionLab API is connected',
        ]);
    }

    public function healthDb(Request $request, Response $response): Response
    {
        try {
            $this->dynamoDb->listTables(['Limit' => 1]);
        } catch (AwsException $exception) {
            error_log($exception->getMessage());

            return $this->json($response, [
                'status' => 'error',
                'service' => 'DynamoDB Local',
                'message' => 'Unable to connect to DynamoDB Local. Check that it is running and DYNAMODB_ENDPOINT is correct.',
            ], 503);
        }

        return $this->json($response, [
            'status' => 'ok',
            'service' => 'DynamoDB Local',
            'message' => 'Database connection successful',
        ]);
    }

    private function json(Response $response, array $payload, int $status = 200): Response
    {
        $response->getBody()->write((string) json_encode($payload));

        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
