<?php
/**
 * Personal Knowledge MCP Server — Config
 * คัดลอกไฟล์นี้เป็น config.php แล้วแก้ค่าให้ถูกต้อง
 */

return [
    'db' => [
        'host' => 'localhost',
        'port' => 3306,
        'dbname' => 'mcp_kb',
        'user' => 'root',
        'pass' => '',
        'charset' => 'utf8mb4'
    ],

    // เลือกกลุ่ม tool ที่จะเปิดให้ MCP client เห็น — ยิ่งเปิดน้อย ยิ่งประหยัด context
    // ต่อ session และ AI เลือก tool ได้แม่นขึ้น
    // กลุ่มที่มี: snippets, knowledge, projects, global_memory, session_digests,
    //            importer, database, context_rank, code_gen, patterns,
    //            file_context, evolution, handoff, project_rules, api_contract, nowjs
    'tools' => [
        // null = เปิดทุกกลุ่ม; หรือระบุเฉพาะที่ใช้ เช่น
        // ['knowledge', 'projects', 'global_memory', 'database', 'file_context', 'handoff', 'project_rules']
        'enabled_groups' => null,
        // ปิดเป็นรายกลุ่ม (ใช้ร่วมกับ enabled_groups = null ได้) เช่น ['evolution', 'importer']
        'disabled_groups' => [],
        // ตรวจ/coerce arguments ของ tools/call กับ inputSchema ที่ normalize แล้วก่อนถึง handler
        // (unknown field, missing required, type ผิด, enum ผิด) — false = ปิดชั้นนี้
        'validate_args' => true
    ],

    // Database tools (read-only) สำหรับให้ AI อ่าน schema/ข้อมูลจากฐานอื่น
    // เว้น profiles เพื่อค้นหา MySQL ในเครื่องและเปิดบัญชี SELECT เฉพาะฐานให้อัตโนมัติ
    // profile สำหรับ server อื่นต้องใช้บัญชีที่มีสิทธิ์อ่านเท่านั้น
    'db_tools' => [
        'enabled' => true,
        'default_limit' => 100,
        'max_limit' => 500,
        'query_timeout_seconds' => 10,
        'blocked_databases' => [],
        'profiles' => [
            // 'app' => [
            //     'label' => 'Application DB (readonly)',
            //     'host' => 'localhost',
            //     'port' => 3306,
            //     'dbname' => 'my_app',
            //     'user' => 'readonly_user',
            //     'pass' => 'change-me',
            //     'charset' => 'utf8mb4',
            //     'allowed_schemas' => ['my_app']
            // ],
            // 'all-db' => [
            //     'label' => 'All databases (readonly)',
            //     'host' => 'localhost',
            //     'port' => 3306,
            //     'user' => 'readonly_user',
            //     'pass' => 'change-me',
            //     'charset' => 'utf8mb4',
            //     'allow_all_databases' => true
            // ]
        ]
    ],

    // ขนาดสูงสุดของ content ก่อนแบ่ง chunk (ตัวอักษร)
    'chunk_size' => 10000,

    // overlap ระหว่าง chunk เพื่อไม่ให้ข้อมูลขาด
    'chunk_overlap' => 200,

    // นามสกุลไฟล์ที่อนุญาตให้ import
    'allowed_extensions' => ['php', 'md', 'txt', 'js', 'ts', 'css', 'html', 'json', 'sql', 'xml', 'yaml', 'yml', 'sh'],

    // Stack ที่อนุญาตใน local KB ชุดนี้
    'allowed_scope_names' => ['Kotchasan', 'Now.js'],

    // อนุญาตให้ file_context_* และ import_* อ่านไฟล์ได้เฉพาะ path ที่ระบุ
    // ถ้าไม่กำหนดหรือปล่อยว่าง = ปิดการอ่านไฟล์ทั้งหมด
    // root ต้องอยู่ใน file_context.allowed_paths ด้านล่าง
    'nowjs' => [
        'root' => dirname(__DIR__).'/now.js',
        'node' => 'node',
        // 'cli' => '/absolute/path/to/vscode/dist/nowjs.js',
    ],
    'file_context' => [
        'allowed_paths' => [
            '/mnt/Server/htdocs'
        ]
    ],

    // MCP ผ่าน HTTP (http.php) สำหรับโปรแกรมในเครื่องที่เปิด stdio เองไม่ได้ เช่นหน้าแชตของโปรเจ็ค ai
    // token ว่าง = ปิด · ต้องยาวอย่างน้อย 32 ตัว สร้างด้วย php -r 'echo bin2hex(random_bytes(24));'
    'http' => [
        'token' => '',
        // จำกัดโฟลเดอร์ให้แคบกว่า file_context.allowed_paths (ไม่ตั้ง = เท่ากัน)
        // 'allowed_paths' => ['/mnt/Server/htdocs/now.js'],
        // tool ที่เปิดให้เรียก (ไม่ตั้ง = เฉพาะที่อ่านอย่างเดียว ดู HTTP_DEFAULT_TOOLS ใน http.php)
        // 'tools' => ['file_context_search', 'file_context_get', 'db_query']
    ],

    // รันโค้ด local แบบ optional เพื่อเอา execution feedback กลับมา
    // แนะนำให้เปิดเฉพาะเครื่อง dev/local และจำกัด path ให้แคบที่สุด
    'run_code' => [
        'enabled' => false,
        'timeout_seconds' => 5,
        'allowed_paths' => [
            '/mnt/Server/htdocs'
        ]
    ],

    // Optional AI rewrite profiles สำหรับหน้า admin/knowledge.php
    // บทความ generate ได้เองโดยไม่ใช้ AI อยู่แล้ว; section นี้มีไว้ rewrite/polish เพิ่มเติม
    'article_ai' => [
        'default_profile' => 'manual',
        'profiles' => [
            // 'ollama-local' => [
            //     'label' => 'Ollama Local (free)',
            //     'provider' => 'ollama',
            //     'model' => 'llama3.1',
            //     'base_url' => 'http://127.0.0.1:11434',
            //     'free_tier' => true,
            //     'notes' => 'รัน local ฟรี ไม่ต้องมี API key'
            // ],
            // 'groq-free' => [
            //     'label' => 'Groq',
            //     'provider' => 'openai_compatible',
            //     'endpoint' => 'https://api.groq.com/openai/v1/chat/completions',
            //     'api_key_env' => 'GROQ_API_KEY',
            //     'model' => 'llama-3.3-70b-versatile',
            //     'free_tier' => true,
            //     'notes' => 'สมัคร free tier แล้ว export GROQ_API_KEY ก่อนเปิด admin'
            // ],
            // 'openrouter-free' => [
            //     'label' => 'OpenRouter Free Models',
            //     'provider' => 'openai_compatible',
            //     'endpoint' => 'https://openrouter.ai/api/v1/chat/completions',
            //     'api_key_env' => 'OPENROUTER_API_KEY',
            //     'model' => 'deepseek/deepseek-chat-v3-0324:free',
            //     'free_tier' => true,
            //     'extra_headers' => [
            //         'HTTP-Referer' => 'http://localhost',
            //         'X-Title' => 'Personal Knowledge MCP'
            //     ]
            // ],
            // 'gemini-flash' => [
            //     'label' => 'Google Gemini Flash',
            //     'provider' => 'google_gemini',
            //     'api_key_env' => 'GEMINI_API_KEY',
            //     'model' => 'gemini-2.0-flash',
            //     'free_tier' => true
            // ],
            // 'claude' => [
            //     'label' => 'Claude',
            //     'provider' => 'anthropic',
            //     'api_key_env' => 'ANTHROPIC_API_KEY',
            //     'model' => 'claude-3-5-sonnet-latest'
            // ]
        ]
    ],

    // defaults สำหรับข้อมูลที่ไม่ระบุเข้ามา
    'knowledge_defaults' => [
        'scope_type' => 'project',
        'scope_name' => 'default',
        'area' => 'general',
        'kind' => 'reference',
        'confidence' => 'draft',
        'status' => 'active',
        'source_type' => 'user_note'
    ]
];
