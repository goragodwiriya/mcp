<?php
/**
 * Integration test — API contract checker
 *
 * ใช้ fixture repo ชั่วคราวแทนรีโปจริง เพื่อให้ผลคงที่ไม่ว่าเอกสารจริงจะเปลี่ยนไปแค่ไหน
 * เคสที่คุมไว้:
 *   1. เมธอดที่เอกสารประกาศแต่ซอร์สไม่มี ต้องถูกจับ
 *   2. เมธอดที่มีจริง ต้องไม่ถูกกล่าวหา
 *   3. คลาสที่ไม่มีไฟล์เอกสาร ต้องถูกรายงาน
 *   4. เอกสารที่มีเฉพาะบางภาษา ต้องถูกรายงาน
 *   5. prefix ของ kb_source_prefix ต้องไม่ข้ามขอบโฟลเดอร์ (nowjs ห้ามแมตช์ nowjs-parts)
 *   6. sync ที่ไม่ส่ง confirm ต้องไม่เขียนข้อมูล
 */
declare (strict_types = 1);

$config = require __DIR__.'/../config.php';
$testDb = $config['db']['dbname'].'_api_contract_test';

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

// ─── fixture repo ────────────────────────────────────────────────────────────

$base = sys_get_temp_dir().'/api_contract_fixture_'.getmypid();
$repo = $base.'/demo';
$sibling = $base.'/demo-parts';   // ชื่อขึ้นต้นเหมือน repo — ใช้ทดสอบขอบ prefix

foreach ([
    $repo.'/Now/js',
    $repo.'/docs/th',
    $repo.'/docs/en',
    $sibling.'/docs/th'
] as $dir) {
    mkdir($dir, 0777, true);
}

file_put_contents($repo.'/Now/js/WidgetManager.js', <<<'JS'
const WidgetManager = {
  startWidget(id) { return id; },
  stopWidget(id) { return id; },
  cancelAllWidgets() { return true; },
  cancelWidget(id) { return id; },
  getValues(id) {
    for (let i = 0; i < 3; i++) {
      if (i) { return i; }
    }
    return id;
  }
};
JS);

// เขียนแบบหลายบรรทัดให้เหมือนซอร์สจริง — ตัวดึงเมธอดอาศัยย่อหน้าต้นบรรทัด
// เพื่อไม่ให้ไปจับการเรียกฟังก์ชันที่ซ้อนอยู่ในตัวเมธอด
file_put_contents($repo.'/Now/js/OrphanManager.js', <<<'JS'
/**
 * Orphan Manager
 */
const OrphanManager = {
  /**
   * Say hello
   */
  ping(times = 1) {
    return times;
  }
};
JS);

// เอกสารไทย: ประกาศ start() ซึ่งไม่มีในซอร์ส และ startWidget() ซึ่งมีจริง
file_put_contents($repo.'/docs/th/WidgetManager.md', <<<'MD'
# WidgetManager

## API อ้างอิง

### WidgetManager.startWidget(id)
มีอยู่จริงในซอร์ส

### WidgetManager.start(id)
เรียกใช้ด้วย `WidgetManager.start(1)` — ชื่อนี้ไม่มีในซอร์ส

### WidgetManager.cancel(id)
ชื่อจริงมีสองตัวที่ขึ้นต้นเหมือนกัน ต้องเลือกตัวที่สั้นกว่า

### WidgetManager.setValues(data)
มี getValues ในซอร์สแต่ความหมายตรงข้าม ห้ามเดาว่าเป็นตัวเดียวกัน

### WidgetManager.forward(id)
ไม่มีอะไรใกล้เคียง และห้ามไปจับคำสงวน for
MD);

file_put_contents($repo.'/docs/en/WidgetManager.md', <<<'MD'
# WidgetManager

### WidgetManager.startWidget(id)
exists
MD);

// มีเฉพาะภาษาไทย — ต้องถูกรายงานว่าขาด en
file_put_contents($repo.'/docs/th/OnlyThai.md', "# OnlyThai\n");

