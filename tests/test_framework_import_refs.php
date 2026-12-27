<?php
declare(strict_types=1);

$config = require __DIR__.'/../config.php';
$testDb = $config['db']['dbname'].'_framework_import_refs_test';

$rootDsn = sprintf('mysql:host=%s;port=%d', $config['db']['host'], $config['db']['port']);
$pdoRoot = new PDO($rootDsn, $config['db']['user'], $config['db']['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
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
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$rawSchema = file_get_contents(__DIR__.'/../db/schema.sql');
$filteredSchema = preg_replace('/CREATE DATABASE.*?;|USE\s+[^;]+;/i', '', (string) $rawSchema);
foreach (array_filter(array_map('trim', explode(';', (string) $filteredSchema))) as $statement) {
    $pdo->exec($statement);
}

require_once __DIR__.'/../tools/importer.php';
require_once __DIR__.'/../admin/import_framework_refs.php';
require_once __DIR__.'/../dispatcher.php';

$testConfig = $config;
$testConfig['db']['dbname'] = $testDb;
$testConfig['file_context']['allowed_paths'] = [sys_get_temp_dir()];
$importer = new ImporterTools($pdo, $testConfig);
$dispatcher = new Dispatcher($pdo, $testConfig);

$pass = 0;
$fail = 0;

function assert_true_framework_import(string $label, bool $condition, string $details = ''): void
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

function assert_contains_framework_import(string $label, string $haystack, string $needle): void
{
    assert_true_framework_import(
        $label,
        str_contains($haystack, $needle),
        "expected to contain: $needle\n     got: $haystack"
    );
}

function call_framework_import_tool(Dispatcher $dispatcher, string $tool, array $args): string
{
    return $dispatcher->callTool($tool, $args)['content'][0]['text'];
}

$tmpDir = sys_get_temp_dir().'/mcp_framework_import_'.uniqid('', true);
mkdir($tmpDir);

$kotchasanFile = $tmpDir.'/Input.php';
file_put_contents(
    $kotchasanFile,
    <<<'PHP'
<?php
class Input { public function post() { return $_POST['name']; } public function token() { return 'csrf-token'; } }
PHP
);

$nowjsFile = $tmpDir.'/SecurityManager.js';
file_put_contents(
    $nowjsFile,
    <<<'JS'
export class SecurityManager { redirect(url) { window.location.href = url; } render(html) { el.innerHTML = html; } fetchUsers() { return fetch('/api/users'); } }
JS
);

echo "\n=== [1] derive framework topic tags ===\n";
$kotchasanJob = [
    'path' => $kotchasanFile,
    'scope_type' => 'framework',
    'scope_name' => 'Kotchasan',
    'area' => 'validation',
    'kind' => 'reference',
    'confidence' => 'source-validated',
    'source_type' => 'source_code',
    'tags' => 'kotchasan,source,core,input,reference',
];
$kotchasanTags = buildFrameworkImportTags($kotchasanJob, $kotchasanFile, (string) file_get_contents($kotchasanFile));
assert_contains_framework_import('buildFrameworkImportTags adds validation topic', $kotchasanTags, 'topic:validation');
assert_contains_framework_import('buildFrameworkImportTags adds input topic', $kotchasanTags, 'topic:input');
assert_contains_framework_import('buildFrameworkImportTags adds csrf topic', $kotchasanTags, 'topic:csrf');

$nowjsJob = [
    'path' => $nowjsFile,
    'scope_type' => 'framework',
    'scope_name' => 'Now.js',
    'area' => 'component',
    'kind' => 'reference',
    'confidence' => 'source-validated',
    'source_type' => 'source_code',
    'tags' => 'nowjs,source,reference',
];
$nowjsTags = buildFrameworkImportTags($nowjsJob, $nowjsFile, (string) file_get_contents($nowjsFile));
assert_contains_framework_import('buildFrameworkImportTags adds security topic', $nowjsTags, 'topic:security');
assert_contains_framework_import('buildFrameworkImportTags adds api topic', $nowjsTags, 'topic:api');
assert_contains_framework_import('buildFrameworkImportTags adds routing topic', $nowjsTags, 'topic:routing');

echo "\n=== [2] framework import stores topic tags ===\n";
$importKotchasan = importFrameworkSources($importer, $kotchasanJob, [$kotchasanFile]);
assert_contains_framework_import('importFrameworkSources imports Kotchasan source', $importKotchasan, 'Framework import สำเร็จ 1 ไฟล์');

$importNowjs = importFrameworkSources($importer, $nowjsJob, [$nowjsFile]);
assert_contains_framework_import('importFrameworkSources imports Now.js source', $importNowjs, 'Framework import สำเร็จ 1 ไฟล์');

$stmt = $pdo->prepare('SELECT tags FROM knowledge WHERE source = ? LIMIT 1');
$stmt->execute([$kotchasanFile]);
$storedKotchasanTags = (string) $stmt->fetchColumn();
assert_contains_framework_import('stored Kotchasan tags include topic:validation', $storedKotchasanTags, 'topic:validation');

$stmt->execute([$nowjsFile]);
$storedNowjsTags = (string) $stmt->fetchColumn();
assert_contains_framework_import('stored Now.js tags include topic:security', $storedNowjsTags, 'topic:security');

echo "\n=== [3] security_scan prefers imported topic tags ===\n";
$kotchasanScan = call_framework_import_tool($dispatcher, 'security_scan', [
    'language' => 'php',
    'framework' => 'Kotchasan',
    'code' => <<<'PHP'
<?php
echo $_POST['name'];
<form method="post"></form>
PHP,
]);
assert_contains_framework_import('security_scan surfaces imported Kotchasan ref', $kotchasanScan, 'Input.php');

$nowjsScan = call_framework_import_tool($dispatcher, 'security_scan', [
    'language' => 'js',
    'framework' => 'Now.js',
    'code' => <<<'JS'
container.innerHTML = html;
fetch('/api/users');
window.location.href = '/login';
JS,
]);
assert_contains_framework_import('security_scan surfaces imported Now.js ref', $nowjsScan, 'SecurityManager.js');

@unlink($kotchasanFile);
@unlink($nowjsFile);
@rmdir($tmpDir);

$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDb}`");

echo "\n".str_repeat('─', 45)."\n";
echo "ผลการทดสอบ: ผ่าน $pass | ล้มเหลว $fail | รวม ".($pass + $fail)."\n";
echo str_repeat('─', 45)."\n";
exit($fail > 0 ? 1 : 0);