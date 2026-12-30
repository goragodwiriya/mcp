# Personal Knowledge MCP Server

> หน้าแนะนำโปรเจ็ค: https://goragodwiriya.github.io/mcp/

MCP Server สำหรับจัดเก็บความรู้และ context ให้ AI editor ใช้งานแบบ local-first
พร้อม database tools แบบ read-only ในโปรเจกต์เดียวกัน
เวอร์ชันนี้ออกแบบให้ใช้กับ **Now.js** + **Kotchasan** เป็นหลัก เพื่อให้ทุกโปรเจกต์ไปในทิศทางเดียวกัน
ใช้ **PHP CLI** + **MySQL** + **MCP stdio transport**

---

## Requirements
- PHP 8.0+
- MySQL 5.7+ หรือ MariaDB 10.2+

---

## Setup

### 1. สร้าง Database
```bash
mysql -u root -p < db/init.sql
```

ไฟล์นี้เป็น bootstrap เดียวสำหรับติดตั้งใหม่: schema + seed ชุดเริ่มต้นอยู่ในคำสั่งเดียว

### 2. ตั้งค่า Config
```bash
cp config.example.php config.php
# แก้ไข config.php ใส่ DB credentials ที่ถูกต้อง
```

`config.php` เป็นไฟล์ local-only สำหรับข้อมูลลับและถูกตั้งใจให้ ignore ตอน publish
ให้ใช้ `config.example.php` เป็นต้นแบบสำหรับคนที่ clone โปรเจ็คจาก GitHub

เมื่อฐานความรู้ของ MCP ใช้ MySQL/MariaDB ในเครื่อง เรียก `db_list_schemas()` ได้ทันที
แล้วส่งชื่อฐานใน `database` เช่น `db_list_tables(database="sales")` ฐานที่สร้างใหม่จะเห็นได้ในการเรียกครั้งถัดไป
หากมี profiles อยู่แล้ว ระบบใช้ profile ในเครื่องที่เปิด `allow_all_databases` ตัวแรก หรือ profile ในเครื่องตัวแรกตามลำดับใน config
หากเพิ่ม profile ของเครื่องอื่นไว้ ยังเรียกฐานในเครื่องได้ตามเดิม และเลือกเครื่องอื่นด้วย `profile`

ถ้าต้องการให้ AI อ่านไฟล์จาก workspace ผ่าน `file_context_*` ให้ตั้ง `file_context.allowed_paths`
เป็น absolute paths ที่อนุญาตเท่านั้น
`import_file`, `import_directory` และหน้า Import ใช้รายการเดียวกัน ถ้าไม่ตั้งค่าไว้จะนำเข้าไม่ได้

ไฟล์ที่เก็บรหัสผ่านหรือคีย์อ่านและนำเข้าไม่ได้แม้อยู่ใต้ `allowed_paths` (`tools/secret_guard.php`) ได้แก่ `config.php` ของ MCP,
`settings/database.php`, `settings/config.php`, `sftp.json`, `.env`, ไฟล์คีย์ และไฟล์ตั้งค่าอื่นที่มีรหัสผ่านเขียนไว้จริง
ค่าของรหัสผ่านและคีย์ถูกแทนด้วย `[hidden]` ก่อนเก็บลง `mcp_request_log` การกันนี้ครอบเฉพาะ tool ของ MCP
AI client ที่มีเครื่องมืออ่านไฟล์เองยังเปิดไฟล์เหล่านี้ได้

หน้า `admin/` ไม่มี login จึงเปิดได้จากเครื่องนี้ผ่าน `http://localhost` หรือ `http://127.0.0.1` เท่านั้น
ฟอร์ม `method="post"` ที่เพิ่มใหม่ต้องมี `<?php echo csrf_field();?>` และไฟล์นอก `admin/` เปิดผ่านเว็บไม่ได้ ยกเว้น `http.php` ที่ต้องมี token
ทั้งสองด่านไม่ใช่ระบบผู้ใช้ อย่านำ server นี้ไปเปิดออนไลน์

ถ้าต้องการใช้ `run_code` ให้เปิด `run_code.enabled=true` และกำหนด `run_code.allowed_paths`
เฉพาะโฟลเดอร์ที่อนุญาตให้ execute ได้จริงบนเครื่อง dev/local เท่านั้น

ถ้าต้องการเปิด AI rewrite สำหรับบทความในหน้า admin ให้กำหนด `article_ai.profiles`
ใน `config.php` โดยระบบรองรับ `manual`, `ollama`, `openai_compatible`, `google_gemini` และ `anthropic`
ผ่าน config เดียวกัน

### 3. ทดสอบ
```bash
echo '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2024-11-05","capabilities":{},"clientInfo":{"name":"test","version":"1"}}}' \
  | php server.php
```

### 4. Import framework references
```bash
php admin/import_framework_refs.php
```

ตัว import นี้จะเติม `topic:*` tags ต่อไฟล์ให้อัตโนมัติจาก path/area/content เพื่อให้ `security_scan` และ retrieval ที่อิง framework หา reference ได้แม่นขึ้นกว่าการใช้ `LIKE` กว้าง ๆ อย่างเดียว

ตัวอย่าง profile/flags:

