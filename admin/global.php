<?php
    /**
 * Admin — Global Memory
 */
    declare (strict_types = 1);
    require __DIR__.'/_db.php';
    require __DIR__.'/_layout.php';

    $categories = ['standard', 'workflow', 'preference', 'constraint', 'decision', 'pattern', 'glossary', 'checklist'];
    $tableReady = q1($pdo, "SHOW TABLES LIKE 'global_memory'") !== false;
    $search = trim($_GET['q'] ?? '');
    $categoryFilter = trim($_GET['category'] ?? '');
    $editId = max(0, (int) ($_GET['edit'] ?? 0));
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = 20;

    if ($tableReady && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id = max(0, (int) ($_POST['id'] ?? 0));
        $key = trim((string) ($_POST['key_name'] ?? ''));
        $value = trim((string) ($_POST['value'] ?? ''));
        $category = trim((string) ($_POST['category'] ?? 'standard'));
        $tags = trim((string) ($_POST['tags'] ?? ''));
        $priority = max(0, min((int) ($_POST['priority'] ?? 100), 1000));

        if ($key === '' || $value === '') {
            set_flash('กรุณากรอก key และ value', 'error');
            redirect('global.php');
        }

        if (!in_array($category, $categories, true)) {
            set_flash('category ไม่ถูกต้อง', 'error');
            redirect('global.php');
        }

        if ($id > 0) {
            $stmt = $pdo->prepare(
                'UPDATE global_memory
                 SET key_name = ?, value = ?, category = ?, tags = ?, priority = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?'
            );
            $stmt->execute([$key, $value, $category, $tags !== '' ? $tags : null, $priority, $id]);
            set_flash("อัปเดต global memory '$key' แล้ว");
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO global_memory (key_name, value, category, tags, priority)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    value = VALUES(value),
                    category = VALUES(category),
                    tags = VALUES(tags),
                    priority = VALUES(priority),
                    updated_at = CURRENT_TIMESTAMP'
            );
            $stmt->execute([$key, $value, $category, $tags !== '' ? $tags : null, $priority]);
            set_flash("บันทึก global memory '$key' แล้ว");
        }

        redirect('global.php');
    }

    if ($action === 'delete' && !empty($_POST['id'])) {
        $row = q1($pdo, 'SELECT key_name FROM global_memory WHERE id = ?', [(int) $_POST['id']]);
        exec_q($pdo, 'DELETE FROM global_memory WHERE id = ?', [(int) $_POST['id']]);
        set_flash("ลบ global memory '".($row['key_name'] ?? '#'.(int) $_POST['id'])."' แล้ว");
        redirect('global.php');
    }
    }

    $editRow = null;
    $rows = [];
    $stats = ['total' => 0, 'categories' => 0, 'last_updated' => null];

    if ($tableReady) {
    if ($editId > 0) {
        $editRow = q1($pdo, 'SELECT * FROM global_memory WHERE id = ?', [$editId]);
    }

    $where = [];
    $params = [];

    if ($search !== '') {
        $like = '%'.$search.'%';
        $where[] = '(key_name LIKE ? OR value LIKE ? OR tags LIKE ?)';
        array_push($params, $like, $like, $like);
    }
    if ($categoryFilter !== '') {
        $where[] = 'category = ?';
        $params[] = $categoryFilter;
    }

    $whereSql = $where ? 'WHERE '.implode(' AND ', $where) : '';
    $stats = q1($pdo,
        'SELECT COUNT(*) AS total, COUNT(DISTINCT category) AS categories, MAX(updated_at) AS last_updated
         FROM global_memory'
    ) ?: $stats;

    $total = (int) (q1($pdo, "SELECT COUNT(*) AS n FROM global_memory $whereSql", $params)['n'] ?? 0);
    $pg = paginate($total, $page, $perPage, '');
    $offset = $pg['offset'];

    $rows = q(
        $pdo,
        "SELECT id, key_name, value, category, tags, priority, updated_at
         FROM global_memory
         $whereSql
         ORDER BY priority DESC, updated_at DESC
         LIMIT $perPage OFFSET $offset",
        $params
    );

    $base_url = 'global.php?'.http_build_query(array_filter([
        'q' => $search,
        'category' => $categoryFilter
    ]));
    }

    layout_head('Global Memory', 'global.php');