// รีโปข้างเคียงที่ชื่อขึ้นต้นเหมือนกัน — ต้องไม่ถูกดึงเข้ามาเมื่อใช้ prefix ของ repo
file_put_contents($sibling.'/docs/th/WidgetManager.md', "# WidgetManager\n`WidgetManager.start(1)`\n");

// ─── seed KB ────────────────────────────────────────────────────────────────

$ins = $pdo->prepare(
    'INSERT INTO knowledge (title, content, source, scope_type, scope_name, area, kind, confidence, status, source_type, chunk_index, chunk_total)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$ins->execute(['WidgetManager.md', 'ใช้ WidgetManager.start(1) เพื่อเริ่ม', $repo.'/docs/th/WidgetManager.md',
    'framework', 'Now.js', 'docs', 'reference', 'doc-based', 'active', 'doc', 0, 1]);
$inRepoId = (int) $pdo->lastInsertId();

$ins->execute(['WidgetManager.md', 'ใช้ WidgetManager.start(1) เพื่อเริ่ม', $sibling.'/docs/th/WidgetManager.md',
    'framework', 'Now.js', 'docs', 'reference', 'doc-based', 'active', 'doc', 0, 1]);
$siblingId = (int) $pdo->lastInsertId();

// ─── run ────────────────────────────────────────────────────────────────────

require_once __DIR__.'/../tools/api_contract.php';

$toolConfig = $config;
$toolConfig['file_context']['allowed_paths'] = [$base];
$tools = new ApiContractTools($pdo, $toolConfig);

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

$report = $tools->handle('api_contract_check', ['repo_path' => $repo]);

check('จับเมธอดที่เอกสารอ้างแต่ซอร์สไม่มี', str_contains($report, 'start()'));
// ghost ถูกพิมพ์เป็น "Class.method()" ส่วนคำแนะนำเป็น "method()" เปล่า ๆ หลังลูกศร
// จึงต้องเช็คแบบมี prefix มิฉะนั้นจะไปชนคำแนะนำของตัวเอง
check('ไม่กล่าวหาเมธอดที่มีอยู่จริง', !str_contains($report, 'WidgetManager.startWidget()'));
check('รายงานคลาสที่ไม่มีเอกสาร', str_contains($report, 'OrphanManager'));
check('รายงานเอกสารที่ขาดบางภาษา', str_contains($report, 'OnlyThai'));

check('เดาชื่อที่ขึ้นต้นเหมือนกันโดยเลือกตัวสั้นสุด', str_contains($report, 'cancel()  →  cancelWidget()'));
check('ไม่เดาข้ามคำกริยา — setValues ต้องไม่กลายเป็น getValues', !str_contains($report, 'setValues()  →  getValues()'));
check('ไม่จับคำสงวนเป็นชื่อเมธอด', !str_contains($report, '→  for()'));
check('แยกกองเปลี่ยนชื่อได้ ออกจากกองไม่มีของเทียบ', str_contains($report, 'ไม่มีอะไรใกล้เคียงในซอร์ส'));

$impact = $tools->handle('api_contract_kb_impact', ['repo_path' => $repo]);
check('KB impact เจอ chunk ในรีโป', str_contains($impact, "[$inRepoId]"));
check('KB impact ไม่ข้ามไปรีโปที่ชื่อขึ้นต้นเหมือนกัน', !str_contains($impact, "[$siblingId]"));

$tools->handle('api_contract_sync', ['repo_path' => $repo]);
$status = $pdo->query("SELECT status FROM knowledge WHERE id = $inRepoId")->fetchColumn();
check('sync ที่ไม่ส่ง confirm ต้องไม่เขียน', $status === 'active');

$tools->handle('api_contract_sync', ['repo_path' => $repo, 'confirm' => true]);
$status = $pdo->query("SELECT status FROM knowledge WHERE id = $inRepoId")->fetchColumn();
$siblingStatus = $pdo->query("SELECT status FROM knowledge WHERE id = $siblingId")->fetchColumn();
check('sync พร้อม confirm เปลี่ยนเป็น deprecated', $status === 'deprecated');
check('sync ไม่แตะ chunk ของรีโปข้างเคียง', $siblingStatus === 'active');

