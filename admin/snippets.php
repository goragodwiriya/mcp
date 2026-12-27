<?php
/**
 * Admin — Code Snippets
 */
declare (strict_types = 1);
require __DIR__.'/_db.php';
require __DIR__.'/_layout.php';

$per_page = 20;
$page = max(1, (int) ($_GET['page'] ?? 1));
$search = trim($_GET['q'] ?? '');
$lang_f = trim($_GET['lang'] ?? '');
$view_id = (int) ($_GET['view'] ?? 0);

// ── Actions ──────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'delete' && !empty($_POST['id'])) {
        exec_q($pdo, 'DELETE FROM snippets WHERE id = ?', [(int) $_POST['id']]);
        set_flash('ลบ snippet #'.(int) $_POST['id'].' แล้ว');
        redirect('snippets.php?'.http_build_query(['q' => $search, 'lang' => $lang_f, 'page' => $page]));
    }

    if ($action === 'bulk_delete' && !empty($_POST['ids'])) {
        $ids = array_map('intval', (array) $_POST['ids']);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $n = exec_q($pdo, "DELETE FROM snippets WHERE id IN ($ph)", $ids);
        set_flash("ลบ $n snippets แล้ว");
        redirect('snippets.php?'.http_build_query(['q' => $search, 'lang' => $lang_f, 'page' => $page]));
    }
}

// ── View single ───────────────────────────────────────────────────────────────
$view_row = null;
if ($view_id) {
    $view_row = q1($pdo, 'SELECT * FROM snippets WHERE id = ?', [$view_id]);
}

// ── Build query ───────────────────────────────────────────────────────────────
$where = [];
$params = [];

if ($search !== '') {
    $where[] = 'MATCH(name, content, tags) AGAINST(? IN BOOLEAN MODE)';
    $params[] = $search.'*';
}
if ($lang_f !== '') {
    $where[] = 'language = ?';
    $params[] = $lang_f;
}

$where_sql = $where ? 'WHERE '.implode(' AND ', $where) : '';
$total = q1($pdo, "SELECT COUNT(*) AS n FROM snippets $where_sql", $params)['n'];
$pg = paginate($total, $page, $per_page, '');
$offset = $pg['offset'];

$order_sql = $search ? 'ORDER BY MATCH(name, content, tags) AGAINST(? IN BOOLEAN MODE) DESC' : 'ORDER BY id DESC';
$order_params = $search ? [$search.'*'] : [];

$rows = q(
    $pdo,
    "SELECT id, name, language, tags, created_at, LEFT(content, 300) AS preview
     FROM snippets $where_sql $order_sql LIMIT $per_page OFFSET $offset",
    array_merge($params, $order_params)
);

// ── All languages for filter ───────────────────────────────────────────────
$all_langs = q($pdo, "SELECT DISTINCT language FROM snippets WHERE language IS NOT NULL AND language != '' ORDER BY language");

$base_url = 'snippets.php?'.http_build_query(array_filter(['q' => $search, 'lang' => $lang_f]));