```bash
# ดู profile ที่รองรับ
php admin/import_framework_refs.php --list-profiles

# import เฉพาะ Kotchasan core source
php admin/import_framework_refs.php --only=kotchasan-core

# import เฉพาะ docs ของ Now.js
php admin/import_framework_refs.php --only=nowjs-docs

# import หลาย profile พร้อมกัน
php admin/import_framework_refs.php --only=kotchasan-docs,nowjs-source

# dry run เพื่อดูว่าจะรัน job อะไรบ้างโดยยังไม่แตะฐานข้อมูล
php admin/import_framework_refs.php --only=kotchasan --dry-run
```

### 5. รัน smoke test ของ MCP
```bash
php admin/smoke_test.php
```

หรือรัน test suite ทั้งหมด:
```bash
php tests/run_all.php

# รันเฉพาะบางไฟล์
php tests/run_all.php --filter=protocol
```

### 6. (Optional, MySQL เท่านั้น) เปิด full-text search ภาษาไทย

MySQL default parser ตัดคำตามช่องว่าง ทำให้ `MATCH...AGAINST` ค้นภาษาไทยแทบไม่เจอ
(ระบบยังหาเจอผ่าน LIKE fallback แต่ไม่มี relevance ranking) ถ้าใช้ MySQL 5.7.6+
สามารถอัปเกรด index เป็น ngram parser ได้:

```bash
mysql -u root -p mcp_kb < db/upgrade_fulltext_ngram.sql
```

**ห้ามรันบน MariaDB** — MariaDB ไม่รองรับ ngram parser

---

## เลือกกลุ่ม tool ที่เปิดใช้งาน (แนะนำ)

server มี tool 95 ตัวใน 16 กลุ่ม การเปิดทั้งหมดจะกิน context ของ AI client
ทุก session ราว 12k+ tokens — ถ้าใช้งานจริงแนะนำเปิดเฉพาะกลุ่มที่ใช้ ผ่าน `config.php`:

```php
'tools' => [
    // null = เปิดทุกกลุ่ม
    'enabled_groups' => ['knowledge', 'projects', 'global_memory', 'database', 'file_context', 'handoff', 'project_rules'],
    // หรือปิดเป็นรายกลุ่ม
    'disabled_groups' => []
],
```

กลุ่มที่มี: `snippets`, `knowledge`, `projects`, `global_memory`, `session_digests`,
`importer`, `database`, `context_rank`, `code_gen`, `patterns`, `file_context`,
`evolution`, `handoff`, `project_rules`, `api_contract`, `nowjs`

ตัวอย่างข้างบน (core profile) เหลือ 38 tools และลดขนาด `tools/list` ลงราวครึ่งหนึ่ง
tool ในกลุ่มที่ปิดจะไม่ถูก list และเรียกใช้ไม่ได้

## พฤติกรรมฝั่ง MCP protocol

- **Server instructions** — ตอน `initialize` server ส่ง `instructions` ให้ AI client ทุกตัวเหมือนกัน
  ประกอบด้วยกฎแกน (entry `00 Core` ใน scope `operations:Agent Rules`), สารบัญกฎทุกข้อพร้อม id และ workflow ย่อ
  รวมต้องไม่เกิน 4,000 ตัวอักษร เพราะบาง client ตัดข้อความยาวโดยไม่แจ้ง (Claude Code ตัดที่ 4,096)
- **กฎฉบับเต็ม** — `project_context` และ `project_bootstrap` แนบกฎทุกข้อต่อท้าย จบด้วย `=== END AGENT RULES (N)`
  ส่ง `include_rules=false` เมื่ออ่านแล้วใน session เดียวกัน เนื้อกฎไม่ถูกเก็บลง `mcp_request_log`
- **เพิ่มหรือแก้กฎ** — แก้ที่ KB จากหน้า admin หรือ `knowledge_update` ถ้าเป็นข้อห้ามหรือขั้นตอนบังคับให้ใส่ใน `00 Core` ด้วย
  แล้วรัน `php tests/test_server_protocol.php` เทสต์จะล้มเมื่อข้อความยาวเกินหรือมีกฎที่ไปไม่ถึง client
- **Tool annotations** — ทุก tool มี `readOnlyHint`/`destructiveHint` เพื่อให้ client
  ลดการถาม confirm สำหรับ tool อ่านอย่างเดียว และเตือนก่อนใช้ tool ที่ลบข้อมูล/เขียนไฟล์/รันโค้ด
- **MySQL ล่ม** — ทุกครั้งที่ `initialize` สำเร็จ server เก็บสำเนากฎไว้ที่ `cache/agent_rules.json` (เปลี่ยนที่ได้ด้วย `rules_cache` ใน config)
  ถ้าต่อฐานข้อมูลไม่ได้ จะส่งกฎจากสำเนานั้นพร้อมข้อความ `KB OFFLINE` และเหลือแค่ `project_context` จนกว่าจะเปิด session ใหม่
- **Version negotiation** — รองรับ protocol `2024-11-05`, `2025-03-26`, `2025-06-18`
  โดย echo เวอร์ชันที่ client ขอถ้ารองรับ
- **Tool errors** — error ระหว่างรัน tool ตอบเป็น result พร้อม `isError: true`
  เพื่อให้ AI เห็น error แล้วแก้ parameter เองได้ (เฉพาะ tool ที่ไม่มีอยู่เท่านั้นที่เป็น protocol error)
