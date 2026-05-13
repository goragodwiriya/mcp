<?php
/**
 * Integration test — Knowledge graph links + article generation
 */
declare (strict_types = 1);

$config = require __DIR__.'/../config.php';
$testDb = $config['db']['dbname'].'_knowledge_graph_test';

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

function assert_contains_graph(string $label, string $haystack, string $needle): void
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
 * @param bool $condition
 * @param string $details
 * @return null
 */
function assert_true_graph(string $label, bool $condition, string $details = ''): void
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
function call_tool_graph(Dispatcher $dispatcher, string $tool, array $args): string
{
    return $dispatcher->callTool($tool, $args)['content'][0]['text'];
}

echo "\n=== [1] seed knowledge nodes ===\n";
call_tool_graph($dispatcher, 'knowledge_add', [
    'title' => 'Python async basics',
    'content' => 'Async IO lets Python multiplex waiting tasks efficiently. Event loops coordinate coroutines and keep IO-heavy workloads responsive.',
    'tags' => 'python,async,architecture',
    'scope_type' => 'project',
    'scope_name' => 'alpha',
    'project_name' => 'alpha',
    'area' => 'architecture',
    'kind' => 'canonical',
    'confidence' => 'source-validated',
    'status' => 'active',
    'source_type' => 'user_note'
]);
call_tool_graph($dispatcher, 'knowledge_add', [
    'title' => 'FastAPI concurrency pattern',
    'content' => 'FastAPI benefits from async endpoints when handlers wait on network or database calls. Keep blocking work out of the event loop.',
    'tags' => 'python,async,fastapi,api',
    'scope_type' => 'project',
    'scope_name' => 'alpha',
    'project_name' => 'alpha',
    'area' => 'api',
    'kind' => 'pattern',
    'confidence' => 'doc-based',
    'status' => 'active',
    'source_type' => 'user_note'
]);
call_tool_graph($dispatcher, 'knowledge_add', [
    'title' => 'MCP tool orchestration',
    'content' => 'MCP tools should compose narrow retrieval steps before synthesis so the caller gets linked context instead of isolated rows.',
    'tags' => 'mcp,tools,async,context',
    'scope_type' => 'operations',
    'scope_name' => 'default',
    'project_name' => 'alpha',
    'area' => 'tooling',
    'kind' => 'runbook',
    'confidence' => 'runtime-verified',
    'status' => 'active',
    'source_type' => 'user_note'
]);

$pythonId = (int) $pdo->query("SELECT id FROM knowledge WHERE title = 'Python async basics'")->fetchColumn();
$fastApiId = (int) $pdo->query("SELECT id FROM knowledge WHERE title = 'FastAPI concurrency pattern'")->fetchColumn();
$mcpId = (int) $pdo->query("SELECT id FROM knowledge WHERE title = 'MCP tool orchestration'")->fetchColumn();
assert_true_graph('seed ids resolved', $pythonId > 0 && $fastApiId > 0 && $mcpId > 0);

echo "\n=== [2] create graph links and inspect related nodes ===\n";
$linkOut = call_tool_graph($dispatcher, 'knowledge_link', [
    'source_id' => $pythonId,
    'target_id' => $fastApiId,
    'relation_type' => 'supports'
]);
assert_contains_graph('knowledge_link returns success', $linkOut, 'relation=supports');

call_tool_graph($dispatcher, 'knowledge_link', [
    'source_id' => $pythonId,
    'target_id' => $mcpId,
    'relation_type' => 'references'
]);
call_tool_graph($dispatcher, 'knowledge_link', [
    'source_id' => $fastApiId,
    'target_id' => $pythonId,
    'relation_type' => 'related'
]);

$related = call_tool_graph($dispatcher, 'knowledge_related', ['id' => $pythonId]);
assert_contains_graph('knowledge_related shows outgoing relation', $related, 'FastAPI concurrency pattern');
assert_contains_graph('knowledge_related shows backlink', $related, 'Backlinks');

echo "\n=== [3] generate article and persist backlinks ===\n";
$articleOut = call_tool_graph($dispatcher, 'knowledge_generate_article', [
    'topic' => 'async',
    'project_name' => 'alpha'
]);
assert_contains_graph('article output includes generated title', $articleOut, 'Generated article draft');
assert_contains_graph('article output includes source nodes section', $articleOut, '## Source Nodes');
assert_contains_graph('article output includes wikilink anchor', $articleOut, '[[Python async basics]]');

$articleRow = $pdo->query("SELECT id, title, kind, area, source_type, content FROM knowledge WHERE kind = 'article' LIMIT 1")->fetch();
assert_true_graph('article stored in knowledge', is_array($articleRow) && (int) ($articleRow['id'] ?? 0) > 0, var_export($articleRow, true));
assert_true_graph('article metadata persisted',
    is_array($articleRow)
    && ($articleRow['area'] ?? '') === 'article'
    && ($articleRow['source_type'] ?? '') === 'generated'
    && str_contains((string) ($articleRow['content'] ?? ''), '## Related Topics')
);

$articleId = (int) ($articleRow['id'] ?? 0);
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM knowledge_links WHERE source_id = ? AND relation_type = 'synthesizes'");
$countStmt->execute([$articleId]);
$linkCount = (int) $countStmt->fetchColumn();
assert_true_graph('article links back to source nodes', $linkCount >= 2, 'expected synthesize links from article to source nodes');

$pythonRelatedAfter = call_tool_graph($dispatcher, 'knowledge_related', ['id' => $pythonId]);
assert_contains_graph('seed node sees article backlink', $pythonRelatedAfter, 'Article: async');
assert_contains_graph('seed node sees synthesize relation', $pythonRelatedAfter, 'synthesizes');

$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDb}`");

echo "\n".str_repeat('-', 45)."\n";
echo "ผลการทดสอบ: ผ่าน $pass | ล้มเหลว $fail | รวม ".($pass + $fail)."\n";
echo str_repeat('-', 45)."\n";
exit($fail > 0 ? 1 : 0);