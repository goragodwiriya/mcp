<?php
/**
 * Integration test — handoff tools + project context integration
 */
declare (strict_types = 1);

$config = require __DIR__.'/../config.php';
$testDb = $config['db']['dbname'].'_handoff_test';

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

function assert_contains_handoff(string $label, string $haystack, string $needle): void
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

function assert_not_contains_handoff(string $label, string $haystack, string $needle): void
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

function call_tool_handoff(Dispatcher $dispatcher, string $tool, array $args): string
{
    return $dispatcher->callTool($tool, $args)['content'][0]['text'];
}

echo "\n=== [1] handoff_save and handoff_get ===\n";
$saveText = call_tool_handoff($dispatcher, 'handoff_save', [
    'project' => 'beta',
    'goal' => 'Implement auth module',
    'done' => ['Added User model', 'Added login route'],
    'next_steps' => ['Add password reset', 'Write integration tests'],
    'branch' => 'feature/auth',
    'tests' => 'php tests/test_auth.php — pass',
    'blockers' => 'none',
]);
assert_contains_handoff('save confirms project', $saveText, "โปรเจกต์ 'beta'");
assert_contains_handoff('save includes next steps', $saveText, 'Add password reset');
assert_contains_handoff('save includes copy prompt', $saveText, 'copy_paste_prompt');

$getText = call_tool_handoff($dispatcher, 'handoff_get', ['project' => 'beta']);
assert_contains_handoff('get includes goal', $getText, 'Implement auth module');
assert_contains_handoff('get includes branch', $getText, 'feature/auth');

echo "\n=== [2] project_context surfaces handoff first ===\n";
$pdo->exec(
    "INSERT INTO global_memory (key_name, value, category, priority)
     VALUES ('test_rule', 'always apply this rule', 'standard', 100)"
);
$context = call_tool_handoff($dispatcher, 'project_context', ['project' => 'beta']);
$handoffPos = strpos($context, 'Active handoff');
$globalPos = strpos($context, 'Global standards');
assert_contains_handoff('context includes active handoff', $context, 'Active handoff');
assert_not_contains_handoff('context hides raw handoff_state key', $context, 'handoff_state');
if ($handoffPos !== false && $globalPos !== false) {
    if ($handoffPos < $globalPos) {
        echo "  PASS: handoff appears before global standards\n";
        $pass++;
    } else {
        echo "  FAIL: handoff should appear before global standards\n";
        $fail++;
    }
}

echo "\n=== [3] handoff_status and clear ===\n";
$statusText = call_tool_handoff($dispatcher, 'handoff_status', ['project' => 'beta']);
assert_contains_handoff('status ready yes', $statusText, 'ready: yes');

$clearText = call_tool_handoff($dispatcher, 'handoff_clear', ['project' => 'beta']);
assert_contains_handoff('clear succeeds', $clearText, 'ล้าง handoff');

$afterClear = call_tool_handoff($dispatcher, 'handoff_get', ['project' => 'beta']);
assert_contains_handoff('get after clear is empty', $afterClear, 'ยังไม่มี handoff');

echo "\n=== [4] session digest warns when coding work lacks handoff ===\n";
$sessionId = 'sess-beta-code-001';
$logStmt = $pdo->prepare(
    'INSERT INTO mcp_request_log
     (session_id, method, tool_name, request_params, response_data, duration_ms, status, error_msg, client_name, client_version)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$logStmt->execute([
    $sessionId,
    'tools/call',
    'code_validate',
    json_encode(['project' => 'beta', 'language' => 'php'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    json_encode(['content' => [['type' => 'text', 'text' => 'ok']]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    8,
    'ok',
    null,
    'test-client',
    '1.0',
]);
$logStmt->execute([
    $sessionId,
    'tools/call',
    'file_context_get',
    json_encode(['project' => 'beta', 'path' => '/tmp/example.php'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    json_encode(['content' => [['type' => 'text', 'text' => 'ok']]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    10,
    'ok',
    null,
    'test-client',
    '1.0',
]);

$digestText = call_tool_handoff($dispatcher, 'session_digest_generate', ['session_id' => $sessionId]);
assert_contains_handoff('digest warns missing handoff', $digestText, 'Handoff missing');

call_tool_handoff($dispatcher, 'handoff_save', [
    'project' => 'beta',
    'goal' => 'Finish auth',
    'done' => ['Validated controller'],
    'next_steps' => ['Add reset flow'],
]);
$logStmt->execute([
    $sessionId,
    'tools/call',
    'handoff_save',
    json_encode(['project' => 'beta', 'next_steps' => ['Add reset flow']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    json_encode(['content' => [['type' => 'text', 'text' => 'saved']]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    4,
    'ok',
    null,
    'test-client',
    '1.0',
]);
$digestWithHandoff = call_tool_handoff($dispatcher, 'session_digest_generate', ['session_id' => $sessionId]);
assert_not_contains_handoff('digest no warning after handoff_save', $digestWithHandoff, 'Handoff missing');

$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDb}`");

echo "\n".str_repeat('-', 45)."\n";
echo "ผลการทดสอบ: ผ่าน $pass | ล้มเหลว $fail | รวม ".($pass + $fail)."\n";
echo str_repeat('-', 45)."\n";
exit($fail > 0 ? 1 : 0);
