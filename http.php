<?php
/**
 * MCP ผ่าน HTTP (Streamable HTTP) สำหรับโปรแกรมในเครื่องนี้ที่เปิดโปรเซส stdio เองไม่ได้
 * เช่นหน้าแชตของโปรเจ็ค ai ซึ่ง PHP ถูกปิด proc_open และอ่านไฟล์นอกโฟลเดอร์ตัวเองไม่ได้
 *
 *   POST http://localhost/mcp/http.php    Authorization: Bearer <config: http.token>
 *
 * ต่างจาก server.php
 * - เปิดใช้เมื่อตั้ง http.token เท่านั้น และรับเฉพาะคำขอจากเครื่องนี้ที่ไม่ได้มาจากหน้าเว็บ
 * - เห็นและเรียกได้เฉพาะ tool ใน http.tools (ค่าเริ่มต้นอ่านอย่างเดียว) โฟลเดอร์จำกัดได้ด้วย http.allowed_paths
 * - ไม่เก็บสถานะ ตอบเป็น JSON ทีละคำขอ · Mcp-Session-Id ใช้จัดกลุ่มใน log เท่านั้น
 */
declare (strict_types = 1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__.'/mcp_error.log');

require_once __DIR__.'/dispatcher.php';
require_once __DIR__.'/tools/protocol.php';
require_once __DIR__.'/tools/request_log.php';
require_once __DIR__.'/admin/_guard.php';
require_once __DIR__.'/admin/_connection.php';

/** token ที่สั้นกว่านี้เดาได้ */
const HTTP_MIN_TOKEN = 32;

/** tool ที่เปิดเมื่อไม่ได้ตั้ง http.tools: อ่านโค้ด อ่านฐานข้อมูล ค้นความรู้ */
const HTTP_DEFAULT_TOOLS = [
    'file_context_summary', 'file_context_search', 'file_context_get',
    'db_list_schemas', 'db_list_tables', 'db_describe_table', 'db_query',
    'nowjs_api', 'nowjs_get_guide', 'nowjs_check',
    'knowledge_search', 'knowledge_get'
];

$config = require (getenv('MCP_CONFIG') ?: __DIR__.'/config.php');
$http = $config['http'] ?? [];
$token = (string) ($http['token'] ?? '');

// หน้าเว็บส่ง Origin มากับ POST เสมอ โปรแกรมไม่ส่ง
if (strlen($token) < HTTP_MIN_TOKEN || !admin_request_is_local($_SERVER) || isset($_SERVER['HTTP_ORIGIN'])) {
    httpReply(403, httpError(null, -32000, 'Forbidden'));
}
if (!hash_equals('Bearer '.$token, (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''))) {
    header('WWW-Authenticate: Bearer');
    httpReply(401, httpError(null, -32000, 'Unauthorized'));
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    httpReply(405, httpError(null, -32000, 'Method not allowed'));
}

$request = json_decode((string) file_get_contents('php://input'), true);
if (json_last_error() !== JSON_ERROR_NONE) {
    httpReply(400, httpError(null, -32700, 'Parse error'));
}
if (!is_array($request) || array_is_list($request) || ($request['jsonrpc'] ?? null) !== '2.0' || !is_string($request['method'] ?? null)) {
    httpReply(400, httpError(null, -32600, 'Invalid Request'));
}
if (!array_key_exists('id', $request)) {
    httpReply(202, null); // notification
}
$id = $request['id'];
$params = is_array($request['params'] ?? null) ? $request['params'] : [];

set_time_limit(60);
SecretGuard::remember($config + ['auth_token' => $token]);
if (!empty($http['allowed_paths'])) {
    $config['file_context']['allowed_paths'] = $http['allowed_paths'];
}

try {
    $pdo = admin_database_connection($config['db']);
    $dispatcher = new Dispatcher($pdo, $config);
} catch (PDOException $e) {
    error_log('[MCP http] '.$e->getMessage());
    httpReply(503, httpError($id, -32603, 'Database unavailable'));
}
$open = $http['tools'] ?? HTTP_DEFAULT_TOOLS;
$tools = array_values(array_filter($dispatcher->listTools(), static fn(array $tool): bool => in_array($tool['name'], $open, true)));