- **Schema normalization + arg validation** — ทุก `inputSchema` ที่ส่งใน `tools/list` ถูก normalize
  ให้เป็นฟอร์แมตเดียวกันเสมอ (`additionalProperties: false`, `required` เป็น array, properties มี `type` ชัดเจน)
  และก่อน dispatch ไปที่ handler จริง `tools/call` จะถูกตรวจกับ schema นี้ก่อน — unknown field/missing
  required/type ผิด/enum ผิด รวมเป็น error เดียวพร้อม suggestion (เช่น field สะกดใกล้เคียง) ส่วน type ที่
  ปลอดภัย (เช่น `"10"` → `10`, `"true"` → `true`) จะถูก coerce ให้อัตโนมัติ ปิดได้ผ่าน `tools.validate_args = false`

---

## MCP ผ่าน HTTP (`http.php`)

สำหรับโปรแกรมในเครื่องนี้ที่เปิดโปรเซส stdio เองไม่ได้ เช่นหน้าแชตของโปรเจ็ค `ai` (ดู `ai/docs/31-web-chat.md`)
ใช้เว็บเซิร์ฟเวอร์เดิม ไม่มีโปรแกรมรันค้างเพิ่ม

1. สร้าง token: `php -r 'echo bin2hex(random_bytes(24));'`
2. ใส่ `http.token` ใน `config.php` (ดู `config.example.php`) token ว่างหรือสั้นกว่า 32 ตัว = ปิด
3. เรียก `POST http://localhost/mcp/http.php` ด้วย `Authorization: Bearer <token>`

- รับเฉพาะคำขอจากเครื่องนี้ ชื่อโฮสต์ `localhost` / `127.0.0.1` / `[::1]` และไม่มี header `Origin` (หน้าเว็บเรียกไม่ได้)
- เห็นและเรียกได้เฉพาะ tool ใน `http.tools` ค่าเริ่มต้นอ่านอย่างเดียว: `file_context_*`, `db_list_*`, `db_describe_table`, `db_query`, `nowjs_api`, `nowjs_get_guide`, `nowjs_check`, `knowledge_search`, `knowledge_get`
- `http.allowed_paths` จำกัดโฟลเดอร์ให้แคบกว่า `file_context.allowed_paths`
- ไม่เก็บสถานะ ตอบเป็น JSON ทีละคำขอ ไม่มี SSE และไม่ส่งกฎของ AI (agent rules) เพราะช่องนี้แก้โค้ดไม่ได้

## Connect กับ VSCode

เพิ่มใน `settings.json`:
```json
{
  "mcp": {
    "servers": {
      "personal-kb": {
        "type": "stdio",
        "command": "php",
        "args": ["/path/to/mcp/server.php"]
      }
    }
  }
}
```

## Connect กับ Claude Desktop / Antigravity

เพิ่มใน `claude_desktop_config.json` หรือ MCP config:
```json
{
  "mcpServers": {
    "personal-kb": {
      "command": "php",
      "args": ["/path/to/mcp/server.php"]
    }
  }
}
```

---

## แนวคิดการจัดความรู้

knowledge ในระบบนี้มีเป้าหมายหลัก 3 แบบ:

- `framework` — ใช้กับ `Kotchasan` หรือ `Now.js`
- `project` — ความรู้เฉพาะโปรเจกต์ที่ต่อยอดจาก framework standard
- `operations` — build, deploy, debug, runbook

metadata สำคัญ:

- `scope_type`
- `scope_name`
- `area`
- `kind`
- `confidence`
- `status`
- `source_type`
- `project_name`

ค่า framework ที่อนุญาตมีเพียง:

- `Kotchasan`
- `Now.js`

เพื่อบังคับให้ KB ใช้กับ stack เดียวกันทุกโปรเจกต์

## Tools ทั้งหมด

### 📦 Code Snippets
| Tool | Description |
|------|-------------|
| `snippet_save` | บันทึก code snippet |
| `snippet_search` | ค้นหา snippet |
| `snippet_list` | แสดงทั้งหมด |
| `snippet_delete` | ลบ snippet |
| `snippet_get` | ดู snippet เต็ม ๆ ตาม ID |
| `snippet_update` | แก้ไข snippet |

### 🧠 Knowledge Base
| Tool | Description |
|------|-------------|
| `knowledge_add` | เพิ่มความรู้/เอกสารพร้อม metadata |
| `knowledge_update` | อัปเดต knowledge entry เดิม |
| `knowledge_deprecate` | เปลี่ยน status เป็น deprecated โดยไม่ลบทิ้ง |
| `knowledge_search` | ค้นหาด้วย full-text + LIKE fallback พร้อม filter ตาม scope/area/project |
| `knowledge_report` | ดู metrics/coverage ของ KB เช่น curated vs reference, scope และ area |
| `knowledge_list` | แสดงรายการพร้อม filter |
| `knowledge_delete` | ลบ entry ตาม ID |
| `knowledge_get` | ดู entry เต็ม ๆ ตาม ID ใส่ `history=true` เพื่อดูรายการฉบับเดิมก่อนแก้หรือลบ และ `revision=<เลขฉบับ>` เพื่ออ่านฉบับนั้น |
| `knowledge_link` | สร้าง relation ระหว่าง knowledge nodes |
| `knowledge_related` | ดู outgoing links และ backlinks ของ node |
| `knowledge_generate_article` | สร้างบทความจาก topic/tag แล้วบันทึกเป็น knowledge kind=article |
| `knowledge_delete_source` | ลบทุก chunk จาก source เดียวกัน |

