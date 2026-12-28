<?php
/**
 * รหัสผ่านและคีย์ต้องไม่ออกไปกับผลของ tool ไม่เข้า KB และไม่ค้างใน log
 */
declare (strict_types = 1);

$config = require __DIR__.'/../config.php';
require_once __DIR__.'/../dispatcher.php';
require_once __DIR__.'/../tools/request_log.php';

$testDb = $config['db']['dbname'].'_secret_test';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $config['db']['host'], $config['db']['port']);
$pdo = new PDO($dsn, $config['db']['user'], $config['db']['pass'], $options);
$pdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
$pdo->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `{$testDb}`");
$schema = preg_replace('/CREATE DATABASE.*?;|USE\s+[^;]+;/i', '', (string) file_get_contents(__DIR__.'/../db/schema.sql'));
foreach (array_filter(array_map('trim', explode(';', (string) $schema))) as $statement) {
    $pdo->exec($statement);
}

$pass = 0;
$fail = 0;
function check(string $label, bool $ok, string $details = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  PASS: ' : '  FAIL: ').$label.(!$ok && $details !== '' ? "\n     $details" : '')."\n";
}

// ค่าสมมติทั้งหมด ไม่ซ้ำกันเพื่อค้นหาได้ว่าหลุดจากไฟล์ไหน
$root = sys_get_temp_dir().'/mcp_secret_'.bin2hex(random_bytes(4));
$files = [
    'shop/settings/database.php' => "<?php\nreturn ['mysql' => ['username' => 'u', 'password' => 'leak-db']];\n",
    'shop/settings/config.php' => "<?php\nreturn ['jwt_secret' => 'leak-jwt', 'web_title' => 'Shop'];\n",
    'shop/.vscode/sftp.json' => '{"name":"shop","profiles":{"live":{"password":"leak-ftp"}}}',
    'shop/.env.json' => '{"password":"leak-env"}',
    'shop/old/db.config.php' => "<?php define('DB_PASSWORD', 'leak-define');\n",
    'shop/app/config.php' => "<?php return ['title' => 'needle ok', 'password' => ''];\n",
    'shop/modules/login.php' => "<?php // needle\n\$rules = ['password' => 'required'];\n",
    'shop/.env.example' => "password=\"example\"\n"
];
foreach ($files as $name => $content) {
    @mkdir(dirname("$root/$name"), 0775, true);
    file_put_contents("$root/$name", $content);
}
$testConfig = $config;
$testConfig['db']['dbname'] = $testDb;
$testConfig['file_context']['allowed_paths'] = [$root, dirname(__DIR__)];
$dispatcher = new Dispatcher($pdo, $testConfig);
$call = static fn(string $tool, array $args): string => $dispatcher->callTool($tool, $args)['content'][0]['text'];

echo "\n=== [1] อ่านและค้นไฟล์ ===\n";
foreach (['shop/settings/database.php', 'shop/settings/config.php', 'shop/.vscode/sftp.json', 'shop/.env.json', 'shop/old/db.config.php'] as $name) {
    $text = $call('file_context_get', ['path' => "$root/$name", 'include_full' => true]);
    check("$name อ่านไม่ได้", str_starts_with($text, '❌') && !str_contains($text, 'leak-'), $text);
}
check('config.php ของ MCP อ่านไม่ได้', str_starts_with($call('file_context_get', ['path' => dirname(__DIR__).'/config.php']), '❌'));
symlink("$root/shop/settings/database.php", "$root/shop/readme.php");
check('symlink ไปไฟล์ลับอ่านไม่ได้', str_starts_with($call('file_context_get', ['path' => "$root/shop/readme.php"]), '❌'));
foreach (['shop/app/config.php', 'shop/modules/login.php'] as $name) {
    check("$name ไม่มีความลับ ยังอ่านได้", str_contains($call('file_context_get', ['path' => "$root/$name"]), 'needle'));
}
foreach (['leak-', 'password'] as $query) {
    $text = $call('file_context_search', ['directory' => $root, 'query' => $query]);
    check("ค้น $query ไม่ได้ค่าของไฟล์ลับ", !preg_match('/leak-(db|jwt|ftp|env|define)/', $text), $text);
    check("ค้น $query บอกจำนวนไฟล์ที่ข้าม", str_contains($text, '🔒 ข้าม'), $text);
}
check('โค้ดที่มีคำว่า password ยังค้นเจอ', str_contains($call('file_context_search', ['directory' => $root, 'query' => 'required']), 'login.php'));

