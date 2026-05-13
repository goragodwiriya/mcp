<?php
    /**
 * Admin — Dashboard
 */
    declare (strict_types = 1);
    require __DIR__.'/_db.php';
    require __DIR__.'/_layout.php';

    // ── stats ──────────────────────────────────────────────────────────────────
    $global_table_ready = q1($pdo, "SHOW TABLES LIKE 'global_memory'") !== false;
    $session_digests_ready = q1($pdo, "SHOW TABLES LIKE 'session_digests'") !== false;

    $stats = [
    'knowledge' => q1($pdo, 'SELECT COUNT(*) AS n, COUNT(DISTINCT source) AS src FROM knowledge'),
    'snippets' => q1($pdo, 'SELECT COUNT(*) AS n FROM snippets'),
    'projects' => q1($pdo, 'SELECT COUNT(DISTINCT project) AS n FROM project_memory'),
    'keys' => q1($pdo, 'SELECT COUNT(*) AS n FROM project_memory'),
    'global' => $global_table_ready ? q1($pdo, 'SELECT COUNT(*) AS n FROM global_memory') : ['n' => 0],
    'digests' => $session_digests_ready ? q1($pdo, 'SELECT COUNT(*) AS n FROM session_digests') : ['n' => 0],
    'curated' => q1($pdo, "SELECT COUNT(*) AS n FROM knowledge WHERE kind IN ('canonical','pattern','runbook','gotcha')"),
    'reference' => q1($pdo, "SELECT COUNT(*) AS n FROM knowledge WHERE kind = 'reference'"),
    'deprecated' => q1($pdo, "SELECT COUNT(*) AS n FROM knowledge WHERE status = 'deprecated'")
    ];

    $frameworks = q($pdo,
    "SELECT scope_name,
      COUNT(*) AS total,
      SUM(CASE WHEN kind IN ('canonical','pattern','runbook','gotcha') THEN 1 ELSE 0 END) AS curated,
      SUM(CASE WHEN source_type = 'source_code' THEN 1 ELSE 0 END) AS source_validated,
      SUM(CASE WHEN source_type = 'doc' THEN 1 ELSE 0 END) AS docs
   FROM knowledge
   WHERE scope_type = 'framework'
   GROUP BY scope_name
   ORDER BY total DESC"
    );

    $health_summary = [
    'db' => q1($pdo, 'SELECT 1 AS ok')['ok'] ?? 0,
    'smoke_available' => is_file(__DIR__.'/smoke_test.php'),
    'server_exists' => is_file(__DIR__.'/../server.php'),
    'db_profiles' => count(($cfg['db_tools']['profiles'] ?? []))
    ];

    // ── recent knowledge ───────────────────────────────────────────────────────
    $recent_k = q($pdo,
    'SELECT id, title, source, tags, created_at FROM knowledge
     ORDER BY id DESC LIMIT 8'
    );

    // ── recent snippets ────────────────────────────────────────────────────────
    $recent_s = q($pdo,
    'SELECT id, name, language, tags, created_at FROM snippets
     ORDER BY id DESC LIMIT 5'
    );

    // ── sources summary ────────────────────────────────────────────────────────
    $sources = q($pdo,
    'SELECT source, COUNT(*) AS chunks, MAX(updated_at) AS last_updated
     FROM knowledge
     WHERE source IS NOT NULL AND source != ""
     GROUP BY source
     ORDER BY last_updated DESC
     LIMIT 10'
    );

    layout_head('Dashboard', 'index.php');
