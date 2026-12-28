<?php
/**
 * Integration test — supported continuity flow (session digests + project context)
 */
declare (strict_types = 1);

$config = require __DIR__.'/../config.php';
$testDb = $config['db']['dbname'].'_continuity_test';

$rootDsn = sprintf('mysql:host=%s;port=%d', $config['db']['host'], $config['db']['port']);
$pdoRoot = new PDO($rootDsn, $config['db']['user'], $config['db']['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
]);
$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDb}`");
$pdoRoot->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$testDsn = sprintf(
    'mysql:host=%s;port=%d;dbname=%s;charset=%s',
    $config['db']['host'],
    $config['db']['port'],
    $testDb,
    $config['db']['charset']
);
$pdo = new PDO($testDsn, $config['db']['user'], $config['db']['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
]);

$rawSchema = file_get_contents(__DIR__.'/../db/schema.sql');
$filteredSchema = preg_replace('/CREATE DATABASE.*?;|USE\s+[^;]+;/i', '', (string) $rawSchema);
foreach (array_filter(array_map('trim', explode(';', (string) $filteredSchema))) as $statement) {
    $pdo->exec($statement);
}

require_once __DIR__.'/../dispatcher.php';
$testConfig = $config;
$testConfig['db']['dbname'] = $testDb;
$dispatcher = new Dispatcher($pdo, $testConfig);

$pass = 0;
$fail = 0;

function assert_contains_continuity(string $label, string $haystack, string $needle): void
{
    global $pass, $fail;
    if (str_contains($haystack, $needle)) {
        echo "  PASS: $label\n";
        $pass++;
        return;
    }

    echo "  FAIL: $label\n     got: $haystack\n     expected to contain: $needle\n";
    $fail++;
}

/**
 * @param string $label
 * @param string $haystack
 * @param string $needle
 * @return null
 */
function assert_not_contains_continuity(string $label, string $haystack, string $needle): void
{
    global $pass, $fail;
    if (!str_contains($haystack, $needle)) {
        echo "  PASS: $label\n";
        $pass++;
        return;
    }

    echo "  FAIL: $label\n     got: $haystack\n     expected not to contain: $needle\n";
    $fail++;
}

/**
 * @param string $label
 * @param bool $condition
 * @param string $details
 * @return null
 */
function assert_true_continuity(string $label, bool $condition, string $details = ''): void
{
    global $pass, $fail;
    if ($condition) {
        echo "  PASS: $label\n";
        $pass++;
        return;
    }

    echo "  FAIL: $label";
    if ($details !== '') {
        echo "\n     $details";
    }
    echo "\n";
    $fail++;
}

/**
 * @param Dispatcher $dispatcher
 * @param string $tool
 * @param array $args
 * @return mixed
 */
function call_tool_continuity(Dispatcher $dispatcher, string $tool, array $args): string
{
    return $dispatcher->callTool($tool, $args)['content'][0]['text'];
}

$legacyConversationSection = 'Recent '.'conversation memory';
$legacyTranscriptSection = 'Transcript '.'archive';

echo "\n=== [1] prepare project memory + knowledge ===\n";
call_tool_continuity($dispatcher, 'project_remember', [
    'project' => 'alpha',
    'key' => 'framework',
    'value' => 'Now.js'
]);
call_tool_continuity($dispatcher, 'knowledge_add', [
    'title' => 'Alpha routing pattern',
    'content' => 'Alpha keeps route modules explicit and tests fallback branches.',
    'scope_type' => 'project',
    'scope_name' => 'alpha',
    'project_name' => 'alpha',
    'area' => 'routing',
    'kind' => 'pattern',
    'confidence' => 'doc-based',
    'status' => 'active',
    'source_type' => 'user_note'
]);

echo "\n=== [2] seed MCP logs and generate digest ===\n";
$sessionId = 'sess-alpha-001';
$logStmt = $pdo->prepare(
    'INSERT INTO mcp_request_log
     (session_id, method, tool_name, request_params, response_data, duration_ms, status, error_msg, client_name, client_version)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$logStmt->execute([
    $sessionId,
    'tools/call',
    'project_remember',
    json_encode(['project' => 'alpha', 'key' => 'framework', 'value' => 'Now.js'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    json_encode(['content' => [['type' => 'text', 'text' => 'ok']]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    6,
    'ok',
    null,
    'test-client',
    '1.0'
]);
$logStmt->execute([
    $sessionId,
    'tools/call',
    'knowledge_add',
    json_encode(['project_name' => 'alpha', 'title' => 'Alpha routing pattern'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    json_encode(['content' => [['type' => 'text', 'text' => 'saved alpha knowledge']]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    9,
    'ok',
    null,
    'test-client',
    '1.0'
]);
$logStmt->execute([
    $sessionId,
    'tools/call',
    'db_query',
    json_encode(['project' => 'alpha', 'profile' => 'app', 'query' => 'SELECT * FROM routes'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    json_encode(['content' => [['type' => 'text', 'text' => 'query ok']]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    12,
    'error',
    'Only read-only SQL is allowed',
    'test-client',
    '1.0'
]);

$digestText = call_tool_continuity($dispatcher, 'session_digest_generate', [
    'session_id' => $sessionId,
    'persist_project_memory' => true
]);
assert_contains_continuity('digest includes project name', $digestText, 'primary_project: alpha');
assert_contains_continuity('digest includes top tools', $digestText, 'project_remember');
assert_contains_continuity('digest includes last error', $digestText, 'Only read-only SQL is allowed');
assert_not_contains_continuity('digest no longer mentions conversations', $digestText, 'conversations');

$pmRow = $pdo->query("SELECT value FROM project_memory WHERE project = 'alpha' AND key_name = 'last_session_digest'")->fetchColumn();
assert_true_continuity(
    'persist_project_memory writes digest back',
    is_string($pmRow) && str_contains($pmRow, 'Session '.$sessionId.' digest')
);

echo "\n=== [3] list digests and auto-generate second session ===\n";
$sessionId2 = 'sess-alpha-002';
$logStmt->execute([
    $sessionId2,
    'tools/call',
    'project_remember',
    json_encode(['project' => 'alpha', 'key' => 'deploy_path', 'value' => '/srv/alpha'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    json_encode(['content' => [['type' => 'text', 'text' => 'ok']]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    5,
    'ok',
    null,
    'test-client',
    '1.0'
]);
SessionDigestTools::autoGenerateForSession($pdo, $sessionId2, 'test-client', '1.0', $testConfig);
$listDigestText = call_tool_continuity($dispatcher, 'session_digest_list', ['project' => 'alpha']);
assert_contains_continuity('session_digest_list includes second session', $listDigestText, substr($sessionId2, 0, 12));

echo "\n=== [4] project bootstrap and context stay digest-first ===\n";
$bootstrap = call_tool_continuity($dispatcher, 'project_bootstrap', [
    'project' => 'alpha',
    'framework' => 'Now.js'
]);
assert_contains_continuity('bootstrap includes recent digests section', $bootstrap, "Recent digests: 'alpha'");
assert_not_contains_continuity('bootstrap does not include legacy section', $bootstrap, $legacyConversationSection);

$contextPacket = call_tool_continuity($dispatcher, 'project_context', [
    'project' => 'alpha',
    'framework' => 'Now.js'
]);
assert_contains_continuity('project_context explains digest-first policy', $contextPacket, 'ไม่ดึง transcript จาก MCP database');
assert_not_contains_continuity('project_context omits legacy archive section', $contextPacket, $legacyTranscriptSection);

echo "\n=== [5] a project name matches only itself ===\n";
$log = static function (string $session, string $tool, array $params, string $response = 'ok') use ($logStmt): void {
    $logStmt->execute([
        $session, 'tools/call', $tool,
        json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        json_encode(['content' => [['type' => 'text', 'text' => $response]]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        1, 'ok', null, 'test-client', '1.0'
    ]);
};
$log('sess-form', 'project_recall', ['project' => 'form'], 'form data');
$log('sess-path', 'file_context_get', ['path' => '/srv/now.js/form/modules/a.php']);
$log('sess-root', 'nowjs_check', ['project' => 'other', 'repo_path' => '/srv/now.js/form']);
$log('sess-perform', 'project_recall', ['project' => 'perform']);
$log('sess-text', 'knowledge_search', ['query' => 'form'], 'a form with information about form');
$log('sess-under', 'project_recall', ['project' => 'a_b']);
$log('sess-wild', 'project_recall', ['project' => 'axb']);
$activity = call_tool_continuity($dispatcher, 'project_activity', ['project' => 'form', 'limit' => 20]);
assert_true_continuity('activity of form has its 3 rows only', substr_count($activity, '  • ') === 3, $activity);
assert_not_contains_continuity('a longer name is not matched', $activity, 'perform');
$under = call_tool_continuity($dispatcher, 'project_activity', ['project' => 'a_b', 'limit' => 20]);
assert_true_continuity('_ in a name is not a wildcard', substr_count($under, '  • ') === 1, $under);
foreach (['sess-form' => 'form', 'sess-perform' => 'perform'] as $session => $name) {
    call_tool_continuity($dispatcher, 'session_digest_generate', ['session_id' => $session]);
}
$digests = call_tool_continuity($dispatcher, 'session_digest_list', ['project' => 'form']);
assert_true_continuity('digests of form leave perform out', str_contains($digests, 'sess-form') && !str_contains($digests, 'sess-perform'), $digests);
$byProject = call_tool_continuity($dispatcher, 'session_digest_generate', ['project' => 'form']);
assert_not_contains_continuity('digest by project leaves perform out', $byProject, 'sess-perform');

$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDb}`");

echo "\n".str_repeat('-', 45)."\n";
echo "ผลการทดสอบ: ผ่าน $pass | ล้มเหลว $fail | รวม ".($pass + $fail)."\n";
echo str_repeat('-', 45)."\n";
exit($fail > 0 ? 1 : 0);