layout_head('Snippets', 'snippets.php');
?>
<div class="container">
  <div class="page-title">📦 Code Snippets
    <span class="badge badge-gray" style="font-size:14px"><?= number_format($total) ;?> snippets</span>
  </div>

  <?php flash_message(); ?>

  <!-- filter bar -->
  <form method="get" class="card" style="margin-bottom:20px">
    <div class="card-body" style="padding:14px 20px">
      <div class="form-row" style="margin-bottom:0">
        <input type="search" name="q" placeholder="ค้นหา snippet…" value="<?= h($search) ;?>">
        <select name="lang">
          <option value="">— ภาษาทั้งหมด —</option>
          <?php foreach ($all_langs as $l): ?>
          <option value="<?= h($l['language']) ;?>" <?= $lang_f === $l['language'] ? 'selected' : '' ;?>><?= h($l['language']) ;?></option>
          <?php endforeach; ?>
        </select>
        <button class="btn btn-primary" type="submit">🔍 ค้นหา</button>
        <?php if ($search || $lang_f): ?>
          <a href="snippets.php" class="btn btn-ghost">✕ ล้าง</a>
        <?php endif; ?>
      </div>
    </div>
  </form>

  <!-- bulk bar -->
  <!-- ปิดฟอร์มก่อนตาราง เพราะแต่ละแถวมีฟอร์มของตัวเองและ HTML ซ้อนฟอร์มไม่ได้ · checkbox ผูกด้วย form="bulk-form" -->
  <form method="post" id="bulk-form">
    <?php echo csrf_field();?>
    <input type="hidden" name="action" value="bulk_delete">
    <div id="bulk-bar" style="display:none;background:#fff4e5;border:1px solid #ffd591;border-radius:6px;padding:10px 16px;margin-bottom:12px;align-items:center;gap:12px">
      <span>เลือก <strong id="bulk-count">0</strong> รายการ</span>
      <button class="btn btn-danger btn-sm" type="submit" onclick="return confirm('ลบ snippets ที่เลือก?')">🗑 ลบที่เลือก</button>
    </div>
  </form>

    <div class="card">
      <div class="card-header">
        รายการ
        <div class="pagination"><?php render_pagination($pg['page'], $pg['pages'], $base_url); ?></div>
      </div>
      <table class="tbl">
        <thead>
          <tr>
            <th><input type="checkbox" onchange="toggleAll(this)"></th>
            <th>ID</th>
            <th>Name</th>
            <th>Language</th>
            <th>Tags</th>
            <th>Date</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
        <tr>
          <td><input type="checkbox" name="ids[]" form="bulk-form" value="<?= $r['id'] ;?>"></td>
          <td class="mono"><?= $r['id'] ;?></td>
          <td style="max-width:320px">
            <a href="snippets.php?view=<?= $r['id'] ;?>&<?= http_build_query(['q'=>$search,'lang'=>$lang_f,'page'=>$page]) ;?>"
               style="font-weight:500"><?= h($r['name']) ;?></a>
            <div style="font-size:11px;color:#999;font-family:monospace;margin-top:2px"><?= h(mb_substr($r['preview'], 0, 80)) ;?>…</div>
          </td>
          <td>
            <?php if ($r['language']): ?>
            <a href="snippets.php?lang=<?= urlencode($r['language']) ;?>">
              <span class="badge badge-orange"><?= h($r['language']) ;?></span>
            </a>
            <?php endif; ?>
          </td>
          <td>
            <?php foreach (array_filter(array_map('trim', explode(',', $r['tags'] ?? ''))) as $t): ?>
            <span class="badge badge-blue"><?= h($t) ;?></span>
            <?php endforeach; ?>
          </td>
          <td style="font-size:11px;color:#999;white-space:nowrap"><?= substr($r['created_at'], 0, 10) ;?></td>
          <td>
            <form method="post" style="display:inline">
              <?php echo csrf_field();?>
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= $r['id'] ;?>">
              <button class="btn btn-danger btn-sm" type="submit"
                onclick="return confirm('ลบ snippet #<?= $r['id'] ;?>?')">🗑</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?>
        <tr><td colspan="7" style="text-align:center;color:#aaa;padding:32px">ไม่พบ snippet</td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    </div>

  <div style="margin-top:12px;display:flex;justify-content:flex-end">
    <?php render_pagination($pg['page'], $pg['pages'], $base_url); ?>
  </div>
</div>

<!-- view modal -->
<?php if ($view_row): ?>
<div class="modal-overlay open" id="view-modal" onclick="if(event.target===this)closeModal('view-modal')">
  <div class="modal" style="max-width:800px">
    <h2><?= h($view_row['name']) ;?></h2>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;font-size:12px;color:#888">
      <span>ID: <strong><?= $view_row['id'] ;?></strong></span>
      <?php if ($view_row['language']): ?><span class="badge badge-orange"><?= h($view_row['language']) ;?></span><?php endif; ?>
      <?php if ($view_row['tags']): ?><span>Tags: <?= h($view_row['tags']) ;?></span><?php endif; ?>
    </div>
    <pre class="pre-block"><?= h($view_row['content']) ;?></pre>
    <div class="modal-footer">
      <form method="post" style="display:inline">
        <?php echo csrf_field();?>
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="id" value="<?= $view_row['id'] ;?>">
        <button class="btn btn-danger" type="submit" onclick="return confirm('ลบ snippet นี้?')">🗑 ลบ</button>
      </form>
      <button class="btn btn-ghost" onclick="closeModal('view-modal')">ปิด</button>
    </div>
  </div>
</div>
<?php endif; ?>

<?php layout_foot(); ?>