echo "\n=== [2] นำเข้าและตรวจโค้ด ===\n";
$text = $call('import_file', ['path' => "$root/shop/old/db.config.php"]);
check('import_file ปฏิเสธไฟล์ตั้งค่าที่มีรหัสผ่าน', str_starts_with($text, '❌'), $text);
$call('import_directory', ['path' => $root]);
$stored = implode("\n", $pdo->query('SELECT content FROM knowledge')->fetchAll(PDO::FETCH_COLUMN));
check('import_directory ไม่นำความลับเข้า KB', !str_contains($stored, 'leak-') && str_contains($stored, 'needle'));

echo "\n=== [3] log ===\n";
$long = json_encode(['a' => "'password' => 'leak-1',\n\"api_key\": \"leak-2\"", 'password' => 'leak-3', 'sql' => 'pass'], JSON_UNESCAPED_SLASHES);
logMcpRequest($pdo, 's1', 'tools/call', 'file_context_get', ['password' => 'leak-4', 'project' => 'shop'],
    ['content' => [['type' => 'text', 'text' => "define('DB_PASSWORD', 'leak-5'); \$jwt_secret = \"leak-6\"; nested $long"]]],
    1, 'error', "login failed: password='leak-7'", 'c', '1');
$row = $pdo->query('SELECT request_params, response_data, error_msg FROM mcp_request_log')->fetch();
check('log ไม่มีค่าของรหัสผ่านและคีย์', !str_contains(implode('', $row), 'leak-'), implode("\n", $row));
check('log ยังเป็น JSON ที่ decode ได้', is_array(json_decode($row['request_params'], true)) && is_array(json_decode($row['response_data'], true)));
check('log ยังมีข้อมูลอื่นครบ', json_decode($row['request_params'], true)['project'] === 'shop');

echo "\n=== [4] mask ===\n";
foreach (["'password' => ''", '"password":""', 'the password is "how"', "SELECT 'x' AS pass_count", '{"type":"password","name":"compass"}'] as $safe) {
    check("ไม่แตะ: $safe", SecretGuard::mask($safe) === $safe, SecretGuard::mask($safe));
}
$broken = '{"text":"\'password\' => \'","next":"it\'s"}';
check('ค่าที่ถูกตัดครึ่งไม่ทำให้ JSON พัง', is_array(json_decode(SecretGuard::mask($broken), true)), SecretGuard::mask($broken));
check('ข้อความที่ไม่ใช่ UTF-8 ยังถูก mask', !str_contains(SecretGuard::mask("\xff\xfe 'password' => 'leak'"), 'leak'));
SecretGuard::remember(['db' => ['user' => 'root', 'pass' => 'leak/"known"'], 'x' => ['pass' => 'abc', 'title' => 'untouched']]);
$text = json_encode(['note' => 'local mysql root:leak/"known" abc untouched'], JSON_UNESCAPED_SLASHES);
check('รหัสจาก config ถูกบังแม้เขียนลอย ๆ', SecretGuard::mask($text) === '{"note":"local mysql root:[hidden] abc untouched"}', SecretGuard::mask($text));
$big = str_repeat("'password' => 'leak' some text \\\" ", 20000);
$start = microtime(true);
check('ข้อความใหญ่ mask ครบ', !str_contains(SecretGuard::mask($big), 'leak'));
check('ข้อความใหญ่ mask ไม่เกิน 1 วินาที', microtime(true) - $start < 1.0, (string) (microtime(true) - $start));

unlink("$root/shop/readme.php");
foreach (array_reverse(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST), false)) as $item) {
    $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
}
rmdir($root);
$pdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
echo "\nสรุป: PASS $pass / FAIL $fail\n";
exit($fail > 0 ? 1 : 0);
