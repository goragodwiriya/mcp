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

    // JSON-RPC requests must be objects. Validate this before reading fields
    // so malformed scalar/array input cannot trigger PHP warnings or terminate
    // the stdio server outside the request error handler.
    if (!is_array($request) || array_is_list($request)) {
        sendError(null, -32600, 'Invalid Request');
        continue;
    }

    if (($request['jsonrpc'] ?? null) !== '2.0' || !isset($request['method']) || !is_string($request['method'])) {
        sendError($request['id'] ?? null, -32600, 'Invalid Request');
        continue;
    }

    $hasId = array_key_exists('id', $request);
    $id = $request['id'] ?? null;
    $method = $request['method'] ?? '';
    $params = $request['params'] ?? [];
    if (!is_array($params)) {
        if ($hasId) {
            sendError($id, -32602, 'Invalid params');
        }
        continue;
    }
    $requestStartMs = (int) (microtime(true) * 1000);

    fwrite(STDERR, "[MCP] << $method\n");

    try {
        switch ($method) {
        case 'initialize':
            $initialized = true;
            $clientName = $params['clientInfo']['name'] ?? '';
            $clientVersion = $params['clientInfo']['version'] ?? '';
            // Version negotiation: echo เวอร์ชันที่ client ขอถ้ารองรับ, ไม่งั้นตอบเวอร์ชันล่าสุดที่รองรับ
            $supportedVersions = ['2025-06-18', '2025-03-26', '2024-11-05'];
            $requestedVersion = $params['protocolVersion'] ?? '';
            $initResult = [
                'protocolVersion' => in_array($requestedVersion, $supportedVersions, true)
                    ? $requestedVersion : $supportedVersions[0],
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => [
                    'name' => 'personal-kb',
                    'version' => '1.6.0'
                ],
                'instructions' => serverInstructions()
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
            if ($hasId) {
                sendResult($id, []);
            }
            logMcpRequest($pdo, $sessionId, $method, null, [], [],
                (int) (microtime(true) * 1000) - $requestStartMs, 'ok', null,
                $clientName, $clientVersion);
            break;

        case 'tools/list':
            if (!$initialized) {
                if ($hasId) {
                    sendError($id, -32002, 'Server not initialized');
                }
                logMcpRequest($pdo, $sessionId, $method, null, [], null,
                    (int) (microtime(true) * 1000) - $requestStartMs, 'error',
                    'Server not initialized', $clientName, $clientVersion);
                break;
            }
            $toolList = $dispatcher->listTools();
            if ($hasId) {
                sendResult($id, ['tools' => $toolList]);
            }
            logMcpRequest($pdo, $sessionId, $method, null, [],
                ['tools_count' => count($toolList)],
                (int) (microtime(true) * 1000) - $requestStartMs, 'ok', null,
                $clientName, $clientVersion);
            break;

        case 'tools/call':
            if (!$initialized) {
                if ($hasId) {
                    sendError($id, -32002, 'Server not initialized');
                }
                logMcpRequest($pdo, $sessionId, $method, null, [], null,
                    (int) (microtime(true) * 1000) - $requestStartMs, 'error',
                    'Server not initialized', $clientName, $clientVersion);
                break;
            }
            $name = $params['name'] ?? '';
            if ($name === '') {
                if ($hasId) {
                    sendError($id, -32602, 'Missing required param: name');
                }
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
            $toolStatus = 'ok';
            $toolError = null;
            try {
                $callResult = $dispatcher->callTool($name, $arguments);
            } catch (UnknownToolException $e) {
                // Tool ไม่มีอยู่ = protocol error; error ระหว่างรัน tool = isError result
                if ($hasId) {
                    sendError($id, -32602, $e->getMessage());
                }
                logMcpRequest($pdo, $sessionId, $method, $name, $arguments, null,
                    (int) (microtime(true) * 1000) - $requestStartMs, 'error',
                    $e->getMessage(), $clientName, $clientVersion);
                break;
            } catch (Throwable $e) {
                // ตอบเป็น tool result พร้อม isError ตาม MCP spec
                // เพื่อให้ AI client เห็น error แล้วแก้ parameter เองได้
                fwrite(STDERR, "[MCP] TOOL ERROR ($name): ".$e->getMessage()."\n");
                $toolStatus = 'error';
                $toolError = $e->getMessage();
                $callResult = [
                    'content' => [['type' => 'text', 'text' => 'Error: '.$e->getMessage()]],
                    'isError' => true
                ];
            }
            if ($hasId) {
                sendResult($id, $callResult);
            }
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
                (int) (microtime(true) * 1000) - $requestStartMs, $toolStatus, $toolError,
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
        if ($hasId) {
            sendError($id, -32603, $e->getMessage());
        }
        logMcpRequest($pdo, $sessionId, $method, $params['name'] ?? null, $params, null,
            $elapsed, 'error', $e->getMessage(), $clientName, $clientVersion);
    }
}

fwrite(STDERR, "[MCP] Server stopped.\n");

// ─── Helpers ────────────────────────────────────────────────

/**
 * Server instructions ที่ส่งให้ AI client ตอน initialize —
 * สอนโมเดลว่าควรใช้ tool ไหน เมื่อไหร่ ตาม workflow ของ KB นี้
 */
function serverInstructions(): string
{
    return <<<'TEXT'
Personal knowledge base for Kotchasan and Now.js development. Workflow:

1. START: When working inside a repository, call `project_activate` with the repo path first (preview mode by default) to load project rules and context. Otherwise call `project_context` or `project_bootstrap` with the project name.
2. LOOKUP before answering framework questions (Kotchasan, Now.js): call `knowledge_search` (add scope_type="framework"). For project-specific context use `project_recall`; for cross-project user preferences use `global_search`. Prefer results with kind="canonical" and higher confidence.
3. SAVE as you work: durable facts/docs -> `knowledge_add`; project decisions -> `project_remember`; user preferences that apply everywhere -> `global_remember`; reusable code -> `snippet_save` or `pattern_save`; runtime errors and their fixes -> `error_learn`.
4. AFTER using retrieved knowledge in an answer or code, call `context_usage_bump` with its id so ranking improves.
5. HANDOFF: Before ending an unfinished task, call `handoff_save` with current state and next steps. When resuming work, call `handoff_get` first.
6. `db_*` tools are read-only database inspection (schemas, tables, SELECT queries). `file_context_*` read workspace files within allowed paths only.
7. For code generation tasks, `code_plan` gathers relevant canonical knowledge before writing; `code_validate`/`security_scan` check the result.

Content may be in Thai or English; search both if the first query returns nothing.
TEXT;
}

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
