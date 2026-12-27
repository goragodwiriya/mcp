<?php
/**
 * Admin — MCP Request / Response Logs
 *
 * Default:  รายการ sessions (group by session_id)
 * ?s=<id>:  รายละเอียดทุก call ใน session นั้น
 * ?id=<n>:  modal JSON สำหรับ call เดี่ยว (AJAX)
 */
declare (strict_types = 1);
require __DIR__.'/_db.php';
require __DIR__.'/_layout.php';

// ── helpers ──────────────────────────────────────────────────────────────────

function fmt_ms($ms): string
{
    if ($ms === null) {
        return '—';
    }

    if ($ms < 1000) {
        return $ms.'ms';
    }

    return round($ms / 1000, 2).'s';
}

/**
 * @param string $start
 * @param string $end
 * @return mixed
 */
function fmt_duration_range(?string $start, ?string $end): string
{
    if (!$start || !$end) {
        return '—';
    }

    $diff = strtotime($end) - strtotime($start);
    if ($diff < 60) {
        return $diff.'s';
    }

    if ($diff < 3600) {
        return floor($diff / 60).'m '.($diff % 60).'s';
    }

    return floor($diff / 3600).'h '.floor(($diff % 3600) / 60).'m';
}

/**
 * @param string $status
 * @return mixed
 */
function status_badge(string $status): string
{
    return $status === 'ok'
    ? '<span class="badge badge-green">ok</span>'
    : '<span class="badge badge-red">error</span>';
}

/**
 * @param string $method
 */
function method_badge(string $method): string
{
    return match ($method) {
        'tools/call' => '<span class="badge badge-blue">tools/call</span>',
        'tools/list' => '<span class="badge badge-gray">tools/list</span>',
        'initialize' => '<span class="badge badge-purple">initialize</span>',
        'ping' => '<span class="badge badge-gray">ping</span>',
        default => '<span class="badge badge-orange">'.h($method).'</span>',
    };
}

// ── AJAX: single call JSON ───────────────────────────────────────────────────
if (isset($_GET['ajax_id'])) {
    $row = q1($pdo,
        'SELECT method, tool_name, request_params, response_data,
                duration_ms, status, error_msg, created_at
         FROM mcp_request_log WHERE id = ?',
        [(int) $_GET['ajax_id']]
    );
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($row ?: [], JSON_UNESCAPED_UNICODE);
    exit;
}

// ── input: filters ───────────────────────────────────────────────────────────
$viewSession = trim($_GET['s'] ?? '');
$filterDate = trim($_GET['date'] ?? '7d');
$filterStatus = trim($_GET['status'] ?? '');
$filterTool = trim($_GET['tool'] ?? '');
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 50;

// date clause
$dateWhere = match ($filterDate) {
    'today' => 'DATE(created_at) = CURDATE()',
    '7d' => 'created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)',
    '30d' => 'created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)',
    default => '1=1',
};

// ── global stats ─────────────────────────────────────────────────────────────
$gTotal = q1($pdo, "SELECT COUNT(*) AS n FROM mcp_request_log WHERE $dateWhere")['n'] ?? 0;
$gSessions = q1($pdo, "SELECT COUNT(DISTINCT session_id) AS n FROM mcp_request_log WHERE $dateWhere")['n'] ?? 0;
$gErrors = q1($pdo, "SELECT COUNT(*) AS n FROM mcp_request_log WHERE status='error' AND $dateWhere")['n'] ?? 0;
$gAvgMs = q1($pdo, "SELECT ROUND(AVG(duration_ms)) AS n FROM mcp_request_log WHERE method='tools/call' AND $dateWhere")['n'];
$gToolCalls = q1($pdo, "SELECT COUNT(*) AS n FROM mcp_request_log WHERE method='tools/call' AND $dateWhere")['n'] ?? 0;

// top tools (for bar chart + filter dropdown)
$topTools = q($pdo,
    "SELECT tool_name,
            COUNT(*) AS calls,
            ROUND(AVG(duration_ms)) AS avg_ms,
            SUM(CASE WHEN status='error' THEN 1 ELSE 0 END) AS errors
     FROM mcp_request_log
     WHERE method='tools/call' AND tool_name IS NOT NULL AND $dateWhere
     GROUP BY tool_name
     ORDER BY calls DESC
     LIMIT 15"
);
$maxToolCalls = $topTools ? max(array_column($topTools, 'calls')) : 1;

