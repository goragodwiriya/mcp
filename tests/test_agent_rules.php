<?php
/**
 * Unit test — Agent rules ที่ส่งให้ client ตอน initialize
 *
 * กฎเหล่านี้คือสิ่งที่แทนไฟล์ CLAUDE.md / AGENTS.md ในแต่ละ repo
 * ถ้ามันหายไปเงียบ ๆ จะไม่มีใครรู้ จนกว่า AI จะเริ่มทำผิดกติกา
 */
declare (strict_types = 1);

$config = require __DIR__.'/../config.php';
$testDb = $config['db']['dbname'].'_agent_rules_test';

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

require_once __DIR__.'/../tools/agent_rules.php';

$pass = 0;
$fail = 0;

function check(string $label, bool $ok): void
{
    global $pass, $fail;
    if ($ok) {
        echo "  PASS: $label\n";
        $pass++;
        return;
    }
    echo "  FAIL: $label\n";
    $fail++;
}

$insert = static function (PDO $pdo, string $title, string $content, string $status = 'active', string $scopeName = AGENT_RULES_SCOPE_NAME): void {
    $stmt = $pdo->prepare(
        'INSERT INTO knowledge (title, content, scope_type, scope_name, area, kind, confidence, status, source_type, chunk_index, chunk_total)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 1)'
    );
    $stmt->execute([$title, $content, AGENT_RULES_SCOPE_TYPE, $scopeName,
        'governance', 'runbook', 'runtime-verified', $status, 'user_note']);
};

// ─── ยังไม่มีกฎ ────────────────────────────────────────────────────────────

$empty = serverInstructions($pdo);
check('ไม่มีกฎใน KB ยังคืน workflow ได้', str_contains($empty, 'Personal knowledge base'));
check('ไม่มีกฎ ต้องไม่มีเส้นคั่นค้างอยู่', !str_contains($empty, "---\n\nPersonal knowledge base"));

// ─── มีกฎแล้ว ──────────────────────────────────────────────────────────────

$insert($pdo, '02 Second', 'RULE-BRAVO body');
$insert($pdo, '01 First', 'RULE-ALPHA body');
$insert($pdo, '03 Retired', 'RULE-CHARLIE body', 'deprecated');
$insert($pdo, '04 Other scope', 'RULE-DELTA body', 'active', 'KB Governance');

$full = serverInstructions($pdo);

check('กฎจาก KB ถูกส่งไปด้วย', str_contains($full, 'RULE-ALPHA body'));
check('เรียงตาม title ไม่ใช่ลำดับที่เพิ่ม',
    strpos($full, 'RULE-ALPHA') < strpos($full, 'RULE-BRAVO'));
check('กฎที่ deprecated ไม่ถูกส่ง', !str_contains($full, 'RULE-CHARLIE'));
check('scope อื่นไม่ปนเข้ามา', !str_contains($full, 'RULE-DELTA'));
check('กฎมาก่อน workflow',
    strpos($full, 'RULE-ALPHA') < strpos($full, 'Personal knowledge base'));
check('ยังมี workflow ต่อท้าย', str_contains($full, 'Personal knowledge base'));

// ─── เพดานขนาด ─────────────────────────────────────────────────────────────

$insert($pdo, '05 Huge', str_repeat('X', 9000));
$capped = agentRulesFromKb($pdo, 200);
check('ตัดที่เพดานไม่ให้ context บวม', strlen($capped) <= 200);
check('กฎตัวแรกยังอยู่แม้ตัวหลังใหญ่เกิน', str_contains($capped, 'RULE-ALPHA'));

check('กฎที่ใหญ่เกินไม่ขวางกฎข้อถัดไป', (static function () use ($pdo, $insert): bool {
    $insert($pdo, '06 After huge', 'RULE-ECHO body');

    return str_contains(agentRulesFromKb($pdo, 200), 'RULE-ECHO');
})());
check('กฎที่ไม่ได้ส่งเนื้อหายังมีชื่อในสารบัญ', str_contains(serverInstructions($pdo), '05 Huge #'));

