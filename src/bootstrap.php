<?php
declare(strict_types=1);

use Dotenv\Dotenv;
use MotionLab\Database\DynamoDbClientFactory;
use MotionLab\Middleware\CorsMiddleware;
use Slim\Factory\AppFactory;

require __DIR__ . '/../vendor/autoload.php';

// Fallback PSR-4 autoloader when vendor/autoload.php was generated without MotionLab\
spl_autoload_register(static function (string $class): void {
    $prefix = 'MotionLab\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relativeClass = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relativeClass) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

$projectRoot = dirname(__DIR__);
if (file_exists($projectRoot . '/.env.local')) {
    Dotenv::createImmutable($projectRoot, '.env.local')->safeLoad();
}

$dynamoDb = DynamoDbClientFactory::createFromEnv();

$app = AppFactory::create();
$app->addRoutingMiddleware();
$app->addBodyParsingMiddleware();

$errorMiddleware = $app->addErrorMiddleware(true, true, true);
$errorMiddleware->getDefaultErrorHandler()->forceContentType('application/json');

$app->add(new CorsMiddleware());

$registerRoutes = require __DIR__ . '/routes.php';
$registerRoutes($app, $dynamoDb);

return $app;