?>
<div class="container">
  <div class="page-title">🏠 Dashboard</div>

  <?php flash_message(); ?>

  <!-- stats -->
  <div class="stats">
    <div class="stat-card">
      <span class="label">Knowledge Entries</span>
      <span class="value"><?php echo $stats['knowledge']['n']; ?></span>
      <span class="sub"><?php echo $stats['knowledge']['src']; ?> unique sources</span>
    </div>
    <div class="stat-card">
      <span class="label">Code Snippets</span>
      <span class="value"><?php echo $stats['snippets']['n']; ?></span>
      <span class="sub">&nbsp;</span>
    </div>
    <div class="stat-card">
      <span class="label">Projects</span>
      <span class="value"><?php echo $stats['projects']['n']; ?></span>
      <span class="sub"><?php echo $stats['keys']['n']; ?> memory keys</span>
    </div>
    <div class="stat-card">
      <span class="label">Global Memory</span>
      <span class="value"><?php echo $stats['global']['n']; ?></span>
      <span class="sub"><?php echo $global_table_ready ? 'cross-project rules and decisions' : 'run db/init.sql to enable'; ?></span>
    </div>
    <div class="stat-card">
      <span class="label">Continuity</span>
      <span class="value"><?php echo $stats['digests']['n']; ?></span>
      <span class="sub"><?php echo $session_digests_ready ? 'session digests available' : 'run db/init.sql to enable'; ?></span>
    </div>
    <div class="stat-card">
      <span class="label">Curated Knowledge</span>
      <span class="value"><?php echo $stats['curated']['n']; ?></span>
      <span class="sub"><?php echo $stats['reference']['n']; ?> reference entries</span>
    </div>
    <div class="stat-card">
      <span class="label">Deprecated</span>
      <span class="value"><?php echo $stats['deprecated']['n']; ?></span>
      <span class="sub">health + report pages linked below</span>
    </div>
  </div>

  <div style="display:grid;grid-template-columns:1.2fr .8fr;gap:20px">
    <div class="card">
      <div class="card-header">
        📊 Framework Coverage Snapshot
        <a href="report.php" class="btn btn-ghost btn-sm">Open reports →</a>
      </div>
      <table class="tbl">
        <thead><tr><th>Framework</th><th>Total</th><th>Curated</th><th>Source</th><th>Docs</th></tr></thead>
        <tbody>
        <?php foreach ($frameworks as $framework): ?>
        <tr>
          <td><a href="report.php?scope_type=framework&scope_name=<?php echo urlencode($framework['scope_name']); ?>"><?php echo h($framework['scope_name']); ?></a></td>
          <td><span class="badge badge-gray"><?php echo $framework['total']; ?></span></td>
          <td><span class="badge badge-purple"><?php echo $framework['curated']; ?></span></td>
          <td><span class="badge badge-green"><?php echo $framework['source_validated']; ?></span></td>
          <td><span class="badge badge-blue"><?php echo $framework['docs']; ?></span></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <div class="stack">
      <div class="card">
        <div class="card-header">🩺 System Status</div>
        <div class="card-body kv-list">
          <div class="kv-row"><span>Database</span><strong><?php echo $health_summary['db'] ? 'Connected' : 'Unavailable'; ?></strong></div>
          <div class="kv-row"><span>MCP server.php</span><strong><?php echo $health_summary['server_exists'] ? 'Present' : 'Missing'; ?></strong></div>
          <div class="kv-row"><span>Smoke test script</span><strong><?php echo $health_summary['smoke_available'] ? 'Ready' : 'Missing'; ?></strong></div>
          <div class="kv-row"><span>DB tool profiles</span><strong><?php echo $health_summary['db_profiles']; ?></strong></div>
          <div class="muted">ดูรายละเอียดเพิ่มเติมและรันทดสอบจากหน้า Health</div>
        </div>
      </div>
      <div class="card">
        <div class="card-header">⚡ Quick Actions</div>
        <div class="card-body" style="display:flex;flex-wrap:wrap;gap:10px">
          <a href="report.php" class="btn btn-primary">📊 Open reports</a>
          <a href="continuity.php" class="btn btn-ghost">🔁 Continuity</a>
          <a href="global.php" class="btn btn-ghost">🌐 Global memory</a>
          <a href="import.php" class="btn btn-ghost">📥 Run import</a>
          <a href="database.php" class="btn btn-ghost">🗄️ Explore DB</a>
          <a href="health.php" class="btn btn-ghost">🩺 Check health</a>
          <a href="knowledge.php?status=deprecated" class="btn btn-ghost">🗂 Deprecated entries</a>
        </div>
      </div>
    </div>
  </div>

  <!-- 2-col -->
  <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px">

    <!-- recent knowledge -->
    <div class="card">
      <div class="card-header">
        🧠 Recent Knowledge
        <a href="knowledge.php" class="btn btn-ghost btn-sm">View all →</a>
      </div>
      <table class="tbl">
        <thead><tr><th>ID</th><th>Title</th><th>Tags</th></tr></thead>
        <tbody>
        <?php foreach ($recent_k as $r): ?>
        <tr>
          <td class="mono"><?php echo $r['id']; ?></td>
          <td class="trunc" style="max-width:200px">
            <a href="knowledge.php?view=<?php echo $r['id']; ?>"><?php echo h($r['title']); ?></a>
          </td>
          <td><?php foreach (array_filter(explode(',', $r['tags'] ?? '')) as $t): ?>
            <span class="badge badge-blue"><?php echo h(trim($t)); ?></span>
          <?php endforeach; ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($recent_k)): ?><tr><td colspan="3" style="color:#aaa;text-align:center">ไม่มีข้อมูล</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>

    <!-- recent snippets -->
    <div class="card">
      <div class="card-header">
        📦 Recent Snippets
        <a href="snippets.php" class="btn btn-ghost btn-sm">View all →</a>
      </div>
      <table class="tbl">
        <thead><tr><th>ID</th><th>Name</th><th>Lang</th></tr></thead>
        <tbody>
        <?php foreach ($recent_s as $r): ?>
        <tr>
          <td class="mono"><?php echo $r['id']; ?></td>
          <td class="trunc"><a href="snippets.php?view=<?php echo $r['id']; ?>"><?php echo h($r['name']); ?></a></td>
          <td><?php if ($r['language']): ?><span class="badge badge-orange"><?php echo h($r['language']); ?></span><?php endif; ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($recent_s)): ?><tr><td colspan="3" style="color:#aaa;text-align:center">ไม่มีข้อมูล</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <!-- sources -->
  <?php if ($sources): ?>
  <div class="card">
    <div class="card-header">📂 Sources (top 10 by recency)</div>
    <table class="tbl">
      <thead><tr><th>Source</th><th>Chunks</th><th>Last Updated</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($sources as $s): ?>
      <tr>
        <td class="mono trunc" style="max-width:500px"><?php echo h($s['source']); ?></td>
        <td><span class="badge badge-gray"><?php echo $s['chunks']; ?></span></td>
        <td style="color:#888;font-size:12px"><?php echo $s['last_updated']; ?></td>
        <td>
          <a href="knowledge.php?source=<?php echo urlencode($s['source']); ?>" class="btn btn-ghost btn-sm">Filter</a>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>

</div>
<?php layout_foot(); ?>
