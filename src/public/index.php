<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/Database.php';
require dirname(__DIR__) . '/app/Router.php';

$router = new Router();
require dirname(__DIR__) . "/app/Portal.php";
require dirname(__DIR__)."/app/Readings.php";
require dirname(__DIR__)."/app/Ingest.php";
require dirname(__DIR__)."/app/History.php";
$router->add("POST","/api/v1/measurements",fn()=>upload(false));
$router->add("POST","/api/v1/environment",fn()=>upload(true));
registerPortal($router);
if (explode("?", $_SERVER["REQUEST_URI"], 2)[0] === "/" && in_array($_SERVER["REQUEST_METHOD"], ["GET","HEAD"],true)) {
    header("Cache-Control: no-store");
    header("Content-Security-Policy: default-src \x27self\x27; frame-ancestors \x27none\x27; base-uri \x27none\x27");
    readfile(dirname(__DIR__)."/views/portal.html");
    exit;
}
$router->add('GET', '/api/v1/health', function (): array {
    try {
        Database::connect()->query('SELECT 1')->fetchColumn();
        return [200, ['status' => 'ok']];
    } catch (Throwable $e) {
        error_log('DB health check failed: ' . get_class($e) . ' ' . $e->getCode());
        return [503, ['status' => 'unavailable']];
    }
});

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    $path = explode('?', $_SERVER['REQUEST_URI'], 2)[0];
    if (preg_match("~^/api/v1/(patients/[1-9][0-9]*/(?:measurements|latest)|devices/[1-9][0-9]*/(?:environment|latest))$~D",$path,$match)) {
        $router->add("GET",$path,fn()=>portal($match[1],false));
    }
    [$status, $body] = $router->dispatch($_SERVER['REQUEST_METHOD'], $path);
    http_response_code($status);
    echo json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} catch (ApiError $e) {
    http_response_code($e->getCode());
    echo json_encode(["error"=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('Request failed: ' . get_class($e) . ' ' . $e->getCode());
    http_response_code(500);
    echo '{"error":"internal_error"}';
}