// ── SESSION DETAIL VIEW ───────────────────────────────────────────────────────
if ($viewSession !== '') {
    // Validate session_id (hex string only)
    if (!preg_match('/^[0-9a-f]{1,64}$/i', $viewSession)) {
        header('Location: logs.php');
        exit;
    }

    $sessionMeta = q1($pdo,
        'SELECT session_id, client_name, client_version,
                MIN(created_at) AS started_at, MAX(created_at) AS last_at,
                COUNT(*) AS total_calls,
                SUM(CASE WHEN status="error" THEN 1 ELSE 0 END) AS errors,
                SUM(CASE WHEN method="tools/call" THEN 1 ELSE 0 END) AS tool_calls,
                SUM(duration_ms) AS total_ms
         FROM mcp_request_log
         WHERE session_id = ?
         GROUP BY session_id, client_name, client_version',
        [$viewSession]
    );

    if (!$sessionMeta) {
        header('Location: logs.php');
        exit;
    }

    $calls = q($pdo,
        'SELECT id, method, tool_name, request_params, response_data,
                duration_ms, status, error_msg, created_at
         FROM mcp_request_log
         WHERE session_id = ?
         ORDER BY id ASC',
        [$viewSession]
    );

    layout_head('Session Detail — Logs', 'logs.php');
    ?>
<div class="container">
  <div class="page-title">
    📋 Session Detail
    <a href="logs.php?date=<?= h($filterDate) ;?>" class="btn btn-ghost btn-sm" style="margin-left:auto">← Back to Sessions</a>
  </div>

  <!-- Session header card -->
  <div class="card" style="margin-bottom:20px">
    <div class="card-body" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:20px;padding:20px 24px">
      <div>
        <div class="muted" style="margin-bottom:4px">Session ID</div>
        <code style="font-size:12px;word-break:break-all"><?= h($sessionMeta['session_id']) ;?></code>
      </div>
      <div>
        <div class="muted" style="margin-bottom:4px">Client</div>
        <strong><?= h($sessionMeta['client_name'] ?: '—') ;?></strong>
        <?php if ($sessionMeta['client_version']): ?>
        <span class="muted"> v<?= h($sessionMeta['client_version']) ;?></span>
        <?php endif; ?>
      </div>
      <div>
        <div class="muted" style="margin-bottom:4px">Started</div>
        <strong><?= h($sessionMeta['started_at']) ;?></strong>
      </div>
      <div>
        <div class="muted" style="margin-bottom:4px">Duration</div>
        <strong><?= fmt_duration_range($sessionMeta['started_at'], $sessionMeta['last_at']) ;?></strong>
      </div>
      <div>
        <div class="muted" style="margin-bottom:4px">Calls</div>
        <strong><?= (int)$sessionMeta['total_calls'] ;?></strong>
        <span class="muted"> (<?= (int)$sessionMeta['tool_calls'] ;?> tool calls)</span>
      </div>
      <div>
        <div class="muted" style="margin-bottom:4px">Errors</div>
        <?php if ($sessionMeta['errors'] > 0): ?>
          <strong class="text-red" style="color:#dc2626"><?= (int)$sessionMeta['errors'] ;?></strong>
        <?php else: ?>
          <strong style="color:#059669">0</strong>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- Timeline -->
  <div class="card">
    <div class="card-header">
      🕐 Call Timeline <span class="muted" style="font-weight:400">(<?= count($calls) ;?> calls)</span>
    </div>
    <div style="overflow-x:auto">
      <?php if (!$calls): ?>
        <div class="empty-state">No calls found in this session.</div>
      <?php else: ?>
      <table class="tbl" id="timeline-tbl">
        <thead>
          <tr>
            <th>#</th>
            <th>Time</th>
            <th>Method</th>
            <th>Tool / Details</th>
            <th>Duration</th>
            <th>Status</th>
            <th style="width:60px">Detail</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($calls as $i => $call): ?>
          <tr>
            <td class="mono" style="color:var(--text-3)"><?= $i+1 ;?></td>
            <td class="mono" style="font-size:11.5px"><?= h(substr($call['created_at'], 11, 8)) ;?></td>
            <td><?= method_badge($call['method']) ;?></td>
            <td class="trunc" style="max-width:280px">
              <?php if ($call['tool_name']): ?>
                <strong><?= h($call['tool_name']) ;?></strong>
                <?php
// Show first argument value as preview
    $args = json_decode((string) $call['request_params'], true) ?? [];
    $preview = '';
    if ($call['tool_name'] === 'db_query' && array_key_exists('schema', $args) && !isset($args['query'])) {
        $summary = json_decode((string) $call['response_data'], true);
        $preview = (string) ($args['schema'] ?? '');
        if (isset($summary['row_count'])) {
            $preview .= ' · '.(int) $summary['row_count'].' rows';
        }
    } elseif (isset($args['query'])) {
        $preview = $args['query'];
    } elseif (isset($args['name'])) {
        $preview = $args['name'];
    } elseif (isset($args['title'])) {
        $preview = $args['title'];
    } elseif (isset($args['id'])) {
        $preview = 'id='.$args['id'];
    } elseif ($args) {
        $preview = array_values($args)[0] ?? '';
    }

    if ($preview):
    ?>
                <span class="muted" style="font-size:12px"> — <?= h(mb_substr((string)$preview, 0, 60)) ;?><?= mb_strlen((string)$preview) > 60 ? '…' : '' ;?></span>
                <?php endif; ?>
              <?php elseif ($call['error_msg']): ?>
                <span style="color:#dc2626;font-size:12px"><?= h(mb_substr($call['error_msg'], 0, 80)) ;?></span>
              <?php endif; ?>
            </td>
            <td class="mono"><?= fmt_ms($call['duration_ms']) ;?></td>
            <td><?= status_badge($call['status']) ;?></td>
            <td>
              <button class="btn btn-ghost btn-sm" onclick="showCallDetail(<?= (int)$call['id'] ;?>)">JSON</button>
            </td>
          </tr>
          <!-- Inline expand area (hidden by default) -->
          <tr class="detail-row" id="detail-row-<?= (int)$call['id'] ;?>" style="display:none">
            <td colspan="7" style="padding:0;background:#fafbff">
              <div class="detail-inner" id="detail-inner-<?= (int)$call['id'] ;?>" style="padding:16px 20px;display:grid;grid-template-columns:1fr 1fr;gap:16px">
                <div>
                  <div class="muted" style="font-size:11px;font-weight:600;margin-bottom:6px">REQUEST PARAMS</div>
                  <pre class="pre-block" style="max-height:300px;font-size:11px"></pre>
                </div>
                <div>
                  <div class="muted" style="font-size:11px;font-weight:600;margin-bottom:6px">RESPONSE</div>
                  <pre class="pre-block" style="max-height:300px;font-size:11px"></pre>
                </div>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>
  </div>
</div>

<!-- Floating JSON modal -->
<div class="modal-overlay" id="json-modal">
  <div class="modal" style="min-width:640px;max-width:900px">
    <h2 id="modal-title">Call Detail</h2>
    <div id="modal-body" style="display:grid;grid-template-columns:1fr 1fr;gap:16px">
      <div>
        <div class="muted" style="font-size:11px;font-weight:600;margin-bottom:6px">REQUEST PARAMS (AI ส่งมา)</div>
        <pre class="pre-block" id="modal-req" style="max-height:400px"></pre>
      </div>
      <div>
        <div class="muted" style="font-size:11px;font-weight:600;margin-bottom:6px">RESPONSE (MCP ตอบกลับ)</div>
        <pre class="pre-block" id="modal-res" style="max-height:400px"></pre>
      </div>
    </div>
    <div id="modal-error-row" style="display:none;margin-top:12px">
      <div class="muted" style="font-size:11px;font-weight:600;margin-bottom:4px">ERROR</div>
      <div id="modal-error" class="alert alert-error" style="margin:0"></div>
    </div>
    <div class="modal-footer">
      <button class="btn btn-ghost" onclick="closeModal('json-modal')">Close</button>
    </div>
  </div>
</div>

<script>
const BASE_URL = 'logs.php';

function syntaxHighlight(json) {
  if (typeof json !== 'string') {
    json = JSON.stringify(json, null, 2);
  } else {
    try { json = JSON.stringify(JSON.parse(json), null, 2); } catch(e) {}
  }
  return json
    .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
    .replace(/"(\w+)":/g, '<span style="color:#93c5fd">"$1"</span>:')
    .replace(/: "([^"]*)"/g, ': <span style="color:#86efac">"$1"</span>')
    .replace(/: (true|false)/g, ': <span style="color:#f9a8d4">$1</span>')
    .replace(/: (\d+)/g, ': <span style="color:#fbbf24">$1</span>');
}

