<?php
    /**
 * Admin — Knowledge Base
 */
    declare (strict_types = 1);
    require __DIR__.'/_db.php';
    require __DIR__.'/_layout.php';
    require_once __DIR__.'/../tools/knowledge.php';
    require_once __DIR__.'/_article_ai.php';

    /**
 * @param PDO $pdo
 * @param string $table
 */
    function knowledge_admin_table_exists(PDO $pdo, string $table): bool
    {
    /**
     * @var array
     */
    static $cache = [];

    if (array_key_exists($table, $cache)) {
        return $cache[$table];
    }

    $stmt = $pdo->prepare('SHOW TABLES LIKE ?');
    $stmt->execute([$table]);
    $cache[$table] = $stmt->fetchColumn() !== false;

    return $cache[$table];
    }

    /**
 * @param string $output
 * @return int
 */
    function knowledge_admin_extract_article_id(string $output): int
    {
    if (preg_match('/\(ID:\s*(\d+)\)/', $output, $matches) === 1) {
        return (int) $matches[1];
    }

    return 0;
    }

    /**
 * @param string $text
 */
    function knowledge_admin_message_type(string $text): string
    {
    return preg_match('/^(❌|🔍)/u', $text) === 1 ? 'error' : 'success';
    }

    /**
 * @param string|null $existing
 * @param array $extra
 */
    function knowledge_admin_append_tags(?string $existing, array $extra): string
    {
    $tags = [];
    foreach (explode(',', (string) $existing) as $tag) {
        $tag = trim($tag);
        if ($tag !== '') {
            $tags[] = $tag;
        }
    }
    foreach ($extra as $tag) {
        $tag = trim((string) $tag);
        if ($tag !== '') {
            $tags[] = $tag;
        }
    }

    return implode(',', array_values(array_unique($tags)));
    }

    /**
 * @param PDO $pdo
 * @param int $knowledgeId
 * @param string $direction
 */
    function knowledge_admin_fetch_links(PDO $pdo, int $knowledgeId, string $direction, int $limit = 12): array
    {
    if (!knowledge_admin_table_exists($pdo, 'knowledge_links')) {
        return [];
    }

    $joinColumn = $direction === 'outgoing' ? 'l.target_id' : 'l.source_id';
    $filterColumn = $direction === 'outgoing' ? 'l.source_id' : 'l.target_id';
    $sql = "SELECT l.relation_type, k.id, k.title, k.kind, k.area, k.scope_type, k.scope_name, k.project_name
      FROM knowledge_links l
      JOIN knowledge k ON k.id = {$joinColumn}
      WHERE {$filterColumn} = ? AND k.status = 'active'
      ORDER BY
        CASE l.relation_type
          WHEN 'synthesizes' THEN 1
          WHEN 'rewrites' THEN 2
          WHEN 'supports' THEN 3
          WHEN 'references' THEN 4
          WHEN 'related' THEN 5
          ELSE 6
        END,
        k.updated_at DESC
      LIMIT {$limit}";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$knowledgeId]);

    return $stmt->fetchAll();
    }

    /**
 * @param PDO $pdo
 * @param array $row
 * @param string $content
 * @param array $profile
 */
    function knowledge_admin_insert_rewrite_copy(PDO $pdo, array $row, string $content, array $profile): int
    {
    $label = trim((string) ($profile['label'] ?? 'AI'));
    $title = trim((string) ($row['title'] ?? '')).' [Rewrite: '.$label.']';
    $source = trim((string) ($row['source'] ?? ''));
    if ($source === '') {
        $source = 'ai-rewrite:'.(int) ($row['id'] ?? 0).':'.($profile['key'] ?? 'manual');
    } else {
        $source .= '|rewrite:'.($profile['key'] ?? 'manual');
    }
    $tags = knowledge_admin_append_tags($row['tags'] ?? '', ['ai-rewritten', 'ai:'.($profile['key'] ?? 'manual')]);

    $stmt = $pdo->prepare(
        'INSERT INTO knowledge
     (title, content, source, tags, scope_type, scope_name, area, kind, confidence, status, source_type, project_name)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $title,
        $content,
        $source,
        $tags,
        $row['scope_type'] ?? 'project',
        $row['scope_name'] ?? 'default',
        $row['area'] ?? 'article',
        'article',
        'draft',
        'active',
        'generated',
        $row['project_name'] ?? null
    ]);
    $newId = (int) $pdo->lastInsertId();

    if (knowledge_admin_table_exists($pdo, 'knowledge_links')) {
        $linkStmt = $pdo->prepare(
            'INSERT INTO knowledge_links (source_id, target_id, relation_type)
       VALUES (?, ?, ?)
       ON DUPLICATE KEY UPDATE updated_at = CURRENT_TIMESTAMP'
        );
        $linkStmt->execute([$newId, (int) ($row['id'] ?? 0), 'rewrites']);
    }

    return $newId;
    }

    $per_page = 20;
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $search = trim($_GET['q'] ?? '');
    $tag_f = trim($_GET['tag'] ?? '');
    $source_f = trim($_GET['source'] ?? '');
    $scope_type_f = trim($_GET['scope_type'] ?? '');
    $scope_name_f = trim($_GET['scope_name'] ?? '');
    $area_f = trim($_GET['area'] ?? '');
    $kind_f = trim($_GET['kind'] ?? '');
    $confidence_f = trim($_GET['confidence'] ?? '');
    $status_f = trim($_GET['status'] ?? '');
    $project_f = trim($_GET['project_name'] ?? '');
    $view_id = (int) ($_GET['view'] ?? 0);

    $knowledgeTools = new KnowledgeTools($pdo, $cfg);
    $articleAi = new ArticleAiService((array) ($cfg['article_ai'] ?? []));
    $aiProfiles = $articleAi->listProfiles();
    $defaultAiProfile = $articleAi->getDefaultProfileKey();
    $generate_form = [
    'topic' => trim((string) ($_POST['article_topic'] ?? $_GET['article_topic'] ?? '')),
    'tag' => trim((string) ($_POST['article_tag'] ?? $_GET['article_tag'] ?? $tag_f)),
    'scope_type' => trim((string) ($_POST['article_scope_type'] ?? $_GET['article_scope_type'] ?? $scope_type_f)),
    'scope_name' => trim((string) ($_POST['article_scope_name'] ?? $_GET['article_scope_name'] ?? $scope_name_f)),
    'project_name' => trim((string) ($_POST['article_project_name'] ?? $_GET['article_project_name'] ?? $project_f)),
    'limit' => max(2, min((int) ($_POST['article_limit'] ?? $_GET['article_limit'] ?? 6), 12))
    ];
    $rewrite_form = [
    'profile' => trim((string) ($_POST['ai_profile'] ?? $defaultAiProfile)),
    'instructions' => trim((string) ($_POST['ai_instructions'] ?? '')),
    'save_mode' => trim((string) ($_POST['rewrite_save_mode'] ?? 'replace'))
    ];
    $studio_message = '';
    $studio_message_type = 'success';
    $rewrite_result = null;

    // ── Actions ─────────────────────────────────────────────────────────────────
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'delete' && !empty($_POST['id'])) {
        knowledgeKeepRevision($pdo, 'delete', 'id = ?', [(int) $_POST['id']]);
        exec_q($pdo, 'DELETE FROM knowledge WHERE id = ?', [(int) $_POST['id']]);
        set_flash('ลบ entry #'.(int) $_POST['id'].' แล้ว');
        redirect('knowledge.php?'.http_build_query(['q' => $search, 'tag' => $tag_f, 'source' => $source_f, 'page' => $page]));
    }

    if ($action === 'delete_source' && !empty($_POST['source'])) {
        knowledgeKeepRevision($pdo, 'delete', 'source = ?', [$_POST['source']]);
        $n = exec_q($pdo, 'DELETE FROM knowledge WHERE source = ?', [$_POST['source']]);
        set_flash("ลบ source '{$_POST['source']}' แล้ว ($n rows)");
        redirect('knowledge.php');
    }

    if ($action === 'bulk_delete' && !empty($_POST['ids'])) {
        $ids = array_map('intval', (array) $_POST['ids']);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        knowledgeKeepRevision($pdo, 'delete', "id IN ($ph)", $ids);
        $n = exec_q($pdo, "DELETE FROM knowledge WHERE id IN ($ph)", $ids);
        set_flash("ลบ $n entries แล้ว");
        redirect('knowledge.php?'.http_build_query(['q' => $search, 'tag' => $tag_f, 'source' => $source_f, 'scope_type' => $scope_type_f, 'scope_name' => $scope_name_f, 'area' => $area_f, 'kind' => $kind_f, 'confidence' => $confidence_f, 'status' => $status_f, 'project_name' => $project_f, 'page' => $page]));
    }

    if ($action === 'deprecate' && !empty($_POST['id'])) {
        knowledgeKeepRevision($pdo, 'update', "id = ? AND status <> 'deprecated'", [(int) $_POST['id']]);
        exec_q($pdo, 'UPDATE knowledge SET status = ? WHERE id = ?', ['deprecated', (int) $_POST['id']]);
        set_flash('เปลี่ยนสถานะ entry #'.(int) $_POST['id'].' เป็น deprecated แล้ว');
        redirect('knowledge.php?'.http_build_query(['q' => $search, 'tag' => $tag_f, 'source' => $source_f, 'scope_type' => $scope_type_f, 'scope_name' => $scope_name_f, 'area' => $area_f, 'kind' => $kind_f, 'confidence' => $confidence_f, 'status' => $status_f, 'project_name' => $project_f, 'page' => $page]));
    }

    if ($action === 'generate_article') {
        $args = [
            'topic' => $generate_form['topic'],
            'tag' => $generate_form['tag'],
            'limit' => $generate_form['limit']
        ];
        foreach (['scope_type', 'scope_name', 'project_name'] as $field) {
            if ($generate_form[$field] !== '') {
                $args[$field] = $generate_form[$field];
            }
        }

        $output = (string) $knowledgeTools->handle('knowledge_generate_article', $args);
        $studio_message = $output;
        $studio_message_type = knowledge_admin_message_type($output);
        if ($studio_message_type !== 'error') {
            $generatedId = knowledge_admin_extract_article_id($output);
            if ($generatedId > 0) {
                set_flash('สร้าง article #'.$generatedId.' แล้ว เปิด modal เพื่อ copy หรือ AI rewrite ต่อได้');
                redirect('knowledge.php?view='.$generatedId.'&kind=article');
            }
        }
    }

    if ($action === 'rewrite_article' && !empty($_POST['article_id'])) {
        $articleId = (int) $_POST['article_id'];
        $view_id = $articleId;
        $articleRow = q1(
            $pdo,
            'SELECT id, title, content, source, tags, scope_type, scope_name, area, kind, confidence, status, source_type, project_name
         FROM knowledge WHERE id = ?',
            [$articleId]
        );
        if (!$articleRow || ($articleRow['kind'] ?? '') !== 'article') {
            $rewrite_result = [
                'type' => 'error',
                'message' => 'เลือกได้เฉพาะ knowledge ที่เป็น article เท่านั้น'
            ];
        } else {
            $rewrite = $articleAi->rewrite($rewrite_form['profile'], (string) $articleRow['content'], $rewrite_form['instructions']);
            if (!($rewrite['ok'] ?? false)) {
                $rewrite_result = [
                    'type' => 'error',
                    'message' => (string) ($rewrite['error'] ?? 'AI rewrite failed'),
                    'prompt_packet' => (string) ($rewrite['prompt_packet'] ?? '')
                ];
            } elseif (($rewrite['mode'] ?? '') === 'manual' || $rewrite_form['save_mode'] === 'preview') {
                $rewrite_result = [
                    'type' => 'success',
                    'message' => ($rewrite['mode'] ?? '') === 'manual'
                        ? 'ระบบไม่ได้เรียก API แต่เตรียม prompt packet ให้แล้ว สามารถ copy ไปใช้กับ AI client ภายนอกได้ทันที'
                        : 'นี่คือ rewritten draft แบบ preview ยังไม่ได้บันทึกลงฐานข้อมูล',
                    'content' => (string) ($rewrite['content'] ?? ''),
                    'prompt_packet' => (string) ($rewrite['prompt_packet'] ?? ''),
                    'profile' => $rewrite['profile'] ?? null
                ];
            } elseif ($rewrite_form['save_mode'] === 'new_copy') {
                $newId = knowledge_admin_insert_rewrite_copy($pdo, $articleRow, (string) ($rewrite['content'] ?? ''), (array) ($rewrite['profile'] ?? []));
                set_flash('สร้าง rewritten article copy #'.$newId.' แล้ว');
                redirect('knowledge.php?view='.$newId.'&kind=article');
            } else {
                $updatedTags = knowledge_admin_append_tags($articleRow['tags'] ?? '', ['ai-rewritten', 'ai:'.$rewrite_form['profile']]);
                knowledgeKeepRevision($pdo, 'update', 'id = ?', [$articleId]);
                exec_q(
                    $pdo,
                    'UPDATE knowledge SET content = ?, tags = ?, confidence = ?, source_type = ? WHERE id = ?',
                    [
                        (string) ($rewrite['content'] ?? ''),
                        $updatedTags,
                        'draft',
                        'generated',
                        $articleId
                    ]
                );
                set_flash('rewrite article #'.$articleId.' เรียบร้อยแล้ว');
                redirect('knowledge.php?view='.$articleId.'&kind=article');
            }
        }
    }
    }

    $hasKnowledgeLinks = knowledge_admin_table_exists($pdo, 'knowledge_links');
    $article_total = (int) ((q1($pdo, "SELECT COUNT(*) AS n FROM knowledge WHERE kind = 'article'")['n'] ?? 0));
    $configured_ai_count = count(array_filter(
    $aiProfiles,
    static fn(array $profile): bool => (bool) ($profile['configured'] ?? false) && ($profile['provider'] ?? '') !== 'manual'
    ));

    // ── View single ──────────────────────────────────────────────────────────────
    $view_row = null;
    if ($view_id) {
    $view_row = q1($pdo, 'SELECT * FROM knowledge WHERE id = ?', [$view_id]);
    }
    $view_outgoing_links = $view_row ? knowledge_admin_fetch_links($pdo, (int) $view_row['id'], 'outgoing', 10) : [];
    $view_incoming_links = $view_row ? knowledge_admin_fetch_links($pdo, (int) $view_row['id'], 'incoming', 10) : [];

    // ── Build query ──────────────────────────────────────────────────────────────
    $where = [];
    $params = [];

    if ($search !== '') {
    $where[] = 'MATCH(title, content, tags) AGAINST(? IN BOOLEAN MODE)';
    $params[] = $search.'*';
    }
    if ($tag_f !== '') {
    $where[] = 'FIND_IN_SET(?, REPLACE(tags, ", ", ","))';
    $params[] = $tag_f;
    }
    if ($source_f !== '') {
    $where[] = 'source = ?';
    $params[] = $source_f;
    }
    if ($scope_type_f !== '') {
    $where[] = 'scope_type = ?';
    $params[] = $scope_type_f;
    }
    if ($scope_name_f !== '') {
    $where[] = 'scope_name = ?';
    $params[] = $scope_name_f;
    }
    if ($area_f !== '') {
    $where[] = 'area = ?';
    $params[] = $area_f;
    }
    if ($kind_f !== '') {
    $where[] = 'kind = ?';
    $params[] = $kind_f;
    }
    if ($confidence_f !== '') {
    $where[] = 'confidence = ?';
    $params[] = $confidence_f;
    }
    if ($status_f !== '') {
    $where[] = 'status = ?';
    $params[] = $status_f;
    }
    if ($project_f !== '') {
    $where[] = 'project_name = ?';
    $params[] = $project_f;
    }

    $where_sql = $where ? 'WHERE '.implode(' AND ', $where) : '';

    $total = q1($pdo, "SELECT COUNT(*) AS n FROM knowledge $where_sql", $params)['n'];
    $pg = paginate($total, $page, $per_page, '');
    $offset = $pg['offset'];

    $order_sql = $search ? 'ORDER BY MATCH(title, content, tags) AGAINST(? IN BOOLEAN MODE) DESC' : 'ORDER BY id DESC';
    $order_params = $search ? [$search.'*'] : [];

    $rows = q(
    $pdo,
    "SELECT id, title, source, tags, scope_type, scope_name, area, kind, confidence, status, project_name, chunk_index, chunk_total, created_at, LEFT(content,200) AS preview
     FROM knowledge $where_sql $order_sql LIMIT $per_page OFFSET $offset",
    array_merge($params, $order_params)
    );

    // ── All tags for filter dropdown ──────────────────────────────────────────────
    $all_tags_raw = q($pdo, 'SELECT DISTINCT tags FROM knowledge WHERE tags IS NOT NULL AND tags != ""');
    $all_tags = [];
    foreach ($all_tags_raw as $r) {
    foreach (explode(',', $r['tags']) as $t) {
        $t = trim($t);
        if ($t) {
            $all_tags[$t] = true;
        }
    }
    }
    ksort($all_tags);

    // ── All sources for bulk-delete dropdown ────────────────────────────────────
    $all_sources = q($pdo, 'SELECT source, COUNT(*) AS n FROM knowledge WHERE source IS NOT NULL AND source != "" GROUP BY source ORDER BY source');
    $all_scope_types = q($pdo, 'SELECT DISTINCT scope_type FROM knowledge WHERE scope_type IS NOT NULL AND scope_type != "" ORDER BY scope_type');
    $all_scope_names = q($pdo, 'SELECT DISTINCT scope_name FROM knowledge WHERE scope_name IS NOT NULL AND scope_name != "" ORDER BY scope_name');
    $all_areas = q($pdo, 'SELECT DISTINCT area FROM knowledge WHERE area IS NOT NULL AND area != "" ORDER BY area');
    $all_kinds = q($pdo, 'SELECT DISTINCT kind FROM knowledge WHERE kind IS NOT NULL AND kind != "" ORDER BY kind');
    $all_confidences = q($pdo, 'SELECT DISTINCT confidence FROM knowledge WHERE confidence IS NOT NULL AND confidence != "" ORDER BY confidence');
    $all_statuses = q($pdo, 'SELECT DISTINCT status FROM knowledge WHERE status IS NOT NULL AND status != "" ORDER BY status');
    $all_projects = q($pdo, 'SELECT DISTINCT project_name FROM knowledge WHERE project_name IS NOT NULL AND project_name != "" ORDER BY project_name');

    $base_url = 'knowledge.php?'.http_build_query(array_filter(['q' => $search, 'tag' => $tag_f, 'source' => $source_f, 'scope_type' => $scope_type_f, 'scope_name' => $scope_name_f, 'area' => $area_f, 'kind' => $kind_f, 'confidence' => $confidence_f, 'status' => $status_f, 'project_name' => $project_f]));

    layout_head('Knowledge', 'knowledge.php');
