<?php
declare (strict_types = 1);

require __DIR__.'/_db.php';
require __DIR__.'/_layout.php';

$scopeType = trim($_GET['scope_type'] ?? '');
$scopeName = trim($_GET['scope_name'] ?? '');
$status = trim($_GET['status'] ?? 'active');
$projectName = trim($_GET['project_name'] ?? '');

$where = [];
$params = [];

if ($scopeType !== '') {
    $where[] = 'scope_type = ?';
    $params[] = $scopeType;
}
if ($scopeName !== '') {
    $where[] = 'scope_name = ?';
    $params[] = $scopeName;
}
if ($projectName !== '') {
    $where[] = 'project_name = ?';
    $params[] = $projectName;
}
if ($status !== '' && $status !== 'all') {
    $where[] = 'status = ?';
    $params[] = $status;
}

$whereSql = $where ? 'WHERE '.implode(' AND ', $where) : '';

$summary = q1($pdo,
    "SELECT COUNT(*) AS total,
            SUM(CASE WHEN kind IN ('canonical','pattern','runbook','gotcha') THEN 1 ELSE 0 END) AS curated,
            SUM(CASE WHEN kind = 'reference' THEN 1 ELSE 0 END) AS reference,
            SUM(CASE WHEN scope_type = 'framework' THEN 1 ELSE 0 END) AS framework,
            SUM(CASE WHEN scope_type = 'project' THEN 1 ELSE 0 END) AS project,
            SUM(CASE WHEN scope_type = 'operations' THEN 1 ELSE 0 END) AS operations
     FROM knowledge $whereSql",
    $params
);

$kinds = q($pdo, "SELECT kind, COUNT(*) AS total FROM knowledge $whereSql GROUP BY kind ORDER BY total DESC", $params);
$scopes = q($pdo, "SELECT CONCAT(scope_type, ':', scope_name) AS scope_label, COUNT(*) AS total FROM knowledge $whereSql GROUP BY scope_type, scope_name ORDER BY total DESC LIMIT 10", $params);
$areas = q($pdo, "SELECT area, COUNT(*) AS total, SUM(CASE WHEN kind IN ('canonical','pattern','runbook','gotcha') THEN 1 ELSE 0 END) AS curated FROM knowledge $whereSql GROUP BY area ORDER BY total DESC LIMIT 12", $params);
$confidence = q($pdo, "SELECT confidence, COUNT(*) AS total FROM knowledge $whereSql GROUP BY confidence ORDER BY total DESC", $params);

$scopeTypes = q($pdo, 'SELECT DISTINCT scope_type FROM knowledge WHERE scope_type IS NOT NULL AND scope_type != "" ORDER BY scope_type');
$scopeNames = q($pdo, 'SELECT DISTINCT scope_name FROM knowledge WHERE scope_name IS NOT NULL AND scope_name != "" ORDER BY scope_name');
$projects = q($pdo, 'SELECT DISTINCT project_name FROM knowledge WHERE project_name IS NOT NULL AND project_name != "" ORDER BY project_name');

layout_head('Reports', 'report.php');
?>
<div class="container">
  <div class="page-title">📊 Knowledge Reports</div>

  <form method="get" class="card">
    <div class="card-body">
      <div class="form-row" style="margin-bottom:0">
        <select name="scope_type">
          <option value="">— Scope type —</option>
          <?php foreach ($scopeTypes as $row): ?>
          <option value="<?= h($row['scope_type']) ;?>" <?= $scopeType === $row['scope_type'] ? 'selected' : '' ;?>><?= h($row['scope_type']) ;?></option>
          <?php endforeach; ?>
        </select>
        <select name="scope_name">
          <option value="">— Scope name —</option>
          <?php foreach ($scopeNames as $row): ?>
          <option value="<?= h($row['scope_name']) ;?>" <?= $scopeName === $row['scope_name'] ? 'selected' : '' ;?>><?= h($row['scope_name']) ;?></option>
          <?php endforeach; ?>
        </select>
        <select name="project_name">
          <option value="">— Project —</option>
          <?php foreach ($projects as $row): ?>
          <option value="<?= h($row['project_name']) ;?>" <?= $projectName === $row['project_name'] ? 'selected' : '' ;?>><?= h($row['project_name']) ;?></option>
          <?php endforeach; ?>
        </select>
        <select name="status">
          <option value="active" <?= $status === 'active' ? 'selected' : '' ;?>>active</option>
          <option value="deprecated" <?= $status === 'deprecated' ? 'selected' : '' ;?>>deprecated</option>
          <option value="superseded" <?= $status === 'superseded' ? 'selected' : '' ;?>>superseded</option>
          <option value="all" <?= $status === 'all' ? 'selected' : '' ;?>>all</option>
        </select>
        <button class="btn btn-primary" type="submit">Filter</button>
        <a href="report.php" class="btn btn-ghost">Reset</a>
      </div>
    </div>
  </form>

  <div class="metric-grid" style="margin-bottom:20px">
    <div class="stat-card"><span class="label">Total</span><span class="value"><?= (int) ($summary['total'] ?? 0) ;?></span><span class="sub">filtered entries</span></div>
    <div class="stat-card"><span class="label">Curated</span><span class="value"><?= (int) ($summary['curated'] ?? 0) ;?></span><span class="sub">canonical/pattern/runbook/gotcha</span></div>
    <div class="stat-card"><span class="label">Reference</span><span class="value"><?= (int) ($summary['reference'] ?? 0) ;?></span><span class="sub">raw docs + source chunks</span></div>
    <div class="stat-card"><span class="label">Scopes</span><span class="value"><?= (int) ($summary['framework'] ?? 0) ;?></span><span class="sub">framework / <?= (int) ($summary['project'] ?? 0) ;?> project / <?= (int) ($summary['operations'] ?? 0) ;?> operations</span></div>
  </div>

  <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px">
    <div class="card">
      <div class="card-header">Kinds</div>
      <div class="card-body kv-list">
        <?php foreach ($kinds as $row): ?>
        <div class="kv-row"><span><?= h($row['kind'] ?: '—') ;?></span><strong><?= $row['total'] ;?></strong></div>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="card">
      <div class="card-header">Confidence</div>
      <div class="card-body kv-list">
        <?php foreach ($confidence as $row): ?>
        <div class="kv-row"><span><?= h($row['confidence'] ?: '—') ;?></span><strong><?= $row['total'] ;?></strong></div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px">
    <div class="card">
      <div class="card-header">Top scopes</div>
      <table class="tbl">
        <thead><tr><th>Scope</th><th>Total</th></tr></thead>
        <tbody>
          <?php foreach ($scopes as $row): ?>
          <tr><td><?= h($row['scope_label']) ;?></td><td><span class="badge badge-gray"><?= $row['total'] ;?></span></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="card">
      <div class="card-header">Top areas</div>
      <table class="tbl">
        <thead><tr><th>Area</th><th>Total</th><th>Curated</th></tr></thead>
        <tbody>
          <?php foreach ($areas as $row): ?>
          <tr>
            <td><?= h($row['area'] ?: '—') ;?></td>
            <td><span class="badge badge-gray"><?= $row['total'] ;?></span></td>
            <td><span class="badge badge-purple"><?= $row['curated'] ;?></span></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php layout_foot(); ?>