## Article Studio

ระบบ generate บทความได้เองโดยไม่ต้องใช้ AI เพิ่ม โดยใช้ `knowledge_generate_article`
ดึง seed nodes + graph links มาประกอบเป็น Markdown article แล้วบันทึกกลับเข้า `knowledge`
ในสถานะ `kind=article`

การใช้งานผ่าน UI:

1. ไปที่ `admin/knowledge.php`
2. ใช้ส่วน `Article Studio` เพื่อ generate บทความจาก `topic` หรือ `tag`
3. เปิด article modal เพื่อดู source nodes, backlinks, และ copy Markdown ออกไปใช้ต่อ
4. ถ้าต้องการ rewrite/polish ให้เลือก AI profile แล้วสั่ง rewrite ได้จาก modal เดียวกัน

AI rewrite เป็น optional:

- ถ้าไม่ตั้งค่า provider เลย ระบบยังสร้างบทความ deterministic ได้ตามปกติ
- ถ้าเลือก `manual` ระบบจะสร้าง prompt packet สำหรับ copy ไปใช้กับ AI เว็บฟรีหรือ client ภายนอก
- ถ้าเลือก provider ที่ตั้งค่าไว้แล้ว เช่น Ollama, Groq, OpenRouter, Gemini หรือ Claude ระบบจะ rewrite ผ่าน UI ได้ตรง ๆ

### 📁 Project Memory
| Tool | Description |
|------|-------------|
| `project_remember` | บันทึก context |
| `project_recall` | ดึง context ทั้งโปรเจกต์ |
| `project_list` | แสดงโปรเจกต์ทั้งหมด |
| `project_forget` | ลบ key หรือโปรเจกต์ |
| `project_context` | ดึง context แบบ summary-first จาก memory, knowledge, digests และ recent activity |
| `project_bootstrap` | สรุป context ตั้งต้นจาก global memory + project memory + knowledge + recent activity |
| `project_activity` | ดู recent MCP activity ของโปรเจกต์ เทียบชื่อแบบตรงตัวจากคำขอ หรือจาก path ที่มีโฟลเดอร์ชื่อนั้น |

### 🌐 Global Memory
| Tool | Description |
|------|-------------|
| `global_remember` | บันทึกมาตรฐาน/ข้อกำหนดระดับ global |
| `global_recall` | ดึง global memory ตาม key หรือ category |
| `global_search` | ค้นหา global memory |
| `global_list` | แสดง global memory ทั้งหมด |
| `global_forget` | ลบ global memory ตาม key หรือ category |

### 📘 Session Digests
| Tool | Description |
|------|-------------|
| `session_digest_generate` | สร้างหรือรีเฟรช session digest จาก MCP logs |
| `session_digest_get` | ดู digest ของ session เดี่ยว |
| `session_digest_list` | ดูรายการ session digests ล่าสุด |

### 🧩 Code Generation
| Tool | Description |
|------|-------------|
| `code_template_save` | บันทึก template ลง knowledge |
| `code_template_resolve` | resolve template จาก knowledge/pattern/snippet พร้อม merge project/global context |
| `code_plan` | วางแผนงานเขียนโค้ดโดยดึง knowledge/project context มาประกอบ |
| `code_validate` | ตรวจ syntax, security และ best-practice เบื้องต้น พร้อม framework-aware findings สำหรับ Kotchasan/Now.js |
| `code_mode` | orchestration mode สำหรับ build/debug/refactor/explain ใน packet เดียว และสร้าง diff packet ได้ทั้งจาก `proposed_code` หรือ auto-candidate ที่ infer จาก goal/template/file context |

### Now.js Toolkit

เปิดกลุ่ม `nowjs` และให้ `file_context.allowed_paths` ครอบคลุม `nowjs.root` ค่าเริ่มต้นคือโฟลเดอร์ `now.js` ที่อยู่ข้าง repo นี้ ใช้ Node.js 20+ และรัน `npm ci` ตามด้วย `npm run build` ใน `now.js/vscode` ก่อนเริ่ม session หากวาง Toolkit ไว้ตำแหน่งอื่น ให้กำหนด `nowjs.cli` เป็น absolute path ของไฟล์ build และ `nowjs.node` เป็นตำแหน่ง Node ใน config.php

| Tool | ตัวอย่าง arguments | หน้าที่ |
|---|---|---|
| `nowjs_inspect` | `{"project":"booking"}` | สำรวจโมดูลและภาษา |
| `nowjs_api` | `{"project":"booking","name":"TableManager"}` | ค้นสมาชิกจาก source ของ adminframework |
| `nowjs_check` | `{"project":"booking","limit":50,"offset":0}` | ตรวจ API ภาษา กฎ สำเนาเฟรมเวิร์กและ template |
| `nowjs_language` | `{"project":"booking"}` | แสดงคีย์ขาดพร้อมตำแหน่ง |
| `nowjs_module_check` | `{"project":"booking","module":"booking"}` | ตรวจโค้ดกับ template ของโมดูล |
| `nowjs_impact` | `{"project":"booking","symbol":"Now.translate"}` | ค้นจุดอ้างอิงแบบข้อความรวมคอมเมนต์ |
| `nowjs_check_changes` | `{"project":"booking"}` | ตรวจ working tree รวมไฟล์ใหม่ รับ base เป็น Git commit hash ได้ |

