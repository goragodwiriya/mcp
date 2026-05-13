<?php
/**
 * Integration test — GlobalMemoryTools + project bootstrap/activity
 */
declare (strict_types = 1);

$config = require __DIR__.'/../config.php';
$testDb = $config['db']['dbname'].'_global_memory_test';

$rootDsn = sprintf('mysql:host=%s;port=%d', $config['db']['host'], $config['db']['port']);
$pdoRoot = new PDO($rootDsn, $config['db']['user'], $config['db']['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDb}`");
$pdoRoot->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$testDsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $config['db']['host'], $config['db']['port'], $testDb, $config['db']['charset']);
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

function assert_contains(string $label, string $haystack, string $needle): void
{
    global $pass, $fail;
    if (str_contains($haystack, $needle)) {
        echo "  ✅ PASS: $label\n";
        $pass++;
        return;
    }

    echo "  ❌ FAIL: $label\n     got: $haystack\n     expected to contain: $needle\n";
    $fail++;
}

/**
 * @param Dispatcher $dispatcher
 * @param string $tool
 * @param array $args
 * @return mixed
 */
function call_tool(Dispatcher $dispatcher, string $tool, array $args): string
{
    return $dispatcher->callTool($tool, $args)['content'][0]['text'];
}

echo "\n=== [1] global_remember + global_recall ===\n";
$res = call_tool($dispatcher, 'global_remember', [
    'key' => 'php_style',
    'value' => 'Use strict_types in new PHP files and avoid string-concat SQL.',
    'category' => 'standard',
    'tags' => 'php,standards',
    'priority' => 300
]);
assert_contains('global_remember returns success', $res, '✅');

$res = call_tool($dispatcher, 'global_recall', ['key' => 'php_style']);
assert_contains('global_recall returns stored value', $res, 'strict_types');
assert_contains('global_recall shows category', $res, 'category: standard');

echo "\n=== [2] global_search ===\n";
call_tool($dispatcher, 'global_remember', [
    'key' => 'deploy_policy',
    'value' => 'Run smoke tests before deployment and keep migrations idempotent.',
    'category' => 'workflow',
    'priority' => 200
]);
$res = call_tool($dispatcher, 'global_search', ['query' => 'smoke']);
assert_contains('global_search finds workflow entry', $res, 'deploy_policy');

echo "\n=== [3] project memory + bootstrap ===\n";
call_tool($dispatcher, 'project_remember', [
    'project' => 'alpha',
    'key' => 'framework',
    'value' => 'Now.js'
]);
call_tool($dispatcher, 'project_remember', [
    'project' => 'alpha',
    'key' => 'deploy_path',
    'value' => '/srv/www/alpha'
]);
call_tool($dispatcher, 'knowledge_add', [
    'title' => 'Operations deploy checklist',
    'content' => 'Always run smoke_test.php before deploy and verify schema migrations.',
    'scope_type' => 'operations',
    'scope_name' => 'default',
    'area' => 'deploy',
    'kind' => 'runbook',
    'confidence' => 'runtime-verified',
    'status' => 'active',
    'source_type' => 'user_note'
]);
call_tool($dispatcher, 'knowledge_add', [
    'title' => 'Now.js component pattern',
    'content' => 'Use Now.js component lifecycle consistently and keep state transitions explicit.',
    'scope_type' => 'framework',
    'scope_name' => 'Now.js',
    'area' => 'component',
    'kind' => 'canonical',
    'confidence' => 'source-validated',
    'status' => 'active',
    'source_type' => 'user_note'
]);
call_tool($dispatcher, 'knowledge_add', [
    'title' => 'Alpha routing rule',
    'content' => 'Alpha keeps route definitions grouped by module and avoids inline closures in production routes.',
    'scope_type' => 'project',
    'scope_name' => 'alpha',
    'project_name' => 'alpha',
    'area' => 'routing',
    'kind' => 'pattern',
    'confidence' => 'doc-based',
    'status' => 'active',
    'source_type' => 'user_note'
]);

$logStmt = $pdo->prepare(
    'INSERT INTO mcp_request_log
     (session_id, method, tool_name, request_params, response_data, duration_ms, status, error_msg, client_name, client_version)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$logStmt->execute([
    'abc12345session',
    'tools/call',
    'project_remember',
    json_encode(['project' => 'alpha', 'key' => 'deploy_path', 'value' => '/srv/www/alpha'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    json_encode(['content' => [['type' => 'text', 'text' => 'ok']]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    5,
    'ok',
    null,
    'test',
    '1.0'
]);
$logStmt->execute([
    'abc12345session',
    'tools/call',
    'knowledge_add',
    json_encode(['project_name' => 'alpha', 'title' => 'Alpha routing rule'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    json_encode(['content' => [['type' => 'text', 'text' => 'saved alpha rule']]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    8,
    'ok',
    null,
    'test',
    '1.0'
]);

$res = call_tool($dispatcher, 'project_bootstrap', ['project' => 'alpha', 'framework' => 'Now.js']);
assert_contains('bootstrap includes global section', $res, 'Global standards');
assert_contains('bootstrap includes project memory', $res, 'deploy_path');
assert_contains('bootstrap includes operations guidance', $res, 'Operations deploy checklist');
assert_contains('bootstrap includes framework guidance', $res, 'Now.js component pattern');
assert_contains('bootstrap includes project knowledge', $res, 'Alpha routing rule');
assert_contains('bootstrap includes recent activity', $res, 'Recent activity');

echo "\n=== [4] project_activity ===\n";
$res = call_tool($dispatcher, 'project_activity', ['project' => 'alpha']);
assert_contains('project_activity shows remembered key', $res, 'deploy_path');
assert_contains('project_activity shows tool name', $res, 'project_remember');

$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDb}`");

echo "\n".str_repeat('─', 45)."\n";
echo "ผลการทดสอบ: ผ่าน $pass | ล้มเหลว $fail | รวม ".($pass + $fail)."\n";
echo str_repeat('─', 45)."\n";
exit($fail > 0 ? 1 : 0);
