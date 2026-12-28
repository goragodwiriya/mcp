<?php
/**
 * Knowledge Tools — จัดการ Knowledge Base
 */

declare (strict_types = 1);

require_once __DIR__.'/knowledge_revisions.php';

class KnowledgeTools
{
    private array $defaults;
    private array $allowedScopeNames;
    private array $tableExistsCache = [];

    /**
     * @param PDO $pdo
     */
    public function __construct(private PDO $pdo, array $config = [])
    {
        $this->defaults = $config['knowledge_defaults'] ?? [
            'scope_type' => 'project',
            'scope_name' => 'default',
            'area' => 'general',
            'kind' => 'reference',
            'confidence' => 'draft',
            'status' => 'active',
            'source_type' => 'user_note'
        ];
        $this->allowedScopeNames = $config['allowed_scope_names'] ?? ['Kotchasan', 'Now.js'];
    }

    public function getToolDefinitions(): array
    {
        return [
            [
                'name' => 'knowledge_add',
                'description' => 'เพิ่มความรู้/เอกสาร เข้า knowledge base',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string', 'description' => 'หัวข้อ'],
                        'content' => ['type' => 'string', 'description' => 'เนื้อหา'],
                        'source' => ['type' => 'string', 'description' => 'แหล่งที่มา URL หรือ path (optional)'],
                        'tags' => ['type' => 'string', 'description' => 'comma-separated tags (optional)'],
                        'scope_type' => ['type' => 'string', 'enum' => ['framework', 'project', 'operations'], 'description' => 'ขอบเขตความรู้ (default project)'],
                        'scope_name' => ['type' => 'string', 'description' => 'เช่น Kotchasan, Now.js, project name'],
                        'area' => ['type' => 'string', 'description' => 'เช่น routing, models, views, css, build, debugging'],
                        'kind' => ['type' => 'string', 'enum' => ['canonical', 'pattern', 'reference', 'runbook', 'gotcha', 'article'], 'description' => 'ชนิดความรู้ (default reference)'],
                        'confidence' => ['type' => 'string', 'enum' => ['draft', 'doc-based', 'source-validated', 'runtime-verified'], 'description' => 'ระดับความเชื่อมั่น (default draft)'],
                        'status' => ['type' => 'string', 'enum' => ['active', 'deprecated', 'superseded'], 'description' => 'สถานะ (default active)'],
                        'source_type' => ['type' => 'string', 'enum' => ['doc', 'source_code', 'imported_file', 'user_note', 'generated'], 'description' => 'ที่มาของข้อมูล (default user_note)'],
                        'project_name' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์ (optional)'],
                        'last_verified_at' => ['type' => 'string', 'description' => 'YYYY-MM-DD HH:MM:SS (optional)']
                    ],
                    'required' => ['title', 'content']
                ]
            ],
            [
                'name' => 'knowledge_update',
                'description' => 'อัปเดตหรือแทนที่ metadata/content ของ knowledge entry ตาม ID',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'ID ของ knowledge entry'],
                        'title' => ['type' => 'string', 'description' => 'หัวข้อใหม่ (optional)'],
                        'content' => ['type' => 'string', 'description' => 'เนื้อหาใหม่ (optional)'],
                        'tags' => ['type' => 'string', 'description' => 'comma-separated tags (optional)'],
                        'scope_type' => ['type' => 'string', 'enum' => ['framework', 'project', 'operations']],
                        'scope_name' => ['type' => 'string'],
                        'area' => ['type' => 'string'],
                        'kind' => ['type' => 'string', 'enum' => ['canonical', 'pattern', 'reference', 'runbook', 'gotcha', 'article']],
                        'confidence' => ['type' => 'string', 'enum' => ['draft', 'doc-based', 'source-validated', 'runtime-verified']],
                        'status' => ['type' => 'string', 'enum' => ['active', 'deprecated', 'superseded']],
                        'source_type' => ['type' => 'string', 'enum' => ['doc', 'source_code', 'imported_file', 'user_note', 'generated']],
                        'project_name' => ['type' => 'string'],
                        'last_verified_at' => ['type' => 'string']
                    ],
                    'required' => ['id']
                ]
            ],
            [
                'name' => 'knowledge_deprecate',
                'description' => 'เปลี่ยนสถานะ knowledge เป็น deprecated โดยไม่ลบทิ้ง',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'ID ของ knowledge entry'],
                        'confidence' => ['type' => 'string', 'description' => 'optional confidence ใหม่'],
                        'last_verified_at' => ['type' => 'string', 'description' => 'optional เวลาที่ยืนยันล่าสุด']
                    ],
                    'required' => ['id']
                ]
            ],
            [
                'name' => 'knowledge_search',
                'description' => 'ค้นหาความรู้ใน knowledge base ด้วย full-text search',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'คำค้นหา'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวนผลลัพธ์ (default 5)'],
                        'scope_type' => ['type' => 'string', 'enum' => ['framework', 'project', 'operations'], 'description' => 'กรองตามขอบเขต (optional)'],
                        'scope_name' => ['type' => 'string', 'description' => 'เช่น Kotchasan, Now.js, project name (optional)'],
                        'area' => ['type' => 'string', 'description' => 'area filter (optional)'],
                        'kind' => ['type' => 'string', 'enum' => ['canonical', 'pattern', 'reference', 'runbook', 'gotcha', 'article'], 'description' => 'kind filter (optional)'],
                        'project_name' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์ (optional)'],
                        'status' => ['type' => 'string', 'enum' => ['active', 'deprecated', 'superseded', 'all'], 'description' => 'default active']
                    ],
                    'required' => ['query']
                ]
            ],
            [
                'name' => 'knowledge_report',
                'description' => 'สรุป metrics ของ knowledge base เช่น curated/reference counts, framework coverage และหมวด area',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'scope_type' => ['type' => 'string', 'enum' => ['framework', 'project', 'operations'], 'description' => 'กรองตามขอบเขต (optional)'],
                        'scope_name' => ['type' => 'string', 'description' => 'เช่น Kotchasan, Now.js, project name (optional)'],
                        'project_name' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์ (optional)'],
                        'status' => ['type' => 'string', 'enum' => ['active', 'deprecated', 'superseded', 'all'], 'description' => 'default active, use all for all statuses']
                    ]
                ]
            ],
            [
                'name' => 'knowledge_list',
                'description' => 'แสดงรายการความรู้ทั้งหมด',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'description' => 'จำนวนผลลัพธ์ (default 20)'],
                        'tags' => ['type' => 'string', 'description' => 'กรองตาม tag (optional)'],
                        'scope_type' => ['type' => 'string', 'enum' => ['framework', 'project', 'operations'], 'description' => 'กรองตามขอบเขต (optional)'],
                        'scope_name' => ['type' => 'string', 'description' => 'เช่น Kotchasan, Now.js, project name (optional)'],
                        'area' => ['type' => 'string', 'description' => 'area filter (optional)'],
                        'kind' => ['type' => 'string', 'enum' => ['canonical', 'pattern', 'reference', 'runbook', 'gotcha', 'article'], 'description' => 'kind filter (optional)'],
                        'project_name' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์ (optional)'],
                        'status' => ['type' => 'string', 'enum' => ['active', 'deprecated', 'superseded', 'all'], 'description' => 'default active']
                    ]
                ]
            ],
            [
                'name' => 'knowledge_delete',
                'description' => 'ลบความรู้ตาม ID',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'ID ของ knowledge entry']
                    ],
                    'required' => ['id']
                ]
            ],
            [
                'name' => 'knowledge_get',
                'description' => 'ดึง content เต็มของ knowledge entry ตาม ID',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'ID ของ knowledge entry'],
                        'history' => ['type' => 'boolean', 'description' => 'true = แสดงรายการฉบับเดิมก่อนแก้หรือลบ (optional)'],
                        'revision' => ['type' => 'integer', 'description' => 'เลขฉบับเดิมที่ต้องการอ่าน (optional)']
                    ],
                    'required' => ['id']
                ]
            ],
            [
                'name' => 'knowledge_link',
                'description' => 'สร้าง directed relation ระหว่าง knowledge nodes สำหรับ graph/backlinks',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'source_id' => ['type' => 'integer', 'description' => 'ID knowledge node ต้นทาง'],
                        'target_id' => ['type' => 'integer', 'description' => 'ID knowledge node ปลายทาง'],
                        'relation_type' => ['type' => 'string', 'description' => 'เช่น related, supports, references, synthesizes'],
                        'bidirectional' => ['type' => 'boolean', 'description' => 'true = สร้าง reverse link ด้วย']
                    ],
                    'required' => ['source_id', 'target_id']
                ]
            ],
            [
                'name' => 'knowledge_related',
                'description' => 'ดึง related nodes และ backlinks ของ knowledge node จาก knowledge graph',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'ID ของ knowledge entry'],
                        'direction' => ['type' => 'string', 'description' => 'outgoing, incoming, both (default both)'],
                        'relation_type' => ['type' => 'string', 'description' => 'กรอง relation_type (optional)'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวนสูงสุดต่อ section (default 12)']
                    ],
                    'required' => ['id']
                ]
            ],
            [
                'name' => 'knowledge_generate_article',
                'description' => 'สร้าง article draft จาก topic หรือ tag โดยดึง knowledge nodes และ graph links มาสรุป แล้วบันทึกกลับเป็น knowledge node kind=article',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'topic' => ['type' => 'string', 'description' => 'topic หลักที่ต้องการสังเคราะห์ (optional ถ้ามี tag)'],
                        'tag' => ['type' => 'string', 'description' => 'tag หลักที่ต้องการดึงความรู้ (optional ถ้ามี topic)'],
                        'scope_type' => ['type' => 'string', 'enum' => ['framework', 'project', 'operations'], 'description' => 'กรองตามขอบเขต (optional)'],
                        'scope_name' => ['type' => 'string', 'description' => 'scope_name (optional)'],
                        'project_name' => ['type' => 'string', 'description' => 'project_name (optional)'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวน seed nodes (default 6, max 12)'],
                        'persist' => ['type' => 'boolean', 'description' => 'false = สร้าง draft แต่ไม่บันทึกลง DB']
                    ]
                ]
            ],
            [
                'name' => 'knowledge_delete_source',
                'description' => 'ลบ knowledge ทุก chunk ที่มาจาก source เดียวกัน (path หรือ URL)',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'source' => ['type' => 'string', 'description' => 'source path หรือ URL ที่ต้องการลบทั้งหมด']
                    ],
                    'required' => ['source']
                ]
            ]
        ];
    }

    /**
     * @param string $name
     * @param array $args
     */
    public function handle(string $name, array $args): mixed
    {
        return match ($name) {
            'knowledge_add' => $this->add($args),
            'knowledge_update' => $this->update($args),
            'knowledge_deprecate' => $this->deprecate($args),
            'knowledge_search' => $this->search($args),
            'knowledge_report' => $this->report($args),
            'knowledge_list' => $this->list($args),
            'knowledge_delete' => $this->delete($args),
            'knowledge_get' => $this->get($args),
            'knowledge_link' => $this->link($args),
            'knowledge_related' => $this->related($args),
            'knowledge_generate_article' => $this->generateArticle($args),
            'knowledge_delete_source' => $this->deleteSource($args),
            default => throw new InvalidArgumentException("Unknown knowledge tool: $name"),
        };
    }

    /**
     * @param array $args
     */
    private function add(array $args): string
    {
        $meta = $this->normalizeMetadata($args);
        $stmt = $this->pdo->prepare(
            'INSERT INTO knowledge (title, content, source, tags, scope_type, scope_name, area, kind, confidence, status, source_type, project_name, last_verified_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $args['title'],
            $args['content'],
            $args['source'] ?? null,
            $args['tags'] ?? null,
            $meta['scope_type'],
            $meta['scope_name'],
            $meta['area'],
            $meta['kind'],
            $meta['confidence'],
            $meta['status'],
            $meta['source_type'],
            $meta['project_name'],
            $meta['last_verified_at']
        ]);
        $id = $this->pdo->lastInsertId();
        return "✅ เพิ่มความรู้ '{$args['title']}' สำเร็จ (ID: $id, {$meta['scope_type']}:{$meta['scope_name']})";
    }

    /**
     * @param array $args
     */
    private function update(array $args): string
    {
        $id = (int) $args['id'];
        $stmt = $this->pdo->prepare('SELECT * FROM knowledge WHERE id = ?');
        $stmt->execute([$id]);
        $current = $stmt->fetch();
        if (!$current) {
            return "❌ ไม่พบ knowledge ID $id";
        }

        $merged = array_merge($current, $args);
        $meta = $this->normalizeMetadata($merged);
        $changed = array_filter(
            KNOWLEDGE_REVISION_FIELDS,
            static fn(string $field): bool => (string) ($meta[$field] ?? $merged[$field] ?? '') !== (string) ($current[$field] ?? '')
        );
        if (!empty($changed)) {
            knowledgeKeepRevision($this->pdo, 'update', 'id = ?', [$id]);
        }
        $stmt = $this->pdo->prepare(
            'UPDATE knowledge
             SET title = ?, content = ?, tags = ?, scope_type = ?, scope_name = ?, area = ?, kind = ?, confidence = ?, status = ?, source_type = ?, project_name = ?, last_verified_at = ?
             WHERE id = ?'
        );
        $stmt->execute([
            $merged['title'],
            $merged['content'],
            $merged['tags'] ?? null,
            $meta['scope_type'],
            $meta['scope_name'],
            $meta['area'],
            $meta['kind'],
            $meta['confidence'],
            $meta['status'],
            $meta['source_type'],
            $meta['project_name'],
            $meta['last_verified_at'],
            $id
        ]);

        return "✅ อัปเดต knowledge ID $id เรียบร้อย";
    }

    /**
     * @param array $args
     */
    private function deprecate(array $args): string
    {
        $id = (int) $args['id'];
        $stmt = $this->pdo->prepare('SELECT id, title FROM knowledge WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            return "❌ ไม่พบ knowledge ID $id";
        }

        knowledgeKeepRevision($this->pdo, 'update', "id = ? AND status <> 'deprecated'", [$id]);
        $stmt = $this->pdo->prepare(
            'UPDATE knowledge SET status = ?, confidence = COALESCE(?, confidence), last_verified_at = COALESCE(?, last_verified_at) WHERE id = ?'
        );
        $stmt->execute([
            'deprecated',
            $args['confidence'] ?? null,
            $args['last_verified_at'] ?? null,
            $id
        ]);

        return "🗃️ เปลี่ยน '{$row['title']}' (ID: $id) เป็น deprecated แล้ว";
    }

    /**
     * @param array $args
     */
    private function search(array $args): string
    {
        $query = $args['query'];
        $limit = (int) ($args['limit'] ?? 5);
        [$filters, $bind] = $this->buildFilters($args, true);
        $orderBy = $this->buildCuratedFirstOrderBy($query);

        // Full-text search ก่อน
        $stmt = $this->pdo->prepare(
            "SELECT id, title, source, tags, scope_type, scope_name, area, kind, confidence, status, project_name, chunk_index, chunk_total,
                    LEFT(content, 1000) AS preview
             FROM knowledge
             WHERE MATCH(title, content, tags) AGAINST(? IN BOOLEAN MODE)$filters
             ORDER BY $orderBy
             LIMIT $limit"
        );
        $stmt->execute(array_merge([$query.'*'], $bind, [$query.'*']));
        $results = $stmt->fetchAll();

        if (empty($results)) {
            // Fallback: LIKE search
            $stmt = $this->pdo->prepare(
                "SELECT id, title, source, tags, scope_type, scope_name, area, kind, confidence, status, project_name, chunk_index, chunk_total,
                        LEFT(content, 1000) AS preview
                 FROM knowledge
                 WHERE (title LIKE ? OR content LIKE ? OR tags LIKE ?)$filters
                 ORDER BY ".$this->buildFallbackCuratedFirstOrderBy()."
                 LIMIT $limit"
            );
            $stmt->execute(array_merge(["%$query%", "%$query%", "%$query%"], $bind));
            $results = $stmt->fetchAll();
        }

        if (empty($results)) {
            return "🔍 ไม่พบความรู้ที่ตรงกับ '$query'";
        }

        $out = "🔍 พบ ".count($results)." รายการสำหรับ '$query':\n\n";
        foreach ($results as $r) {
            $out .= "═══════════════════════\n";
            $out .= "📄 [{$r['id']}] {$r['title']}";
            if ($r['chunk_total'] > 1) {
                $out .= " (ส่วนที่ ".($r['chunk_index'] + 1)."/{$r['chunk_total']})";
            }

            $out .= "\n";
            $out .= "🧭 {$r['scope_type']}: {$r['scope_name']}";
            if (!empty($r['project_name'])) {
                $out .= " | project: {$r['project_name']}";
            }
            if (!empty($r['area'])) {
                $out .= " | area: {$r['area']}";
            }
            $out .= "\n";
            $out .= "📌 {$r['kind']} | {$r['confidence']} | {$r['status']}\n";
            if ($r['tags']) {
                $out .= "🏷️  {$r['tags']}\n";
            }

            if ($r['source']) {
                $out .= "🔗 {$r['source']}\n";
            }

            $out .= "\n{$r['preview']}";
            if (strlen($r['preview']) >= 1000) {
                $out .= "\n...";
            }

            $out .= "\n\n";
        }
        return $out;
    }

    private function list(array $args): string
    {
        $limit = (int) ($args['limit'] ?? 20);
        [$filters, $bind] = $this->buildFilters($args, false);

        $sql = 'SELECT id, title, source, tags, scope_type, scope_name, area, kind, confidence, status, project_name, chunk_index, chunk_total, created_at FROM knowledge';
        $sql .= $filters;
        $sql .= ' ORDER BY '.$this->buildFallbackCuratedFirstOrderBy().", created_at DESC LIMIT $limit";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($bind);
        $results = $stmt->fetchAll();

        if (empty($results)) {
            return "🧠 ยังไม่มี knowledge entries";
        }

        $out = "🧠 Knowledge Base (".count($results)." รายการ):\n\n";
        foreach ($results as $r) {
            $out .= "  #{$r['id']} {$r['title']}";
            if ($r['chunk_total'] > 1) {
                $out .= " [chunk ".($r['chunk_index'] + 1)."/{$r['chunk_total']}]";
            }

            $out .= " — {$r['scope_type']}:{$r['scope_name']}";
            if (!empty($r['area'])) {
                $out .= " | {$r['area']}";
            }
            $out .= " | {$r['kind']} | {$r['confidence']}";
            if (!empty($r['project_name'])) {
                $out .= " | project={$r['project_name']}";
            }
            if ($r['tags']) {
                $out .= " | tags={$r['tags']}";
            }
            $out .= "\n";
        }
        return $out;
    }

    /**
     * @param array $args
     * @return mixed
     */
    private function report(array $args): string
    {
        [$filters, $bind] = $this->buildFilters($args, false);
        [$areaFilters, $areaBind] = $this->buildAreaFilters($args);

        $summaryStmt = $this->pdo->prepare(
            'SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN kind IN (\'canonical\', \'pattern\', \'runbook\', \'gotcha\') THEN 1 ELSE 0 END) AS curated_total,
                SUM(CASE WHEN kind = \'reference\' THEN 1 ELSE 0 END) AS reference_total,
                SUM(CASE WHEN scope_type = \'framework\' THEN 1 ELSE 0 END) AS framework_total,
                SUM(CASE WHEN scope_type = \'project\' THEN 1 ELSE 0 END) AS project_total,
                SUM(CASE WHEN scope_type = \'operations\' THEN 1 ELSE 0 END) AS operations_total
             FROM knowledge'.$filters
        );
        $summaryStmt->execute($bind);
        $summary = $summaryStmt->fetch() ?: [];

        $kindStmt = $this->pdo->prepare(
            'SELECT kind, COUNT(*) AS total
             FROM knowledge'.$filters.'
             GROUP BY kind
             ORDER BY FIELD(kind, \'canonical\', \'pattern\', \'runbook\', \'gotcha\', \'reference\'), total DESC'
        );
        $kindStmt->execute($bind);
        $kindRows = $kindStmt->fetchAll();

        $scopeStmt = $this->pdo->prepare(
            'SELECT scope_type, scope_name, COUNT(*) AS total
             FROM knowledge'.$filters.'
             GROUP BY scope_type, scope_name
             ORDER BY scope_type ASC, total DESC, scope_name ASC'
        );
        $scopeStmt->execute($bind);
        $scopeRows = $scopeStmt->fetchAll();

        $areaStmt = $this->pdo->prepare(
            'SELECT area, COUNT(*) AS total,
                    SUM(CASE WHEN kind IN (\'canonical\', \'pattern\', \'runbook\', \'gotcha\') THEN 1 ELSE 0 END) AS curated_total
           FROM knowledge'.$areaFilters.'
             GROUP BY area
             ORDER BY curated_total DESC, total DESC, area ASC'
        );
        $areaStmt->execute($areaBind);
        $areaRows = $areaStmt->fetchAll();

        $confidenceStmt = $this->pdo->prepare(
            'SELECT confidence, COUNT(*) AS total
             FROM knowledge'.$filters.'
             GROUP BY confidence
             ORDER BY FIELD(confidence, \'runtime-verified\', \'source-validated\', \'doc-based\', \'draft\'), total DESC'
        );
        $confidenceStmt->execute($bind);
        $confidenceRows = $confidenceStmt->fetchAll();

        $out = "📊 Knowledge Report\n\n";
        $out .= 'Total: '.(int) ($summary['total'] ?? 0)."\n";
        $out .= 'Curated: '.(int) ($summary['curated_total'] ?? 0)."\n";
        $out .= 'Reference: '.(int) ($summary['reference_total'] ?? 0)."\n";
        $out .= 'Framework: '.(int) ($summary['framework_total'] ?? 0)."\n";
        $out .= 'Project: '.(int) ($summary['project_total'] ?? 0)."\n";
        $out .= 'Operations: '.(int) ($summary['operations_total'] ?? 0)."\n\n";

        $out .= "Kinds:\n";
        foreach ($kindRows as $row) {
            $out .= '  - '.$row['kind'].': '.$row['total']."\n";
        }

        $out .= "\nScopes:\n";
        foreach ($scopeRows as $row) {
            $out .= '  - '.$row['scope_type'].':'.$row['scope_name'].' = '.$row['total']."\n";
        }

        $out .= "\nTop areas:\n";
        foreach (array_slice($areaRows, 0, 10) as $row) {
            $out .= '  - '.$row['area'].': total='.$row['total'].', curated='.$row['curated_total']."\n";
        }

        $out .= "\nConfidence:\n";
        foreach ($confidenceRows as $row) {
            $out .= '  - '.$row['confidence'].': '.$row['total']."\n";
        }

        return $out;
    }

    /**
     * @param array $args
     */
    private function buildAreaFilters(array $args): array
    {
        [$filters, $bind] = $this->buildFilters($args, false);

        if ($filters === '') {
            return [' WHERE area IS NOT NULL AND area != \'\'', []];
        }

        return [$filters.' AND area IS NOT NULL AND area != \'\'', $bind];
    }

    /**
     * @param array $args
     */
    private function delete(array $args): string
    {
        $id = (int) $args['id'];
        $stmt = $this->pdo->prepare('SELECT title FROM knowledge WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            return "❌ ไม่พบ knowledge ID $id";
        }

        knowledgeKeepRevision($this->pdo, 'delete', 'id = ?', [$id]);
        $this->pdo->prepare('DELETE FROM knowledge WHERE id = ?')->execute([$id]);
        return "🗑️ ลบ '{$row['title']}' (ID: $id) เรียบร้อย (ดูฉบับเดิมด้วย knowledge_get id=$id history=true)";
    }

    /**
     * @param array $args
     */
    private function get(array $args): string
    {
        $id = (int) $args['id'];
        $revision = max(0, (int) ($args['revision'] ?? 0));
        if ($revision > 0 || !empty($args['history'])) {
            return knowledgeRevisionText($this->pdo, $id, $revision);
        }
        $stmt = $this->pdo->prepare(
            'SELECT id, title, content, source, tags, scope_type, scope_name, area, kind, confidence, status, source_type, project_name, last_verified_at, chunk_index, chunk_total, created_at
             FROM knowledge WHERE id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            return "❌ ไม่พบ knowledge ID $id";
        }

        $out = "📄 [{$row['id']}] {$row['title']}\n";
        if ($row['chunk_total'] > 1) {
            $out .= "📑 ส่วนที่ ".($row['chunk_index'] + 1)."/{$row['chunk_total']}\n";
        }
        if ($row['tags']) {
            $out .= "🏷️  {$row['tags']}\n";
        }
        $out .= "🧭 {$row['scope_type']}: {$row['scope_name']}\n";
        if (!empty($row['project_name'])) {
            $out .= "📁 project: {$row['project_name']}\n";
        }
        if (!empty($row['area'])) {
            $out .= "🗂️  area: {$row['area']}\n";
        }
        $out .= "📌 {$row['kind']} | {$row['confidence']} | {$row['status']}\n";
        if (!empty($row['source_type'])) {
            $out .= "📚 source_type: {$row['source_type']}\n";
        }
        if (!empty($row['last_verified_at'])) {
            $out .= "✅ verified: {$row['last_verified_at']}\n";
        }

        if ($row['source']) {
            $out .= "🔗 {$row['source']}\n";
        }

        $out .= "🕐 {$row['created_at']}\n\n";
        $out .= $row['content'];
        return $out;
    }

    /**
     * @param array $args
     */
    private function deleteSource(array $args): string
    {
        $source = $args['source'];
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM knowledge WHERE source = ?');
        $stmt->execute([$source]);
        $count = (int) $stmt->fetchColumn();
        if ($count === 0) {
            return "❌ ไม่พบ knowledge ที่มี source: $source";
        }

        knowledgeKeepRevision($this->pdo, 'delete', 'source = ?', [$source]);
        $this->pdo->prepare('DELETE FROM knowledge WHERE source = ?')->execute([$source]);
        return "🗑️ ลบ knowledge ($count รายการ/chunks) ของ source '$source' เรียบร้อย";
    }

    /**
     * @param array $args
     */
    private function link(array $args): string
    {
        if (!$this->tableExists('knowledge_links')) {
            return $this->knowledgeGraphUnavailableMessage();
        }

        $sourceId = (int) ($args['source_id'] ?? 0);
        $targetId = (int) ($args['target_id'] ?? 0);
        if ($sourceId <= 0 || $targetId <= 0) {
            return '❌ กรุณาระบุ source_id และ target_id ให้ถูกต้อง';
        }
        if ($sourceId === $targetId) {
            return '❌ source_id และ target_id ต้องไม่ซ้ำกัน';
        }

        $source = $this->fetchKnowledgeNode($sourceId);
        $target = $this->fetchKnowledgeNode($targetId);
        if (!$source || !$target) {
            return '❌ ไม่พบ knowledge node สำหรับการเชื่อม relation';
        }

        $relationType = $this->normalizeRelationType((string) ($args['relation_type'] ?? 'related'));
        $bidirectional = !empty($args['bidirectional']);

        $this->upsertKnowledgeLink($sourceId, $targetId, $relationType);
        if ($bidirectional) {
            $this->upsertKnowledgeLink($targetId, $sourceId, $relationType);
        }

        $out = "🔗 เชื่อม knowledge graph แล้ว\n";
        $out .= "{$source['id']} {$source['title']} -> {$target['id']} {$target['title']} | relation={$relationType}";
        if ($bidirectional) {
            $out .= ' | bidirectional=true';
        }

        return $out;
    }

    /**
     * @param array $args
     */
    private function related(array $args): string
    {
        if (!$this->tableExists('knowledge_links')) {
            return $this->knowledgeGraphUnavailableMessage();
        }

        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) {
            return '❌ กรุณาระบุ id ของ knowledge entry';
        }

        $node = $this->fetchKnowledgeNode($id);
        if (!$node) {
            return "❌ ไม่พบ knowledge ID $id";
        }

        $direction = strtolower(trim((string) ($args['direction'] ?? 'both')));
        if (!in_array($direction, ['both', 'outgoing', 'incoming'], true)) {
            return '❌ direction ต้องเป็น outgoing, incoming หรือ both';
        }

        $relationType = trim((string) ($args['relation_type'] ?? ''));
        if ($relationType !== '') {
            $relationType = $this->normalizeRelationType($relationType);
        }
        $limit = max(1, min((int) ($args['limit'] ?? 12), 30));

        $outgoing = $direction !== 'incoming'
            ? $this->fetchKnowledgeLinks($id, 'outgoing', $relationType, $limit)
            : [];
        $incoming = $direction !== 'outgoing'
            ? $this->fetchKnowledgeLinks($id, 'incoming', $relationType, $limit)
            : [];

        if (empty($outgoing) && empty($incoming)) {
            return "🔗 ยังไม่มี related nodes สำหรับ [{$node['id']}] {$node['title']}";
        }

        $out = "🔗 Related knowledge for [{$node['id']}] {$node['title']}\n";
        $out .= "🧭 {$node['scope_type']}:{$node['scope_name']}";
        if (!empty($node['project_name'])) {
            $out .= " | project={$node['project_name']}";
        }
        if (!empty($node['area'])) {
            $out .= " | area={$node['area']}";
        }
        $out .= "\n\n";

        if ($direction !== 'incoming') {
            $out .= $this->formatKnowledgeLinkSection('Outgoing links', $outgoing);
        }
        if ($direction === 'both') {
            $out .= "\n";
        }
        if ($direction !== 'outgoing') {
            $out .= $this->formatKnowledgeLinkSection('Backlinks', $incoming);
        }

        return rtrim($out);
    }

    /**
     * @param array $args
     */
    private function generateArticle(array $args): string
    {
        if (!$this->tableExists('knowledge_links')) {
            return $this->knowledgeGraphUnavailableMessage();
        }

        $topic = trim((string) ($args['topic'] ?? ''));
        $tag = trim((string) ($args['tag'] ?? ''));
        if ($topic === '' && $tag === '') {
            return '❌ กรุณาระบุ topic หรือ tag อย่างน้อยหนึ่งค่า';
        }

        $limit = max(2, min((int) ($args['limit'] ?? 6), 12));
        $persist = !array_key_exists('persist', $args) || (bool) $args['persist'];
        $seedRows = $this->findArticleSeedRows($topic, $tag, $args, $limit);
        if (empty($seedRows)) {
            $label = $topic !== '' ? $topic : $tag;
            return "🔍 ไม่พบ knowledge nodes สำหรับสร้าง article จาก '$label'";
        }

        $neighborRows = $this->fetchLinkedNeighbors(array_column($seedRows, 'id'), max(4, $limit));
        $articleTitle = $this->buildArticleTitle($topic, $tag, $seedRows);
        $articleMeta = $this->inferArticleMetadata($args, $seedRows);
        $articleTags = $this->buildArticleTags($topic, $tag, $seedRows, $neighborRows);
        $articleBody = $this->buildArticleMarkdown($articleTitle, $topic, $tag, $seedRows, $neighborRows);

        if (!$persist) {
            $out = "📝 Article draft (not persisted)\n";
            $out .= 'Seed nodes: '.count($seedRows).' | linked topics: '.count($neighborRows)."\n";
            $out .= "Tags: $articleTags\n\n";
            $out .= $articleBody;

            return $out;
        }

        $dedupKey = $this->buildArticleDedupKey($topic, $tag, $articleMeta);
        $source = 'generated:'.($topic !== '' ? 'topic:'.$this->slugify($topic) : 'tag:'.$this->slugify($tag));

        $stmt = $this->pdo->prepare(
            'INSERT INTO knowledge
             (title, content, source, tags, scope_type, scope_name, area, kind, confidence, status, source_type, project_name, dedup_key, last_verified_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE
               id = LAST_INSERT_ID(id),
               title = VALUES(title),
               content = VALUES(content),
               source = VALUES(source),
               tags = VALUES(tags),
               scope_type = VALUES(scope_type),
               scope_name = VALUES(scope_name),
               area = VALUES(area),
               kind = VALUES(kind),
               confidence = VALUES(confidence),
               status = VALUES(status),
               source_type = VALUES(source_type),
               project_name = VALUES(project_name),
               last_verified_at = NOW(),
               updated_at = NOW()'
        );
        $stmt->execute([
            $articleTitle,
            $articleBody,
            $source,
            $articleTags,
            $articleMeta['scope_type'],
            $articleMeta['scope_name'],
            'article',
            'article',
            'draft',
            'active',
            'generated',
            $articleMeta['project_name'],
            $dedupKey
        ]);
        $articleId = (int) $this->pdo->lastInsertId();

        $cleanupStmt = $this->pdo->prepare("DELETE FROM knowledge_links WHERE source_id = ? AND relation_type = 'synthesizes'");
        $cleanupStmt->execute([$articleId]);
        foreach ($seedRows as $row) {
            if ((int) $row['id'] === $articleId) {
                continue;
            }
            $this->upsertKnowledgeLink($articleId, (int) $row['id'], 'synthesizes');
        }

        $out = "📝 Generated article draft '{$articleTitle}' (ID: {$articleId})\n";
        $out .= 'Seed nodes: '.count($seedRows).' | linked topics: '.count($neighborRows)."\n";
        $out .= "🧭 {$articleMeta['scope_type']}:{$articleMeta['scope_name']}";
        if (!empty($articleMeta['project_name'])) {
            $out .= " | project={$articleMeta['project_name']}";
        }
        $out .= "\n";
        $out .= "🏷️  {$articleTags}\n";
        $out .= "🔗 Backlinks ready via relation=synthesizes\n\n";
        $out .= $articleBody;

        return $out;
    }

    /**
     * @param int $id
     */
    private function fetchKnowledgeNode(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, title, scope_type, scope_name, area, kind, project_name, status
             FROM knowledge
             WHERE id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    /**
     * @param int $sourceId
     * @param int $targetId
     * @param string $relationType
     */
    private function upsertKnowledgeLink(int $sourceId, int $targetId, string $relationType): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO knowledge_links (source_id, target_id, relation_type)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE updated_at = CURRENT_TIMESTAMP'
        );
        $stmt->execute([$sourceId, $targetId, $relationType]);
    }

    /**
     * @param int $id
     * @param string $direction
     * @param string $relationType
     * @param int $limit
     */
    private function fetchKnowledgeLinks(int $id, string $direction, string $relationType, int $limit): array
    {
        $joinColumn = $direction === 'outgoing' ? 'l.target_id' : 'l.source_id';
        $filterColumn = $direction === 'outgoing' ? 'l.source_id' : 'l.target_id';

        $sql = "SELECT l.relation_type, k.id, k.title, k.kind, k.scope_type, k.scope_name, k.area, k.project_name
                FROM knowledge_links l
                JOIN knowledge k ON k.id = {$joinColumn}
                WHERE {$filterColumn} = ? AND k.status = 'active'";
        $bind = [$id];
        if ($relationType !== '') {
            $sql .= ' AND l.relation_type = ?';
            $bind[] = $relationType;
        }
        $sql .= "
                ORDER BY
                    CASE l.relation_type
                        WHEN 'synthesizes' THEN 1
                        WHEN 'supports' THEN 2
                        WHEN 'references' THEN 3
                        WHEN 'related' THEN 4
                        ELSE 5
                    END,
                    CASE k.kind
                        WHEN 'article' THEN 1
                        WHEN 'canonical' THEN 2
                        WHEN 'pattern' THEN 3
                        WHEN 'runbook' THEN 4
                        WHEN 'gotcha' THEN 5
                        ELSE 6
                    END,
                    k.updated_at DESC
                LIMIT {$limit}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($bind);

        return $stmt->fetchAll();
    }

    /**
     * @param string $title
     * @param array $rows
     */
    private function formatKnowledgeLinkSection(string $title, array $rows): string
    {
        $out = $title.":\n";
        if (empty($rows)) {
            return $out."  - ไม่มี\n";
        }

        foreach ($rows as $row) {
            $out .= "  - [{$row['relation_type']}] {$row['id']} {$row['title']} | {$row['kind']} | {$row['scope_type']}:{$row['scope_name']}";
            if (!empty($row['project_name'])) {
                $out .= " | project={$row['project_name']}";
            }
            if (!empty($row['area'])) {
                $out .= " | area={$row['area']}";
            }
            $out .= "\n";
        }

        return $out;
    }

    /**
     * @param string $topic
     * @param string $tag
     * @param array $args
     * @param int $limit
     */
    private function findArticleSeedRows(string $topic, string $tag, array $args, int $limit): array
    {
        $conditions = ["status = 'active'", "kind <> 'article'"];
        $bind = [];

        if ($topic !== '') {
            $conditions[] = '(title LIKE ? OR content LIKE ? OR tags LIKE ?)';
            $bind[] = '%'.$topic.'%';
            $bind[] = '%'.$topic.'%';
            $bind[] = '%'.$topic.'%';
        }
        if ($tag !== '') {
            $conditions[] = 'tags LIKE ?';
            $bind[] = '%'.$tag.'%';
        }

        foreach (['scope_type', 'scope_name', 'project_name'] as $field) {
            if (!empty($args[$field])) {
                $conditions[] = $field.' = ?';
                $bind[] = (string) $args[$field];
            }
        }

        $sql = 'SELECT id, title, content, tags, scope_type, scope_name, area, kind, confidence, project_name, updated_at
                FROM knowledge
                WHERE '.implode(' AND ', $conditions).'
                ORDER BY '.$this->buildFallbackCuratedFirstOrderBy().", updated_at DESC
                LIMIT {$limit}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($bind);

        return $stmt->fetchAll();
    }

    /**
     * @param array $seedIds
     * @param int $limit
     */
    private function fetchLinkedNeighbors(array $seedIds, int $limit): array
    {
        $seedIds = array_values(array_unique(array_map('intval', $seedIds)));
        if (empty($seedIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($seedIds), '?'));
        $sql = "SELECT l.relation_type, k.id, k.title, k.tags, k.area, k.kind, k.scope_type, k.scope_name, k.project_name,
                       LEFT(k.content, 500) AS preview
                FROM knowledge_links l
                JOIN knowledge k ON k.id = l.target_id
                WHERE l.source_id IN ({$placeholders})
                  AND k.status = 'active'
                ORDER BY
                    CASE l.relation_type
                        WHEN 'supports' THEN 1
                        WHEN 'references' THEN 2
                        WHEN 'related' THEN 3
                        ELSE 4
                    END,
                    k.updated_at DESC
                LIMIT {$limit}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($seedIds);
        $rows = $stmt->fetchAll();

        $unique = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if (!isset($unique[$id])) {
                $unique[$id] = $row;
            }
        }

        return array_values($unique);
    }

    /**
     * @param string $topic
     * @param string $tag
     * @param array $seedRows
     */
    private function buildArticleTitle(string $topic, string $tag, array $seedRows): string
    {
        if ($topic !== '') {
            return 'Article: '.$topic;
        }
        if ($tag !== '') {
            return 'Article: tag/'.$tag;
        }

        return 'Article: '.($seedRows[0]['title'] ?? 'knowledge draft');
    }

    /**
     * @param array $args
     * @param array $seedRows
     */
    private function inferArticleMetadata(array $args, array $seedRows): array
    {
        $scopeType = trim((string) ($args['scope_type'] ?? ''));
        $scopeName = trim((string) ($args['scope_name'] ?? ''));
        $projectName = trim((string) ($args['project_name'] ?? ''));

        if ($scopeType === '') {
            $scopeType = (string) ($seedRows[0]['scope_type'] ?? $this->defaults['scope_type']);
        }
        if ($scopeName === '') {
            $scopeName = (string) ($seedRows[0]['scope_name'] ?? $this->defaults['scope_name']);
        }
        if ($projectName === '') {
            $projects = array_values(array_unique(array_filter(array_map(
                static fn(array $row): string => trim((string) ($row['project_name'] ?? '')),
                $seedRows
            ))));
            if (count($projects) === 1) {
                $projectName = $projects[0];
            }
        }

        return [
            'scope_type' => $scopeType,
            'scope_name' => $scopeName,
            'project_name' => $projectName !== '' ? $projectName : null
        ];
    }

    /**
     * @param string $topic
     * @param string $tag
     * @param array $seedRows
     * @param array $neighborRows
     */
    private function buildArticleTags(string $topic, string $tag, array $seedRows, array $neighborRows): string
    {
        $tags = ['article', 'generated'];
        if ($tag !== '') {
            $tags[] = $tag;
        }
        if ($topic !== '') {
            $tags[] = 'topic:'.$this->slugify($topic);
        }

        foreach (array_merge($seedRows, $neighborRows) as $row) {
            foreach ($this->splitTags((string) ($row['tags'] ?? '')) as $item) {
                $tags[] = $item;
                if (count(array_unique($tags)) >= 12) {
                    break 2;
                }
            }
        }

        return implode(',', array_values(array_unique(array_filter($tags))));
    }

    /**
     * @param string $articleTitle
     * @param string $topic
     * @param string $tag
     * @param array $seedRows
     * @param array $neighborRows
     */
    private function buildArticleMarkdown(string $articleTitle, string $topic, string $tag, array $seedRows, array $neighborRows): string
    {
        $out = '# '.$articleTitle."\n\n";
        $out .= '> Generated from '.count($seedRows).' seed nodes';
        if ($topic !== '') {
            $out .= ' | topic: '.$topic;
        }
        if ($tag !== '') {
            $out .= ' | tag: '.$tag;
        }
        if (!empty($neighborRows)) {
            $out .= ' | linked topics: '.count($neighborRows);
        }
        $out .= "\n\n";

        $out .= "## Overview\n\n";
        $titles = array_map(static fn(array $row): string => (string) $row['title'], $seedRows);
        $out .= 'This draft synthesizes '.count($seedRows).' knowledge nodes';
        if ($topic !== '') {
            $out .= " around '".$topic."'";
        } elseif ($tag !== '') {
            $out .= " tagged '".$tag."'";
        }
        $out .= '. Core anchors: '.implode(', ', array_slice($titles, 0, 3));
        if (count($titles) > 3) {
            $out .= ', and related notes';
        }
        $out .= ".\n\n";

        $out .= "## Key Points\n\n";
        foreach ($seedRows as $index => $row) {
            $out .= ($index + 1).'. **'.$row['title'].'**';
            $meta = [$row['kind']];
            if (!empty($row['area'])) {
                $meta[] = $row['area'];
            }
            $out .= ' ('.implode(' | ', $meta).")\n";
            $out .= '   '.$this->summarizeContent((string) $row['content'])."\n";
        }

        $grouped = [];
        foreach ($seedRows as $row) {
            $area = trim((string) ($row['area'] ?? ''));
            if ($area === '') {
                $area = 'general';
            }
            $grouped[$area][] = $row;
        }

        foreach ($grouped as $area => $rows) {
            $heading = ucwords(str_replace(['_', '-'], ' ', $area));
            $out .= "\n## {$heading}\n\n";
            foreach ($rows as $row) {
                $out .= '### '.$row['title']."\n\n";
                $out .= $this->summarizeContent((string) $row['content'], 360)."\n\n";
            }
        }

        if (!empty($neighborRows)) {
            $out .= "## Related Topics\n\n";
            foreach ($neighborRows as $row) {
                $out .= '- [['.$row['title'].']]';
                $meta = [(string) $row['relation_type']];
                if (!empty($row['area'])) {
                    $meta[] = (string) $row['area'];
                }
                $out .= ' ('.implode(' | ', $meta).")\n";
                $out .= '  '.$this->summarizeContent((string) ($row['preview'] ?? ''), 160)."\n";
            }
            $out .= "\n";
        }

        $out .= "## Source Nodes\n\n";
        foreach ($seedRows as $row) {
            $out .= '- [['.$row['title'].']] (#'.$row['id'].' | '.$row['kind'].")\n";
        }

        return $out;
    }

    /**
     * @param string $text
     */
    private function summarizeContent(string $text, int $length = 220): string
    {
        $summary = trim((string) preg_replace('/\s+/', ' ', strip_tags($text)));
        if ($summary === '') {
            return 'No summary available.';
        }
        if (mb_strlen($summary) <= $length) {
            return $summary;
        }

        $snippet = mb_substr($summary, 0, $length);
        $sentenceEnd = max(
            (int) mb_strrpos($snippet, '.'),
            (int) mb_strrpos($snippet, '!'),
            (int) mb_strrpos($snippet, '?')
        );
        if ($sentenceEnd > (int) floor($length / 2)) {
            return rtrim(mb_substr($snippet, 0, $sentenceEnd + 1));
        }

        return rtrim($snippet)."…";
    }

    /**
     * @param string $tags
     */
    private function splitTags(string $tags): array
    {
        return array_values(array_filter(array_map(
            static fn(string $item): string => trim($item),
            explode(',', $tags)
        )));
    }

    /**
     * @param string $value
     */
    private function slugify(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9]+/i', '-', $value) ?? '';
        $value = trim($value, '-');

        return $value !== '' ? $value : 'article';
    }

    /**
     * @param string $topic
     * @param string $tag
     * @param array $meta
     */
    private function buildArticleDedupKey(string $topic, string $tag, array $meta): string
    {
        $label = $topic !== '' ? $topic : 'tag-'.$tag;

        return 'article::'.$meta['scope_type'].'::'.$meta['scope_name'].'::'.($meta['project_name'] ?? 'global').'::'.$this->slugify($label);
    }

    /**
     * @param string $relationType
     */
    private function normalizeRelationType(string $relationType): string
    {
        $relationType = strtolower(trim($relationType));
        $relationType = preg_replace('/[^a-z0-9_-]+/', '_', $relationType) ?? '';

        return $relationType !== '' ? $relationType : 'related';
    }

    private function knowledgeGraphUnavailableMessage(): string
    {
        return '❌ knowledge graph ยังไม่พร้อม — รัน db/schema.sql เพื่อสร้างฐานข้อมูลชุดเดียวของโปรเจ็ค';
    }

    /**
     * @param array $args
     * @return mixed
     */
    private function normalizeMetadata(array $args): array
    {
        $meta = [
            'scope_type' => $args['scope_type'] ?? $this->defaults['scope_type'],
            'scope_name' => $args['scope_name'] ?? $this->defaults['scope_name'],
            'area' => $args['area'] ?? $this->defaults['area'],
            'kind' => $args['kind'] ?? $this->defaults['kind'],
            'confidence' => $args['confidence'] ?? $this->defaults['confidence'],
            'status' => $args['status'] ?? $this->defaults['status'],
            'source_type' => $args['source_type'] ?? $this->defaults['source_type'],
            'project_name' => $args['project_name'] ?? null,
            'last_verified_at' => $args['last_verified_at'] ?? null
        ];

        if ($meta['scope_type'] === 'framework' && !in_array($meta['scope_name'], $this->allowedScopeNames)) {
            throw new InvalidArgumentException('framework scope_name ต้องเป็น Now.js หรือ Kotchasan เท่านั้น');
        }

        return $meta;
    }

    /**
     * @param array $args
     * @param bool $prefixAnd
     */
    private function buildFilters(array $args, bool $prefixAnd): array
    {
        $conditions = [];
        $bind = [];

        $status = $args['status'] ?? 'active';
        if ($status !== 'all') {
            $conditions[] = 'status = ?';
            $bind[] = $status;
        }

        foreach (['scope_type', 'scope_name', 'area', 'kind', 'project_name'] as $field) {
            if (!empty($args[$field])) {
                $conditions[] = "$field = ?";
                $bind[] = $args[$field];
            }
        }

        if (!empty($args['tags'])) {
            $conditions[] = 'tags LIKE ?';
            $bind[] = '%'.$args['tags'].'%';
        }

        if (empty($conditions)) {
            return ['', []];
        }

        return [($prefixAnd ? ' AND ' : ' WHERE ').implode(' AND ', $conditions), $bind];
    }

    /**
     * @param string $query
     */
    private function buildCuratedFirstOrderBy(string $query): string
    {
        return "
            CASE kind
                WHEN 'canonical' THEN 1
                WHEN 'pattern' THEN 2
                WHEN 'runbook' THEN 3
                WHEN 'article' THEN 4
                WHEN 'gotcha' THEN 5
                ELSE 6
            END ASC,
            CASE confidence
                WHEN 'runtime-verified' THEN 1
                WHEN 'source-validated' THEN 2
                WHEN 'doc-based' THEN 3
                ELSE 4
            END ASC,
            CASE source_type
                WHEN 'user_note' THEN 1
                WHEN 'source_code' THEN 2
                WHEN 'doc' THEN 3
                WHEN 'imported_file' THEN 4
                ELSE 5
            END ASC,
            MATCH(title, content, tags) AGAINST(? IN BOOLEAN MODE) DESC,
            chunk_total ASC,
            chunk_index ASC,
            updated_at DESC
        ";
    }

    private function buildFallbackCuratedFirstOrderBy(): string
    {
        return "
            CASE kind
                WHEN 'canonical' THEN 1
                WHEN 'pattern' THEN 2
                WHEN 'runbook' THEN 3
                WHEN 'article' THEN 4
                WHEN 'gotcha' THEN 5
                ELSE 6
            END ASC,
            CASE confidence
                WHEN 'runtime-verified' THEN 1
                WHEN 'source-validated' THEN 2
                WHEN 'doc-based' THEN 3
                ELSE 4
            END ASC,
            CASE source_type
                WHEN 'user_note' THEN 1
                WHEN 'source_code' THEN 2
                WHEN 'doc' THEN 3
                WHEN 'imported_file' THEN 4
                ELSE 5
            END ASC,
            chunk_total ASC,
            chunk_index ASC,
            updated_at DESC
        ";
    }

    /**
     * @param string $table
     */
    private function tableExists(string $table): bool
    {
        if (array_key_exists($table, $this->tableExistsCache)) {
            return $this->tableExistsCache[$table];
        }

        $stmt = $this->pdo->prepare('SHOW TABLES LIKE ?');
        $stmt->execute([$table]);
        $exists = $stmt->fetchColumn() !== false;
        $this->tableExistsCache[$table] = $exists;

        return $exists;
    }
}
