<?php
    /**
 * Admin — Continuity (session digests)
 */
    declare (strict_types = 1);

    require __DIR__.'/_db.php';
    require __DIR__.'/_layout.php';

    $project = trim($_GET['project'] ?? '');
    $sessionDigestsReady = q1($pdo, "SHOW TABLES LIKE 'session_digests'") !== false;

    $digestStats = ['n' => 0, 'last' => null];
    $digests = [];

    if ($sessionDigestsReady) {
    $digestWhere = [];
    $digestParams = [];
    if ($project !== '') {
        $digestWhere[] = '(primary_project = ? OR project_names LIKE ?)';
        $digestParams[] = $project;
        $digestParams[] = '%'.$project.'%';
    }
    $digestWhereSql = $digestWhere ? 'WHERE '.implode(' AND ', $digestWhere) : '';

    $digestStats = q1($pdo,
        'SELECT COUNT(*) AS n, MAX(COALESCE(ended_at, updated_at)) AS last FROM session_digests'
    ) ?: $digestStats;

    $digests = q(
        $pdo,
        "SELECT session_id, primary_project, project_names, tool_summary, total_calls, tool_calls,
                error_count, started_at, ended_at, updated_at
         FROM session_digests
         $digestWhereSql
         ORDER BY COALESCE(ended_at, updated_at) DESC
         LIMIT 15",
        $digestParams
    );
    }

    layout_head('Continuity', 'continuity.php');
?>
<div class="container">
  <div class="page-title">🔁 Continuity</div>

  <div class="stats">
    <div class="stat-card">
      <span class="label">Session Digests</span>
      <span class="value"><?php echo (int) ($digestStats['n'] ?? 0); ?></span>
      <span class="sub"><?php echo $sessionDigestsReady ? ('ล่าสุด: '.($digestStats['last'] ?? '—')) : 'run db/init.sql to enable'; ?></span>
    </div>
    <div class="stat-card">
      <span class="label">Continuity Mode</span>
      <span class="value" style="font-size:20px">Digest-first</span>
      <span class="sub">MCP สรุป continuity ผ่าน session digests และ recent activity</span>
    </div>
    <div class="stat-card">
      <span class="label">Raw Transcript</span>
      <span class="value" style="font-size:20px">External</span>
      <span class="sub">ถ้าต้องเก็บข้อความเต็ม ให้ทำผ่าน editor hook/archive ภายนอก MCP</span>
    </div>
  </div>

  <form method="get" class="card" style="margin-bottom:20px">
    <div class="card-body">
      <div class="form-row" style="margin-bottom:0">
        <input type="text" name="project" placeholder="กรองตามโปรเจกต์" value="<?php echo h($project); ?>">
        <button class="btn btn-primary" type="submit">Filter</button>
        <?php if ($project !== ''): ?>
        <a href="continuity.php" class="btn btn-ghost">Clear</a>
        <?php endif; ?>
      </div>
    </div>
  </form>

  <div class="card" style="border-left:3px solid var(--accent);margin-bottom:20px">
    <div class="card-header">How To Use</div>
    <div class="card-body kv-list">
      <div class="kv-row"><span>เริ่มโปรเจกต์ใหม่</span><strong>project_activate repo_path=... apply=true</strong></div>
      <div class="kv-row"><span>เริ่มทุก session</span><strong>project_bootstrap / handoff_get</strong></div>
      <div class="kv-row"><span>ส่งต่องานข้าม session</span><strong>handoff_save / handoff_get / handoff_clear</strong></div>
      <div class="kv-row"><span>สรุปข้าม session (auto)</span><strong>session_digest_generate / auto digest</strong></div>
      <div class="kv-row"><span>ย้อนดู activity</span><strong>project_activity</strong></div>
      <div class="muted">handoff เก็บใน project_memory.handoff_state — editor-agnostic ผ่าน MCP ทุก client</div>
      <div class="muted">MCP ตัวนี้ไม่รับ transcript เต็มแล้ว; ถ้าต้องมี raw archive ให้เก็บผ่าน hook ของ editor ภายนอกระบบนี้</div>
    </div>
  </div>

  <div class="card">
    <div class="card-header">📘 Recent Session Digests</div>
    <?php if (!$sessionDigestsReady): ?>
    <div class="card-body">
      <div class="alert alert-error" style="margin-bottom:0">ยังไม่พบตาราง session_digests กรุณารัน db/init.sql</div>
    </div>
    <?php else: ?>
    <table class="tbl">
      <thead>
        <tr>
          <th>Session</th>
          <th>Project</th>
          <th>Calls</th>
          <th>Tools</th>
          <th>Errors</th>
          <th>Ended</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($digests as $row): ?>
        <tr>
          <td class="mono"><?php echo h(substr($row['session_id'], 0, 12)); ?>…</td>
          <td><?php echo h($row['primary_project'] ?: $row['project_names'] ?: '—'); ?></td>
          <td><span class="badge badge-gray"><?php echo (int) $row['total_calls']; ?></span></td>
          <td style="max-width:260px">
            <?php if (!empty($row['tool_summary'])): ?>
            <span class="muted"><?php echo h(mb_substr($row['tool_summary'], 0, 80)); ?><?php echo mb_strlen($row['tool_summary']) > 80 ? '…' : ''; ?></span>
            <?php else: ?>—<?php endif; ?>
          </td>
          <td><span class="badge badge-red"><?php echo (int) $row['error_count']; ?></span></td>
          <td style="white-space:nowrap;font-size:12px;color:#888"><?php echo h($row['ended_at'] ?: $row['updated_at']); ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($digests)): ?>
        <tr><td colspan="6" style="text-align:center;color:#aaa;padding:32px">ยังไม่มี digests ที่ตรงเงื่อนไข</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
</div>
<?php layout_foot(); ?>