ชื่อเครื่องมือสำหรับ AI ตามลำดับการออกแบบและตรวจงาน ใช้ `project` เป็นชื่อโฟลเดอร์ในทุกคำสั่ง

| Tool | arguments เพิ่มเติม | ผลลัพธ์ |
|---|---|---|
| `nowjs_project_context` | — | เช่นเดียวกับ nowjs_inspect |
| `nowjs_api_lookup` | `name` | เช่นเดียวกับ nowjs_api |
| `nowjs_design_module` | `goal` | โมดูลตัวอย่าง schema จากไฟล์ติดตั้ง component กฎ และบทเรียนของโปรเจ็คเมื่อเปิดกลุ่ม knowledge |
| `nowjs_find_example` | `query` | เส้นทางตัวอย่างข้ามโปรเจ็ค เช่น เบิกวัสดุ |
| `nowjs_get_guide` | `topic` | หัวข้อคู่มือที่ตรงกัน เช่น 2.1 URL |
| `nowjs_validate_code` | `path`, `code` | ตรวจ PHP, JS หรือ HTML ก่อนเขียน ส่ง path ใต้ modules หรือ templates และโค้ดไม่เกิน 1 MB |
| `nowjs_check_project` | `limit`, `offset` | เช่นเดียวกับ nowjs_check |
| `nowjs_check_language` | `limit`, `offset` | คีย์ขาด คำแปลว่าง และ placeholder |
| `nowjs_check_impact` | `symbol` หรือเว้นไว้ | จุดอ้างอิงในโปรเจ็คหรือจุดเรียกชื่อเมธอดจาก Git |

บันทึกวิธีแก้ที่ตรวจแล้วด้วย `error_learn` โดยส่ง `verification="source"`, `project_name`, `tags="nowjslesson"`, `error` เป็นรหัสกฎ, `lesson` พร้อมที่มา และ `fix` ระบบใช้รหัสปัญหาในโปรเจ็คนั้นป้องกันรายการซ้ำ การตรวจแบบ runtime ใช้ค่าเดิม

เครื่องมือส่ง JSON ใน text content และรันแบบอ่านอย่างเดียว จำกัด 60 วินาทีและ 8 MB ต่อครั้ง ผลตรวจที่มี warning คืน `ok=false` พร้อม `issues` ส่วน `isError=true` หมายถึงเรียกเครื่องมือไม่สำเร็จ อ่านผลต่อด้วย `offset` และ `limit` (เริ่มที่ 200 สูงสุด 1000) จนครบ `total` ตัวตรวจฟอร์มและเส้นทางใช้ข้อมูลที่ระบุใน HTML และ PHP จึงควรทบทวน hint ก่อนแก้ไข

เมื่อเปิดกลุ่มนี้ MCP จะส่ง workflow ย่อใน `initialize` และฉบับเต็มใน `project_context` ให้ AI ออกแบบจากข้อมูลโปรเจ็ค ตรวจงาน และแก้ซ้ำสูงสุดสามรอบ การแก้โค้ดและรันทดสอบขึ้นกับเครื่องมือและสิทธิ์ของ AI client

### 🧪 Runtime Feedback
| Tool | Description |
|------|-------------|
| `run_code` | รันโค้ด PHP local ภายใต้ allowed_paths และ timeout |
| `error_learn` | บันทึก runtime error เป็น gotcha/runtime-verified knowledge |

### 🛡️ Security
| Tool | Description |
|------|-------------|
| `security_scan` | สแกน SQL injection, XSS, CSRF, unsafe eval, shell exec, deserialization risk และเสริม framework-specific guidance จาก Kotchasan/Now.js knowledge/reference โดย prefer topic tags ที่ import มาจาก framework refs |

### 🌉 Cross-project Intelligence
| Tool | Description |
|------|-------------|
| `cross_project_insight` | สรุป pattern/insight ข้ามโปรเจกต์จาก memory, knowledge และ digests |

### 📐 Pattern Engine
| Tool | Description |
|------|-------------|
| `pattern_save` | บันทึก reusable pattern |
| `pattern_search` | ค้นหา pattern |
| `pattern_apply` | ดึง pattern/example output ไปใช้ |
| `pattern_list` | ดู patterns ทั้งหมด |
| `pattern_promote` | promote snippet/knowledge เป็น pattern |
| `pattern_delete` | ลบ pattern |

### 🏆 Context Ranking
| Tool | Description |
|------|-------------|
| `context_rank` | จัดอันดับ knowledge + snippet ที่ควรใช้ก่อน |
| `context_rank_explain` | อธิบาย score ของผลลัพธ์แต่ละรายการ |
| `context_usage_bump` | เพิ่ม usage_count หลังนำไปใช้จริง |
| `context_top` | ดึง top-ranked context ของโปรเจกต์ |

