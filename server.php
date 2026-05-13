<?php
/**
 * Personal Knowledge MCP Server
 * Entry point — MCP stdio transport (JSON-RPC 2.0)
 *
 * วิธีใช้: php server.php
 * เชื่อมต่อผ่าน stdin/stdout
 */

declare (strict_types = 1);

// ปิด output buffering ทั้งหมด
if (ob_get_level()) {
    ob_end_clean();
}

// Error logging ไปที่ stderr (ไม่รบกวน stdout ที่ใช้สื่อสาร MCP)
ini_set('log_errors', '1');
ini_set('error_log', __DIR__.'/mcp_error.log');
error_reporting(E_ALL);

// Load config
$configFile = __DIR__.'/config.php';
if (!file_exists($configFile)) {
    fwrite(STDERR, "ERROR: config.php not found. Copy config.example.php to config.php and fill in your credentials.\n");
    exit(1);
}
$config = require $configFile;

// Load dispatcher
require_once __DIR__.'/dispatcher.php';

// สร้าง DB connection
try {
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $config['db']['host'],
        $config['db']['port'],
        $config['db']['dbname'],
        $config['db']['charset']
    );
    $pdo = new PDO($dsn, $config['db']['user'], $config['db']['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4"
    ]);
} catch (PDOException $e) {
    fwrite(STDERR, "DB ERROR: ".$e->getMessage()."\n");
    exit(1);
}

$dispatcher = new Dispatcher($pdo, $config);

// Session tracking
$sessionId = bin2hex(random_bytes(16)); // unique per server process
$clientName = '';
$clientVersion = '';

// MCP Handshake flag
$initialized = false;

register_shutdown_function(static function () use (&$pdo, &$sessionId, &$clientName, &$clientVersion, &$config): void {
    if (!isset($pdo) || !$pdo instanceof PDO) {
        return;
    }

    SessionDigestTools::autoGenerateForSession($pdo, $sessionId, $clientName, $clientVersion, $config);
});

fwrite(STDERR, "[MCP] Server started. Session: $sessionId. Waiting for requests...\n");

// Event loop — อ่าน stdin ทีละบรรทัด
while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') {
        continue;
    }

    $request = json_decode($line, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        sendError(null, -32700, 'Parse error');
        continue;
    }

    $id = $request['id'] ?? null;
    $method = $request['method'] ?? '';
    $params = $request['params'] ?? [];
    $requestStartMs = (int) (microtime(true) * 1000);

    fwrite(STDERR, "[MCP] << $method\n");

    try {
        switch ($method) {
        case 'initialize':
            $initialized = true;
            $clientName = $params['clientInfo']['name'] ?? '';
            $clientVersion = $params['clientInfo']['version'] ?? '';
            $initResult = [
                'protocolVersion' => '2024-11-05',
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => [
                    'name' => 'personal-kb',
                    'version' => '1.5.0'
                ]
            ];
            sendResult($id, $initResult);
            logMcpRequest($pdo, $sessionId, $method, null, $params, $initResult,
                (int) (microtime(true) * 1000) - $requestStartMs, 'ok', null,
                $clientName, $clientVersion);
            break;

        case 'notifications/initialized':
            // Client แจ้งว่า init เสร็จแล้ว — ไม่ต้องตอบ
            break;

        case 'ping':
            sendResult($id, []);
            logMcpRequest($pdo, $sessionId, $method, null, [], [],
                (int) (microtime(true) * 1000) - $requestStartMs, 'ok', null,
                $clientName, $clientVersion);
            break;

        case 'tools/list':
            if (!$initialized) {
                sendError($id, -32002, 'Server not initialized');
                logMcpRequest($pdo, $sessionId, $method, null, [], null,
                    (int) (microtime(true) * 1000) - $requestStartMs, 'error',
                    'Server not initialized', $clientName, $clientVersion);
                break;
            }
            $toolList = $dispatcher->listTools();
            sendResult($id, ['tools' => $toolList]);
            logMcpRequest($pdo, $sessionId, $method, null, [],
                ['tools_count' => count($toolList)],
                (int) (microtime(true) * 1000) - $requestStartMs, 'ok', null,
                $clientName, $clientVersion);
            break;

        case 'tools/call':
            if (!$initialized) {
                sendError($id, -32002, 'Server not initialized');
                logMcpRequest($pdo, $sessionId, $method, null, [], null,
                    (int) (microtime(true) * 1000) - $requestStartMs, 'error',
                    'Server not initialized', $clientName, $clientVersion);
                break;
            }
            $name = $params['name'] ?? '';
            if ($name === '') {
                sendError($id, -32602, 'Missing required param: name');
                logMcpRequest($pdo, $sessionId, $method, null, $params, null,
                    (int) (microtime(true) * 1000) - $requestStartMs, 'error',
                    'Missing required param: name', $clientName, $clientVersion);
                break;
            }
            $arguments = $params['arguments'] ?? [];
            if ($name === 'session_digest_generate') {
                $hasSessionId = isset($arguments['session_id']) && trim((string) $arguments['session_id']) !== '';
                $hasProject = isset($arguments['project']) && trim((string) $arguments['project']) !== '';
                if (!$hasSessionId && !$hasProject) {
                    $arguments['session_id'] = $sessionId;
                }
            }
            $callResult = $dispatcher->callTool($name, $arguments);
            sendResult($id, $callResult);
            // Log — truncate oversized responses before storing
            $logResult = $callResult;
            $rawText = $callResult['content'][0]['text'] ?? '';
            if (strlen($rawText) > 60000) {
                $logResult = [
                    'content' => [['type' => 'text',
                        'text' => mb_substr($rawText, 0, 60000)."\n[...TRUNCATED]"]],
                    '_original_bytes' => strlen($rawText)
                ];
            }
            logMcpRequest($pdo, $sessionId, $method, $name, $arguments, $logResult,
                (int) (microtime(true) * 1000) - $requestStartMs, 'ok', null,
                $clientName, $clientVersion);
            break;

        default:
            sendError($id, -32601, "Method not found: $method");
            logMcpRequest($pdo, $sessionId, $method, null, $params, null,
                (int) (microtime(true) * 1000) - $requestStartMs, 'error',
                "Method not found: $method", $clientName, $clientVersion);
        }
    } catch (Throwable $e) {
        $elapsed = (int) (microtime(true) * 1000) - $requestStartMs;
        fwrite(STDERR, "[MCP] ERROR: ".$e->getMessage()."\n");
        sendError($id, -32603, $e->getMessage());
        logMcpRequest($pdo, $sessionId, $method, $params['name'] ?? null, $params, null,
            $elapsed, 'error', $e->getMessage(), $clientName, $clientVersion);
    }
}

