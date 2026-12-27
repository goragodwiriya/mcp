<?php
    /**
 * Admin — shared layout functions
 */
    declare (strict_types = 1);

    require_once __DIR__.'/_guard.php';
    admin_guard();

    function ensure_admin_session_started(): void
    {
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    if (headers_sent()) {
        return;
    }

    session_start();
    }

    /**
 * @param string $title
 * @param string $active
 */
    function layout_head(string $title, string $active = ''): void
    {
    ensure_admin_session_started();

    $nav = [
        'index.php' => ['🏠', 'Dashboard'],
        'report.php' => ['📊', 'Reports'],
        'logs.php' => ['📋', 'Logs'],
      'continuity.php' => ['🔁', 'Continuity'],
        'global.php' => ['🌐', 'Global'],
        'knowledge.php' => ['🧠', 'Knowledge'],
        'snippets.php' => ['📦', 'Snippets'],
        'projects.php' => ['📁', 'Projects'],
        'database.php' => ['🗄️', 'Database'],
        'import.php' => ['📥', 'Import'],
        'health.php' => ['🩺', 'Health'],
        'setup.php' => ['⚙️', 'Setup']
    ];
    ?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo h($title); ?> — MCP Admin</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<style>
:root{
  --bg:       #f4f5f7;
  --surface:  #ffffff;
  --border:   #e5e7eb;
  --border-2: #f0f1f3;
  --text:     #111827;
  --text-2:   #6b7280;
  --text-3:   #9ca3af;

  --accent:   #6366f1;
  --accent-h: #4f46e5;
  --accent-l: #eef2ff;
  --accent-lt:#c7d2fe;

  --green:    #10b981;
  --green-l:  #d1fae5;
  --orange:   #f59e0b;
  --orange-l: #fef3c7;
  --red:      #ef4444;
  --red-l:    #fee2e2;

  --navy:     #0f172a;
  --navy-2:   #1e293b;
  --navy-3:   #334155;

  --radius:   10px;
  --radius-s: 6px;
  --shadow:   0 1px 3px rgba(0,0,0,.07), 0 1px 2px rgba(0,0,0,.04);
  --shadow-m: 0 4px 16px rgba(0,0,0,.10);
  --shadow-l: 0 12px 40px rgba(0,0,0,.16);
}

*{box-sizing:border-box;margin:0;padding:0}
body{
  font-family:'Inter',system-ui,sans-serif;
  font-size:16px;
  line-height:1.6;
  background:var(--bg);
  color:var(--text);
  -webkit-font-smoothing:antialiased;
}
a{color:var(--accent);text-decoration:none}
a:hover{color:var(--accent-h);text-decoration:underline}

/* ── Navbar ──────────────────────────────────────────────────── */
.navbar{
  background:var(--navy);
  display:flex;align-items:center;
  padding:0 24px;height:52px;
  box-shadow:0 1px 0 rgba(255,255,255,.05);
  position:sticky;top:0;z-index:50;
}
.navbar .brand{
  font-weight:700;font-size:15px;
  background:linear-gradient(135deg,#a5b4fc,#818cf8);
  -webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent;
  margin-right:28px;white-space:nowrap;letter-spacing:-.3px;
}
.navbar a{
  color:#94a3b8;
  padding:0 12px;height:52px;
  display:flex;align-items:center;gap:7px;
  font-size:13px;font-weight:500;
  border-bottom:2px solid transparent;
  transition:color .15s, border-color .15s;
}
.navbar a:hover{color:#e2e8f0;text-decoration:none;border-bottom-color:#475569}
.navbar a.active{color:#fff;border-bottom-color:var(--accent)}

/* ── Layout ──────────────────────────────────────────────────── */
.container{margin:0 auto;padding:28px 24px}
.page-title{
  font-size:21px;font-weight:700;letter-spacing:-.4px;
  margin-bottom:24px;
  display:flex;align-items:center;gap:10px;
  color:var(--text);
}

/* ── Card ────────────────────────────────────────────────────── */
.card{
  background:var(--surface);
  border-radius:var(--radius);
  border:1px solid var(--border);
  box-shadow:var(--shadow);
  margin-bottom:20px;
}
.card-header{
  padding:14px 20px;
  border-bottom:1px solid var(--border-2);
  font-weight:600;font-size:13.5px;
  display:flex;align-items:center;justify-content:space-between;gap:10px;
  color:var(--text);
}
.card-body{padding:20px}

/* ── Stats ───────────────────────────────────────────────────── */
.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:16px;margin-bottom:24px}
.stat-card{
  background:var(--surface);
  border:1px solid var(--border);
  border-radius:var(--radius);
  padding:22px 20px;
  box-shadow:var(--shadow);
  display:flex;flex-direction:column;gap:6px;
  position:relative;overflow:hidden;
}
.stat-card::before{
  content:'';position:absolute;top:0;left:0;right:0;height:3px;
  background:linear-gradient(90deg,var(--accent),#a78bfa);
  border-radius:var(--radius) var(--radius) 0 0;
}
.stat-card .label{font-size:11px;color:var(--text-2);text-transform:uppercase;letter-spacing:.8px;font-weight:600}
.stat-card .value{font-size:34px;font-weight:700;color:var(--text);letter-spacing:-1px;line-height:1}
.stat-card .sub{font-size:12px;color:var(--text-3)}

/* ── Table ───────────────────────────────────────────────────── */
.tbl{width:100%;border-collapse:collapse}
.tbl th{
  background:#fafafa;
  text-align:left;padding:10px 14px;
  font-size:11.5px;color:var(--text-2);font-weight:600;
  border-bottom:1px solid var(--border);
  white-space:nowrap;letter-spacing:.3px;text-transform:uppercase;
}
.tbl td{padding:11px 14px;border-bottom:1px solid var(--border-2);vertical-align:middle}
.tbl tr:last-child td{border-bottom:none}
.tbl tr:hover td{background:#fafbff}
.tbl td.mono{font-family:'JetBrains Mono',monospace;font-size:12px}
.tbl td.trunc{max-width:340px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}

/* ── Badge ───────────────────────────────────────────────────── */
.badge{
  display:inline-block;padding:2px 9px;
  border-radius:99px;font-size:11px;font-weight:600;white-space:nowrap;
  letter-spacing:.2px;
}
.badge-blue  {background:var(--accent-l);color:var(--accent)}
.badge-green {background:var(--green-l);color:#059669}
.badge-gray  {background:#f1f5f9;color:#475569}
.badge-orange{background:var(--orange-l);color:#d97706}
.badge-red   {background:var(--red-l);color:#dc2626}
.badge-purple{background:#ede9fe;color:#7c3aed}

.metric-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px}
.kv-list{display:flex;flex-direction:column;gap:10px}
.kv-row{display:flex;align-items:center;justify-content:space-between;gap:12px;font-size:13px}
.kv-row strong{font-weight:600;color:var(--text)}
.muted{color:var(--text-3);font-size:12px}
.stack{display:flex;flex-direction:column;gap:14px}
.empty-state{padding:32px 20px;text-align:center;color:var(--text-3)}

/* ── Form ────────────────────────────────────────────────────── */
.form-row{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:16px}
.form-row label{font-size:13px;color:var(--text-2);white-space:nowrap;font-weight:500}
input[type=text],input[type=search],select,textarea{
  border:1.5px solid var(--border);
  border-radius:var(--radius-s);
  padding:7px 11px;
  font-size:13px;font-family:'Inter',inherit;
  background:var(--surface);color:var(--text);
  outline:none;transition:border-color .15s, box-shadow .15s;
}
input[type=text]:focus,input[type=search]:focus,select:focus,textarea:focus{
  border-color:var(--accent);
  box-shadow:0 0 0 3px rgba(99,102,241,.12);
}
input[type=search]{width:260px}
select{padding:7px 9px}
textarea{width:100%;min-height:120px;resize:vertical;font-family:'JetBrains Mono',monospace;font-size:12.5px;line-height:1.6}

/* ── Buttons ─────────────────────────────────────────────────── */
.btn{
  display:inline-flex;align-items:center;gap:5px;
  padding:7px 15px;border-radius:var(--radius-s);
  font-size:13px;font-family:'Inter',inherit;font-weight:500;
  cursor:pointer;border:1.5px solid transparent;
  transition:all .15s;white-space:nowrap;
}
.btn-primary{background:var(--accent);color:#fff;border-color:var(--accent)}
.btn-primary:hover{background:var(--accent-h);border-color:var(--accent-h);box-shadow:0 2px 8px rgba(99,102,241,.35)}
.btn-danger{background:var(--surface);color:var(--red);border-color:#fca5a5}
.btn-danger:hover{background:var(--red-l);border-color:var(--red)}
.btn-sm{padding:4px 10px;font-size:12px;border-radius:5px}
.btn-ghost{background:transparent;color:var(--text-2);border-color:var(--border)}
.btn-ghost:hover{background:#f8fafc;color:var(--text);border-color:#cbd5e1}

/* ── Pre/Code ────────────────────────────────────────────────── */
.pre-block{
  background:var(--navy);color:#e2e8f0;
  padding:18px;border-radius:var(--radius);
  overflow:auto;font-size:12.5px;
  font-family:'JetBrains Mono',Consolas,monospace;
  line-height:1.7;max-height:420px;
  border:1px solid #1e293b;
}

/* ── Modal ───────────────────────────────────────────────────── */
.modal-overlay{
  display:none;position:fixed;inset:0;
  background:rgba(15,23,42,.55);
  backdrop-filter:blur(3px);
  z-index:100;align-items:center;justify-content:center;
}
.modal-overlay.open{display:flex}
.modal{
  background:var(--surface);
  border-radius:14px;
  padding:28px;
  min-width:420px;max-width:700px;max-height:90vh;
  overflow:auto;
  box-shadow:var(--shadow-l);
  border:1px solid var(--border);
}
.modal h2{margin-bottom:16px;font-size:17px;font-weight:700;letter-spacing:-.3px}
.modal-footer{display:flex;gap:10px;justify-content:flex-end;margin-top:24px;padding-top:16px;border-top:1px solid var(--border-2)}

/* ── Alert ───────────────────────────────────────────────────── */
.alert{padding:13px 16px;border-radius:var(--radius-s);margin-bottom:16px;font-size:13px;font-weight:500;display:flex;align-items:center;gap:8px}
.alert-success{background:var(--green-l);color:#065f46;border:1.5px solid #6ee7b7}
.alert-error  {background:var(--red-l);color:#991b1b;border:1.5px solid #fca5a5}

/* ── Pagination ──────────────────────────────────────────────── */
.pagination{display:flex;gap:4px;align-items:center}
.pagination a,.pagination span{
  padding:5px 11px;border-radius:var(--radius-s);font-size:13px;
  border:1.5px solid var(--border);color:var(--text-2);font-weight:500;
}
.pagination a:hover{background:var(--accent-l);border-color:var(--accent-lt);color:var(--accent);text-decoration:none}
.pagination span.cur{background:var(--accent);color:#fff;border-color:var(--accent)}

/* ── Responsive ──────────────────────────────────────────────── */
@media(max-width:600px){
  .stats{grid-template-columns:1fr 1fr}
  input[type=search]{width:100%}
  .form-row{flex-direction:column;align-items:flex-start}
  .navbar{padding:0 14px}
  .container{padding:16px 14px}
}
</style>
</head>
<body>
<nav class="navbar">
  <span class="brand">🔧 MCP Admin</span>
  <?php foreach ($nav as $file => [$icon, $label]): ?>
  <a href="<?php echo $file; ?>" class="<?php echo $active === $file ? 'active' : ''; ?>"><?php echo $icon; ?> <?php echo $label; ?></a>
  <?php endforeach; ?>
</nav>
    <?php
        }

        function layout_foot(): void
        {
        ?>
<script>
// modal helper
function openModal(id){document.getElementById(id).classList.add('open')}
function closeModal(id){document.getElementById(id).classList.remove('open')}
document.addEventListener('keydown',e=>{if(e.key==='Escape')document.querySelectorAll('.modal-overlay.open').forEach(m=>m.classList.remove('open'))})

// confirm delete
function confirmDelete(msg, form){
  if(confirm(msg)) form.submit();
  return false;
}

// bulk-select all
function toggleAll(src){
  document.querySelectorAll('input[name="ids[]"]').forEach(cb=>cb.checked=src.checked);
  updateBulkBar();
}
function updateBulkBar(){
  const n = document.querySelectorAll('input[name="ids[]"]:checked').length;
  const bar = document.getElementById('bulk-bar');
  if(bar) bar.style.display = n > 0 ? 'flex' : 'none';
  const cnt = document.getElementById('bulk-count');
  if(cnt) cnt.textContent = n;
}
document.addEventListener('change', e=>{
  if(e.target.name==='ids[]') updateBulkBar();
});
</script>
</body>
</html>
    <?php
        }

        /**
         * @return null
         */
        function flash_message(): void
        {
            ensure_admin_session_started();

            if (session_status() !== PHP_SESSION_ACTIVE) {
                return;
            }

            if (!empty($_SESSION['flash'])) {
                $type = $_SESSION['flash']['type'] === 'error' ? 'alert-error' : 'alert-success';
                echo '<div class="alert '.$type.'">'.h($_SESSION['flash']['msg']).'</div>';
                unset($_SESSION['flash']);
            }
        }

        /**
         * @param string $msg
         * @param string $type
         */
        function set_flash(string $msg, string $type = 'success'): void
        {
            ensure_admin_session_started();

            if (session_status() !== PHP_SESSION_ACTIVE) {
                return;
            }

            $_SESSION['flash'] = ['msg' => $msg, 'type' => $type];
        }

        /**
         * @param string $url
         */
        function redirect(string $url): never
        {
            header('Location: '.$url);
            exit;
        }

        /**
         * @param int $total
         * @param int $page
         * @param int $per
         * @param string $base
         */
        function paginate(int $total, int $page, int $per, string $base): array
        {
            $pages = (int) ceil($total / $per);
            $page = max(1, min($page, $pages ?: 1));
            return ['total' => $total, 'page' => $page, 'pages' => $pages, 'offset' => ($page - 1) * $per];
        }

        /**
         * @param int $page
         * @param int $pages
         * @param string $base_url
         * @return null
         */
        function render_pagination(int $page, int $pages, string $base_url): void
        {
            if ($pages <= 1) {
                return;
            }

            echo '<div class="pagination">';
            if ($page > 1) {
                echo '<a href="'.$base_url.'&page='.($page - 1).'">‹</a>';
            }
            $start = max(1, $page - 2);
            $end = min($pages, $page + 2);
            if ($start > 1) {
                echo '<a href="'.$base_url.'&page=1">1</a>'.($start > 2 ? '<span>…</span>' : '');
            }

            for ($i = $start; $i <= $end; $i++) {
                if ($i === $page) {
                    echo '<span class="cur">'.$i.'</span>';
                } else {
                    echo '<a href="'.$base_url.'&page='.$i.'">'.$i.'</a>';
                }
            }
            if ($end < $pages) {
                echo($end < $pages - 1 ? '<span>…</span>' : '').'<a href="'.$base_url.'&page='.$pages.'">'.$pages.'</a>';
            }

            echo '</div>';
    }