let openCallId = null;

async function showCallDetail(callId) {
  // Toggle inline expand
  const detailRow = document.getElementById('detail-row-' + callId);
  if (!detailRow) return;

  if (openCallId === callId) {
    detailRow.style.display = 'none';
    openCallId = null;
    return;
  }

  // Close previous
  if (openCallId !== null) {
    const prev = document.getElementById('detail-row-' + openCallId);
    if (prev) prev.style.display = 'none';
  }

  openCallId = callId;
  detailRow.style.display = '';

  const inner = document.getElementById('detail-inner-' + callId);
  const pres = inner.querySelectorAll('pre');
  pres[0].innerHTML = '<span style="color:#6b7280">Loading…</span>';
  pres[1].innerHTML = '<span style="color:#6b7280">Loading…</span>';

  try {
    const resp = await fetch(BASE_URL + '?ajax_id=' + callId);
    const data = await resp.json();

    pres[0].innerHTML = syntaxHighlight(data.request_params || '{}');

    if (data.method === 'tools/call' && data.response_data) {
      try {
        const rd = JSON.parse(data.response_data);
        const text = rd?.content?.[0]?.text;
        if (text) {
          pres[1].innerHTML = '<span style="color:#e2e8f0">' +
            text.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;') + '</span>';
        } else {
          pres[1].innerHTML = syntaxHighlight(data.response_data);
        }
      } catch(e) {
        pres[1].textContent = data.response_data || '—';
      }
    } else {
      pres[1].innerHTML = syntaxHighlight(data.response_data || 'null');
    }
  } catch(e) {
    pres[0].textContent = 'Error loading: ' + e.message;
    pres[1].textContent = '';
  }
}
</script>
    <?php
