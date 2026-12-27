<?php
    declare (strict_types = 1);

    require __DIR__.'/_db.php';
    require __DIR__.'/_layout.php';

    $healthResult = null;
    $healthError = null;

    $checks = [
    'DB connection' => false,
    'server.php exists' => is_file(__DIR__.'/../server.php'),
    'smoke_test.php exists' => is_file(__DIR__.'/smoke_test.php'),
    'config.php exists' => is_file(__DIR__.'/../config.php')
    ];

    try {
    $checks['DB connection'] = (bool) (q1($pdo, 'SELECT 1 AS ok')['ok'] ?? false);
    } catch (Throwable) {
    $checks['DB connection'] = false;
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
      <span class="sub">quick readiness signal</span>
    </div>
    <?php endforeach; ?>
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