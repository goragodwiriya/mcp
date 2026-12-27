<?php
/**
 * Admin — Project Memory
 */
declare (strict_types = 1);
require __DIR__.'/_db.php';
require __DIR__.'/_layout.php';

$view_project = trim($_GET['project'] ?? '');

// ── Actions ──────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'delete_key' && !empty($_POST['id'])) {
        $row = q1($pdo, 'SELECT project FROM project_memory WHERE id = ?', [(int) $_POST['id']]);
        exec_q($pdo, 'DELETE FROM project_memory WHERE id = ?', [(int) $_POST['id']]);
        set_flash('ลบ key #'.(int) $_POST['id'].' แล้ว');
        redirect('projects.php?project='.urlencode($row['project'] ?? ''));
    }

    if ($action === 'delete_project' && !empty($_POST['project'])) {
        $n = exec_q($pdo, 'DELETE FROM project_memory WHERE project = ?', [$_POST['project']]);
        set_flash("ลบ project '{$_POST['project']}' แล้ว ($n keys)");
        redirect('projects.php');
    }
}

// ── Projects list ─────────────────────────────────────────────────────────────
$projects = q($pdo,
    'SELECT project,
            COUNT(*) AS keys_count,
            MAX(updated_at) AS last_updated
     FROM project_memory
     GROUP BY project
     ORDER BY last_updated DESC'
);

// ── Keys for selected project ─────────────────────────────────────────────────
$keys = [];
if ($view_project !== '') {
    $keys = q($pdo,
        'SELECT id, key_name, value, updated_at
         FROM project_memory
         WHERE project = ?
         ORDER BY key_name',
        [$view_project]
    );
}

layout_head('Projects', 'projects.php');
?>
<div class="container">
  <div class="page-title">📁 Project Memory</div>

  <?php flash_message(); ?>

  <div style="display:grid;grid-template-columns:280px 1fr;gap:20px;align-items:start">

    <!-- sidebar: project list -->
    <div class="card">
      <div class="card-header">Projects <span class="badge badge-gray"><?= count($projects) ;?></span></div>
      <div style="padding:8px 0">
        <?php if (empty($projects)): ?>
          <div style="padding:16px 20px;color:#aaa">ไม่มีโปรเจกต์</div>
        <?php endif; ?>
        <?php foreach ($projects as $p): ?>
        <?php $active = $view_project === $p['project']; ?>
        <div style="display:flex;align-items:center;gap:6px;padding:6px 14px;
             background:<?= $active ? '#eff4ff' : 'transparent' ;?>;border-left:3px solid <?= $active ? '#4a6cf7' : 'transparent' ;?>">
          <a href="projects.php?project=<?= urlencode($p['project']) ;?>"
             style="flex:1;color:<?= $active ? '#4a6cf7' : '#222' ;?>;font-weight:<?= $active ? '600' : 'normal' ;?>">
            <?= h($p['project']) ;?>
          </a>
          <span class="badge badge-gray"><?= $p['keys_count'] ;?></span>
          <form method="post" style="display:inline">
            <?php echo csrf_field();?>
            <input type="hidden" name="action" value="delete_project">
            <input type="hidden" name="project" value="<?= h($p['project']) ;?>">
            <button class="btn btn-danger btn-sm" type="submit"
              onclick="return confirm('ลบ project \'<?= h(addslashes($p['project'])) ;?>\' ทั้งหมด?')"
              title="ลบโปรเจกต์นี้">🗑</button>
          </form>
        </div>
        <?php endforeach; ?>
      </div>
    </div>

    <!-- main: keys -->
    <div>
      <?php if ($view_project !== ''): ?>
      <div class="card">
        <div class="card-header">
          <span>📌 <?= h($view_project) ;?></span>
          <form method="post" style="display:inline">
            <?php echo csrf_field();?>
            <input type="hidden" name="action" value="delete_project">
            <input type="hidden" name="project" value="<?= h($view_project) ;?>">
            <button class="btn btn-danger btn-sm" type="submit"
              onclick="return confirm('ลบ project \'<?= h(addslashes($view_project)) ;?>\' ทั้งหมด?')">
              🗑 ลบทั้งโปรเจกต์
            </button>
          </form>
        </div>
        <table class="tbl">
          <thead>
            <tr><th>Key</th><th>Value</th><th>Updated</th><th></th></tr>
          </thead>
          <tbody>
          <?php foreach ($keys as $k): ?>
          <tr>
            <td style="font-weight:600;white-space:nowrap;color:#4a6cf7"><?= h($k['key_name']) ;?></td>
            <td style="max-width:500px">
              <?php
$val = $k['value'];
$long = mb_strlen($val) > 200;
$short_id = 'v'.$k['id'];
?>
              <?php if ($long): ?>
              <span id="<?= $short_id ;?>_short"><?= h(mb_substr($val, 0, 200)) ;?>…
                <a href="#" onclick="document.getElementById('<?= $short_id ;?>_short').style.display='none';
                  document.getElementById('<?= $short_id ;?>_full').style.display='block';return false">[ดูเพิ่ม]</a>
              </span>
              <span id="<?= $short_id ;?>_full" style="display:none"><?= h($val) ;?>
                <a href="#" onclick="document.getElementById('<?= $short_id ;?>_full').style.display='none';
                  document.getElementById('<?= $short_id ;?>_short').style.display='block';return false">[ย่อ]</a>
              </span>
              <?php else: ?>
              <?= h($val) ;?>
              <?php endif; ?>
            </td>
            <td style="font-size:11px;color:#999;white-space:nowrap"><?= $k['updated_at'] ;?></td>
            <td>
              <form method="post" style="display:inline">
                <?php echo csrf_field();?>
                <input type="hidden" name="action" value="delete_key">
                <input type="hidden" name="id" value="<?= $k['id'] ;?>">
                <button class="btn btn-danger btn-sm" type="submit"
                  onclick="return confirm('ลบ key \'<?= h(addslashes($k['key_name'])) ;?>\'?')">🗑</button>
              </form>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($keys)): ?>
          <tr><td colspan="4" style="text-align:center;color:#aaa;padding:32px">ไม่มีข้อมูล</td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
      <?php else: ?>
      <div class="card">
        <div class="card-body" style="text-align:center;padding:60px 20px;color:#aaa">
          ← เลือกโปรเจกต์จากรายการ
        </div>
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php layout_foot(); ?>
