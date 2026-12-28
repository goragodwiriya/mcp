<?php
/**
 * Integration test — project_activate writes pointer files only, never a copy of the rules
 */
declare (strict_types = 1);

$config = require __DIR__.'/../config.php';
$testDb = $config['db']['dbname'].'_activate_test';
$repoRoot = sys_get_temp_dir().'/mcp_activate_test_'.bin2hex(random_bytes(4));
mkdir($repoRoot, 0775, true);
file_put_contents($repoRoot.'/index.html', "<!doctype html>\n");
file_put_contents($repoRoot.'/api.php', "<?php\n");
file_put_contents($repoRoot.'/package.json', json_encode(['scripts' => ['build' => 'vite build', 'dev' => 'vite']], JSON_UNESCAPED_UNICODE));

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
$testConfig['file_context']['allowed_paths'] = [sys_get_temp_dir()];
$dispatcher = new Dispatcher($pdo, $testConfig);

$pass = 0;
$fail = 0;

function assert_activate(string $label, bool $ok, string $details = ''): void
{
    global $pass, $fail;
    if ($ok) {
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

function call_activate(Dispatcher $dispatcher, array $args): string
{
    return $dispatcher->callTool('project_activate', $args)['content'][0]['text'];
}

echo "\n=== [1] preview plan ===\n";
$preview = call_activate($dispatcher, [
    'repo_path' => $repoRoot,
    'project' => 'demo-booking',
    'apply' => false,
]);
assert_activate('preview mentions project', str_contains($preview, 'demo-booking'));
assert_activate('preview lists AGENTS.md', str_contains($preview, 'AGENTS.md'));

echo "\n=== [2] apply files ===\n";
$apply = call_activate($dispatcher, [
    'repo_path' => $repoRoot,
    'project' => 'demo-booking',
    'apply' => true,
]);
assert_activate('apply success', str_contains($apply, 'Project activated'));
assert_activate('AGENTS.md written', is_file($repoRoot.'/AGENTS.md'));
assert_activate('no instruction copies', !is_dir($repoRoot.'/.github/instructions') && !is_dir($repoRoot.'/.github/prompts'));
assert_activate('copilot index written', is_file($repoRoot.'/.github/copilot-instructions.md'));

$agents = (string) file_get_contents($repoRoot.'/AGENTS.md');
assert_activate('AGENTS mentions handoff_save', str_contains($agents, 'handoff_save'));
assert_activate('AGENTS sends the client to project_context', str_contains($agents, '`project_context` with project="demo-booking"'));
assert_activate('AGENTS names the server that exists', str_contains($agents, 'php '.dirname(__DIR__).'/server.php'));
assert_activate('AGENTS holds no rule text', !str_contains($agents, 'adminframework') && !str_contains($agents, 'Kotchasan'));
file_put_contents($repoRoot.'/AGENTS.md', 'mine');
call_activate($dispatcher, ['repo_path' => $repoRoot, 'project' => 'demo-booking', 'apply' => true]);
assert_activate('existing file kept without overwrite', file_get_contents($repoRoot.'/AGENTS.md') === 'mine');
$sibling = $repoRoot.'_outside';
$narrowConfig = $testConfig;
$narrowConfig['file_context']['allowed_paths'] = [$repoRoot];
mkdir($sibling);
$outside = (new ProjectRulesTools($pdo, $narrowConfig))->handle('project_activate', ['repo_path' => $sibling]);
assert_activate('folder that only shares the prefix is refused', str_contains($outside, 'ไม่ได้รับอนุญาต'), $outside);
rmdir($sibling);

echo "\n=== [3] bootstrap memory ===\n";
$row = $pdo->query("SELECT value FROM project_memory WHERE project = 'demo-booking' AND key_name = 'stack'")->fetchColumn();
assert_activate('memory stack saved', $row === 'Now.js + Kotchasan + GCMS');

// cleanup
@unlink($repoRoot.'/.github/copilot-instructions.md');
@rmdir($repoRoot.'/.github');
@unlink($repoRoot.'/AGENTS.md');
@unlink($repoRoot.'/index.html');
@unlink($repoRoot.'/api.php');
@unlink($repoRoot.'/package.json');
@rmdir($repoRoot);
$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDb}`");

echo "\n".str_repeat('-', 45)."\n";
echo "ผลการทดสอบ: ผ่าน $pass | ล้มเหลว $fail | รวม ".($pass + $fail)."\n";
echo str_repeat('-', 45)."\n";
exit($fail > 0 ? 1 : 0);
