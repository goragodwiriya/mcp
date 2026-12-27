<?php
declare (strict_types = 1);

require_once __DIR__.'/_connection.php';
require_once __DIR__.'/_layout.php';
require_once __DIR__.'/../dispatcher.php';

ensure_admin_session_started();
$_SESSION['reader_probe_token'] ??= bin2hex(random_bytes(32));
$healthResult = null;
$healthError = null;
$connectionError = $catalogError = $readerError = null;
$schemas = $profiles = [];
$readerOk = false;
$catalogReady = false;
$profile = is_string($_GET['profile'] ?? null) ? $_GET['profile'] : '';
$database = is_string($_POST['database'] ?? null) ? $_POST['database'] : '';
$configFile = __DIR__.'/../config.php';
$checks = [
    'DB connection' => false,
    'server.php exists' => is_file(__DIR__.'/../server.php'),
    'smoke_test.php exists' => is_file(__DIR__.'/smoke_test.php'),
    'config.php exists' => is_file($configFile)
];
try {
    if (!$checks['config.php exists']) {
        throw new RuntimeException('ไม่พบ config.php');
    }
    $cfg = require $configFile;
    $pdo = admin_database_connection($cfg['db']);
    $checks['DB connection'] = (int) $pdo->query('SELECT 1')->fetchColumn() === 1;
} catch (Throwable $e) {
    $connectionError = $e instanceof PDOException
        ? 'ตรวจสอบบริการ MySQL และค่าการเชื่อมต่อฐานความรู้ (MySQL '.($e->errorInfo[1] ?? $e->getCode()).')'
        : 'ตรวจสอบไฟล์ config.php และค่าฐานความรู้';
}

