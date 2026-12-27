<?php
/**
 * Admin — Web Import UI
 * เรียก ImporterTools โดยตรงโดยไม่ต้องผ่าน MCP stdio
 */
declare (strict_types = 1);
require __DIR__.'/_db.php';
require __DIR__.'/_layout.php';
require __DIR__.'/../tools/importer.php';
require __DIR__.'/import_framework_refs.php';

$cfg = require __DIR__.'/../config.php';
$importer = new ImporterTools($pdo, $cfg);

$result = null;
$error = null;
$mode = $_POST['mode'] ?? 'directory'; // 'file' | 'directory'
$importProfile = trim($_POST['import_profile'] ?? '');
$dryRun = isset($_POST['dry_run']);

$uiProfiles = [
    'kotchasan-docs' => 'Kotchasan docs',
    'kotchasan-core' => 'Kotchasan core source',
    'nowjs-source' => 'Now.js source',
    'nowjs-docs' => 'Now.js docs',
    'kotchasan' => 'All Kotchasan jobs',
    'nowjs' => 'All Now.js jobs'
];

// ── Handle POST ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $importProfile !== '') {
    $jobs = getFrameworkImportJobs();
    $jobs = filterJobsByProfiles($jobs, [$importProfile]);

    if (empty($jobs)) {
        $error = 'ไม่พบ job สำหรับ profile ที่เลือก';
    } else {
        $messages = [];
        foreach ($jobs as $job) {
            $messages[] = "Importing {$job['scope_name']} from {$job['path']}...";
            $sources = scanImportSources(
                $job['path'],
                $job['pattern'] ?? null,
                $job['recursive'] ?? true
            );

            if ($dryRun) {
                $messages[] = '🧪 Dry run: handler='.(is_dir($job['path']) ? 'import_directory' : 'import_file').', matched_sources='.count($sources);
                $messages[] = '';
                continue;
            }

            // ตรวจก่อนลบ ไม่อย่างนั้นความรู้เดิมหายโดยไม่มีของใหม่มาแทน
            if (($denied = $importer->guardPath($job['path'])) !== null) {
                $messages[] = $denied;
                $messages[] = '';
                continue;
            }

            $deleted = deleteByJobSource($pdo, $job);
            if ($deleted > 0) {
                $messages[] = "♻️  Refreshed $deleted existing chunk(s) for source set";
            }

            $handler = is_dir($job['path']) ? 'import_directory' : 'import_file';
            $messages[] = $importer->handle($handler, $job);
            $messages[] = '';
        }

        $messages[] = $dryRun ? 'Framework profile dry run completed.' : 'Framework profile import completed.';
        $result = implode("\n", $messages);
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['path'])) {
    $path = trim($_POST['path']);
    $tags = trim($_POST['tags'] ?? '');
    $pattern = trim($_POST['pattern'] ?? '');
    $recursive = isset($_POST['recursive']);

    try {
        if ($mode === 'file') {
            $result = $importer->handle('import_file', [
                'path' => $path,
                'tags' => $tags ?: null
            ]);
        } else {
            $result = $importer->handle('import_directory', [
                'path' => $path,
                'tags' => $tags ?: null,
                'pattern' => $pattern ?: null,
                'recursive' => $recursive
            ]);
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

// ── Recent imports ───────────────────────────────────────────────────────────
$recent_sources = q($pdo,
    'SELECT source, COUNT(*) AS chunks, MAX(updated_at) AS imported_at
     FROM knowledge
     WHERE source IS NOT NULL AND source != ""
     GROUP BY source
     ORDER BY imported_at DESC
     LIMIT 15'
);

$kb_total = q1($pdo, 'SELECT COUNT(*) AS n FROM knowledge')['n'];

layout_head('Import', 'import.php');
?>
<div class="container">
  <div class="page-title">📥 Web Import
    <span class="badge badge-gray" style="font-size:14px"><?= number_format($kb_total) ;?> entries ใน KB</span>
  </div>

  <?php flash_message(); ?>

  <div style="display:grid;grid-template-columns:1fr 380px;gap:24px;align-items:start">

    <!-- form -->
    <div>
      <div class="card">
        <div class="card-header">นำเข้าไฟล์ / โฟลเดอร์ / framework profile</div>
        <div class="card-body">

          <div class="card" style="margin-bottom:18px">
            <div class="card-header">⚡ Framework Import Profiles</div>
            <div class="card-body">
              <form method="post" style="display:flex;flex-wrap:wrap;gap:12px;align-items:end">
                <?php echo csrf_field();?>
                <div>
                  <label style="display:block;font-size:12px;font-weight:600;color:var(--text-2);margin-bottom:6px;text-transform:uppercase;letter-spacing:.5px">Profile</label>
                  <select name="import_profile" required>
                    <option value="">— Select profile —</option>
                    <?php foreach ($uiProfiles as $value => $label): ?>
                    <option value="<?= h($value) ;?>" <?= $importProfile === $value ? 'selected' : '' ;?>><?= h($label) ;?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <label style="display:flex;align-items:center;gap:8px;padding-bottom:8px;font-size:13px;font-weight:500">
                  <input type="checkbox" name="dry_run" <?= $dryRun ? 'checked' : '' ;?> style="width:16px;height:16px;accent-color:var(--accent)">
                  Dry run
                </label>
                <button type="submit" class="btn btn-primary">▶ Run profile</button>
              </form>
              <div class="muted" style="margin-top:10px">profile import จะใช้ logic เดียวกับ CLI runner และ refresh source เดิมก่อน import เมื่อไม่ได้อยู่ใน dry-run</div>
            </div>
          </div>

          <!-- mode tabs -->
          <div style="display:flex;gap:0;margin-bottom:20px;border:1.5px solid var(--border);border-radius:var(--radius-s);overflow:hidden;width:fit-content">
            <button type="button" id="tab-dir" onclick="setMode('directory')"
              style="padding:8px 20px;font-size:13px;font-weight:500;border:none;cursor:pointer;
                     background:<?= ($mode!=='file')?'var(--accent)':'var(--surface)' ;?>;
                     color:<?= ($mode!=='file')?'#fff':'var(--text-2)' ;?>">
              📂 Import Directory
            </button>
            <button type="button" id="tab-file" onclick="setMode('file')"
              style="padding:8px 20px;font-size:13px;font-weight:500;border:none;cursor:pointer;
                     background:<?= ($mode==='file')?'var(--accent)':'var(--surface)' ;?>;
                     color:<?= ($mode==='file')?'#fff':'var(--text-2)' ;?>">
              📄 Import File
            </button>
          </div>

          <form method="post" id="import-form">
            <?php echo csrf_field();?>
            <input type="hidden" name="mode" id="mode-input" value="<?= h($mode) ;?>">

            <div style="margin-bottom:14px">
              <label style="display:block;font-size:12px;font-weight:600;color:var(--text-2);margin-bottom:6px;text-transform:uppercase;letter-spacing:.5px">
                Path <span id="path-hint" style="font-weight:400;text-transform:none">(absolute path ของ<?= $mode==='file' ? 'ไฟล์' : 'โฟลเดอร์' ;?>)</span>
              </label>
              <input type="text" name="path" id="path-input"
                placeholder="<?= $mode==='file' ? '/mnt/Server/htdocs/project/README.md' : '/mnt/Server/htdocs/project/docs' ;?>"
                value="<?= h($_POST['path'] ?? '') ;?>"
                style="width:100%" required>
            </div>

            <div id="dir-options" style="display:<?= $mode!=='file' ? 'block' : 'none' ;?>">
              <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-bottom:14px">
                <div>
                  <label style="display:block;font-size:12px;font-weight:600;color:var(--text-2);margin-bottom:6px;text-transform:uppercase;letter-spacing:.5px">
                    Pattern <span style="font-weight:400;text-transform:none">(optional)</span>
                  </label>
                  <input type="text" name="pattern" placeholder="*.md  หรือ  *.php" value="<?= h($_POST['pattern'] ?? '') ;?>" style="width:100%">
                </div>
                <div style="display:flex;flex-direction:column;justify-content:flex-end;padding-bottom:2px">
                  <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:13px;font-weight:500">
                    <input type="checkbox" name="recursive" <?= !isset($_POST['path']) || isset($_POST['recursive']) ? 'checked' : '' ;?>
                      style="width:16px;height:16px;accent-color:var(--accent)">
                    Recursive (scan sub-folders)
                  </label>
                </div>
              </div>
            </div>

            <div style="margin-bottom:20px">
              <label style="display:block;font-size:12px;font-weight:600;color:var(--text-2);margin-bottom:6px;text-transform:uppercase;letter-spacing:.5px">
                Tags <span style="font-weight:400;text-transform:none">(optional, comma-separated)</span>
              </label>
              <input type="text" name="tags" placeholder="docs, framework, php"
                value="<?= h($_POST['tags'] ?? '') ;?>" style="width:100%">
            </div>

            <button type="submit" class="btn btn-primary" id="submit-btn">
              📥 Start Import
            </button>
          </form>
        </div>
      </div>

      <!-- result -->
      <?php if ($error !== null): ?>
      <div class="alert alert-error">❌ <?= h($error) ;?></div>
      <?php endif; ?>

      <?php if ($result !== null): ?>
      <?php $is_err = str_starts_with($result, '❌');
$is_warn = str_starts_with($result, '⚠️'); ?>
      <div class="card">
        <div class="card-header" style="color:<?= $is_err ? 'var(--red)' : ($is_warn ? 'var(--orange)' : 'var(--green)') ;?>">
          <?= $is_err ? '❌' : ($is_warn ? '⚠️' : '✅') ;?> ผลการ Import
        </div>
        <div class="card-body">
          <pre style="white-space:pre-wrap;font-family:'JetBrains Mono',monospace;font-size:12.5px;
                      line-height:1.7;color:var(--text)"><?= h($result) ;?></pre>
        </div>
      </div>
      <?php endif; ?>
    </div>

    <!-- sidebar: recent imports + allowed extensions -->
    <div>
      <div class="card">
        <div class="card-header">🕐 Recently Imported Sources</div>
        <?php if (empty($recent_sources)): ?>
        <div class="card-body" style="color:var(--text-3);text-align:center;padding:32px">ยังไม่มีข้อมูล</div>
        <?php else: ?>
        <div style="padding:6px 0">
          <?php foreach ($recent_sources as $s): ?>
          <?php $name = basename($s['source']);
$dir = dirname($s['source']); ?>
          <div style="padding:8px 16px;border-bottom:1px solid var(--border-2);display:flex;gap:8px;align-items:flex-start">
            <div style="flex:1;min-width:0">
              <div style="font-size:12.5px;font-weight:500;color:var(--text);overflow:hidden;text-overflow:ellipsis;white-space:nowrap"
                   title="<?= h($s['source']) ;?>">
                <?= is_dir($s['source']) || !str_contains($name, '.') ? '📂 ' : '📄 ' ;?><?= h($name) ;?>
              </div>
              <div style="font-size:11px;color:var(--text-3);overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= h($dir) ;?></div>
              <div style="font-size:11px;color:var(--text-3);margin-top:2px"><?= $s['imported_at'] ;?></div>
            </div>
            <span class="badge badge-gray"><?= $s['chunks'] ;?> chunk<?= $s['chunks']>1?'s':'' ;?></span>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
      </div>

      <div class="card">
        <div class="card-header">📎 Allowed Extensions</div>
        <div class="card-body" style="display:flex;flex-wrap:wrap;gap:6px">
          <?php foreach ($cfg['allowed_extensions'] as $ext): ?>
          <span class="badge badge-blue">.<?= h($ext) ;?></span>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="card">
        <div class="card-header">⚙️ Chunk Settings</div>
        <div class="card-body" style="display:flex;flex-direction:column;gap:10px">
          <div style="display:flex;justify-content:space-between;align-items:center">
            <span style="font-size:13px;color:var(--text-2)">Chunk size</span>
            <span class="badge badge-orange"><?= number_format($cfg['chunk_size']) ;?> chars</span>
          </div>
          <div style="display:flex;justify-content:space-between;align-items:center">
            <span style="font-size:13px;color:var(--text-2)">Chunk overlap</span>
            <span class="badge badge-gray"><?= number_format($cfg['chunk_overlap']) ;?> chars</span>
          </div>
          <div style="font-size:11.5px;color:var(--text-3);border-top:1px solid var(--border-2);padding-top:10px">
            ไฟล์ที่ใหญ่กว่า <?= number_format($cfg['chunk_size']) ;?> ตัวอักษรจะถูกแบ่งเป็นหลาย chunk อัตโนมัติ
          </div>
        </div>
      </div>

      <div class="card">
        <div class="card-header">🧭 Available Profiles</div>
        <div class="card-body" style="display:flex;flex-wrap:wrap;gap:8px">
          <?php foreach ($uiProfiles as $value => $label): ?>
          <span class="badge badge-purple" title="<?= h($value) ;?>"><?= h($label) ;?></span>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
function setMode(m) {
  document.getElementById('mode-input').value = m;
  const isFile = m === 'file';
  document.getElementById('dir-options').style.display = isFile ? 'none' : 'block';
  document.getElementById('path-hint').textContent = isFile ? '(absolute path ของไฟล์)' : '(absolute path ของโฟลเดอร์)';
  document.getElementById('path-input').placeholder = isFile
    ? '/mnt/Server/htdocs/project/README.md'
    : '/mnt/Server/htdocs/project/docs';

  document.getElementById('tab-file').style.background = isFile ? 'var(--accent)' : 'var(--surface)';
  document.getElementById('tab-file').style.color      = isFile ? '#fff' : 'var(--text-2)';
  document.getElementById('tab-dir').style.background  = !isFile ? 'var(--accent)' : 'var(--surface)';
  document.getElementById('tab-dir').style.color       = !isFile ? '#fff' : 'var(--text-2)';
}

document.getElementById('import-form').addEventListener('submit', function() {
  const btn = document.getElementById('submit-btn');
  btn.disabled = true;
  btn.textContent = '⏳ Importing…';
});
</script>

<?php layout_foot(); ?>
