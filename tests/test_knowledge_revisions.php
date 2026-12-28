<?php
/**
 * แก้หรือลบ knowledge แล้วต้องยังอ่านฉบับเดิมได้
 */
declare (strict_types = 1);

$config = require __DIR__.'/../config.php';
require_once __DIR__.'/../dispatcher.php';

$testDb = $config['db']['dbname'].'_revision_test';
$dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $config['db']['host'], $config['db']['port']);
$pdo = new PDO($dsn, $config['db']['user'], $config['db']['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
]);
$pdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
$pdo->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `{$testDb}`");
$schema = preg_replace('/CREATE DATABASE.*?;|USE\s+[^;]+;/i', '', (string) file_get_contents(__DIR__.'/../db/schema.sql'));
foreach (array_filter(array_map('trim', explode(';', (string) $schema))) as $statement) {
    $pdo->exec($statement);
}
// ฐานที่ติดตั้งก่อนมีฟีเจอร์นี้ยังไม่มีตาราง ต้องสร้างให้เอง
$pdo->exec('DROP TABLE knowledge_revisions');

$pass = 0;
$fail = 0;
function check(string $label, bool $ok, string $details = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  PASS: ' : '  FAIL: ').$label.(!$ok && $details !== '' ? "\n     $details" : '')."\n";
}
$tools = new KnowledgeTools($pdo, $config);
$add = static function (string $title, string $content, ?string $source = null) use ($tools): int {
    preg_match('/ID: (\d+)/', $tools->handle('knowledge_add', ['title' => $title, 'content' => $content, 'source' => $source]), $match);

    return (int) $match[1];
};
$count = static fn(int $id): int => (int) $pdo->query("SELECT COUNT(*) FROM knowledge_revisions WHERE knowledge_id = $id")->fetchColumn();

$id = $add('Rule', 'version one');
check('ยังไม่มีตาราง ดูประวัติได้โดยไม่ล้ม', str_contains($tools->handle('knowledge_get', ['id' => $id, 'history' => true]), 'ยังไม่มีฉบับเดิม'));
$tools->handle('knowledge_update', ['id' => $id, 'content' => 'version two']);
check('แก้เนื้อหาแล้วเก็บฉบับเดิม', $count($id) === 1);
$tools->handle('knowledge_update', ['id' => $id, 'content' => 'version two']);
$tools->handle('knowledge_update', ['id' => $id, 'last_verified_at' => '2026-01-01 00:00:00']);
check('ไม่มีอะไรเปลี่ยน ไม่เก็บซ้ำ', $count($id) === 1);
$tools->handle('knowledge_deprecate', ['id' => $id]);
$tools->handle('knowledge_deprecate', ['id' => $id]);
check('เปลี่ยนเป็น deprecated เก็บครั้งเดียว', $count($id) === 2);
$tools->handle('knowledge_delete', ['id' => $id]);
$list = $tools->handle('knowledge_get', ['id' => $id, 'history' => true]);
check('ลบแล้วยังเห็นประวัติครบ 3 ฉบับ', substr_count($list, '  • ') === 3, $list);
$first = (int) $pdo->query("SELECT MIN(id) FROM knowledge_revisions WHERE knowledge_id = $id")->fetchColumn();
$text = $tools->handle('knowledge_get', ['id' => $id, 'revision' => $first]);
check('อ่านเนื้อหาฉบับแรกได้', str_ends_with($text, 'version one'), $text);
check('เลขฉบับของ entry อื่นใช้ไม่ได้', str_starts_with($tools->handle('knowledge_get', ['id' => $id + 1, 'revision' => $first]), '❌'));
$a = $add('A', 'a', 'manual.md');
$b = $add('B', 'b', 'manual.md');
$tools->handle('knowledge_delete_source', ['source' => 'manual.md']);
check('ลบทั้ง source เก็บทุกแถว', $count($a) === 1 && $count($b) === 1);

$pdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
echo "\nสรุป: PASS $pass / FAIL $fail\n";
exit($fail > 0 ? 1 : 0);
