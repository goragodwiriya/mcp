<?php
/**
 * Admin — Database explorer (read-only via db_tools profiles)
 */
declare (strict_types = 1);

require __DIR__.'/_db.php';
require __DIR__.'/_layout.php';
require_once __DIR__.'/../tools/database.php';

$dbTools = new DatabaseTools($cfg);

$profilesResponse = null;
$profiles = [];
$schemas = [];
$profileWarnings = [];
$selectedProfile = trim((string) ($_REQUEST['profile'] ?? ''));
$selectedSchema = trim((string) ($_REQUEST['schema'] ?? ''));
$selectedTable = trim((string) ($_REQUEST['table'] ?? ''));
$sqlInput = trim((string) ($_POST['query'] ?? ''));
$queryLimit = trim((string) ($_POST['limit'] ?? ''));
$queryMode = trim((string) ($_POST['query_mode'] ?? 'query'));
$pageError = null;
$tablesData = null;
$tableDetail = null;
$queryResult = null;

try {
    $profilesResponse = $dbTools->handle('db_list_profiles', []);
    if (is_array($profilesResponse)) {
        $profiles = $profilesResponse['profiles'] ?? [];
        $profileWarnings = $profilesResponse['warnings'] ?? [];
    }
} catch (Throwable $e) {
    $pageError = $e->getMessage();
}

if ($selectedProfile === '' && !empty($profiles)) {
    $selectedProfile = (string) $profiles[0]['name'];
}

$activeProfile = null;
foreach ($profiles as $profile) {
    if (($profile['name'] ?? null) === $selectedProfile) {
        $activeProfile = $profile;
        break;
    }
}

if ($activeProfile && $selectedSchema === '') {
    try {
        $schemasResponse = $dbTools->handle('db_list_schemas', ['profile' => $selectedProfile]);
        if (is_array($schemasResponse)) {
            $schemas = array_map(
                static fn(array $row): string => (string) ($row['name'] ?? ''),
                $schemasResponse['schemas'] ?? []
            );
        }
    } catch (Throwable $e) {
        $pageError = $e->getMessage();
    }

    $selectedSchema = (string) ($schemas[0] ?? $activeProfile['database'] ?? '');
} elseif ($activeProfile) {
    try {
        $schemasResponse = $dbTools->handle('db_list_schemas', ['profile' => $selectedProfile]);
        if (is_array($schemasResponse)) {
            $schemas = array_map(
                static fn(array $row): string => (string) ($row['name'] ?? ''),
                $schemasResponse['schemas'] ?? []
            );
        }
    } catch (Throwable $e) {
        $pageError = $e->getMessage();
    }
}