// ─── php_contract_check ─────────────────────────────────────────────────────

$php = $base.'/php';
mkdir($php.'/src', 0777, true);
mkdir($php.'/docs', 0777, true);

file_put_contents($php.'/src/Base.php', <<<'PHP'
<?php
namespace App;

/**
 * ตัวหลอก — คำว่า class ในคอมเมนต์ต้องไม่ถูกจับเป็นประกาศคลาส
 */
class Base
{
    public function shared() {}
    protected function hidden() {}
}
PHP);

file_put_contents($php.'/src/Child.php', <<<'PHP'
<?php
namespace App;

class Child extends Base
{
    public static function onlyOnChild() {}
}
PHP);

file_put_contents($php.'/src/Widget.php', <<<'PHP'
<?php
namespace App;

class Widget
{
    public function renderThing() {}
}
PHP);

file_put_contents($php.'/docs/guide.md', <<<'MD'
# Guide

- `Base::shared()` มีจริงบนคลาสเอง
- `Child::shared()` สืบทอดมาจาก Base
- `Base::onlyOnChild()` อยู่ที่คลาสลูก ไม่ใช่คลาสนี้
- `Base::neverExisted()` ไม่มีที่ไหนเลย
- `Base::hidden()` เป็น protected ไม่ใช่ API สาธารณะ
- `Base::renderThing()` ชื่อตรงกับ Widget อาจเรียกชื่อคลาสผิด ยังไม่ควรลบ
- `V1\Users\Base::neverExisted()` มี namespace ของแอป ไม่ใช่คลาสเฟรมเวิร์ก ต้องข้าม
- `Base::alsoNeverExisted()` ❌ ไม่มีเมธอดนี้ — เป็นตัวอย่างสอนว่าอย่าใช้ ต้องข้าม
MD);

$php_report = $tools->handle('php_contract_check', [
    'source_dir' => $php.'/src',
    'docs_dir' => $php.'/docs'
]);

check('PHP: นับเมธอดที่สืบทอดมาว่ามีจริง', !str_contains($php_report, 'Child::shared()'));
check('PHP: จับเมธอดที่ไม่มีที่ไหนเลย', str_contains($php_report, 'Base::neverExisted()'));
check('PHP: แยกเมธอดที่อยู่ที่คลาสลูกออกมาต่างหาก',
    str_contains($php_report, 'Base::onlyOnChild()  →  Child::onlyOnChild()'));
check('PHP: protected ไม่ถือเป็น API สาธารณะ', str_contains($php_report, 'Base::hidden()'));
check('PHP: ไม่จับคำว่า class ในคอมเมนต์เป็นคลาส',
    str_contains($php_report, 'ซอร์ส 3 คลาส'));
check('PHP: เมธอดชื่อซ้ำที่คลาสอื่น ต้องไม่ถูกจัดว่าไม่มีจริง',
    str_contains($php_report, 'Base::renderThing()') && str_contains($php_report, 'มีที่: Widget'));
check('PHP: ข้ามคลาสที่มี namespace ของแอป', !str_contains($php_report, 'Base::neverExisted()  ×2'));
check('PHP: ข้ามบรรทัดที่เอกสารบอกเองว่าไม่มี',
    !str_contains($php_report, 'Base::alsoNeverExisted()'));

// ─── api_surface_sync ───────────────────────────────────────────────────────

$dry = $tools->handle('api_surface_sync', ['repo_path' => $repo]);
check('api surface: dry run ไม่เขียนอะไร',
    str_contains($dry, 'dry run') &&
    (int) $pdo->query("SELECT COUNT(*) FROM knowledge WHERE source LIKE '%#api-surface'")->fetchColumn() === 0);

