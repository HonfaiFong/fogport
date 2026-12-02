<?php
// PHP 内置 HTTP Server 的测试路由，模拟插件在线接口并记录真实 SDK 的发帧请求。
$directory = getenv('FOGPORT_TEST_PUSH_DIRECTORY');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] === 'GET' && str_starts_with($path, '/apps/1024/channels/private-user-')) {
    echo json_encode(['occupied' => !str_ends_with($path, '-offline')]);
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $path === '/apps/1024/events') {
    if (is_file("$directory/fail")) {
        http_response_code(503);
        return;
    }

    file_put_contents("$directory/events", file_get_contents('php://input') . "\n", FILE_APPEND);
    echo '{}';
} else {
    http_response_code(404);
}