if ($checks['DB connection']) {
    try {
        $dispatcher = new Dispatcher($pdo, $cfg);
        $profileList = $dispatcher->callTool('db_list_profiles', []);
        $profileData = json_decode($profileList['content'][0]['text'], true);
        $profiles = array_column($profileData['profiles'] ?? [], 'name');
        $profileArgs = $profile === '' ? [] : ['profile' => $profile];
        $catalog = $dispatcher->callTool('db_list_schemas', $profileArgs);
        $data = json_decode($catalog['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        $schemas = array_column($data['schemas'], 'name');
        $catalogReady = true;
    } catch (UnknownToolException $e) {
        $catalogError = 'ตรวจการเปิดกลุ่ม database ใน tools.enabled_groups และการปิดกลุ่มใน tools.disabled_groups ของ config.php';
    } catch (Throwable $e) {
        $catalogError = $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'check_reader' && $catalogReady) {
    try {
        $token = $_POST['token'] ?? null;
        if (!is_string($token) || !hash_equals($_SESSION['reader_probe_token'], $token)) {
            throw new RuntimeException('โหลดหน้า Health ใหม่แล้วลองอีกครั้ง');
        }
        if (!in_array($database, $schemas, true)) {
            throw new RuntimeException('เลือกฐานข้อมูลจากรายการที่ MCP เห็น');
        }
        $probe = $dispatcher->callTool('db_query', $profileArgs + [
            'database' => $database, 'query' => 'SELECT DATABASE() AS db_name', 'limit' => 1
        ]);
        $result = json_decode($probe['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        if (($result['rows'][0]['db_name'] ?? null) !== $database) {
            throw new RuntimeException('ฐานข้อมูลที่เชื่อมต่อไม่ตรงกับฐานที่เลือก');
        }
        $readerOk = true;
    } catch (Throwable $e) {
        $readerError = $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'run_smoke') {
    $cmd = 'php '.escapeshellarg(__DIR__.'/smoke_test.php').' 2>&1';
    exec($cmd, $output, $exitCode);
    $healthResult = implode("\n", $output);
    if ($exitCode !== 0) {
        $healthError = $healthResult ?: 'Smoke test failed';
    }
}

layout_head('Health', 'health.php');
?>
<div class="container">
  <div class="page-title">🩺 Health & Smoke Checks</div>

  <?php if ($healthError): ?>
  <div class="alert alert-error">❌ <?php echo h($healthError);?></div>
  <?php elseif ($healthResult): ?>
  <div class="alert alert-success">✅ Smoke test completed</div>
  <?php endif; ?>

  <div class="metric-grid">
    <?php foreach ($checks as $label => $ok): ?>
    <div class="stat-card">
      <span class="label"><?php echo h($label);?></span>
      <span class="value" style="font-size:24px"><?php echo $ok ? 'PASS' : 'FAIL';?></span>
      <?php if ($label === 'DB connection' && $connectionError): ?><span class="sub"><?= h($connectionError) ?></span><?php endif; ?>
    </div>
    <?php endforeach; ?>
  </div>

  <div class="card">
    <div class="card-header">ฐานข้อมูลที่ MCP เห็น</div>
    <div class="card-body stack">
      <?php if ($profiles): ?>
      <form method="get" class="form-row">
        <label for="profile">Profile</label>
        <select id="profile" name="profile">
          <option value="">ค่าเริ่มต้นในเครื่อง</option>
          <?php foreach ($profiles as $name): ?>
          <option value="<?= h($name) ?>" <?= $profile === $name ? 'selected' : '' ?>><?= h($name) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="btn btn-ghost" type="submit">ดูรายชื่อฐาน</button>
      </form>
      <?php endif; ?>
      <?php if ($catalogError !== null): ?>
        <div class="alert alert-error">ค้นหารายชื่อฐานไม่สำเร็จ · <?= h($catalogError) ?></div>
      <?php elseif ($catalogReady): ?>
        <div>พบ <?= count($schemas) ?> ฐาน ผ่าน profile <strong><?= h($data['profile']) ?></strong></div>
        <?php if (!$schemas): ?><div class="muted">ตรวจสิทธิ์ของบัญชีและรายการฐานที่อนุญาตใน profile นี้</div><?php endif; ?>
      <?php else: ?>
        <div class="muted">รอการเชื่อมต่อฐานความรู้</div>
      <?php endif; ?>
    </div>
  </div>
  <div class="card">
    <div class="card-header">ทดสอบบัญชีอ่าน</div>
    <div class="card-body stack">
      <?php if ($schemas): ?>
      <form method="post" class="form-row">
        <?php echo csrf_field();?>
        <input type="hidden" name="action" value="check_reader">
        <input type="hidden" name="token" value="<?= h($_SESSION['reader_probe_token']) ?>">
        <label for="database">ฐานข้อมูล</label>
        <select id="database" name="database" required>
          <option value="">เลือกฐานข้อมูล</option>
          <?php foreach ($schemas as $name): ?>
          <option value="<?= h($name) ?>" <?= $database === $name ? 'selected' : '' ?>><?= h($name) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="btn btn-primary" type="submit">ทดสอบการอ่าน</button>
      </form>
      <div class="muted">ทดสอบด้วย SELECT DATABASE() การเปิดฐานในเครื่องครั้งแรกอาจสร้างบัญชี SELECT สำหรับฐานนั้น</div>
      <?php endif; ?>
      <?php if ($readerError !== null): ?>
        <div class="alert alert-error">เปิดบัญชีอ่านไม่สำเร็จ · <?= h($readerError) ?></div>
      <?php elseif ($readerOk): ?>
        <div class="alert alert-success">เปิดบัญชีอ่านและรันคำสั่งสำเร็จในฐาน <?= h($database) ?></div>
      <?php else: ?>
        <div class="muted"><?= $schemas ? 'ยังไม่ได้ทดสอบบัญชีอ่าน' : 'รอรายชื่อฐานที่เลือกทดสอบได้' ?></div>
      <?php endif; ?>
    </div>
  </div>

  <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-top:20px;">
    <div class="card">
      <div class="card-header">Run smoke test</div>
      <div class="card-body stack">
        <div class="muted">ทดสอบ `initialize`, `tools/list` และ `knowledge_report` ผ่านสคริปต์เดียวกับ CLI</div>
        <form method="post">
          <?php echo csrf_field();?>
          <input type="hidden" name="action" value="run_smoke">
          <button class="btn btn-primary" type="submit">▶ Run smoke test</button>
        </form>
      </div>
    </div>
    <div class="card">
      <div class="card-header">Quick links</div>
      <div class="card-body" style="display:flex;flex-wrap:wrap;gap:10px">
        <a href="setup.php" class="btn btn-ghost">⚙️ Setup</a>
        <a href="report.php" class="btn btn-ghost">📊 Reports</a>
        <a href="database.php" class="btn btn-ghost">🗄️ Database</a>
        <a href="import.php" class="btn btn-ghost">📥 Import</a>
      </div>
    </div>
  </div>

  <?php if ($healthResult): ?>
  <div class="card">
    <div class="card-header">Latest smoke test output</div>
    <div class="card-body">
      <pre class="pre-block"><?php echo h($healthResult);?></pre>
    </div>
  </div>
  <?php endif; ?>
</div>
<?php layout_foot(); ?>