### 📄 File-aware Context
| Tool | Description |
|------|-------------|
| `file_context_get` | อ่านไฟล์พร้อมสรุป structure และ preview content · `start_line` + `preview_lines` อ่านเฉพาะช่วงของไฟล์ยาว |
| `file_context_search` | ค้นหา text/pattern ใน directory ที่อนุญาต |
| `file_context_summary` | สรุปโครงสร้าง directory สำหรับการเขียนต่อยอด |

### 🔁 Evolution & Diff
| Tool | Description |
|------|-------------|
| `auto_promote` | promote snippet/knowledge ที่ usage สูงเป็น pattern อัตโนมัติ |
| `evolution_report` | รายงาน candidates ที่ควร promote หรือ cleanup |
| `code_diff` | สร้าง unified diff ระหว่างโค้ดเดิมและโค้ดใหม่ |
| `code_diff_apply` | apply diff กลับเข้า original code แบบไม่ rewrite ทั้งไฟล์ |

### 🗄️ Database Access (Read-only)
| Tool | Description |
|------|-------------|
| `db_list_profiles` | ดูรายชื่อ database profiles ที่อนุญาต |
| `db_list_schemas` | ดูรายการ schema/database ที่ profile นั้นเข้าถึงได้ |
| `db_list_tables` | ดู tables ใน schema ของ profile โดยเลือกฐานด้วย database หรือ db_name ของโปรเจกต์ |
| `db_describe_table` | ดู columns ของ table โดยเลือกฐานด้วย database หรือ db_name ของโปรเจกต์ |
| `db_query` | รัน `SELECT` / `SHOW` / `DESCRIBE` แบบ read-only พร้อม limit โดยเลือกฐานด้วย database หรือ db_name ของโปรเจกต์ |
| `db_explain` | ดู execution plan ของ `SELECT` ในฐานที่เลือก |

### 📥 Document Ingestion
| Tool | Description |
|------|-------------|
| `import_file` | import ไฟล์เดียวพร้อม metadata เช่น framework/project/area |
| `import_directory` | import ทั้งโฟลเดอร์พร้อม chunking และ metadata |

---

## ตัวอย่างการใช้งาน

```
# บันทึก snippet
"บันทึก snippet สำหรับ PDO connection ใน PHP"

# import docs ของ Kotchasan
"import directory ./docs/Kotchasan.docs แบบ *.md scope_type=framework scope_name=Kotchasan area=docs kind=reference confidence=doc-based"

# ดู tables ใน application DB
"db_list_tables database=app_db"

# ดูฐานข้อมูลในเครื่อง
"db_list_schemas"

# อ่านข้อมูลแบบจำกัดจำนวนแถว
"db_query profile=app schema=app_db query=SELECT id,name,email FROM users ORDER BY id DESC limit=50"

# อ่านจาก schema อื่นโดยใช้ profile เดียว
"db_query profile=all-db schema=sales_db query=SELECT id,total FROM orders ORDER BY id DESC limit=50"

# ดู execution plan ก่อน optimize query
"db_explain profile=app schema=app_db query=SELECT * FROM orders WHERE customer_id = 10"

# import source ของ Now.js
"import directory ./docs/Now แบบ *.js scope_type=framework scope_name=Now.js area=component kind=reference confidence=source-validated"

# จำ context โปรเจกต์
"จำว่าโปรเจกต์ gcms ใช้ Kotchasan framework เวอร์ชัน 3.x"

# จำมาตรฐานข้ามทุกโปรเจกต์
"global_remember key=php_style category=standard value=ใช้ strict_types ทุกไฟล์ PHP ใหม่และห้ามใช้ query แบบ string concat"

# เริ่ม session ใหม่ด้วย context เดิม
"project_context project=gcms framework=Kotchasan"

# สร้าง digest ของ session ล่าสุดเพื่อเก็บ continuity ข้ามวัน
"session_digest_generate session_id=<session-id> persist_project_memory=true"

# รันโค้ด PHP local เพื่อดู execution feedback
"run_code file=./app/test.php language=php"

# เก็บ runtime error เป็น gotcha
"error_learn error=Undefined index user_id project_name=gcms framework=Kotchasan"

# สแกน security ของโค้ดก่อน commit
"security_scan language=php code=<?php echo $_GET['q']; ?>"

# สแกนด้วย framework-aware rules ของ Kotchasan
"security_scan language=php framework=Kotchasan code=<?php class UserController { public function save() { echo $_POST['name']; } }"

# ดึง framework reference มาเสริมผลสแกน security
"security_scan language=js framework=Now.js code=container.innerHTML = html; fetch('/api/users');"

# หา pattern ข้ามโปรเจกต์
"cross_project_insight query=auth framework=Kotchasan exclude_project=gcms"

# ให้ MCP orchestrate flow แบบ build/debug/refactor/explain
"code_mode mode=build goal=create user auth module project_name=gcms framework=Kotchasan template=php_controller_crud entity=User"

# ให้ code_mode สรุป file context และคืน diff packet จาก proposed_code
"code_mode mode=refactor file=/mnt/Server/htdocs/app/UserController.php framework=Kotchasan proposed_code=<?php ...โค้ดใหม่... ?>"

# ถ้าไม่ส่ง proposed_code ระบบจะพยายาม infer template/entity จาก goal และ file context เพื่อสร้าง auto-candidate ให้เอง
"code_mode mode=refactor file=/mnt/Server/htdocs/app/UserController.php framework=Kotchasan goal=controller crud"

# ดูว่าโปรเจกต์นี้เคยทำอะไรผ่าน MCP บ้าง
"project_activity project=gcms"

# เพิ่ม canonical guidance
"เพิ่ม knowledge เรื่อง Kotchasan routing pattern scope_type=framework scope_name=Kotchasan area=routing kind=canonical confidence=source-validated"

# ค้นหาแบบ scoped
"ช่วยหาวิธีใช้ Kotchasan Model scope_type=framework scope_name=Kotchasan area=model"

# ดู coverage ของ framework knowledge
"ขอ knowledge report ของ Now.js"
```

