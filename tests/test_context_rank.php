<?php
/**
 * Integration test — context ranking search and score filters.
 */
declare (strict_types = 1);

$config = require __DIR__.'/../config.php';
$testDb = $config['db']['dbname'].'_context_rank_test';
$rootDsn = sprintf('mysql:host=%s;port=%d', $config['db']['host'], $config['db']['port']);
$pdoRoot = new PDO($rootDsn, $config['db']['user'], $config['db']['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDb}`");
$pdoRoot->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $config['db']['host'], $config['db']['port'], $testDb, $config['db']['charset']);
$pdo = new PDO($dsn, $config['db']['user'], $config['db']['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
]);

$schema = file_get_contents(__DIR__.'/../db/schema.sql');
$schema = preg_replace('/CREATE DATABASE.*?;|USE\s+[^;]+;/i', '', (string) $schema);
foreach (array_filter(array_map('trim', explode(';', (string) $schema))) as $statement) {
    $pdo->exec($statement);
}

require_once __DIR__.'/../dispatcher.php';
$testConfig = $config;
$testConfig['db']['dbname'] = $testDb;
$dispatcher = new Dispatcher($pdo, $testConfig);

$pdo->prepare(
    'INSERT INTO knowledge
     (title, content, tags, source, scope_type, scope_name, area, kind, confidence, status, source_type, project_name)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
)->execute([
    'MariaDB PDO binding',
    'MariaDB PDO prepared statements require correct placeholder ordering for filtered context ranking.',
    'mariadb,pdo,sql',
    'test/context.md',
    'framework',
    'Kotchasan',
    'database',
    'canonical',
    'source-validated',
    'active',
    'source_code',
    'nowjs-gcms'
]);
$pdo->prepare(
    'INSERT INTO knowledge
     (title, content, tags, source, scope_type, scope_name, area, kind, confidence, status, source_type, project_name)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
)->execute([
    'Unrelated routing note',
    'Router dispatch and controller mapping.',
    'routing',
    'test/routing.md',
    'project',
    'nowjs-gcms',
    'routing',
    'reference',
    'doc-based',
    'active',
    'doc',
    'nowjs-gcms'
]);

$pass = 0;
$fail = 0;
function check_context(string $label, bool $condition, string $details = ''): void
{
    global $pass, $fail;
    if ($condition) {
        echo "  ✅ PASS: $label\n";
        $pass++;
    } else {
        echo "  ❌ FAIL: $label".($details !== '' ? "\n     $details" : '')."\n";
        $fail++;
    }
}
/**
 * @param Dispatcher $dispatcher
 * @param string $name
 * @param array $args
 * @return mixed
 */
function context_call(Dispatcher $dispatcher, string $name, array $args): string
{
    return $dispatcher->callTool($name, $args)['content'][0]['text'];
}

$result = context_call($dispatcher, 'context_rank', [
    'query' => 'MariaDB PDO',
    'scope_type' => 'framework',
    'scope_name' => 'Kotchasan',
    'limit' => 0,
    'include_snippets' => false,
    'track_usage' => false
]);
check_context('multi-word query finds filtered knowledge', str_contains($result, 'MariaDB PDO binding'), $result);
check_context('positive limit clamp returns one result', substr_count($result, '[knowledge:') === 1, $result);

$filtered = context_call($dispatcher, 'context_rank', [
    'query' => 'MariaDB PDO',
    'scope_type' => 'framework',
    'scope_name' => 'Kotchasan',
    'limit' => 5,
    'include_snippets' => false,
    'track_usage' => false
]);
check_context('filtered search excludes unrelated project result', !str_contains($filtered, 'Unrelated routing note'), $filtered);

context_call($dispatcher, 'pattern_save', [
    'name' => 'mariadb_pdo_pattern',
    'title' => 'MariaDB PDO filtered query',
    'description' => 'Use MariaDB PDO bindings with filtered context ranking queries.',
    'language' => 'php',
    'tags' => 'mariadb,pdo,query'
]);
$patternResult = context_call($dispatcher, 'pattern_search', [
    'query' => 'MariaDB PDO',
    'language' => 'php',
    'limit' => 0
]);
check_context('pattern search supports filtered multi-word query', str_contains($patternResult, 'mariadb_pdo_pattern'), $patternResult);
check_context('pattern search positive limit clamp returns one result', substr_count($patternResult, 'mariadb_pdo_pattern') === 1, $patternResult);

$pdo->exec('DROP DATABASE `'.$testDb.'`');
echo "\nผลการทดสอบ: ผ่าน $pass | ล้มเหลว $fail | รวม ".($pass + $fail)."\n";
exit($fail > 0 ? 1 : 0);