layout_foot();
    exit;
}

// ── SESSION LIST VIEW ─────────────────────────────────────────────────────────

// build WHERE for session list
$swhere = [$dateWhere];
$sparams = [];
if ($filterStatus !== '') {
    // filter sessions that have at least one matching status row
    // We do this via HAVING
}
if ($filterTool !== '') {
    $swhere[] = 'session_id IN (SELECT DISTINCT session_id FROM mcp_request_log WHERE tool_name = ?)';
    $sparams[] = $filterTool;
}

$swhereSQL = 'WHERE '.implode(' AND ', $swhere);

// count for pagination
$totalSessions = q1($pdo,
    "SELECT COUNT(DISTINCT session_id) AS n FROM mcp_request_log $swhereSQL",
    $sparams
)['n'] ?? 0;

$pagi = paginate($totalSessions, $page, $perPage, "logs.php?date=".urlencode($filterDate)."&status=".urlencode($filterStatus)."&tool=".urlencode($filterTool));

$sessions = q($pdo,
    "SELECT
        session_id,
        client_name,
        client_version,
        MIN(created_at) AS started_at,
        MAX(created_at) AS last_at,
        COUNT(*) AS total_calls,
        SUM(CASE WHEN status='error' THEN 1 ELSE 0 END) AS errors,
        SUM(CASE WHEN method='tools/call' THEN 1 ELSE 0 END) AS tool_calls,
        SUM(duration_ms) AS total_ms,
        ROUND(AVG(CASE WHEN method='tools/call' THEN duration_ms END)) AS avg_tool_ms,
        GROUP_CONCAT(DISTINCT tool_name ORDER BY tool_name SEPARATOR ', ') AS tools_used
     FROM mcp_request_log
     $swhereSQL
     GROUP BY session_id, client_name, client_version
     ".($filterStatus !== '' ? "HAVING SUM(CASE WHEN status='".($filterStatus === 'error' ? 'error' : 'ok')."' THEN 1 ELSE 0 END) > 0" : '')."
     ORDER BY started_at DESC
     LIMIT $perPage OFFSET {$pagi['offset']}",
    $sparams
);