?>
<div class="container">
  <div class="page-title">🌐 Global Memory</div>

  <?php flash_message(); ?>

  <?php if (!$tableReady): ?>
    <div class="alert alert-error">ยังไม่พบตาราง global_memory กรุณารัน <strong>db/init.sql</strong> ก่อนใช้งานหน้านี้</div>
    <div class="card">
      <div class="card-header">Bootstrap</div>
      <div class="card-body">
        <pre class="pre-block">mysql -u root -p mcp_kb &lt; <?php echo h(dirname(__DIR__)); ?>/db/init.sql</pre>
      </div>
    </div>
  <?php else: ?>

  <div class="stats">
    <div class="stat-card">
      <span class="label">Entries</span>
      <span class="value"><?php echo (int) ($stats['total'] ?? 0); ?></span>
      <span class="sub">global rules and decisions</span>
    </div>
    <div class="stat-card">
      <span class="label">Categories</span>
      <span class="value"><?php echo (int) ($stats['categories'] ?? 0); ?></span>
      <span class="sub">standardized buckets</span>
    </div>
    <div class="stat-card">
      <span class="label">Last Updated</span>
      <span class="value" style="font-size:20px"><?php echo h($stats['last_updated'] ?? '—'); ?></span>
      <span class="sub">latest cross-project change</span>
    </div>
  </div>

  <div style="display:grid;grid-template-columns:minmax(320px,420px) 1fr;gap:20px;align-items:start">
    <div class="card">
      <div class="card-header"><?php echo $editRow ? '✏️ Edit Entry' : '➕ Add Entry'; ?></div>
      <div class="card-body">
        <form method="post">
          <?php echo csrf_field();?>
          <input type="hidden" name="action" value="save">
          <input type="hidden" name="id" value="<?php echo (int) ($editRow['id'] ?? 0); ?>">

          <div class="form-row" style="display:block">
            <label for="key_name">Key</label>
            <input type="text" id="key_name" name="key_name" value="<?php echo h($editRow['key_name'] ?? ''); ?>" style="width:100%" required>
          </div>

          <div class="form-row" style="display:block">
            <label for="category">Category</label>
            <select id="category" name="category" style="width:100%">
              <?php foreach ($categories as $category): ?>
              <option value="<?php echo h($category); ?>" <?php echo($editRow['category'] ?? 'standard') === $category ? 'selected' : ''; ?>><?php echo h($category); ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="form-row" style="display:block">
            <label for="tags">Tags</label>
            <input type="text" id="tags" name="tags" value="<?php echo h($editRow['tags'] ?? ''); ?>" style="width:100%" placeholder="php, standards, deploy">
          </div>

          <div class="form-row" style="display:block">
            <label for="priority">Priority</label>
            <input type="text" id="priority" name="priority" value="<?php echo h((string) ($editRow['priority'] ?? 100)); ?>" style="width:100%">
          </div>

          <div class="form-row" style="display:block">
            <label for="value">Value</label>
            <textarea id="value" name="value" required><?php echo h($editRow['value'] ?? ''); ?></textarea>
          </div>

          <div style="display:flex;gap:10px;align-items:center">
            <button class="btn btn-primary" type="submit"><?php echo $editRow ? 'Update entry' : 'Save entry'; ?></button>
            <?php if ($editRow): ?>
            <a href="global.php" class="btn btn-ghost">Cancel</a>
            <?php endif; ?>
          </div>
        </form>
      </div>
    </div>

    <div>
      <form method="get" class="card" style="margin-bottom:20px">
        <div class="card-body">
          <div class="form-row" style="margin-bottom:0">
            <input type="search" name="q" placeholder="ค้นหา key / value / tags" value="<?php echo h($search); ?>">
            <select name="category">
              <option value="">— ทุก category —</option>
              <?php foreach ($categories as $category): ?>
              <option value="<?php echo h($category); ?>" <?php echo $categoryFilter === $category ? 'selected' : ''; ?>><?php echo h($category); ?></option>
              <?php endforeach; ?>
            </select>
            <button class="btn btn-primary" type="submit">Filter</button>
            <?php if ($search !== '' || $categoryFilter !== ''): ?>
            <a href="global.php" class="btn btn-ghost">Clear</a>
            <?php endif; ?>
          </div>
        </div>
      </form>

      <div class="card">
        <div class="card-header">
          Entries
          <div class="pagination"><?php render_pagination($pg['page'] ?? 1, $pg['pages'] ?? 1, $base_url ?? 'global.php'); ?></div>
        </div>
        <table class="tbl">
          <thead>
            <tr>
              <th>Key</th>
              <th>Category</th>
              <th>Priority</th>
              <th>Value</th>
              <th>Updated</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($rows as $row): ?>
          <tr>
            <td>
              <div style="font-weight:600;color:#4a6cf7"><?php echo h($row['key_name']); ?></div>
              <?php if (!empty($row['tags'])): ?>
              <div class="muted"><?php echo h($row['tags']); ?></div>
              <?php endif; ?>
            </td>
            <td><span class="badge badge-blue"><?php echo h($row['category']); ?></span></td>
            <td><span class="badge badge-gray"><?php echo (int) $row['priority']; ?></span></td>
            <td style="max-width:460px">
              <?php $preview = trim((string) preg_replace('/\s+/', ' ', (string) $row['value'])); ?>
              <?php echo h(mb_substr($preview, 0, 220)); ?><?php echo mb_strlen($preview) > 220 ? '…' : ''; ?>
            </td>
            <td style="white-space:nowrap;font-size:12px;color:#888"><?php echo h($row['updated_at']); ?></td>
            <td style="white-space:nowrap">
              <a href="global.php?edit=<?php echo (int) $row['id']; ?>" class="btn btn-ghost btn-sm">Edit</a>
              <form method="post" style="display:inline">
                <?php echo csrf_field();?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
                <button class="btn btn-danger btn-sm" type="submit" onclick="return confirm('ลบ global memory นี้?')">🗑</button>
              </form>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($rows)): ?>
          <tr><td colspan="6" style="text-align:center;color:#aaa;padding:32px">ไม่มีข้อมูล</td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <?php endif; ?>
</div>
<?php layout_foot(); ?>
