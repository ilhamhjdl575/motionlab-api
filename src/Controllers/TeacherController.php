<?php
declare(strict_types=1);

namespace MotionLab\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class TeacherController
{
    public function __construct(private readonly string $pin)
    {
    }

    public function verify(Request $request, Response $response): Response
    {
        if ($this->pin === '') {
            return $this->json($response, ['status' => 'error', 'message' => 'Teacher mode is not enabled'], 503);
        }
        $data = json_decode((string) $request->getBody(), true);
        $given = is_array($data) ? (string) ($data['pin'] ?? '') : '';
        if (!hash_equals($this->pin, $given)) {
            usleep(800000);
            return $this->json($response, ['status' => 'error', 'message' => 'Invalid PIN'], 401);
        }
        return $this->json($response, ['ok' => true]);
    }

    private function json(Response $response, array $payload, int $status = 200): Response
    {
        $response->getBody()->write((string) json_encode($payload));
        return $response->withStatus($status)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
