<?php
declare (strict_types = 1);

require_once __DIR__.'/agent_rules.php';
require_once __DIR__.'/secret_guard.php';

/**
 * Write one MCP request/response record to mcp_request_log.
 * All errors are suppressed — logging must never crash the server.
 */
function logMcpRequest(
    PDO $pdo,
    string $sessionId,
    string $method,
    ?string $toolName,
    mixed $requestParams,
    ?array $response,
    int $durationMs,
    string $status,
    ?string $errorMsg,
    string $clientName,
    string $clientVersion,
    ?array $queryStats = null
): void {
    try {
        if ($toolName === 'db_query') {
            // Driver errors can echo SQL literals. Persist only metadata from the handler.
            $requestParams = ['schema' => $queryStats['schema'] ?? null];
            $response = ['row_count' => $queryStats['row_count'] ?? null];
            $errorMsg = null;
        } elseif ($method === 'tools/call' && isset($response['content'][0]['text'])) {
            $rawText = $response['content'][0]['text'];
            if (in_array($toolName, ['project_context', 'project_bootstrap'], true)) {
                $rawText = agentRulesStrip((string) $rawText);
                $response['content'][0]['text'] = $rawText;
            }
            if (strlen($rawText) > 60000) {
                $response = [
                    'content' => [['type' => 'text',
                        'text' => mb_substr($rawText, 0, 60000)."\n[...TRUNCATED]"]],
                    '_original_bytes' => strlen($rawText)
                ];
            }
        }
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

        // log อยู่นานและค้นได้จากหน้า admin จึงไม่เก็บค่าของรหัสผ่านและคีย์
        $reqJson = SecretGuard::mask((string) $reqJson);
        $resJson = $resJson !== null ? SecretGuard::mask($resJson) : null;
        $errorMsg = $errorMsg !== null ? SecretGuard::mask($errorMsg) : null;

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