// ─── กฎแกน ─────────────────────────────────────────────────────────────────

$insert($pdo, '00 Core', 'RULE-CORE body');
$insert($pdo, '07 Long title — '.str_repeat('detail ', 20), 'RULE-FOXTROT body');
$rows = agentRulesRows($pdo);
$withCore = serverInstructions($pdo, ['nowjs_inspect']);

check('มีกฎแกนแล้วส่งกฎแกน', str_starts_with($withCore, 'RULE-CORE body'));
check('มีกฎแกนแล้วไม่ส่งเนื้อกฎข้ออื่น', !str_contains($withCore, 'RULE-ALPHA'));
$missing = array_filter($rows, static fn(array $row): bool => !agentRuleIsCore($row)
    && !str_contains($withCore, '#'.$row['id']));
check('ทุกกฎที่ active มี id ในสารบัญ', count($rows) === 6 && $missing === []);
check('สารบัญนับจำนวนถูก', str_contains($withCore, 'FULL RULES (5)'));
check('สารบัญใช้ชื่อสั้น', !str_contains($withCore, 'detail detail'));
check('กฎ deprecated ไม่อยู่ในสารบัญ', !str_contains($withCore, '03 Retired'));

$fullRules = agentRulesFull($pdo);
check('ฉบับเต็มมีเนื้อหาครบทุกข้อ แม้ข้อที่ใหญ่มาก',
    str_contains($fullRules, 'RULE-ALPHA body') && str_contains($fullRules, 'RULE-BRAVO body')
    && str_contains($fullRules, str_repeat('X', 9000)) && str_contains($fullRules, 'RULE-FOXTROT body'));
check('ฉบับเต็มมี workflow ฉบับเต็ม', str_contains($fullRules, 'context_usage_bump'));
check('ฉบับเต็มปิดท้ายด้วยเครื่องหมายจบ', str_ends_with($fullRules, AGENT_RULES_FULL_END.' (5)'));

// ─── project_context / project_bootstrap ──────────────────────────────────

require_once __DIR__.'/../tools/projects.php';
$projects = new ProjectTools($pdo);
foreach (['project_context', 'project_bootstrap'] as $tool) {
    $text = $projects->handle($tool, ['project' => 'alpha']);
    check("$tool แนบกฎฉบับเต็ม", str_ends_with($text, $fullRules));
    $without = $projects->handle($tool, ['project' => 'alpha', 'include_rules' => false]);
    check("$tool include_rules=false ไม่แนบกฎ", !str_contains($without, 'AGENT RULES'));
    check("$tool ข้อความที่เก็บลง log ไม่มีเนื้อกฎ",
        !str_contains(agentRulesStrip($text), 'RULE-ALPHA') && str_starts_with($text, substr(agentRulesStrip($text), 0, 40)));
}
check('ข้อความที่ไม่มีกฎ ไม่ถูกตัด', agentRulesStrip('plain text') === 'plain text');

// ─── KB พัง ────────────────────────────────────────────────────────────────

// เปลี่ยนชื่อแทนการ drop เพราะ knowledge_links มี FK ชี้อยู่
$pdo->exec('RENAME TABLE knowledge TO knowledge_gone');
$broken = serverInstructions($pdo);
check('อ่านตาราง knowledge ไม่ได้ ต้องไม่ throw', str_contains($broken, 'Personal knowledge base'));
check('อ่านไม่ได้ ต้องไม่หลุดกฎเก่าออกไป', !str_contains($broken, 'RULE-'));
check('อ่านไม่ได้ ฉบับเต็มต้องว่างและไม่ throw', agentRulesFull($pdo) === '');

// ─── cleanup ───────────────────────────────────────────────────────────────

$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDb}`");

echo "\nสรุป: PASS $pass / FAIL $fail\n";
exit($fail > 0 ? 1 : 0);
