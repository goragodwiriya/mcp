<?php
    /**
 * Admin — Setup & Installation Guide
 */
    declare (strict_types = 1);
    require __DIR__.'/_db.php';
    require __DIR__.'/_layout.php';

    // auto-detect
    $php_bin = 'php';
    $server_path = realpath(__DIR__.'/../server.php');
    $server_dir = realpath(__DIR__.'/..');

    layout_head('Setup', 'setup.php');
?>
<style>
.copy-block{position:relative}
.copy-btn{
  position:absolute;top:10px;right:10px;
  background:rgba(255,255,255,.1);color:#94a3b8;
  border:1px solid rgba(255,255,255,.15);border-radius:5px;
  padding:4px 10px;font-size:11px;font-family:'Inter',sans-serif;
  cursor:pointer;transition:all .15s;
}
.copy-btn:hover{background:rgba(255,255,255,.2);color:#e2e8f0}
.copy-btn.copied{background:#10b981;color:#fff;border-color:#10b981}

.editor-grid{display:grid;grid-template-columns:1fr 1fr;gap:20px}
@media(max-width:900px){.editor-grid{grid-template-columns:1fr}}

.step{display:flex;gap:14px;margin-bottom:20px;align-items:flex-start}
.step-num{
  min-width:28px;height:28px;border-radius:50%;
  background:var(--accent);color:#fff;
  display:flex;align-items:center;justify-content:center;
  font-size:12px;font-weight:700;flex-shrink:0;margin-top:2px;
}
.step-body{flex:1}
.step-body h4{font-size:14px;font-weight:600;margin-bottom:6px}
.step-body p{font-size:13px;color:var(--text-2);margin-bottom:8px}

.editor-card{
  background:var(--surface);border:1.5px solid var(--border);
  border-radius:var(--radius);overflow:hidden;
}
.editor-card-head{
  padding:14px 18px;border-bottom:1px solid var(--border);
  display:flex;align-items:center;gap:10px;
}
.editor-card-head .logo{font-size:22px}
.editor-card-head .name{font-weight:700;font-size:14px}
.editor-card-head .meta{font-size:12px;color:var(--text-3)}
.editor-card-head .badge-status{margin-left:auto}
.editor-card-body{padding:16px 18px}
.config-label{font-size:11px;font-weight:600;color:var(--text-2);text-transform:uppercase;letter-spacing:.6px;margin-bottom:6px}
.config-path{font-size:12px;color:var(--text-3);font-family:'JetBrains Mono',monospace;margin-bottom:8px}
</style>

<div class="container">
  <div class="page-title">⚙️ Setup & Installation</div>

  <!-- auto-detected info -->
  <div class="card" style="border-left:3px solid var(--accent)">
    <div class="card-body" style="display:flex;gap:32px;flex-wrap:wrap">
      <div>
        <div style="font-size:11px;font-weight:600;color:var(--text-3);text-transform:uppercase;letter-spacing:.6px;margin-bottom:4px">PHP Binary</div>
        <code style="font-family:'JetBrains Mono',monospace;font-size:13px;color:var(--accent)"><?php echo h($php_bin); ?></code>
      </div>
      <div>
        <div style="font-size:11px;font-weight:600;color:var(--text-3);text-transform:uppercase;letter-spacing:.6px;margin-bottom:4px">Server Path</div>
        <code style="font-family:'JetBrains Mono',monospace;font-size:13px;color:var(--accent)"><?php echo h($server_path); ?></code>
      </div>
      <div>
        <div style="font-size:11px;font-weight:600;color:var(--text-3);text-transform:uppercase;letter-spacing:.6px;margin-bottom:4px">Transport</div>
        <span class="badge badge-green">stdio (JSON-RPC 2.0)</span>
      </div>
    </div>
  </div>

  <!-- editor configs -->
  <div class="page-title" style="font-size:16px;margin-top:8px;margin-bottom:16px">📋 Config สำหรับแต่ละ Editor</div>
  <div class="editor-grid" style="margin-bottom:28px">

    <!-- VS Code -->
    <div class="editor-card">
      <div class="editor-card-head">
        <span class="logo">🔵</span>
        <div><div class="name">VS Code</div><div class="meta">v1.99+ (GitHub Copilot Chat)</div></div>
        <span class="badge badge-green badge-status">✓ ติดตั้งแล้ว</span>
      </div>
      <div class="editor-card-body">
        <div class="config-label">ไฟล์ config</div>
        <div class="config-path">~/.config/Code/User/settings.json</div>
        <div class="copy-block">
          <pre class="pre-block" id="cfg-vscode">{
  "mcp": {
    "servers": {
      "personal-kb": {
        "type": "stdio",
        "command": "<?php echo h($php_bin); ?>",
        "args": ["<?php echo h($server_path); ?>"]
      }
    }
  }
}</pre>
          <button class="copy-btn" onclick="copyCode('cfg-vscode',this)">Copy</button>
        </div>
        <p style="font-size:12px;color:var(--text-3);margin-top:10px">
          จากนั้น Reload Window (<kbd style="background:#f1f5f9;padding:1px 5px;border-radius:3px;font-size:11px">Ctrl+Shift+P</kbd>) แล้วเปิด Copilot Chat → Agent mode
        </p>
      </div>
    </div>

    <!-- Claude Desktop -->
    <div class="editor-card">
      <div class="editor-card-head">
        <span class="logo">🟠</span>
        <div><div class="name">Claude Desktop</div><div class="meta">Anthropic</div></div>
        <span class="badge badge-blue badge-status">MCP native</span>
      </div>
      <div class="editor-card-body">
        <div class="config-label">ไฟล์ config</div>
        <div class="config-path">
          Linux: ~/.config/claude/claude_desktop_config.json<br>
          macOS: ~/Library/Application Support/Claude/claude_desktop_config.json
        </div>
        <div class="copy-block">
          <pre class="pre-block" id="cfg-claude">{
  "mcpServers": {
    "personal-kb": {
      "command": "<?php echo h($php_bin); ?>",
      "args": ["<?php echo h($server_path); ?>"]
    }
  }
}</pre>
          <button class="copy-btn" onclick="copyCode('cfg-claude',this)">Copy</button>
        </div>
        <p style="font-size:12px;color:var(--text-3);margin-top:10px">Restart Claude Desktop หลังบันทึก config</p>
      </div>
    </div>

    <!-- Cursor -->
    <div class="editor-card">
      <div class="editor-card-head">
        <span class="logo">⚫</span>
        <div><div class="name">Cursor</div><div class="meta">cursor.sh</div></div>
        <span class="badge badge-blue badge-status">MCP native</span>
      </div>
      <div class="editor-card-body">
        <div class="config-label">ไฟล์ config</div>
        <div class="config-path">~/.cursor/mcp.json  หรือ  .cursor/mcp.json (workspace)</div>
        <div class="copy-block">
          <pre class="pre-block" id="cfg-cursor">{
  "mcpServers": {
    "personal-kb": {
      "command": "<?php echo h($php_bin); ?>",
      "args": ["<?php echo h($server_path); ?>"]
    }
  }
}</pre>
          <button class="copy-btn" onclick="copyCode('cfg-cursor',this)">Copy</button>
        </div>
        <p style="font-size:12px;color:var(--text-3);margin-top:10px">Settings → MCP → แล้ว reload</p>
      </div>
    </div>

    <!-- Windsurf / Antigravity -->
    <div class="editor-card">
      <div class="editor-card-head">
        <span class="logo">🌊</span>
        <div><div class="name">Windsurf / Antigravity</div><div class="meta">Codeium</div></div>
        <span class="badge badge-blue badge-status">MCP native</span>
      </div>
      <div class="editor-card-body">
        <div class="config-label">ไฟล์ config</div>
        <div class="config-path">~/.codeium/windsurf/mcp_config.json</div>
        <div class="copy-block">
          <pre class="pre-block" id="cfg-windsurf">{
  "mcpServers": {
    "personal-kb": {
      "command": "<?php echo h($php_bin); ?>",
      "args": ["<?php echo h($server_path); ?>"]
    }
  }
}</pre>
          <button class="copy-btn" onclick="copyCode('cfg-windsurf',this)">Copy</button>
        </div>
        <p style="font-size:12px;color:var(--text-3);margin-top:10px">Cascade panel → MCP Servers → Add server from config file</p>
      </div>
    </div>

    <!-- Zed -->
    <div class="editor-card">
      <div class="editor-card-head">
        <span class="logo">⚡</span>
        <div><div class="name">Zed</div><div class="meta">zed.dev</div></div>
        <span class="badge badge-blue badge-status">context_servers</span>
      </div>
      <div class="editor-card-body">
        <div class="config-label">ไฟล์ config</div>
        <div class="config-path">~/.config/zed/settings.json</div>
        <div class="copy-block">
          <pre class="pre-block" id="cfg-zed">{
  "context_servers": {
    "personal-kb": {
      "command": {
        "path": "<?php echo h($php_bin); ?>",
        "args": ["<?php echo h($server_path); ?>"]
      }
    }
  }
}</pre>
          <button class="copy-btn" onclick="copyCode('cfg-zed',this)">Copy</button>
        </div>
      </div>
    </div>

    <!-- Generic / CLI test -->
    <div class="editor-card">
      <div class="editor-card-head">
        <span class="logo">🖥️</span>
        <div><div class="name">ทดสอบ CLI</div><div class="meta">ใช้ได้กับทุก MCP client</div></div>
      </div>
      <div class="editor-card-body">
        <div class="config-label">ทดสอบ initialize</div>
        <div class="copy-block">
          <pre class="pre-block" id="cfg-cli">echo '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2024-11-05","capabilities":{},"clientInfo":{"name":"test","version":"1"}}}' \
  | <?php echo h($php_bin); ?> <?php echo h($server_path); ?></pre>
          <button class="copy-btn" onclick="copyCode('cfg-cli',this)">Copy</button>
        </div>
        <div class="config-label" style="margin-top:14px">tools/list</div>
        <div class="copy-block">
          <pre class="pre-block" id="cfg-cli2">printf '%s\n%s\n' \
  '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2024-11-05","capabilities":{},"clientInfo":{"name":"test","version":"1"}}}' \
  '{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}}' \
  | <?php echo h($php_bin); ?> <?php echo h($server_path); ?></pre>
          <button class="copy-btn" onclick="copyCode('cfg-cli2',this)">Copy</button>
        </div>
      </div>
    </div>
  </div>

  <!-- quick start steps -->
  <div class="page-title" style="font-size:16px;margin-bottom:16px">🚀 Quick Start Steps</div>
  <div class="card">
    <div class="card-body">
      <div class="step">
        <div class="step-num">1</div>
        <div class="step-body">
          <h4>สร้าง Database</h4>
          <p>รันครั้งแรกเพื่อสร้างฐานข้อมูลและ seed เริ่มต้นในคำสั่งเดียว</p>
          <div class="copy-block">
            <pre class="pre-block" id="step1">mysql -u root -p &lt; <?php echo h($server_dir); ?>/db/init.sql</pre>
            <button class="copy-btn" onclick="copyCode('step1',this)">Copy</button>
          </div>
          <p style="margin-top:10px">init.sql จะสร้าง schema และ seed ชุดเริ่มต้นให้อัตโนมัติในการติดตั้งใหม่</p>
        </div>
      </div>
      <div class="step">
        <div class="step-num">2</div>
        <div class="step-body">
          <h4>ตั้งค่า config.php</h4>
          <p>แก้ DB credentials ใน <code style="font-family:'JetBrains Mono',monospace"><?php echo h($server_dir); ?>/config.php</code></p>
          <a href="../config.php" class="btn btn-ghost btn-sm" style="font-size:12px">ดู config.php →</a>
        </div>
      </div>
      <div class="step">
        <div class="step-num">3</div>
        <div class="step-body">
          <h4>Import เอกสาร</h4>
          <p>ใช้หน้า <a href="import.php">📥 Import</a> เพื่อนำเข้าไฟล์/โฟลเดอร์เข้า Knowledge Base</p>
        </div>
      </div>
      <div class="step">
        <div class="step-num">4</div>
        <div class="step-body">
          <h4>เริ่มใช้งานใน Editor</h4>
          <p>เริ่ม session ด้วย <em>"project_context project=ชื่อโปรเจกต์ framework=Now.js"</em> แล้วค่อยสั่งงานต่อ เช่น <em>"ค้นหาความรู้เรื่อง AnimationManager"</em>, <em>"knowledge_related id=123"</em>, <em>"knowledge_generate_article topic=async"</em> หรือ <em>"project_activity project=ชื่อโปรเจกต์"</em> เมื่อต้องย้อนดู MCP activity ล่าสุด</p>
          <p style="margin-top:10px">ถ้าต้องการใช้งานผ่าน UI ให้ไปที่ <a href="knowledge.php?kind=article">🧠 Knowledge</a> เพื่อสร้างบทความ, ดู backlinks/source nodes และสั่ง AI rewrite เพิ่มจากหน้าเดียวกัน</p>
        </div>
      </div>
      <div class="step">
        <div class="step-num">5</div>
        <div class="step-body">
          <h4>ตั้ง continuity policy ให้ชัด</h4>
          <p>ใช้ <strong>handoff_save / handoff_get</strong> สำหรับส่งต่องานข้าม session/editor และใช้ session digests สำหรับสรุป MCP activity อัตโนมัติ — raw transcript archive อยู่ที่ editor hook ภายนอก MCP ตาม workflow ของทีม</p>
          <p style="margin-top:10px">ถ้าจะเปิด AI rewrite ใน UI ให้เพิ่ม `article_ai.profiles` ใน <a href="../config.example.php">config.php</a> โดยเลือก provider ที่ต้องการ เช่น Ollama, Groq, OpenRouter, Gemini หรือ Claude; ถ้าไม่ตั้งค่า ระบบยัง generate บทความแบบ deterministic ได้ตามปกติ</p>
        </div>
      </div>
    </div>
  </div>

  <!-- tools list -->
  <?php
      require_once __DIR__.'/../dispatcher.php';

      $dispatcher = new Dispatcher($pdo, $cfg);
      $tool_definitions = $dispatcher->listTools();
      $group_meta = [
          'snippet' => ['title' => '📦 Snippets', 'order' => 10],
          'knowledge' => ['title' => '🧠 Knowledge', 'order' => 20],
          'global' => ['title' => '🌐 Global', 'order' => 30],
          'project' => ['title' => '📁 Projects', 'order' => 40],
          'session' => ['title' => '📘 Sessions', 'order' => 50],
          'handoff' => ['title' => '🔁 Handoff', 'order' => 55],
          'import' => ['title' => '📥 Import', 'order' => 60],
          'db' => ['title' => '🗄️ Database', 'order' => 70],
          'context' => ['title' => '🎯 Context', 'order' => 80],
          'code' => ['title' => '🛠️ Code', 'order' => 90],
          'pattern' => ['title' => '🧩 Patterns', 'order' => 100],
          'file' => ['title' => '📂 File Context', 'order' => 110],
          'evolution' => ['title' => '🧬 Evolution', 'order' => 120],
          'misc' => ['title' => '🔧 Other', 'order' => 999]
      ];
      $tool_group_key = static function (string $tool_name): string {
          return match (true) {
              str_starts_with($tool_name, 'file_context_') => 'file',
              str_starts_with($tool_name, 'pattern_') => 'pattern',
              str_starts_with($tool_name, 'context_') => 'context',
              in_array($tool_name, ['security_scan', 'run_code', 'error_learn', 'cross_project_insight'], true) => 'code',
              in_array($tool_name, ['auto_promote', 'evolution_report', 'code_diff', 'code_diff_apply'], true) => 'evolution',
              default => explode('_', $tool_name, 2)[0] ?: 'misc',
          };
      };
      $tool_groups_map = [];
      foreach ($tool_definitions as $tool_definition) {
          $tool_name = (string) ($tool_definition['name'] ?? '');
          if ($tool_name === '') {
              continue;
          }
          $group_key = $tool_group_key($tool_name);
          $meta = $group_meta[$group_key] ?? ['title' => '🔧 '.ucfirst($group_key), 'order' => 900];
          if (!isset($tool_groups_map[$group_key])) {
              $tool_groups_map[$group_key] = [
            'title' => $meta['title'],
            'tools' => [],
            'order' => $meta['order']
              ];
          }
          $tool_groups_map[$group_key]['tools'][] = $tool_name;
      }
      uasort(
          $tool_groups_map,
          static fn(array $left, array $right): int => ($left['order'] <=> $right['order']) ?: strcmp($left['title'], $right['title'])
      );
      $tool_groups = array_map(
          static fn(array $group): array=> [$group['title'], $group['tools']],
          $tool_groups_map
      );
      $tool_count = count($tool_definitions);
  ?>
  <div class="page-title" style="font-size:16px;margin-bottom:16px">🔧 Tools ทั้งหมด (<?php echo $tool_count; ?> tools)</div>
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px">
    <?php
        foreach ($tool_groups as [$title, $tools]):
    ?>
    <div class="card" style="margin-bottom:0">
      <div class="card-header"><?php echo $title; ?></div>
      <div class="card-body" style="display:flex;flex-direction:column;gap:6px">
        <?php foreach ($tools as $t): ?>
        <code style="font-family:'JetBrains Mono',monospace;font-size:12px;
                     background:var(--bg);padding:4px 8px;border-radius:4px;color:var(--text)">
          <?php echo h($t); ?>
        </code>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<script>
function copyCode(id, btn) {
  const text = document.getElementById(id).textContent;
  navigator.clipboard.writeText(text).then(() => {
    btn.textContent = '✓ Copied!';
    btn.classList.add('copied');
    setTimeout(() => { btn.textContent = 'Copy'; btn.classList.remove('copied'); }, 2000);
  });
}
</script>

<?php layout_foot(); ?>
