<?php
/**
 * Integration test — DatabaseTools
 * ครอบคลุม: profile listing, schema introspection, read-only query guardrails, auto-limit, explain
 */
declare (strict_types = 1);

$config = require __DIR__.'/../config.php';
$kbTestDb = $config['db']['dbname'].'_dbtools_kb_test';
$appTestDb = $config['db']['dbname'].'_dbtools_app_test';
$reportingTestDb = $config['db']['dbname'].'_dbtools_reporting_test';

$rootDsn = sprintf('mysql:host=%s;port=%d', $config['db']['host'], $config['db']['port']);
$pdoRoot = new PDO($rootDsn, $config['db']['user'], $config['db']['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$pdoRoot->exec("DROP DATABASE IF EXISTS `{$kbTestDb}`");
$pdoRoot->exec("DROP DATABASE IF EXISTS `{$appTestDb}`");
$pdoRoot->exec("DROP DATABASE IF EXISTS `{$reportingTestDb}`");
$pdoRoot->exec("CREATE DATABASE `{$kbTestDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdoRoot->exec("CREATE DATABASE `{$appTestDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdoRoot->exec("CREATE DATABASE `{$reportingTestDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$kbDsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $config['db']['host'], $config['db']['port'], $kbTestDb, $config['db']['charset']);
$pdoKb = new PDO($kbDsn, $config['db']['user'], $config['db']['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

$rawSchema = file_get_contents(__DIR__.'/../db/schema.sql');
$filteredSchema = preg_replace('/CREATE DATABASE.*?;|USE\s+[^;]+;/i', '', $rawSchema);
foreach (array_filter(array_map('trim', explode(';', (string) $filteredSchema))) as $statement) {
    $pdoKb->exec($statement);
}

$appDsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $config['db']['host'], $config['db']['port'], $appTestDb, $config['db']['charset']);
$pdoApp = new PDO($appDsn, $config['db']['user'], $config['db']['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdoApp->exec(
    'CREATE TABLE users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(255) NOT NULL,
        status VARCHAR(50) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);
$insert = $pdoApp->prepare('INSERT INTO users (email, status) VALUES (?, ?)');
foreach ([
    ['a@example.com', 'active'],
    ['b@example.com', 'active'],
    ['c@example.com', 'disabled']
] as $row) {
    $insert->execute($row);
}

$reportingDsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $config['db']['host'], $config['db']['port'], $reportingTestDb, $config['db']['charset']);
$pdoReporting = new PDO($reportingDsn, $config['db']['user'], $config['db']['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdoReporting->exec(
    'CREATE TABLE metrics (
        id INT AUTO_INCREMENT PRIMARY KEY,
        metric_name VARCHAR(100) NOT NULL,
        metric_value INT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);
$metricInsert = $pdoReporting->prepare('INSERT INTO metrics (metric_name, metric_value) VALUES (?, ?)');
foreach ([
    ['orders_today', 14],
    ['orders_week', 93]
] as $row) {
    $metricInsert->execute($row);
}

require_once __DIR__.'/../dispatcher.php';

$testConfig = $config;
$testConfig['db']['dbname'] = $kbTestDb;
$testConfig['db_tools'] = [
    'enabled' => true,
    'default_limit' => 2,
    'max_limit' => 5,
    'query_timeout_seconds' => 5,
    'profiles' => [
        'app' => [
            'label' => 'App readonly',
            'host' => $config['db']['host'],
            'port' => $config['db']['port'],
            'dbname' => $appTestDb,
            'user' => $config['db']['user'],
            'pass' => $config['db']['pass'],
            'charset' => $config['db']['charset'],
            'allowed_schemas' => [$appTestDb]
        ],
        'all_db' => [
            'label' => 'All DBs readonly',
            'host' => $config['db']['host'],
            'port' => $config['db']['port'],
            'user' => $config['db']['user'],
            'pass' => $config['db']['pass'],
            'charset' => $config['db']['charset'],
            'allow_all_databases' => true
        ],
        'blocked_kb' => [
            'host' => $config['db']['host'],
            'port' => $config['db']['port'],
            'dbname' => $kbTestDb,
            'user' => $config['db']['user'],
            'pass' => $config['db']['pass']
        ]
    ]
];

$dispatcher = new Dispatcher($pdoKb, $testConfig);

$pass = $fail = 0;
function assert_true(string $label, bool $condition, string $details = ''): void
{
    global $pass, $fail;
    if ($condition) {
        echo "  ✅ PASS: $label\n";
        $pass++;
        return;
    }

    echo "  ❌ FAIL: $label";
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
function call_text(Dispatcher $dispatcher, string $tool, array $args): string
{
    return $dispatcher->callTool($tool, $args)['content'][0]['text'];
}

/**
 * @param Dispatcher $dispatcher
 * @param string $tool
 * @param array $args
 * @return mixed
 */
function call_json(Dispatcher $dispatcher, string $tool, array $args): array
{
    $text = call_text($dispatcher, $tool, $args);
    $decoded = json_decode($text, true);
    if (!is_array($decoded)) {
        throw new RuntimeException("Expected JSON response, got: $text");
    }

    return $decoded;
}

echo "\n=== [1] db_list_profiles ===\n";
$profiles = call_json($dispatcher, 'db_list_profiles', []);
assert_true('มี 2 profile ที่ใช้งานได้', count($profiles['profiles']) === 2, 'profiles: '.json_encode($profiles));
$profileNames = array_column($profiles['profiles'], 'name');
sort($profileNames);
assert_true('มี profile app และ all_db', $profileNames === ['all_db', 'app'], 'profiles: '.json_encode($profiles));

$toolDefinitions = [];
foreach ($dispatcher->listTools() as $definition) {
    $toolDefinitions[$definition['name']] = $definition;
}
foreach ([
    'db_list_tables' => ['profile'],
    'db_describe_table' => ['profile', 'table'],
    'db_query' => ['profile', 'query'],
    'db_explain' => ['profile', 'query']
] as $toolName => $requiredFields) {
    // schema ไม่อยู่ใน required — resolveSchema() fallback เป็น profile['dbname'] ได้เมื่อไม่ระบุ
    $required = $toolDefinitions[$toolName]['inputSchema']['required'] ?? [];
    assert_true("tool metadata requires: $toolName", $required === $requiredFields, 'required: '.json_encode($required));
}

echo "\n=== [2] db_list_schemas (all_db) ===\n";
$schemas = call_json($dispatcher, 'db_list_schemas', ['profile' => 'all_db']);
$schemaNames = array_column($schemas['schemas'], 'name');
sort($schemaNames);
assert_true('เจอ app และ reporting schemas', in_array($appTestDb, $schemaNames, true) && in_array($reportingTestDb, $schemaNames, true), 'schemas: '.json_encode($schemas));
assert_true('ไม่ expose kb schema ภายใน', !in_array($kbTestDb, $schemaNames, true), 'schemas: '.json_encode($schemas));

echo "\n=== [3] db_list_tables ===\n";
$tables = call_json($dispatcher, 'db_list_tables', ['profile' => 'app']);
assert_true('schema ถูกต้อง', $tables['schema'] === $appTestDb);
assert_true('เจอ table users', $tables['tables'][0]['table_name'] === 'users', 'tables: '.json_encode($tables));

echo "\n=== [4] db_describe_table ===\n";
$desc = call_json($dispatcher, 'db_describe_table', ['profile' => 'app', 'table' => 'users']);
assert_true('มี 4 columns', count($desc['columns']) === 4, 'columns: '.json_encode($desc));
assert_true('column แรกคือ id', $desc['columns'][0]['column_name'] === 'id');

echo "\n=== [5] db_query auto-limit ===\n";
$query = call_json($dispatcher, 'db_query', [
    'profile' => 'app',
    'query' => 'SELECT id, email, status FROM users ORDER BY id ASC'
]);
assert_true('query type เป็น SELECT', $query['query_type'] === 'SELECT');
assert_true('ถูก truncate ตาม default limit', $query['truncated'] === true, 'result: '.json_encode($query));
assert_true('เหลือ 2 rows ตาม default limit', $query['row_count'] === 2, 'result: '.json_encode($query));

echo "\n=== [6] db_query limit clamp ===\n";
$limited = call_json($dispatcher, 'db_query', [
    'profile' => 'app',
    'query' => 'SELECT id FROM users ORDER BY id ASC',
    'limit' => 99
]);
assert_true('limit ถูก clamp เป็น max_limit', $limited['limit'] === 5, 'result: '.json_encode($limited));

echo "\n=== [7] db_query SHOW ไม่เติม SQL LIMIT ===\n";
$showTables = call_json($dispatcher, 'db_query', [
    'profile' => 'all_db',
    'database' => $appTestDb,
    'query' => "SHOW TABLES LIKE 'us%';",
    'limit' => 1
]);
assert_true('query type เป็น SHOW', $showTables['query_type'] === 'SHOW', 'result: '.json_encode($showTables));
assert_true('SHOW query ไม่ถูกเติม LIMIT', !str_contains(strtoupper($showTables['sql']), ' LIMIT '), 'result: '.json_encode($showTables));
assert_true('SHOW query ยังคืน table users ได้', $showTables['row_count'] === 1, 'result: '.json_encode($showTables));

echo "\n=== [8] db_query ข้าม database ด้วย schema param ===\n";
$crossDb = call_json($dispatcher, 'db_query', [
    'profile' => 'all_db',
    'schema' => $reportingTestDb,
    'query' => 'SELECT metric_name, metric_value FROM metrics ORDER BY id ASC'
]);
assert_true('schema ที่เลือกถูกต้อง', $crossDb['schema'] === $reportingTestDb, 'result: '.json_encode($crossDb));
assert_true('อ่าน metrics ได้ 2 rows', $crossDb['row_count'] === 2, 'result: '.json_encode($crossDb));

echo "\n=== [9] db_query รองรับ database alias ===\n";
$crossDbAlias = call_json($dispatcher, 'db_query', [
    'profile' => 'all_db',
    'database' => $reportingTestDb,
    'query' => 'SELECT metric_name, metric_value FROM metrics ORDER BY id ASC'
]);
assert_true('database alias ใช้แทน schema ได้', $crossDbAlias['schema'] === $reportingTestDb, 'result: '.json_encode($crossDbAlias));

echo "\n=== [10] db_query รองรับ databaseOrSchemaName alias ===\n";
$crossDbNamedAlias = call_json($dispatcher, 'db_query', [
    'profile' => 'all_db',
    'databaseOrSchemaName' => $reportingTestDb,
    'query' => 'SELECT metric_name, metric_value FROM metrics ORDER BY id ASC'
]);
assert_true('databaseOrSchemaName alias ใช้แทน schema ได้', $crossDbNamedAlias['schema'] === $reportingTestDb, 'result: '.json_encode($crossDbNamedAlias));

echo "\n=== [11] db_query บังคับเลือก schema เมื่อ profile ไม่มี default db ===\n";
try {
    call_text($dispatcher, 'db_query', ['profile' => 'all_db', 'query' => 'SELECT 1']);
    assert_true('ควร throw error', false, 'all_db ไม่มี schema ไม่ควรถูกรัน');
} catch (Throwable $e) {
    assert_true('throw error เมื่อไม่ระบุ schema', str_contains($e->getMessage(), 'Missing required param: schema') || str_contains($e->getMessage(), 'requires a schema/database selection'), $e->getMessage());
}

echo "\n=== [12] db_query ปฏิเสธ write ===\n";
try {
    call_text($dispatcher, 'db_query', ['profile' => 'app', 'query' => 'DELETE FROM users']);
    assert_true('ควร throw error', false, 'DELETE ไม่ควรถูกรัน');
} catch (Throwable $e) {
    assert_true('throw error สำหรับ write statement', str_contains($e->getMessage(), 'Only SELECT, SHOW, DESCRIBE, DESC statements are allowed') || str_contains($e->getMessage(), 'Only read-only SQL is allowed'), $e->getMessage());
}

echo "\n=== [13] db_query ปฏิเสธ multi-statement ===\n";
try {
    call_text($dispatcher, 'db_query', ['profile' => 'app', 'query' => 'SELECT * FROM users; SELECT 1']);
    assert_true('ควร throw error', false, 'multi-statement ไม่ควรถูกรัน');
} catch (Throwable $e) {
    assert_true('throw error สำหรับ multi-statement', str_contains($e->getMessage(), 'Only a single SQL statement is allowed'), $e->getMessage());
}

echo "\n=== [14] db_explain ===\n";
$plan = call_json($dispatcher, 'db_explain', ['profile' => 'app', 'query' => 'SELECT * FROM users WHERE email = "a@example.com"']);
assert_true('ได้ execution plan', !empty($plan['plan']), 'plan: '.json_encode($plan));

echo "\n=== [15] blocked profile ถูกปฏิเสธ ===\n";
try {
    call_text($dispatcher, 'db_list_tables', ['profile' => 'blocked_kb']);
    assert_true('ควร throw error', false, 'blocked profile ไม่ควรใช้งานได้');
} catch (Throwable $e) {
    assert_true('throw error สำหรับ blocked database', str_contains($e->getMessage(), 'blocked'), $e->getMessage());
}

$pdoRoot->exec("DROP DATABASE IF EXISTS `{$reportingTestDb}`");
$pdoRoot->exec("DROP DATABASE IF EXISTS `{$appTestDb}`");
$pdoRoot->exec("DROP DATABASE IF EXISTS `{$kbTestDb}`");

echo "\n".str_repeat('─', 45)."\n";
echo "ผลการทดสอบ: ผ่าน $pass | ล้มเหลว $fail | รวม ".($pass + $fail)."\n";
echo str_repeat('─', 45)."\n";
exit($fail > 0 ? 1 : 0);