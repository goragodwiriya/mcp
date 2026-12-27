<?php
/**
 * Integration test — ImporterTools (import_file + import_directory)
 * ครอบคลุม: happy path, error cases, chunking, re-import, recursive/non-recursive, pattern filter
 */
declare (strict_types = 1);

$config = require __DIR__.'/../config.php';
$testDb = $config['db']['dbname'].'_test';

// ─── Bootstrap: สร้าง test DB + schema ─────────────────────────────────────
$rootDsn = sprintf('mysql:host=%s;port=%d', $config['db']['host'], $config['db']['port']);
$pdoRoot = new PDO($rootDsn, $config['db']['user'], $config['db']['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDb}`");
$pdoRoot->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$testDsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $config['db']['host'], $config['db']['port'], $testDb, $config['db']['charset']);
$pdo = new PDO($testDsn, $config['db']['user'], $config['db']['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

$raw = file_get_contents(__DIR__.'/../db/schema.sql');
$filtered = preg_replace('/CREATE DATABASE.*?;|USE\s+[^;]+;/i', '', $raw);
foreach (array_filter(array_map('trim', explode(';', $filtered))) as $stmt) {
    $pdo->exec($stmt);
}

// ─── Dispatcher ──────────────────────────────────────────────────────────────
require_once __DIR__.'/../dispatcher.php';
$testConfig = $config;
$testConfig['db']['dbname'] = $testDb;
$testConfig['chunk_size'] = 100; // ขนาดเล็กเพื่อทดสอบ chunking ได้ง่าย
$testConfig['chunk_overlap'] = 20;
$testConfig['file_context']['allowed_paths'] = [sys_get_temp_dir(), dirname(__DIR__)];
$dispatcher = new Dispatcher($pdo, $testConfig);

// ─── Test helpers ────────────────────────────────────────────────────────────
$pass = $fail = 0;
function assert_contains(string $label, string $haystack, string $needle): void
{
    global $pass, $fail;
    if (str_contains($haystack, $needle)) {
        echo "  ✅ PASS: $label\n";
        $pass++;
    } else {
        echo "  ❌ FAIL: $label\n     got: $haystack\n     expected to contain: $needle\n";
        $fail++;
    }
}
/**
 * @param string $label
 * @param string $haystack
 * @param string $needle
 */
function assert_not_contains(string $label, string $haystack, string $needle): void
{
    global $pass, $fail;
    if (!str_contains($haystack, $needle)) {
        echo "  ✅ PASS: $label\n";
        $pass++;
    } else {
        echo "  ❌ FAIL: $label\n     got: $haystack\n     should NOT contain: $needle\n";
        $fail++;
    }
}
/**
 * @param Dispatcher $d
 * @param string $tool
 * @param array $args
 * @return mixed
 */
function call(Dispatcher $d, string $tool, array $args): string
{
    return $d->callTool($tool, $args)['content'][0]['text'];
}
/**
 * @param PDO $pdo
 */
function countKnowledge(PDO $pdo): int
{
    return (int) $pdo->query('SELECT COUNT(*) FROM knowledge')->fetchColumn();
}

// ─── Temp directory สำหรับสร้างไฟล์ทดสอบ ────────────────────────────────────
$tmpDir = sys_get_temp_dir().'/mcp_import_test_'.uniqid();
mkdir($tmpDir);
mkdir($tmpDir.'/sub');

// สร้างไฟล์ทดสอบต่าง ๆ
file_put_contents($tmpDir.'/hello.md', "# Hello\nThis is a markdown file.");
file_put_contents($tmpDir.'/code.php', "<?php echo 'hello';");
file_put_contents($tmpDir.'/data.json', '{"key":"value"}');
file_put_contents($tmpDir.'/empty.txt', '');
file_put_contents($tmpDir.'/bad.xyz', 'not supported extension');
file_put_contents($tmpDir.'/sub/deep.md', "# Deep\nInside sub-folder.");

// ไฟล์ขนาดใหญ่กว่า chunk_size (ตั้งไว้ 100 chars)
file_put_contents($tmpDir.'/big.txt', str_repeat('A', 350));

// ─── Test Suite ──────────────────────────────────────────────────────────────

echo "\n=== [1] import_file: happy path ===\n";
$res = call($dispatcher, 'import_file', ['path' => $tmpDir.'/hello.md', 'tags' => 'test,md']);
assert_contains('returns success', $res, '✅');
assert_contains('ชื่อไฟล์ถูกต้อง', $res, 'hello.md');
assert_contains('row เพิ่มเข้า DB', countKnowledge($pdo).'', '1');

echo "\n=== [2] import_file: ไฟล์ไม่มีอยู่จริง ===\n";
$res = call($dispatcher, 'import_file', ['path' => $tmpDir.'/no-such-file.md']);
assert_contains('ตอบ error ไม่พบไฟล์', $res, '❌');

echo "\n=== [3] import_file: นามสกุลไม่รองรับ ===\n";
$res = call($dispatcher, 'import_file', ['path' => $tmpDir.'/bad.xyz']);
assert_contains('ตอบ error นามสกุล', $res, '❌');
assert_contains('แจ้ง extension', $res, '.xyz');

echo "\n=== [4] import_file: ไฟล์ว่างเปล่า ===\n";
$res = call($dispatcher, 'import_file', ['path' => $tmpDir.'/empty.txt']);
assert_contains('แจ้งไฟล์ว่าง', $res, '⚠️');

echo "\n=== [5] import_file: ไฟล์ใหญ่ → ต้องแบ่ง chunks ===\n";
$before = countKnowledge($pdo);
$res = call($dispatcher, 'import_file', ['path' => $tmpDir.'/big.txt']);
$after = countKnowledge($pdo);
$chunks = $after - $before;
assert_contains('success', $res, '✅');
assert_contains('แสดง chunk count ใน response', $res, 'chunks');
// 350 chars, chunk_size=100, overlap=20: ควรได้ >1 chunk
if ($chunks > 1) {
    echo "  ✅ PASS: แบ่งได้ $chunks chunks (>1)\n";
    $pass++;
} else {
    echo "  ❌ FAIL: ได้แค่ $chunks chunk (ควรมากกว่า 1)\n";
    $fail++;
}

echo "\n=== [6] import_file: re-import (update) ===\n";
$before = countKnowledge($pdo);
$res = call($dispatcher, 'import_file', ['path' => $tmpDir.'/hello.md']);
$after = countKnowledge($pdo);
assert_contains('ตอบ อัปเดต', $res, 'อัปเดต');
// row count ควรเท่าเดิม (ลบ old แล้ว insert ใหม่ 1 chunk)
if ($after === $before) {
    echo "  ✅ PASS: row count คงที่ (delete + re-insert)\n";
    $pass++;
} else {
    echo "  ❌ FAIL: row count เปลี่ยน (before=$before after=$after)\n";
    $fail++;
}

echo "\n=== [7] import_directory: recursive=true (default) ===\n";
// ใช้ pattern *.md เท่านั้น
$countBefore = countKnowledge($pdo);
$res = call($dispatcher, 'import_directory', ['path' => $tmpDir, 'pattern' => '*.md']);
$added = countKnowledge($pdo) - $countBefore;
assert_contains('success', $res, '✅');
// ควรพบ hello.md (top) + sub/deep.md = 2 ไฟล์ (hello.md re-import = update)
assert_contains('รายงาน import directory', $res, '📥');
if ($added >= 1) {
    echo "  ✅ PASS: import directory เพิ่ม/อัปเดต ไฟล์ ($added new rows)\n";
    $pass++;
} else {
    echo "  ❌ FAIL: ไม่มี row เพิ่มเลย\n";
    $fail++;
}
assert_contains('deep.md อยู่ใน log', $res, 'deep.md');
assert_contains('hello.md อยู่ใน log', $res, 'hello.md');

echo "\n=== [8] import_directory: recursive=false ===\n";
// ลบ hello.md ก่อนเพื่อสร้าง row ใหม่ตรง ๆ
$pdo->exec("DELETE FROM knowledge WHERE source LIKE '%hello.md'");
$countBefore = countKnowledge($pdo);
$res = call($dispatcher, 'import_directory', ['path' => $tmpDir, 'pattern' => '*.md', 'recursive' => false]);
$added = countKnowledge($pdo) - $countBefore;
assert_contains('success recursive=false', $res, '✅');
// ต้องไม่มี deep.md (อยู่ใน sub/)
assert_not_contains('ไม่พบ deep.md', $res, 'deep.md');
assert_contains('พบ hello.md', $res, 'hello.md');

echo "\n=== [9] import_directory: path ไม่มีจริง ===\n";
$res = call($dispatcher, 'import_directory', ['path' => $tmpDir.'/no-such-dir']);
assert_contains('ตอบ error ไม่พบโฟลเดอร์', $res, '❌');

echo "\n=== [10] import_directory: โฟลเดอร์ที่มีแต่ไฟล์ไม่รองรับ ===\n";
$onlyBadDir = $tmpDir.'/onlybad';
mkdir($onlyBadDir);
file_put_contents($onlyBadDir.'/test.xyz', 'nothing');
$res = call($dispatcher, 'import_directory', ['path' => $onlyBadDir]);
assert_contains('ตอบ ไม่พบไฟล์ที่รองรับ', $res, '⚠️');

echo "\n=== [11] allowed_paths: กันไฟล์นอกขอบเขตและ config.php ===\n";
$insideDir = $tmpDir.'/inside';
$outsideDir = $tmpDir.'/inside-other'; // ชื่อขึ้นต้นเหมือนกัน ต้องไม่ถือว่าอยู่ข้างใน
mkdir($insideDir);
mkdir($outsideDir);
file_put_contents($insideDir.'/ok.md', 'inside');
file_put_contents($outsideDir.'/secret.md', 'outside-secret');
symlink($outsideDir.'/secret.md', $insideDir.'/link.md');

$limitedConfig = $testConfig;
$limitedConfig['file_context']['allowed_paths'] = [$insideDir];
$limited = new Dispatcher($pdo, $limitedConfig);
$before = countKnowledge($pdo);
foreach ([
    'ไฟล์นอกขอบเขต' => $outsideDir.'/secret.md',
    'path ที่ย้อนด้วย ..' => $insideDir.'/../inside-other/secret.md',
    'symlink ที่ชี้ออกนอก' => $insideDir.'/link.md'
] as $label => $path) {
    assert_contains("import_file ปฏิเสธ$label", call($limited, 'import_file', ['path' => $path]), '❌ Path ไม่ได้รับอนุญาต');
}
assert_contains('import_directory ปฏิเสธโฟลเดอร์นอกขอบเขต', call($limited, 'import_directory', ['path' => $outsideDir]), '❌ Path ไม่ได้รับอนุญาต');
assert_contains('ไฟล์ที่ถูกปฏิเสธไม่เข้า KB', (string) (countKnowledge($pdo) - $before), '0');
$res = call($limited, 'import_directory', ['path' => $insideDir]);
assert_contains('import_directory นำเข้าเฉพาะไฟล์ในขอบเขต', $res, 'สำเร็จ 1 ไฟล์');
assert_not_contains('import_directory ข้าม symlink ที่ชี้ออกนอก', $res, 'secret.md');

$limitedConfig['file_context']['allowed_paths'] = [];
assert_contains('ไม่ตั้ง allowed_paths = ปิดการนำเข้า', call(new Dispatcher($pdo, $limitedConfig), 'import_file', ['path' => $insideDir.'/ok.md']), '❌');

$ownConfig = dirname(__DIR__).'/config.php';
assert_contains('config.php ของ MCP นำเข้าไม่ได้แม้อยู่ใต้ allowed_paths', call($dispatcher, 'import_file', ['path' => $ownConfig]), '❌ ไม่อนุญาต');
call($dispatcher, 'import_directory', ['path' => dirname(__DIR__), 'pattern' => 'config*.php', 'recursive' => false]);
$sources = $pdo->query('SELECT DISTINCT source FROM knowledge')->fetchAll(PDO::FETCH_COLUMN);
assert_contains('import_directory ยังนำเข้า config.example.php', implode("\n", $sources), 'config.example.php');
assert_not_contains('import_directory ข้าม config.php', implode("\n", $sources), realpath($ownConfig));
unlink($insideDir.'/link.md'); // getRealPath() ใน cleanup จะตาม symlink

// ─── Cleanup ─────────────────────────────────────────────────────────────────
// ลบไฟล์ temp
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
    $f->isDir() ? rmdir($f->getRealPath()) : unlink($f->getRealPath());
}
rmdir($tmpDir);

// ลบ test DB
$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDb}`");

// ─── Summary ─────────────────────────────────────────────────────────────────
echo "\n".str_repeat('─', 45)."\n";
echo "ผลการทดสอบ: ผ่าน $pass | ล้มเหลว $fail | รวม ".($pass + $fail)."\n";
echo str_repeat('─', 45)."\n";
exit($fail > 0 ? 1 : 0);