fwrite(STDERR, "[MCP] Server stopped.\n");

// ─── Helpers ────────────────────────────────────────────────

/**
 * Write one MCP request/response record to mcp_request_log.
 * All errors are suppressed — logging must never crash the server.
 */
function logMcpRequest(
    PDO $pdo,
    string $sessionId,
    string $method,
    ?string $toolName,
    array $requestParams,
    ?array $response,
    int $durationMs,
    string $status,
    ?string $errorMsg,
    string $clientName,
    string $clientVersion
): void {
    try {
        $reqJson = json_encode($requestParams,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $resJson = $response !== null
            ? json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;

        // Safety: guard against very large payloads
        if (strlen((string) $reqJson) > 500000) {
            $reqJson = json_encode(['_note' => 'request truncated',
                '_bytes' => strlen((string) $reqJson)]);
        }
        if ($resJson !== null && strlen($resJson) > 500000) {
            $resJson = json_encode(['_note' => 'response truncated',
                '_bytes' => strlen($resJson)]);
        }

        $stmt = $pdo->prepare(
            'INSERT INTO mcp_request_log
             (session_id, method, tool_name, request_params, response_data,
              duration_ms, status, error_msg, client_name, client_version)
             VALUES (?,?,?,?,?,?,?,?,?,?)'
        );
        $stmt->execute([
            $sessionId,
            $method,
            $toolName,
            $reqJson,
            $resJson,
            $durationMs,
            $status,
            $errorMsg,
            $clientName ?: null,
            $clientVersion ?: null
        ]);
    } catch (Throwable $e) {
        fwrite(STDERR, "[MCP] LOG ERROR: ".$e->getMessage()."\n");
    }
}

/**
 * @param $id
 * @param array $result
 */
function sendResult($id, array $result): void
{
    $response = ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    $json = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    fwrite(STDOUT, $json."\n");
    fflush(STDOUT);
    fwrite(STDERR, "[MCP] >> OK\n");
}

/**
 * @param $id
 * @param int $code
 * @param string $message
 */
function sendError($id, int $code, string $message): void
{
    $response = [
        'jsonrpc' => '2.0',
        'id' => $id,
        'error' => ['code' => $code, 'message' => $message]
    ];
    $json = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    fwrite(STDOUT, $json."\n");
    fflush(STDOUT);
    fwrite(STDERR, "[MCP] >> ERROR $code: $message\n");
}