$tools->handle('api_surface_sync', ['repo_path' => $repo, 'confirm' => true]);
$row = $pdo->query("SELECT * FROM knowledge WHERE source LIKE '%WidgetManager.js#api-surface'")->fetch();

check('api surface: สร้างรายการต่อคลาส', is_array($row));
check('api surface: เป็น canonical + source-validated',
    ($row['kind'] ?? '') === 'canonical' && ($row['confidence'] ?? '') === 'source-validated');
check('api surface: source_type เป็น source_code จึงจัดอันดับสูงกว่า doc',
    ($row['source_type'] ?? '') === 'source_code');
check('api surface: มีเมธอดจริงอยู่ในรายการ', str_contains($row['content'] ?? '', 'startWidget()'));
check('api surface: ไม่เอาฟังก์ชัน global ของเบราว์เซอร์',
    !str_contains($row['content'] ?? '', 'setTimeout()'));
check('api surface: บอกได้ว่าคลาสไหนยังไม่มีเอกสาร',
    str_contains((string) $pdo->query("SELECT content FROM knowledge WHERE source LIKE '%OrphanManager.js#api-surface'")->fetchColumn(), 'ยังไม่มี'));

$before = (int) $pdo->query("SELECT COUNT(*) FROM knowledge WHERE source LIKE '%#api-surface'")->fetchColumn();
$tools->handle('api_surface_sync', ['repo_path' => $repo, 'confirm' => true]);
$after = (int) $pdo->query("SELECT COUNT(*) FROM knowledge WHERE source LIKE '%#api-surface'")->fetchColumn();
check('api surface: รันซ้ำแล้วไม่เกิดรายการซ้ำ', $before === $after && $before > 0);

// ─── docs_scaffold ──────────────────────────────────────────────────────────

$handWritten = file_get_contents($repo.'/docs/th/WidgetManager.md');

$tools->handle('docs_scaffold', ['repo_path' => $repo, 'confirm' => true]);

check('scaffold: สร้างเอกสารให้คลาสที่ยังไม่มี',
    file_exists($repo.'/docs/th/OrphanManager.md') && file_exists($repo.'/docs/en/OrphanManager.md'));
check('scaffold: ไม่แตะเอกสารที่มีอยู่แล้ว',
    file_get_contents($repo.'/docs/th/WidgetManager.md') === $handWritten);

$generated = file_get_contents($repo.'/docs/th/OrphanManager.md');
check('scaffold: มี signature พร้อมพารามิเตอร์', str_contains($generated, 'ping(times = 1)'));
check('scaffold: ดึงคำอธิบายจาก JSDoc มาด้วย', str_contains($generated, 'Say hello'));
check('scaffold: ติดเครื่องหมายว่า generate มา', str_contains($generated, 'docs_scaffold'));

// overwrite ต้องทับเฉพาะไฟล์ที่ tool สร้างเอง ไม่แตะของคนเขียน
file_put_contents($repo.'/docs/th/OrphanManager.md', $generated."\n\nแก้เพิ่มภายหลัง");
$tools->handle('docs_scaffold', ['repo_path' => $repo, 'overwrite' => true, 'confirm' => true]);
check('scaffold: overwrite ทับไฟล์ที่ตัวเองสร้าง',
    !str_contains(file_get_contents($repo.'/docs/th/OrphanManager.md'), 'แก้เพิ่มภายหลัง'));
check('scaffold: overwrite ต้องไม่ทับเอกสารที่คนเขียน',
    file_get_contents($repo.'/docs/th/WidgetManager.md') === $handWritten);

// ─── cleanup ────────────────────────────────────────────────────────────────

$rrmdir = static function (string $dir) use (&$rrmdir): void {
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $item) {
        $path = $dir.'/'.$item;
        is_dir($path) ? $rrmdir($path) : unlink($path);
    }
    rmdir($dir);
};
$rrmdir($base);
$pdoRoot->exec("DROP DATABASE IF EXISTS `{$testDb}`");

echo "\nสรุป: PASS $pass / FAIL $fail\n";
exit($fail > 0 ? 1 : 0);