?>
<div class="container">
  <div class="page-title">🧠 Knowledge Base
    <span class="badge badge-gray" style="font-size:14px"><?php echo number_format($total);?> entries</span>
    <span class="badge badge-blue" style="font-size:14px"><?php echo number_format($article_total);?> articles</span>
  </div>

  <?php flash_message(); ?>

  <?php if ($studio_message !== ''): ?>
  <div class="alert <?php echo $studio_message_type === 'error' ? 'alert-error' : 'alert-success';?>"><?php echo h($studio_message);?></div>
  <?php endif; ?>

  <div class="card">
    <div class="card-header">
      <span>📝 Article Studio</span>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <span class="badge <?php echo $hasKnowledgeLinks ? 'badge-green' : 'badge-orange';?>"><?php echo $hasKnowledgeLinks ? 'knowledge graph ready' : 'run db/init.sql';?></span>
        <span class="badge badge-gray"><?php echo $configured_ai_count;?> direct AI profiles</span>
      </div>
    </div>
    <div class="card-body">
      <div style="display:grid;grid-template-columns:minmax(0,2fr) minmax(280px,1fr);gap:20px">
        <div>
          <div style="font-size:13px;color:var(--text-2);margin-bottom:12px">สร้างบทความจาก knowledge graph โดยตรงได้เลย ไม่จำเป็นต้องใช้ AI เพิ่ม ระบบจะดึง seed nodes + backlinks มาประกอบเป็น Markdown article แล้วบันทึกเข้า KB เป็น kind=article</div>
          <form method="post">
            <?php echo csrf_field();?>
            <input type="hidden" name="action" value="generate_article">
            <div class="form-row">
              <label for="article-topic">Topic</label>
              <input id="article-topic" type="text" name="article_topic" placeholder="เช่น async, auth flow" value="<?php echo h($generate_form['topic']);?>">
              <label for="article-tag">Tag</label>
              <input id="article-tag" type="text" name="article_tag" placeholder="เช่น architecture" value="<?php echo h($generate_form['tag']);?>">
            </div>
            <div class="form-row">
              <label for="article-scope-type">Scope type</label>
              <select id="article-scope-type" name="article_scope_type">
                <option value="">— optional —</option>
                <?php foreach ($all_scope_types as $row): ?>
                <option value="<?php echo h($row['scope_type']);?>" <?php echo $generate_form['scope_type'] === $row['scope_type'] ? 'selected' : '';?>><?php echo h($row['scope_type']);?></option>
                <?php endforeach; ?>
              </select>
              <label for="article-scope-name">Scope name</label>
              <select id="article-scope-name" name="article_scope_name">
                <option value="">— optional —</option>
                <?php foreach ($all_scope_names as $row): ?>
                <option value="<?php echo h($row['scope_name']);?>" <?php echo $generate_form['scope_name'] === $row['scope_name'] ? 'selected' : '';?>><?php echo h($row['scope_name']);?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-row">
              <label for="article-project">Project</label>
              <select id="article-project" name="article_project_name">
                <option value="">— optional —</option>
                <?php foreach ($all_projects as $row): ?>
                <option value="<?php echo h($row['project_name']);?>" <?php echo $generate_form['project_name'] === $row['project_name'] ? 'selected' : '';?>><?php echo h($row['project_name']);?></option>
                <?php endforeach; ?>
              </select>
              <label for="article-limit">Seed limit</label>
              <select id="article-limit" name="article_limit">
                <?php for ($limit = 2; $limit <= 12; $limit++): ?>
                <option value="<?php echo $limit;?>" <?php echo $generate_form['limit'] === $limit ? 'selected' : '';?>><?php echo $limit;?></option>
                <?php endfor; ?>
              </select>
            </div>
            <div class="form-row" style="margin-bottom:0">
              <button class="btn btn-primary" type="submit" <?php echo $hasKnowledgeLinks ? '' : 'disabled';?>>📝 Generate article</button>
              <a href="knowledge.php?kind=article" class="btn btn-ghost">ดู articles ทั้งหมด</a>
              <span class="muted">Generate เสร็จแล้วระบบจะเปิด article modal ให้ทันที เพื่อ copy Markdown หรือสั่ง AI rewrite ต่อได้</span>
            </div>
          </form>
        </div>
        <div class="stack">
          <div>
            <strong style="display:block;margin-bottom:8px">Workflow</strong>
            <div class="muted">1. Generate deterministic draft จาก topic/tag</div>
            <div class="muted">2. ตรวจ source nodes และ backlinks ใน modal</div>
            <div class="muted">3. ถ้าต้องการ polish เพิ่ม ค่อยเลือก AI profile แล้ว rewrite</div>
          </div>
          <div>
            <strong style="display:block;margin-bottom:8px">AI Profiles</strong>
            <div class="kv-list">
              <?php foreach ($aiProfiles as $profile): ?>
              <div class="kv-row" style="align-items:flex-start">
                <div>
                  <strong><?php echo h($profile['label']);?></strong>
                  <div class="muted"><?php echo h($profile['provider']);?><?php echo !empty($profile['model']) ? ' · '.h($profile['model']) : '';?></div>
                  <?php if (!empty($profile['notes'])): ?><div class="muted"><?php echo h($profile['notes']);?></div><?php endif; ?>
                </div>
                <div style="display:flex;gap:6px;flex-wrap:wrap;justify-content:flex-end">
                  <?php if (!empty($profile['free_tier'])): ?><span class="badge badge-blue">free-friendly</span><?php endif; ?>
                  <span class="badge <?php echo !empty($profile['configured']) ? 'badge-green' : 'badge-orange';?>"><?php echo !empty($profile['configured']) ? 'ready' : 'needs setup';?></span>
                </div>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- ฟอร์มลบตาม source ต้องอยู่นอก filter bar เพราะ HTML ซ้อนฟอร์มไม่ได้ -->
  <form method="post" id="delete-source-form" onsubmit="return confirm('ลบทุก entry จาก source นี้?')">
    <?php echo csrf_field();?>
    <input type="hidden" name="action" value="delete_source">
  </form>

  <!-- filter bar -->
  <form method="get" class="card" style="margin-bottom:20px">
    <div class="card-body" style="padding:14px 20px">
      <div class="form-row" style="margin-bottom:0">
        <input type="search" name="q" placeholder="ค้นหา full-text…" value="<?php echo h($search);?>">
        <select name="tag">
          <option value="">— Tag ทั้งหมด —</option>
          <?php foreach ($all_tags as $t => $_): ?>
          <option value="<?php echo h($t);?>" <?php echo $tag_f === $t ? 'selected' : '';?>><?php echo h($t);?></option>
          <?php endforeach; ?>
        </select>
        <select name="scope_type">
          <option value="">— Scope type —</option>
          <?php foreach ($all_scope_types as $row): ?>
          <option value="<?php echo h($row['scope_type']);?>" <?php echo $scope_type_f === $row['scope_type'] ? 'selected' : '';?>><?php echo h($row['scope_type']);?></option>
          <?php endforeach; ?>
        </select>
        <select name="scope_name">
          <option value="">— Scope name —</option>
          <?php foreach ($all_scope_names as $row): ?>
          <option value="<?php echo h($row['scope_name']);?>" <?php echo $scope_name_f === $row['scope_name'] ? 'selected' : '';?>><?php echo h($row['scope_name']);?></option>
          <?php endforeach; ?>
        </select>
        <select name="area">
          <option value="">— Area —</option>
          <?php foreach ($all_areas as $row): ?>
          <option value="<?php echo h($row['area']);?>" <?php echo $area_f === $row['area'] ? 'selected' : '';?>><?php echo h($row['area']);?></option>
          <?php endforeach; ?>
        </select>
        <select name="kind">
          <option value="">— Kind —</option>
          <?php foreach ($all_kinds as $row): ?>
          <option value="<?php echo h($row['kind']);?>" <?php echo $kind_f === $row['kind'] ? 'selected' : '';?>><?php echo h($row['kind']);?></option>
          <?php endforeach; ?>
        </select>
        <select name="confidence">
          <option value="">— Confidence —</option>
          <?php foreach ($all_confidences as $row): ?>
          <option value="<?php echo h($row['confidence']);?>" <?php echo $confidence_f === $row['confidence'] ? 'selected' : '';?>><?php echo h($row['confidence']);?></option>
          <?php endforeach; ?>
        </select>
        <select name="status">
          <option value="">— Status —</option>
          <?php foreach ($all_statuses as $row): ?>
          <option value="<?php echo h($row['status']);?>" <?php echo $status_f === $row['status'] ? 'selected' : '';?>><?php echo h($row['status']);?></option>
          <?php endforeach; ?>
        </select>
        <select name="project_name">
          <option value="">— Project —</option>
          <?php foreach ($all_projects as $row): ?>
          <option value="<?php echo h($row['project_name']);?>" <?php echo $project_f === $row['project_name'] ? 'selected' : '';?>><?php echo h($row['project_name']);?></option>
          <?php endforeach; ?>
        </select>
        <?php if ($source_f): ?>
          <span class="badge badge-orange" style="padding:6px 10px">
            Source: <?php echo h(basename($source_f));?>
            <a href="knowledge.php" style="color:inherit;margin-left:4px">✕</a>
          </span>
          <input type="hidden" name="source" value="<?php echo h($source_f);?>">
        <?php endif; ?>
        <button class="btn btn-primary" type="submit">🔍 ค้นหา</button>
        <a href="knowledge.php?kind=article" class="btn btn-ghost">📝 Articles</a>
        <?php if ($search || $tag_f || $source_f || $scope_type_f || $scope_name_f || $area_f || $kind_f || $confidence_f || $status_f || $project_f): ?>
          <a href="knowledge.php" class="btn btn-ghost">✕ ล้าง</a>
        <?php endif; ?>

        <div style="margin-left:auto;display:flex;gap:8px">
          <!-- bulk delete by source -->
          <select name="source" form="delete-source-form" required style="max-width:240px">
            <option value="">— Bulk delete by source —</option>
            <?php foreach ($all_sources as $s): ?>
            <option value="<?php echo h($s['source']);?>"><?php echo h(basename($s['source']));?> (<?php echo $s['n'];?>)</option>
            <?php endforeach; ?>
          </select>
          <button class="btn btn-danger btn-sm" type="submit" form="delete-source-form">🗑 Delete source</button>
        </div>
      </div>
    </div>
  </form>

  <!-- bulk action bar (hidden until checkbox checked) -->
  <!-- ปิดฟอร์มก่อนตาราง เพราะแต่ละแถวมีฟอร์มของตัวเองและ HTML ซ้อนฟอร์มไม่ได้ · checkbox ผูกด้วย form="bulk-form" -->
  <form method="post" id="bulk-form">
    <?php echo csrf_field();?>
    <input type="hidden" name="action" value="bulk_delete">
    <div id="bulk-bar" style="display:none;background:#fff4e5;border:1px solid #ffd591;border-radius:6px;padding:10px 16px;margin-bottom:12px;align-items:center;gap:12px">
      <span>เลือก <strong id="bulk-count">0</strong> รายการ</span>
      <button class="btn btn-danger btn-sm" type="submit" onclick="return confirm('ลบรายการที่เลือกทั้งหมด?')">🗑 ลบที่เลือก</button>
      <button type="button" class="btn btn-ghost btn-sm" onclick="const all=document.querySelector('input[name=all]');all.checked=false;toggleAll(all)">ยกเลิก</button>
    </div>
  </form>

    <!-- table -->
    <div class="card">
      <div class="card-header">
        รายการ
        <div class="pagination"><?php render_pagination($pg['page'], $pg['pages'], $base_url); ?></div>
      </div>
      <table class="tbl">
        <thead>
          <tr>
            <th><input type="checkbox" name="all" onchange="toggleAll(this)"></th>
            <th>ID</th>
            <th>Title</th>
            <th>Scope</th>
            <th>Area</th>
            <th>Kind</th>
            <th>Status</th>
            <th>Source</th>
            <th>Tags / Confidence</th>
            <th>Chunk</th>
            <th>Date</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
        <tr>
          <td><input type="checkbox" name="ids[]" form="bulk-form" value="<?php echo $r['id'];?>"></td>
          <td class="mono"><?php echo $r['id'];?></td>
          <td style="max-width:280px">
            <a href="knowledge.php?view=<?php echo $r['id'];?>&<?php echo http_build_query(['q'=>$search,'tag'=>$tag_f,'source'=>$source_f,'page'=>$page]);?>"
               style="font-weight:500"><?php echo h($r['title']);?></a>
            <div style="font-size:11px;color:#999;margin-top:2px"><?php echo h(mb_substr($r['preview'], 0, 80));?>…</div>
          </td>
          <td style="white-space:nowrap">
            <div><span class="badge badge-gray"><?php echo h($r['scope_type'] ?: '—');?></span></div>
            <div class="muted" style="margin-top:4px"><?php echo h($r['scope_name'] ?: '—');?></div>
            <?php if ($r['project_name']): ?><div class="muted"><?php echo h($r['project_name']);?></div><?php endif; ?>
          </td>
          <td><span class="badge badge-blue"><?php echo h($r['area'] ?: '—');?></span></td>
          <td><span class="badge <?php echo $r['kind'] === 'article' ? 'badge-green' : 'badge-purple';?>"><?php echo h($r['kind'] ?: '—');?></span></td>
          <td>
            <span class="badge <?php echo $r['status'] === 'deprecated' ? 'badge-red' : ($r['status'] === 'active' ? 'badge-green' : 'badge-orange');?>">
              <?php echo h($r['status'] ?: '—');?>
            </span>
          </td>
          <td class="mono trunc" style="max-width:200px;font-size:11px">
            <?php if ($r['source']): ?>
            <a href="knowledge.php?source=<?php echo urlencode($r['source']);?>" title="<?php echo h($r['source']);?>">
              <?php echo h(basename($r['source']));?>
            </a>
            <?php endif; ?>
          </td>
          <td style="white-space:nowrap">
            <?php foreach (array_filter(array_map('trim', explode(',', $r['tags'] ?? ''))) as $t): ?>
            <a href="knowledge.php?tag=<?php echo urlencode($t);?>"><span class="badge badge-blue"><?php echo h($t);?></span></a>
            <?php endforeach; ?>
            <div style="margin-top:6px"><span class="badge badge-orange"><?php echo h($r['confidence'] ?: '—');?></span></div>
          </td>
          <td class="mono" style="font-size:12px">
            <?php if ($r['chunk_total'] > 1): ?>
            <span class="badge badge-gray"><?php echo $r['chunk_index'];?>/<?php echo $r['chunk_total'];?></span>
            <?php else: ?><span style="color:#ccc">—</span><?php endif; ?>
          </td>
          <td style="font-size:11px;color:#999;white-space:nowrap"><?php echo substr($r['created_at'], 0, 10);?></td>
          <td>
            <?php if ($r['status'] !== 'deprecated'): ?>
            <form method="post" style="display:inline">
              <?php echo csrf_field();?>
              <input type="hidden" name="action" value="deprecate">
              <input type="hidden" name="id" value="<?php echo $r['id'];?>">
              <button class="btn btn-ghost btn-sm" type="submit" onclick="return confirm('เปลี่ยนสถานะ #<?php echo $r['id'];?> เป็น deprecated?')">⏬</button>
            </form>
            <?php endif; ?>
            <form method="post" style="display:inline">
              <?php echo csrf_field();?>
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?php echo $r['id'];?>">
              <button class="btn btn-danger btn-sm" type="submit"
                onclick="return confirm('ลบ #<?php echo $r['id'];?>?')">🗑</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?>
        <tr><td colspan="12" style="text-align:center;color:#aaa;padding:32px">ไม่พบข้อมูล</td></tr>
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
  <div class="modal" style="max-width:920px;width:min(96vw,920px)">
    <h2><?php echo h($view_row['title']);?></h2>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;font-size:12px;color:#888">
      <span>ID: <strong><?php echo $view_row['id'];?></strong></span>
      <?php if ($view_row['source']): ?><span>Source: <code><?php echo h($view_row['source']);?></code></span><?php endif; ?>
      <?php if ($view_row['chunk_total'] > 1): ?><span class="badge badge-gray">Chunk <?php echo $view_row['chunk_index'];?>/<?php echo $view_row['chunk_total'];?></span><?php endif; ?>
      <?php if ($view_row['tags']): ?><span>Tags: <?php echo h($view_row['tags']);?></span><?php endif; ?>
      <?php if ($view_row['scope_type']): ?><span class="badge badge-gray"><?php echo h($view_row['scope_type']);?></span><?php endif; ?>
      <?php if ($view_row['scope_name']): ?><span class="badge badge-blue"><?php echo h($view_row['scope_name']);?></span><?php endif; ?>
      <?php if ($view_row['area']): ?><span class="badge badge-blue"><?php echo h($view_row['area']);?></span><?php endif; ?>
      <?php if ($view_row['kind']): ?><span class="badge <?php echo $view_row['kind'] === 'article' ? 'badge-green' : 'badge-purple';?>"><?php echo h($view_row['kind']);?></span><?php endif; ?>
      <?php if ($view_row['confidence']): ?><span class="badge badge-orange"><?php echo h($view_row['confidence']);?></span><?php endif; ?>
      <?php if ($view_row['status']): ?><span class="badge <?php echo $view_row['status'] === 'deprecated' ? 'badge-red' : 'badge-green';?>"><?php echo h($view_row['status']);?></span><?php endif; ?>
    </div>

    <div class="form-row" style="justify-content:space-between;margin-bottom:12px">
      <span class="muted">Markdown content พร้อมใช้งานต่อได้ทันทีจาก modal นี้</span>
      <button type="button" class="btn btn-ghost btn-sm" onclick="copyElementText('knowledge-content-<?php echo $view_row['id'];?>', this)">Copy Markdown</button>
    </div>

    <?php if ($view_row['kind'] === 'article'): ?>
    <div class="card" style="margin-bottom:16px">
      <div class="card-header">✨ AI Rewrite</div>
      <div class="card-body">
        <div class="muted" style="margin-bottom:12px">AI เป็น optional เท่านั้น: draft จาก graph ใช้งานได้เลย ถ้าต้องการให้สำนวนลื่นขึ้นหรือจัดโครงสร้างใหม่ค่อยเลือก profile แล้ว rewrite</div>
        <form method="post">
          <?php echo csrf_field();?>
          <input type="hidden" name="action" value="rewrite_article">
          <input type="hidden" name="article_id" value="<?php echo $view_row['id'];?>">
          <div class="form-row">
            <label for="ai-profile">Profile</label>
            <select id="ai-profile" name="ai_profile">
              <?php foreach ($aiProfiles as $profile): ?>
              <option value="<?php echo h($profile['key']);?>" <?php echo $rewrite_form['profile'] === $profile['key'] ? 'selected' : '';?>><?php echo h($profile['label']);?><?php echo !empty($profile['configured']) ? '' : ' (needs setup)';?></option>
              <?php endforeach; ?>
            </select>
            <label for="rewrite-save-mode">Save mode</label>
            <select id="rewrite-save-mode" name="rewrite_save_mode">
              <option value="replace" <?php echo $rewrite_form['save_mode'] === 'replace' ? 'selected' : '';?>>replace current article</option>
              <option value="new_copy" <?php echo $rewrite_form['save_mode'] === 'new_copy' ? 'selected' : '';?>>save as new copy</option>
              <option value="preview" <?php echo $rewrite_form['save_mode'] === 'preview' ? 'selected' : '';?>>preview only</option>
            </select>
          </div>
          <div style="margin-bottom:12px">
            <label for="ai-instructions" style="display:block;font-size:13px;color:var(--text-2);margin-bottom:6px">Extra instructions</label>
            <textarea id="ai-instructions" name="ai_instructions" placeholder="เช่น rewrite เป็นภาษาไทยทางการ, ทำให้อ่านง่ายขึ้น, คง wikilinks และ source nodes ไว้"><?php echo h($rewrite_form['instructions']);?></textarea>
          </div>
          <div class="form-row" style="margin-bottom:0">
            <button class="btn btn-primary" type="submit">✨ Rewrite article</button>
            <span class="muted">เลือก Manual Prompt Pack ถ้าต้องการ prompt สำหรับเอาไปใช้กับ AI ฟรีผ่านเว็บหรือ client ภายนอก</span>
          </div>
        </form>

        <?php if ($rewrite_result): ?>
        <div class="alert <?php echo $rewrite_result['type'] === 'error' ? 'alert-error' : 'alert-success';?>" style="margin-top:16px"><?php echo h($rewrite_result['message']);?></div>
        <?php if (!empty($rewrite_result['content'])): ?>
        <div class="form-row" style="justify-content:flex-end;margin-bottom:8px">
          <button type="button" class="btn btn-ghost btn-sm" onclick="copyElementText('rewrite-preview', this)">Copy rewritten draft</button>
        </div>
        <pre class="pre-block" id="rewrite-preview"><?php echo h($rewrite_result['content']);?></pre>
        <?php endif; ?>
        <?php if (!empty($rewrite_result['prompt_packet'])): ?>
        <div class="form-row" style="justify-content:flex-end;margin:10px 0 8px">
          <button type="button" class="btn btn-ghost btn-sm" onclick="copyElementText('rewrite-prompt-packet', this)">Copy prompt packet</button>
        </div>
        <pre class="pre-block" id="rewrite-prompt-packet"><?php echo h($rewrite_result['prompt_packet']);?></pre>
        <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($hasKnowledgeLinks): ?>
    <div class="card" style="margin-bottom:16px">
      <div class="card-header">🔗 Knowledge Graph</div>
      <div class="card-body" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px">
        <div>
          <strong style="display:block;margin-bottom:8px">Outgoing links</strong>
          <?php if (empty($view_outgoing_links)): ?>
          <div class="muted">ไม่มี outgoing links</div>
          <?php else: ?>
          <div class="stack">
            <?php foreach ($view_outgoing_links as $link): ?>
            <div>
              <span class="badge badge-gray"><?php echo h($link['relation_type']);?></span>
              <a href="knowledge.php?view=<?php echo $link['id'];?>"><?php echo h($link['title']);?></a>
              <div class="muted"><?php echo h($link['kind']);?> · <?php echo h($link['scope_type']);?>:<?php echo h($link['scope_name']);?><?php echo !empty($link['area']) ? ' · '.h($link['area']) : '';?></div>
            </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
        </div>
        <div>
          <strong style="display:block;margin-bottom:8px">Backlinks</strong>
          <?php if (empty($view_incoming_links)): ?>
          <div class="muted">ยังไม่มี backlinks</div>
          <?php else: ?>
          <div class="stack">
            <?php foreach ($view_incoming_links as $link): ?>
            <div>
              <span class="badge badge-gray"><?php echo h($link['relation_type']);?></span>
              <a href="knowledge.php?view=<?php echo $link['id'];?>"><?php echo h($link['title']);?></a>
              <div class="muted"><?php echo h($link['kind']);?> · <?php echo h($link['scope_type']);?>:<?php echo h($link['scope_name']);?><?php echo !empty($link['area']) ? ' · '.h($link['area']) : '';?></div>
            </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <pre class="pre-block" id="knowledge-content-<?php echo $view_row['id'];?>"><?php echo h($view_row['content']);?></pre>
    <div class="modal-footer">
      <form method="post" style="display:inline">
        <?php echo csrf_field();?>
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="id" value="<?php echo $view_row['id'];?>">
        <button class="btn btn-danger" type="submit" onclick="return confirm('ลบ entry นี้?')">🗑 ลบ</button>
      </form>
      <button class="btn btn-ghost" onclick="closeModal('view-modal')">ปิด</button>
    </div>
  </div>
</div>
<?php endif; ?>

<script>
function copyElementText(id, button) {
  const element = document.getElementById(id);
  if (!element) {
    return;
  }
  const original = button ? button.textContent : '';
  navigator.clipboard.writeText(element.textContent).then(() => {
    if (!button) {
      return;
    }
    button.textContent = 'Copied';
    setTimeout(() => { button.textContent = original; }, 1600);
  });
}
</script>

<?php layout_foot(); ?>