## Local-first workflow ที่แนะนำ

1. import docs/source ของ `Kotchasan` และ `Now.js` เป็น `framework`
2. สรุปเป็น canonical knowledge สำหรับหัวข้อสำคัญ เช่น routing, MVC, CSS, build
3. ใช้ `global_memory` เก็บกฎและมาตรฐานที่ทุก repo ต้องใช้ร่วมกัน
4. ใช้ `project_memory` เก็บ quick facts ของแต่ละ repo
5. เริ่ม session ใหม่ด้วย `project_context` เพื่อดึง context แบบ summary-first กลับมาก่อนลงมือ
6. ปล่อยให้ server สร้าง `session_digests` อัตโนมัติเมื่อ session จบ หรือเรียก `session_digest_generate` เพื่อ backfill/on-demand
7. เก็บความรู้เฉพาะ repo เป็น `scope_type=project`
8. เวลาค้นหา ให้เริ่มจาก scope ของ framework หรือ project ที่เกี่ยวข้องก่อนเสมอ
9. ถ้า knowledge ล้าสมัยหรือมี canonical ใหม่กว่า ให้ใช้ `knowledge_deprecate` แทนการลบตรง ๆ

## Continuity policy

- ภายใน MCP ตัวนี้ continuity ใช้ `session_digests`, `project_memory`, `global_memory` และ `mcp_request_log`
- ใช้ `project_context` เป็นค่าเริ่มต้น เพราะจะดึง summary, memory, digests และ activity ก่อน
- raw transcript archive ควรจัดการผ่าน editor hook หรือ workflow ภายนอก MCP server นี้
- อย่า inject raw transcript ทั้งก้อนเข้า prompt โดยอัตโนมัติ; เก็บ MCP ไว้สำหรับ structured memory และ digests เป็นหลัก

ระบบจะจัดลำดับผลแบบ **curated-first** โดยให้ความสำคัญกับ:

1. `canonical`
2. `pattern`
3. `runbook`
4. `gotcha`
5. `reference`

## Database tools: ขอบเขตความปลอดภัย

- เครื่องมือฐานข้อมูลใช้ MySQL/MariaDB instance ที่เชื่อมต่ออยู่ เมื่อเว้น profiles และฐานความรู้อยู่บน loopback ระบบจะสร้าง profile `local` ให้อัตโนมัติ
- ระบบซ่อนฐานความรู้ ฐานระบบ และชื่อใน `blocked_databases` จากรายการ และตรวจชื่อฐานที่เลือกทุกครั้ง
- เมื่อใช้ข้อมูลล็อกอินเดียวกับฐานความรู้ในเครื่อง MCP ใช้บัญชีหลักเฉพาะค้นหารายชื่อและจัดเตรียมบัญชีอ่าน เมื่อเปิดฐานงานครั้งแรก ระบบสร้างบัญชี MySQL `mcp_ro_…` ผูกกับ loopback และให้ `SELECT` เฉพาะฐานนั้น บัญชีนี้ใช้ซ้ำใน session ถัดไป การ query ข้ามฐานต้องแยกเรียกตามฐาน
- บัญชีหลักต้องสร้างตารางในฐานความรู้ สร้าง user และให้สิทธิ์ SELECT บนฐานที่เลือกได้ เก็บ credentials ของ reader ในตาราง `mcp_database_readers` ภายในฐานความรู้ ควรจำกัดการเข้าถึงตารางนี้และ backup เมื่อเลิกใช้ ให้ผู้ดูแลลบบัญชี MySQL ที่ตรงกับ username/account_host ในตารางก่อนลบแถวนั้นหรือฐานความรู้
- ใช้ profile แยกได้เมื่อมีบัญชีอ่านอยู่แล้วหรือใช้ MySQL เครื่องอื่น ให้สิทธิ์อ่านโดยตรงเฉพาะฐานที่ต้องการเปิด เพราะ SQL อ้างอิงข้ามฐานได้ตาม MySQL grants โปรไฟล์ที่ใช้ role หรือมีสิทธิ์เขียนจะถูกปฏิเสธ
- `project_context` หรือ `project_bootstrap` เลือกโปรเจกต์สำหรับ MCP session นั้น เก็บฐานประจำด้วย `project_remember(project="shop", key="db_name", value="sales")` หรือส่ง `project="shop"` เฉพาะการเรียก ให้ชื่อฐานที่ระบุโดยตรงมาก่อนเสมอ หากระบุ `profile` โดยตรง จะใช้ `dbname` ของ profile นั้นก่อนโปรเจกต์ของ session
- `db_query` รองรับ SELECT, SHOW, DESCRIBE และ DESC แบบคำสั่งเดียว โดยจำกัดแถวตาม `limit` และ `max_limit` แม้ SQL จะใส่ LIMIT มาเอง ใช้ `db_explain` เพื่อดูแผนของ SELECT
- สำหรับ `db_query` รายการใหม่ใน `mcp_request_log` เก็บชื่อฐานที่เลือกได้ จำนวนแถวที่ส่งกลับ ระยะเวลาของคำขอ และสถานะ พร้อมข้อมูล session ตามปกติ ค่า `null` หมายถึงขั้นนั้นยังไม่สำเร็จ SQL, แถวข้อมูล และข้อความผิดพลาดฉบับเต็มส่งให้ client ที่เรียกเท่านั้น การเปลี่ยนนี้มีผลกับรายการใหม่
- หน้า Admin → Health ตรวจการเชื่อมต่อฐานความรู้และแสดงฐานที่ MCP เห็นใน profile ที่เลือก กด **ทดสอบการอ่าน** บนฐานที่ต้องการเพื่อยืนยันว่าบัญชีอ่านเปิดได้จริงด้วย `SELECT DATABASE()` การดูรายชื่ออย่างเดียวไม่สร้างบัญชีอ่าน