$session = (string) ($_SERVER['HTTP_MCP_SESSION_ID'] ?? '');
if (preg_match('/^[a-f0-9]{32}$/D', $session) !== 1) {
    $session = bin2hex(random_bytes(16));
}
$log = static function (?string $tool, array $sent, ?array $result, ?string $error = null, ?array $stats = null) use ($pdo, $session, $request, $params): void {
    logMcpRequest($pdo, $session, $request['method'], $tool, $sent, $result,
        (int) ((microtime(true) - $_SERVER['REQUEST_TIME_FLOAT']) * 1000), $error === null ? 'ok' : 'error', $error,
        (string) ($params['clientInfo']['name'] ?? 'http'), (string) ($params['clientInfo']['version'] ?? ''), $stats);
};

switch ($request['method']) {
case 'initialize':
    $result = [
        'protocolVersion' => negotiateProtocolVersion((string) ($params['protocolVersion'] ?? '')),
        'capabilities' => ['tools' => ['listChanged' => false]],
        'serverInfo' => ['name' => 'personal-kb', 'version' => SERVER_VERSION],
        'instructions' => httpInstructions($config)
    ];
    header('Mcp-Session-Id: '.$session);
    $log(null, $params, $result);
    httpReply(200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);

case 'ping':
    httpReply(200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass()]);

case 'tools/list':
    httpReply(200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => $tools]]);

case 'tools/call':
    $name = (string) ($params['name'] ?? '');
    $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
    if (!in_array($name, array_column($tools, 'name'), true)) {
        $log($name, $arguments, null, "Unknown tool: $name");
        httpReply(200, httpError($id, -32602, "Unknown tool: $name"));
    }
    $error = $stats = null;
    try {
        $result = $dispatcher->callTool($name, $arguments, $stats);
    } catch (Throwable $e) {
        // ข้อผิดพลาดของ tool เป็นผลลัพธ์ เพื่อให้โมเดลแก้ argument เองได้
        $error = $e->getMessage();
        $result = ['content' => [['type' => 'text', 'text' => 'Error: '.$error]], 'isError' => true];
    }
    $log($name, $arguments, $result, $error, $stats);
    httpReply(200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);

default:
    httpReply(200, httpError($id, -32601, 'Method not found: '.$request['method']));
}

/**
 * @param mixed $id
 */
function httpError(mixed $id, int $code, string $message): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
}

function httpReply(int $status, ?array $body): never
{
    http_response_code($status);
    header('Cache-Control: no-store');
    if ($body !== null) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

/**
 * วิธีใช้สำหรับโมเดลที่เรียก tool ผ่านช่องนี้: อ่านที่ไหนได้ และโปรเจ็คชื่ออะไรบ้าง
 * กฎของ AI ที่แก้โค้ด (agent rules) ไม่ส่ง เพราะช่องนี้อ่านอย่างเดียว
 */
function httpInstructions(array $config): string
{
    $paths = $config['file_context']['allowed_paths'] ?? [];
    $text = "These tools read the code and the MySQL databases of the user's computer. They cannot change anything.\n"
        .'Folders you may read: '.($paths ? implode(', ', $paths) : 'none').".\n";
    $root = realpath($config['nowjs']['root'] ?? dirname(__DIR__).'/now.js');
    $projects = [];
    foreach ($root ? glob($root.'/*', GLOB_ONLYDIR) : [] as $dir) {
        $projects[] = basename($dir);
    }
    if ($projects) {
        $text .= "Now.js + Kotchasan (PHP) projects, each a folder in $root: ".implode(', ', $projects).".\n"
            ."adminframework is the source of the shared framework folders Now/ and Kotchasan/. In a project, modules/<name>/ has controllers (PHP) and JavaScript, templates/ has the pages.\n";
    }

    return $text.'Search one project folder at a time with file_context_search, then read the lines around a match with file_context_get and start_line.'
        .' For data call db_list_schemas first, then db_describe_table, then db_query with only the columns you need.'
        .' Files that hold passwords or keys cannot be read; do not try to get around that.';
}