layout_head('MCP Logs', 'logs.php');
?>
<div class="container">
  <div class="page-title">📋 MCP Request / Response Logs</div>

  <!-- ── Global stats ── -->
  <div class="stats">
    <div class="stat-card">
      <span class="label">Total Calls</span>
      <span class="value"><?= number_format($gTotal) ;?></span>
      <span class="sub">in selected period</span>
    </div>
    <div class="stat-card">
      <span class="label">Sessions</span>
      <span class="value"><?= number_format($gSessions) ;?></span>
      <span class="sub">unique AI sessions</span>
    </div>
    <div class="stat-card">
      <span class="label">Tool Calls</span>
      <span class="value"><?= number_format($gToolCalls) ;?></span>
      <span class="sub">tools/call requests</span>
    </div>
    <div class="stat-card">
      <span class="label">Errors</span>
      <span class="value" style="color:<?= $gErrors > 0 ? '#dc2626' : 'inherit' ;?>"><?= number_format($gErrors) ;?></span>
      <span class="sub"><?= $gTotal > 0 ? round($gErrors / $gTotal * 100, 1) : 0 ;?>% error rate</span>
    </div>
    <div class="stat-card">
      <span class="label">Avg Tool Duration</span>
      <span class="value"><?= $gAvgMs !== null ? $gAvgMs.'ms' : '—' ;?></span>
      <span class="sub">tools/call average</span>
    </div>
  </div>

  <!-- ── Top Tools bar chart ── -->
  <?php if ($topTools): ?>
  <div class="card" style="margin-bottom:20px">
    <div class="card-header">🛠️ Top Tools</div>
    <div class="card-body" style="padding:16px 20px">
      <div style="display:grid;gap:8px">
        <?php foreach ($topTools as $t): ?>
        <?php $pct = $maxToolCalls > 0 ? round($t['calls'] / $maxToolCalls * 100) : 0; ?>
        <div style="display:grid;grid-template-columns:200px 1fr 60px 80px 60px;align-items:center;gap:12px;font-size:13px">
          <a href="logs.php?date=<?= h($filterDate) ;?>&tool=<?= urlencode($t['tool_name']) ;?>" style="font-family:'JetBrains Mono',monospace;font-size:12px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= h($t['tool_name']) ;?>"><?= h($t['tool_name']) ;?></a>
          <div style="background:var(--border-2);border-radius:4px;height:8px;overflow:hidden">
            <div style="width:<?= $pct ;?>%;height:100%;background:linear-gradient(90deg,var(--accent),#a78bfa);border-radius:4px"></div>
          </div>
          <span style="color:var(--text-2);text-align:right"><?= number_format($t['calls']) ;?></span>
          <span class="muted" style="text-align:right"><?= fmt_ms((int)$t['avg_ms']) ;?> avg</span>
          <?php if ($t['errors'] > 0): ?>
          <span class="badge badge-red"><?= (int)$t['errors'] ;?> err</span>
          <?php else: ?>
          <span class="badge badge-green">ok</span>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <!-- ── Filters ── -->
  <div class="card" style="margin-bottom:20px">
    <div class="card-body" style="padding:14px 20px">
      <form method="get" class="form-row" style="margin:0">
        <label>Period</label>
        <select name="date" onchange="this.form.submit()">
          <option value="today" <?= $filterDate==='today'?'selected':'' ;?>>Today</option>
          <option value="7d"    <?= $filterDate==='7d'   ?'selected':'' ;?>>Last 7 days</option>
          <option value="30d"   <?= $filterDate==='30d'  ?'selected':'' ;?>>Last 30 days</option>
          <option value="all"   <?= $filterDate==='all'  ?'selected':'' ;?>>All time</option>
        </select>
        <label>Status</label>
        <select name="status" onchange="this.form.submit()">
          <option value=""      <?= $filterStatus===''     ?'selected':'' ;?>>All</option>
          <option value="ok"    <?= $filterStatus==='ok'   ?'selected':'' ;?>>OK only</option>
          <option value="error" <?= $filterStatus==='error'?'selected':'' ;?>>Errors only</option>
        </select>
        <label>Tool</label>
        <select name="tool" onchange="this.form.submit()">
          <option value="">All tools</option>
          <?php foreach ($topTools as $t): ?>
          <option value="<?= h($t['tool_name']) ;?>" <?= $filterTool===$t['tool_name']?'selected':'' ;?>><?= h($t['tool_name']) ;?></option>
          <?php endforeach; ?>
        </select>
        <?php if ($filterTool !== '' || $filterStatus !== ''): ?>
        <a href="logs.php?date=<?= h($filterDate) ;?>" class="btn btn-ghost btn-sm">✕ Clear</a>
        <?php endif; ?>
      </form>
    </div>
  </div>

  <!-- ── Session list ── -->
  <div class="card">
    <div class="card-header">
      📡 Sessions
      <span class="muted" style="font-weight:400"><?= number_format($totalSessions) ;?> sessions</span>
    </div>
    <?php if (!$sessions): ?>
    <div class="empty-state">No sessions found for the selected filters.</div>
    <?php else: ?>
    <div style="overflow-x:auto">
      <table class="tbl">
        <thead>
          <tr>
            <th>Session ID</th>
            <th>Client</th>
            <th>Started</th>
            <th>Duration</th>
            <th style="text-align:right">Calls</th>
            <th style="text-align:right">Avg ms</th>
            <th>Tools Used</th>
            <th style="text-align:right">Errors</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($sessions as $sess): ?>
          <tr>
            <td class="mono" style="font-size:11px;white-space:nowrap">
              <?= h(substr($sess['session_id'], 0, 8)) ;?>…
            </td>
            <td>
              <?php if ($sess['client_name']): ?>
              <span style="font-size:13px;font-weight:500"><?= h($sess['client_name']) ;?></span>
              <?php if ($sess['client_version']): ?>
              <span class="muted"> v<?= h($sess['client_version']) ;?></span>
              <?php endif; ?>
              <?php else: ?>
              <span class="muted">—</span>
              <?php endif; ?>
            </td>
            <td class="mono" style="font-size:12px;white-space:nowrap"><?= h($sess['started_at']) ;?></td>
            <td class="mono" style="white-space:nowrap"><?= fmt_duration_range($sess['started_at'], $sess['last_at']) ;?></td>
            <td class="mono" style="text-align:right"><?= (int)$sess['total_calls'] ;?></td>
            <td class="mono" style="text-align:right"><?= $sess['avg_tool_ms'] !== null ? (int)$sess['avg_tool_ms'].'ms' : '—' ;?></td>
            <td class="trunc" style="max-width:260px;font-size:12px;color:var(--text-2)"><?= h((string)$sess['tools_used']) ;?></td>
            <td style="text-align:right">
              <?php if ((int) $sess['errors'] > 0): ?>
              <span class="badge badge-red"><?= (int)$sess['errors'] ;?></span>
              <?php else: ?>
              <span class="badge badge-green">0</span>
              <?php endif; ?>
            </td>
            <td>
              <a href="logs.php?s=<?= urlencode($sess['session_id']) ;?>&date=<?= h($filterDate) ;?>"
                 class="btn btn-ghost btn-sm">Detail →</a>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($pagi['pages'] > 1): ?>
    <div style="padding:16px 20px;border-top:1px solid var(--border-2)">
      <?php render_pagination($pagi['page'], $pagi['pages'],
    "logs.php?date=".urlencode($filterDate)."&status=".urlencode($filterStatus)."&tool=".urlencode($filterTool)); ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>
  </div>

</div>
<?php layout_foot(); ?>