และจะให้ความสำคัญกับ confidence ที่ยืนยันมากกว่า เช่น `runtime-verified` และ `source-validated` ก่อน raw reference chunks.

## Seed ที่มีให้ในชุดเริ่มต้น

ไฟล์ `db/init.sql` จะ bootstrap ทั้ง schema และ seed ชุดเริ่มต้นสำหรับ:

- `Kotchasan` routing, MVC, query, model, view, request/validation, auth/session
- `Now.js` component, routing, state/storage, API/security, CSS, build
- operations knowledge สำหรับ governance และ debugging workflow

canonical, pattern, runbook และ gotcha knowledge ใช้ `dedup_key` เพื่อให้ seed ซ้ำได้แบบ update เดิมแทนการเพิ่มรายการซ้ำ

ไฟล์ `admin/import_framework_refs.php` จะ import reference knowledge สำหรับ:

- เอกสาร `Kotchasan`
- source core ของ `Kotchasan` แบบ selective เช่น routing, controller, model, view, query, validation, auth/session
- source `Now.js`
- docs `Now.js`

runner นี้จะ **refresh ต่อ source path** ก่อน import ทุกครั้ง เพื่อให้รันซ้ำได้แบบ idempotent:

- ถ้าเป็นไฟล์เดี่ยว จะลบ knowledge เดิมที่ importer สร้างจาก path นั้นก่อน
- ถ้าเป็นโฟลเดอร์ จะสแกนไฟล์ตาม `pattern` และ `recursive` ของ job แล้วลบ knowledge เดิมที่ importer สร้างจาก source เหล่านั้นก่อน import ใหม่
- "ที่ importer สร้าง" = แถวที่ title เป็นชื่อไฟล์ หรือ "ชื่อไฟล์ (ส่วนที่ i/n)" — บันทึกที่เขียนเองแล้วตั้ง `source` เป็นไฟล์เดียวกันจะไม่ถูกลบ

รองรับ CLI flags สำหรับคุมงาน import:

- `--list-profiles` แสดง profile ที่เลือกได้
- `--only=...` เลือกเฉพาะบางกลุ่มงาน เช่น `kotchasan-core`, `kotchasan-docs`, `nowjs-source`, `nowjs-docs`
- `--dry-run` แสดงจำนวน source ที่ match และ handler ที่จะใช้ โดยยังไม่ลบ/นำเข้าข้อมูลจริง

และมี `admin/smoke_test.php` สำหรับเช็กสุขภาพ MCP แบบเร็ว โดยจะทดสอบ `initialize`, `tools/list` และ `knowledge_report`

ถ้าต้องการปรับ path หรือ job เพิ่ม เติม ให้ใช้ `admin/import_framework_refs.sample.json` เป็นตัวอย่างอ้างอิง

## Canonical dedup / upsert

- curated knowledge (`canonical`, `pattern`, `runbook`, `gotcha`) ใช้ `dedup_key`
- raw reference imports จาก docs/source ไม่ใช้ `dedup_key` นี้ จึงยังเก็บเป็น reference chunks ได้ตามปกติ

## Metrics / coverage report

ใช้ `knowledge_report` เพื่อดูภาพรวมของ KB เช่น:

- จำนวน curated vs reference
- จำนวนข้อมูลใน `framework`, `project`, `operations`
- coverage ราย `scope_name`
- area ไหนมีข้อมูลมากหรือน้อย
- confidence distribution

เหมาะสำหรับเช็กว่า:

- `Kotchasan` กับ `Now.js` มี curated knowledge เพียงพอหรือยัง
- area ไหนยังควรเติม canonical knowledge เพิ่ม
- KB โตไปทาง reference มากเกินไปหรือไม่

## หมวด area ที่แนะนำ

- `architecture`
- `routing`
- `controller`
- `model`
- `view`
- `query`
- `validation`
- `component`
- `css`
- `build`
- `deploy`
- `debugging`
- `docs`
