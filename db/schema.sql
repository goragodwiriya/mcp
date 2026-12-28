-- Personal Knowledge MCP Server
-- Database: mcp_kb
-- MySQL 5.7+ / MariaDB 10.2+

CREATE DATABASE IF NOT EXISTS mcp_kb CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE mcp_kb;

-- ------------------------------------
-- 1. Code Snippets
-- ------------------------------------
CREATE TABLE IF NOT EXISTS snippets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL COMMENT 'ชื่อ snippet',
    content TEXT NOT NULL COMMENT 'โค้ด',
    language VARCHAR(50) COMMENT 'ภาษา เช่น php, js, sql',
    tags VARCHAR(500) COMMENT 'comma-separated tags',
    usage_count INT NOT NULL DEFAULT 0 COMMENT 'จำนวนครั้งที่ถูก retrieve/ใช้งาน',
    last_used_at TIMESTAMP NULL DEFAULT NULL COMMENT 'ครั้งล่าสุดที่ถูกใช้',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FULLTEXT INDEX ft_snippets (name, content, tags),
    INDEX idx_snippets_usage (usage_count),
    INDEX idx_snippets_last_used (last_used_at)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- ------------------------------------
-- 2. Knowledge Base
-- ------------------------------------
CREATE TABLE IF NOT EXISTS knowledge (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(500) NOT NULL COMMENT 'หัวข้อ',
    content LONGTEXT NOT NULL COMMENT 'เนื้อหา',
    source VARCHAR(1000) COMMENT 'path หรือ URL ต้นทาง',
    tags VARCHAR(500) COMMENT 'comma-separated tags',
    scope_type VARCHAR(50) NOT NULL DEFAULT 'project' COMMENT 'framework, project, operations',
    scope_name VARCHAR(255) NOT NULL DEFAULT 'default' COMMENT 'เช่น Kotchasan, Now.js, project name',
    area VARCHAR(100) COMMENT 'เช่น routing, model, view, css, build, debugging',
    kind VARCHAR(50) NOT NULL DEFAULT 'reference' COMMENT 'canonical, pattern, reference, runbook, gotcha, article',
    confidence VARCHAR(50) NOT NULL DEFAULT 'draft' COMMENT 'draft, doc-based, source-validated, runtime-verified',
    status VARCHAR(50) NOT NULL DEFAULT 'active' COMMENT 'active, deprecated, superseded',
    source_type VARCHAR(50) COMMENT 'doc, source_code, imported_file, user_note',
    project_name VARCHAR(255) COMMENT 'ชื่อโปรเจกต์ถ้ามี',
    dedup_key VARCHAR(255) COMMENT 'fingerprint สำหรับ curated knowledge',
    last_verified_at TIMESTAMP NULL DEFAULT NULL COMMENT 'เวลาที่ยืนยันล่าสุด',
    usage_count INT NOT NULL DEFAULT 0 COMMENT 'จำนวนครั้งที่ถูก retrieve/ใช้งาน',
    last_used_at TIMESTAMP NULL DEFAULT NULL COMMENT 'ครั้งล่าสุดที่ถูกใช้',
    chunk_index INT DEFAULT 0 COMMENT 'ลำดับ chunk (0 = ไม่ได้แบ่ง)',
    chunk_total INT DEFAULT 1 COMMENT 'จำนวน chunk ทั้งหมด',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FULLTEXT INDEX ft_knowledge (title, content, tags),
    INDEX idx_knowledge_scope (scope_type, scope_name),
    INDEX idx_knowledge_area (area),
    INDEX idx_knowledge_kind (kind),
    INDEX idx_knowledge_status (status),
    INDEX idx_knowledge_project (project_name),
    INDEX idx_knowledge_usage (usage_count),
    INDEX idx_knowledge_last_used (last_used_at),
    UNIQUE KEY uq_knowledge_dedup (dedup_key)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- ------------------------------------
-- 2.1 Knowledge Graph Links
-- ------------------------------------
CREATE TABLE IF NOT EXISTS knowledge_revisions (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    knowledge_id INT NOT NULL COMMENT 'id เดิมใน knowledge ไม่มี FK เพราะต้องอยู่ต่อหลังแถวถูกลบ',
    action VARCHAR(20) NOT NULL COMMENT 'สิ่งที่ทำหลังเก็บฉบับนี้: update, delete',
    title VARCHAR(500) NOT NULL,
    content LONGTEXT NOT NULL,
    source VARCHAR(1000),
    tags VARCHAR(500),
    scope_type VARCHAR(50),
    scope_name VARCHAR(255),
    area VARCHAR(100),
    kind VARCHAR(50),
    confidence VARCHAR(50),
    status VARCHAR(50),
    source_type VARCHAR(50),
    project_name VARCHAR(255),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_knowledge_revisions_knowledge (knowledge_id, id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COMMENT = 'ฉบับเดิมของ knowledge ก่อนแก้หรือลบ';
CREATE TABLE IF NOT EXISTS knowledge_links (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        source_id INT NOT NULL COMMENT 'knowledge node ต้นทาง',
        target_id INT NOT NULL COMMENT 'knowledge node ปลายทาง',
        relation_type VARCHAR(50) NOT NULL DEFAULT 'related' COMMENT 'related, supports, references, synthesizes, etc.',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_knowledge_link (source_id, target_id, relation_type),
        INDEX idx_knowledge_links_source (source_id),
        INDEX idx_knowledge_links_target (target_id),
        INDEX idx_knowledge_links_relation (relation_type),
        CONSTRAINT fk_knowledge_links_source FOREIGN KEY (source_id) REFERENCES knowledge(id) ON DELETE CASCADE,
        CONSTRAINT fk_knowledge_links_target FOREIGN KEY (target_id) REFERENCES knowledge(id) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4
    COMMENT = 'Directed links between knowledge nodes for backlinks and article synthesis';

-- ------------------------------------
-- 3. Pattern Engine
-- ------------------------------------
CREATE TABLE IF NOT EXISTS patterns (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL COMMENT 'ชื่อ pattern เช่น crud_controller, auth_middleware',
    title VARCHAR(500) NOT NULL COMMENT 'หัวข้อ human-readable',
    description TEXT COMMENT 'อธิบาย pattern',
    language VARCHAR(50) COMMENT 'php, js, sql, etc.',
    input_schema TEXT COMMENT 'JSON: parameters ที่ pattern ต้องการ',
    output_schema TEXT COMMENT 'JSON: รูปแบบ output ที่คาดหวัง',
    example_input TEXT COMMENT 'JSON ตัวอย่าง input',
    example_output TEXT COMMENT 'ตัวอย่าง output / code ที่ได้',
    tags VARCHAR(500) COMMENT 'comma-separated tags',
    scope_name VARCHAR(255) DEFAULT 'default' COMMENT 'เช่น Kotchasan, Now.js',
    usage_count INT NOT NULL DEFAULT 0 COMMENT 'จำนวนครั้งที่ถูกใช้',
    last_used_at TIMESTAMP NULL DEFAULT NULL,
    confidence VARCHAR(50) NOT NULL DEFAULT 'draft'
        COMMENT 'draft, doc-based, source-validated, runtime-verified',
    status VARCHAR(50) NOT NULL DEFAULT 'active'
        COMMENT 'active, deprecated',
    promoted_from_snippet_id INT NULL COMMENT 'ถ้า promote จาก snippet',
    promoted_from_knowledge_id INT NULL COMMENT 'ถ้า promote จาก knowledge',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pattern_name (name),
    INDEX idx_pattern_language (language),
    INDEX idx_pattern_scope (scope_name),
    INDEX idx_pattern_usage (usage_count),
    INDEX idx_pattern_status (status),
    FULLTEXT INDEX ft_patterns (name, title, description, tags)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4
  COMMENT = 'Reusable coding patterns — AI ไม่ต้องคิดใหม่ทุกครั้ง';

-- ------------------------------------
-- 4. Project Memory
-- ------------------------------------
CREATE TABLE IF NOT EXISTS project_memory (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project VARCHAR(255) NOT NULL COMMENT 'ชื่อโปรเจกต์',
    key_name VARCHAR(255) NOT NULL COMMENT 'ชื่อ key',
    value TEXT NOT NULL COMMENT 'ค่า',
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_project_key (project, key_name)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- ------------------------------------
-- 5. Global Memory
-- ------------------------------------
CREATE TABLE IF NOT EXISTS global_memory (
    id INT AUTO_INCREMENT PRIMARY KEY,
    key_name VARCHAR(255) NOT NULL COMMENT 'ชื่อ key ระดับ global',
    value LONGTEXT NOT NULL COMMENT 'ค่า / guideline / decision',
    category VARCHAR(100) NOT NULL DEFAULT 'standard' COMMENT 'standard, workflow, preference, constraint, decision, pattern, glossary, checklist',
    tags VARCHAR(500) COMMENT 'comma-separated tags',
    priority INT NOT NULL DEFAULT 100 COMMENT 'ตัวเลขมาก = สำคัญกว่า',
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_global_key (key_name),
    INDEX idx_global_category (category),
    INDEX idx_global_priority (priority),
    FULLTEXT INDEX ft_global_memory (key_name, value, tags)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4;

-- ------------------------------------
-- 6. MCP Request / Response Log
-- ------------------------------------
CREATE TABLE IF NOT EXISTS mcp_request_log (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    session_id VARCHAR(64) NOT NULL COMMENT 'hex UUID ของ MCP server process (สร้างใหม่ทุก start)',
    method VARCHAR(100) NOT NULL COMMENT 'MCP method: initialize | tools/list | tools/call | ping | …',
    tool_name VARCHAR(255) NULL COMMENT 'ชื่อ tool ถ้า method = tools/call',
    request_params MEDIUMTEXT NULL COMMENT 'JSON arguments ที่ AI ส่งมา',
    response_data MEDIUMTEXT NULL COMMENT 'JSON result ที่ MCP ตอบกลับ',
    duration_ms INT NULL COMMENT 'เวลาประมวลผล (milliseconds)',
    status VARCHAR(10) NOT NULL DEFAULT 'ok' COMMENT 'ok | error',
    error_msg TEXT NULL COMMENT 'error message ถ้า status = error',
    client_name VARCHAR(255) NULL COMMENT 'clientInfo.name จาก initialize',
    client_version VARCHAR(100) NULL COMMENT 'clientInfo.version จาก initialize',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_log_session (session_id),
    INDEX idx_log_method (method),
    INDEX idx_log_tool (tool_name),
    INDEX idx_log_status (status),
    INDEX idx_log_created (created_at)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COMMENT = 'บันทึก request/response ระหว่าง AI client และ MCP server';

-- ------------------------------------
-- 7. Session Digests
-- ------------------------------------
CREATE TABLE IF NOT EXISTS session_digests (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    session_id VARCHAR(64) NOT NULL COMMENT 'อ้างถึง session_id ใน mcp_request_log',
    client_name VARCHAR(255) NULL,
    client_version VARCHAR(100) NULL,
    primary_project VARCHAR(255) NULL COMMENT 'โปรเจกต์หลักที่ตรวจพบใน session',
    project_names VARCHAR(2000) NULL COMMENT 'comma-separated รายชื่อโปรเจกต์ที่พบใน session',
    tool_summary VARCHAR(2000) NULL COMMENT 'สรุป top tools เช่น knowledge_add x3, project_remember x2',
    highlights MEDIUMTEXT NULL COMMENT 'bullet summary ของสิ่งที่ทำใน session',
    summary_text LONGTEXT NOT NULL COMMENT 'human-readable digest',
    total_calls INT NOT NULL DEFAULT 0,
    tool_calls INT NOT NULL DEFAULT 0,
    error_count INT NOT NULL DEFAULT 0,
    started_at TIMESTAMP NULL DEFAULT NULL,
    ended_at TIMESTAMP NULL DEFAULT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_session_digests_session (session_id),
    INDEX idx_session_digests_project (primary_project),
    INDEX idx_session_digests_started (started_at),
    INDEX idx_session_digests_updated (updated_at)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COMMENT = 'สรุป session จาก MCP logs เพื่อ continuity ข้าม session';