if ($activeProfile) {
    try {
        $tableArgs = ['profile' => $selectedProfile];
        if ($selectedSchema !== '') {
            $tableArgs['schema'] = $selectedSchema;
        }
        $tablesData = $dbTools->handle('db_list_tables', $tableArgs);
    } catch (Throwable $e) {
        $pageError = $e->getMessage();
    }

    if ($selectedTable !== '') {
        try {
            $describeArgs = ['profile' => $selectedProfile, 'table' => $selectedTable];
            if ($selectedSchema !== '') {
                $describeArgs['schema'] = $selectedSchema;
            }
            $tableDetail = $dbTools->handle('db_describe_table', $describeArgs);
        } catch (Throwable $e) {
            $pageError = $e->getMessage();
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $activeProfile && $sqlInput !== '') {
    try {
        if ($queryMode === 'explain') {
            $queryResult = $dbTools->handle('db_explain', [
                'profile' => $selectedProfile,
                'schema' => $selectedSchema,
                'query' => $sqlInput
            ]);
        } else {
            $queryArgs = [
                'profile' => $selectedProfile,
                'schema' => $selectedSchema,
                'query' => $sqlInput
            ];
            if ($queryLimit !== '') {
                $queryArgs['limit'] = (int) $queryLimit;
            }
            $queryResult = $dbTools->handle('db_query', $queryArgs);
        }
    } catch (Throwable $e) {
        $pageError = $e->getMessage();
    }
}

function render_assoc_table(array $rows, array $columns = []): void
{
    if (empty($rows)) {
        echo '<div class="empty-state">ไม่มีข้อมูล</div>';
        return;
    }

    if (empty($columns)) {
        $columns = array_keys($rows[0]);
    }

    echo '<div style="overflow:auto"><table class="tbl"><thead><tr>';
    foreach ($columns as $column) {
        echo '<th>'.h((string) $column).'</th>';
    }
    echo '</tr></thead><tbody>';

    foreach ($rows as $row) {
        echo '<tr>';
        foreach ($columns as $column) {
            $value = $row[$column] ?? null;
            echo '<td>';
            if (is_scalar($value) || $value === null) {
                echo h((string) ($value ?? ''));
            } else {
                echo '<span class="mono">'.h(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)).'</span>';
            }
            echo '</td>';
        }
        echo '</tr>';
    }

    echo '</tbody></table></div>';
}

layout_head('Database', 'database.php');
?>
<div class="container">
  <div class="page-title">🗄️ Database Explorer</div>

  <?php if ($pageError): ?>
  <div class="alert alert-error">❌ <?php echo h($pageError); ?></div>
  <?php endif; ?>

  <?php if (is_string($profilesResponse)): ?>
  <div class="alert alert-error"><?php echo h($profilesResponse); ?></div>
  <div class="card">
    <div class="card-header">Enable database profiles</div>
    <div class="card-body stack">
      <div class="muted">เพิ่ม `db_tools.profiles` ใน config.php แล้วใช้ DB user แบบ read-only เท่านั้น</div>
      <pre class="pre-block"><?php echo h("'db_tools' => [\n    'enabled' => true,\n    'profiles' => [\n        'all-db' => [\n            'label' => 'All Databases (readonly)',\n            'host' => 'localhost',\n            'port' => 3306,\n            'user' => 'readonly_user',\n            'pass' => 'change-me',\n            'charset' => 'utf8mb4',\n            'allow_all_databases' => true\n        ]\n    ]\n]"); ?></pre>
    </div>
  </div>
  <?php else: ?>

  <div class="stats">
    <div class="stat-card">
      <span class="label">Profiles</span>
      <span class="value"><?php echo count($profiles); ?></span>
      <span class="sub">available read-only connections</span>
    </div>
    <div class="stat-card">
      <span class="label">Active Profile</span>
      <span class="value" style="font-size:26px"><?php echo h($activeProfile['name'] ?? '—'); ?></span>
      <span class="sub"><?php echo h(($activeProfile['allow_all_databases'] ?? false) ? 'all databases enabled' : ($activeProfile['database'] ?? 'no profile selected')); ?></span>
    </div>
    <div class="stat-card">
      <span class="label">Schema</span>
      <span class="value" style="font-size:26px"><?php echo h($selectedSchema !== '' ? $selectedSchema : '—'); ?></span>
      <span class="sub"><?php echo h($selectedProfile !== '' ? count($schemas).' visible database(s)' : 'select a profile'); ?></span>
    </div>
    <div class="stat-card">
      <span class="label">Safety</span>
      <span class="value" style="font-size:24px">Read-only</span>
      <span class="sub">SELECT / SHOW / DESCRIBE / EXPLAIN only</span>
    </div>
  </div>

  <?php if ($profileWarnings): ?>
  <div class="card">
    <div class="card-header">Profile warnings</div>
    <div class="card-body">
      <?php foreach ($profileWarnings as $warning): ?>
      <div class="alert alert-error" style="margin-bottom:10px"><?php echo h($warning); ?></div>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>

  <div style="display:grid;grid-template-columns:300px 1fr;gap:20px;align-items:start">
    <div class="stack">
      <div class="card">
        <div class="card-header">Profiles</div>
        <div style="padding:10px 0">
          <?php foreach ($profiles as $profile): ?>
          <?php
$isActive = ($profile['name'] ?? '') === $selectedProfile;
$label = h((string) $profile['label']);
?>
          <div style="padding:10px 16px;border-left:3px solid <?php echo $isActive ? '#6366f1' : 'transparent'; ?>;background:<?php echo $isActive ? '#eef2ff' : 'transparent'; ?>">
            <a title="<?php echo $label; ?>" href="database.php?profile=<?php echo urlencode((string) $profile['name']); ?>" style="font-weight:600;color:<?php echo $isActive ? '#4338ca' : '#111827'; ?>;display:block;text-decoration:none;text-overflow:ellipsis;white-space:nowrap;overflow:hidden">
              <?php echo $label; ?>
            </a>
            <div class="muted" style="margin-top:4px">profile: <?php echo h((string) $profile['name']); ?></div>
            <div class="muted">database: <?php echo h((string) $profile['database']); ?></div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>

      <?php if ($activeProfile): ?>
      <div class="card">
        <div class="card-header">Schemas</div>
        <div class="card-body" style="display:flex;flex-wrap:wrap;gap:8px">
          <?php foreach ($schemas as $schemaName): ?>
          <a href="database.php?profile=<?php echo urlencode($selectedProfile); ?>&schema=<?php echo urlencode((string) $schemaName); ?>" class="badge <?php echo $selectedSchema === $schemaName ? 'badge-purple' : 'badge-gray'; ?>" style="padding:7px 10px;text-decoration:none">
            <?php echo h((string) $schemaName); ?>
          </a>
          <?php endforeach; ?>
          <?php if (empty($schemas)): ?>
          <div class="empty-state" style="padding:10px 0;width:100%">ไม่มี database ที่อนุญาตให้ใช้</div>
          <?php endif; ?>
        </div>
      </div>
      <?php endif; ?>

      <div class="card">
        <div class="card-header">Safety rules</div>
        <div class="card-body kv-list">
          <div class="kv-row"><span>Allowed SQL</span><strong>SELECT / SHOW / DESCRIBE / EXPLAIN</strong></div>
          <div class="kv-row"><span>Writes</span><strong>Blocked</strong></div>
          <div class="kv-row"><span>Multiple statements</span><strong>Blocked</strong></div>
          <div class="kv-row"><span>Database scope</span><strong><?php echo !empty($activeProfile['allow_all_databases']) ? 'All non-blocked DBs' : 'Configured DB only'; ?></strong></div>
          <div class="muted">ถ้า query ไม่มี LIMIT ระบบจะเติมให้เองสำหรับ SELECT และ SHOW</div>
        </div>
      </div>
    </div>

    <div class="stack">
      <div class="card">
        <div class="card-header">Tables</div>
        <div class="card-body">
          <?php if (is_array($tablesData) && !empty($tablesData['tables'])): ?>
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px">
            <?php foreach ($tablesData['tables'] as $table): ?>
            <?php $tableName = (string) ($table['table_name'] ?? ''); ?>
            <a title="<?php echo h($tableName); ?>" href="database.php?profile=<?php echo urlencode($selectedProfile); ?>&schema=<?php echo urlencode($selectedSchema); ?>&table=<?php echo urlencode($tableName); ?>"
               class="card"
               style="margin-bottom:0;text-decoration:none;border-color:<?php echo $selectedTable === $tableName ? '#a5b4fc' : '#e5e7eb'; ?>;background:<?php echo $selectedTable === $tableName ? '#eef2ff' : '#fff'; ?>">
              <div class="card-body" style="padding:14px 16px">
                <div style="font-weight:600;color:#111827;text-overflow:ellipsis;white-space:nowrap;overflow:hidden"><?php echo h($tableName); ?></div>
                <div class="muted" style="margin-top:4px"><?php echo h((string) ($table['table_type'] ?? 'TABLE')); ?></div>
              </div>
            </a>
            <?php endforeach; ?>
          </div>
          <?php else: ?>
          <div class="empty-state">ไม่มีตารางให้แสดง</div>
          <?php endif; ?>
        </div>
      </div>

      <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;align-items:start">
        <div class="card">
          <div class="card-header">Query Console</div>
          <div class="card-body stack">
            <?php $selectedTableSql = $selectedTable !== '' ? 'SELECT * FROM `'.str_replace('`', '``', $selectedTable).'` LIMIT 20' : ''; ?>
            <form method="post" class="stack">
              <?php echo csrf_field();?>
              <input type="hidden" name="profile" value="<?php echo h($selectedProfile); ?>">
              <input type="hidden" name="schema" value="<?php echo h($selectedSchema); ?>">
              <input type="hidden" name="table" value="<?php echo h($selectedTable); ?>">
              <div class="form-row" style="margin-bottom:0">
                <label for="query_mode">Mode</label>
                <select id="query_mode" name="query_mode">
                  <option value="query" <?php echo $queryMode === 'query' ? 'selected' : ''; ?>>Run query</option>
                  <option value="explain" <?php echo $queryMode === 'explain' ? 'selected' : ''; ?>>Explain query</option>
                </select>
                <label for="limit">Limit</label>
                <input id="limit" type="text" name="limit" value="<?php echo h($queryLimit); ?>" placeholder="optional" style="width:100px">
              </div>
              <textarea name="query" placeholder="SELECT id, email FROM users ORDER BY id DESC"><?php echo h($sqlInput); ?></textarea>
              <div style="display:flex;gap:10px;flex-wrap:wrap">
                <button class="btn btn-primary" type="submit">▶ Run</button>
                <?php if ($selectedTable !== ''): ?>
                <button class="btn btn-ghost" type="button" onclick='document.querySelector("textarea[name=query]").value=<?php echo h(json_encode($selectedTableSql, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); ?>'>Use selected table</button>
                <?php endif; ?>
              </div>
            </form>
          </div>
        </div>

        <div class="card">
          <div class="card-header">Table Details</div>
          <div class="card-body">
            <?php if (is_array($tableDetail) && !empty($tableDetail['columns'])): ?>
              <?php render_assoc_table($tableDetail['columns'], ['column_name', 'data_type', 'column_type', 'is_nullable', 'column_key', 'extra']); ?>
            <?php elseif (is_string($tableDetail)): ?>
              <div class="alert alert-error"><?php echo h($tableDetail); ?></div>
            <?php else: ?>
              <div class="empty-state">เลือก table จากด้านบนเพื่อดู columns</div>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <?php if (is_array($queryResult)): ?>
      <div class="card">
        <div class="card-header">
          <?php echo $queryMode === 'explain' ? 'Execution Plan' : 'Query Result'; ?>
          <span class="muted"><?php echo h(($queryResult['execution_ms'] ?? 0).' ms'); ?></span>
        </div>
        <div class="card-body stack">
          <pre class="pre-block"><?php echo h((string) ($queryResult['sql'] ?? '')); ?></pre>

          <?php if ($queryMode === 'explain'): ?>
            <?php render_assoc_table($queryResult['plan'] ?? []); ?>
          <?php else: ?>
            <div class="kv-list">
              <div class="kv-row"><span>Rows returned</span><strong><?php echo (int) ($queryResult['row_count'] ?? 0); ?></strong></div>
              <div class="kv-row"><span>Limit</span><strong><?php echo (int) ($queryResult['limit'] ?? 0); ?></strong></div>
              <div class="kv-row"><span>Truncated</span><strong><?php echo !empty($queryResult['truncated']) ? 'yes' : 'no'; ?></strong></div>
            </div>
            <?php
$columnNames = [];
foreach (($queryResult['columns'] ?? []) as $columnMeta) {
    $columnNames[] = (string) ($columnMeta['name'] ?? '');
}
render_assoc_table($queryResult['rows'] ?? [], array_filter($columnNames));
?>
          <?php endif; ?>
        </div>
      </div>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>
</div>
<?php layout_foot(); ?>