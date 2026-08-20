<?php
/**
 * Pattern Engine Tools
 * pattern_save / pattern_search / pattern_apply / pattern_list / pattern_promote
 */
declare (strict_types = 1);

class PatternTools
{
    /**
     * @param PDO $pdo
     */
    public function __construct(private PDO $pdo)
    {}

    public function getToolDefinitions(): array
    {
        return [
            [
                'name' => 'pattern_save',
                'description' => 'บันทึก reusable pattern — AI จะได้ไม่ต้องคิด pattern ซ้ำทุกครั้ง',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'ชื่อ pattern เช่น crud_controller (unique)'],
                        'title' => ['type' => 'string', 'description' => 'หัวข้อ human-readable'],
                        'description' => ['type' => 'string', 'description' => 'อธิบาย pattern'],
                        'language' => ['type' => 'string', 'description' => 'php, js, sql, etc.'],
                        'input_schema' => ['type' => 'string', 'description' => 'JSON: parameters ที่ pattern ต้องการ'],
                        'output_schema' => ['type' => 'string', 'description' => 'JSON: รูปแบบ output'],
                        'example_input' => ['type' => 'string', 'description' => 'JSON ตัวอย่าง input'],
                        'example_output' => ['type' => 'string', 'description' => 'ตัวอย่าง code output'],
                        'tags' => ['type' => 'string', 'description' => 'comma-separated tags'],
                        'scope_name' => ['type' => 'string', 'description' => 'เช่น Kotchasan, Now.js (optional)'],
                        'confidence' => ['type' => 'string', 'description' => 'draft, doc-based, source-validated, runtime-verified']
                    ],
                    'required' => ['name', 'title']
                ]
            ],
            [
                'name' => 'pattern_search',
                'description' => 'ค้นหา pattern ด้วย keyword พร้อม usage_count และ confidence',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'คำค้นหา'],
                        'language' => ['type' => 'string', 'description' => 'กรอง language (optional)'],
                        'scope_name' => ['type' => 'string', 'description' => 'กรอง scope (optional)'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวนผลลัพธ์ (default 6)']
                    ],
                    'required' => ['query']
                ]
            ],
            [
                'name' => 'pattern_apply',
                'description' => 'ดึง pattern พร้อม example_output — ใช้เป็น starting point ของโค้ด บวก usage_count อัตโนมัติ',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'ชื่อ pattern']
                    ],
                    'required' => ['name']
                ]
            ],
            [
                'name' => 'pattern_list',
                'description' => 'แสดง patterns ทั้งหมด เรียงตาม usage_count (popular first)',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'language' => ['type' => 'string', 'description' => 'กรอง language (optional)'],
                        'scope_name' => ['type' => 'string', 'description' => 'กรอง scope (optional)'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวน (default 20)']
                    ]
                ]
            ],
            [
                'name' => 'pattern_promote',
                'description' => 'Promote snippet หรือ knowledge ที่ใช้บ่อย (usage_count สูง) ขึ้นเป็น pattern',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'source_type' => ['type' => 'string', 'description' => 'snippet หรือ knowledge'],
                        'source_id' => ['type' => 'integer', 'description' => 'ID ของ source'],
                        'name' => ['type' => 'string', 'description' => 'ชื่อ pattern ใหม่'],
                        'title' => ['type' => 'string', 'description' => 'หัวข้อ (optional — ใช้ชื่อ source ถ้าไม่ระบุ)']
                    ],
                    'required' => ['source_type', 'source_id', 'name']
                ]
            ],
            [
                'name' => 'pattern_delete',
                'description' => 'ลบ pattern ตาม name',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'ชื่อ pattern']
                    ],
                    'required' => ['name']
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
            'pattern_save' => $this->save($args),
            'pattern_search' => $this->search($args),
            'pattern_apply' => $this->apply($args),
            'pattern_list' => $this->listPatterns($args),
            'pattern_promote' => $this->promote($args),
            'pattern_delete' => $this->delete($args),
            default => throw new InvalidArgumentException("Unknown pattern tool: $name"),
        };
    }

    /**
     * @param array $args
     */
    private function save(array $args): string
    {
        $name = trim($args['name']);
        if ($name === '') {
            return '❌ กรุณาระบุ name';
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO patterns
             (name, title, description, language, input_schema, output_schema,
              example_input, example_output, tags, scope_name, confidence)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               title          = VALUES(title),
               description    = VALUES(description),
               language       = VALUES(language),
               input_schema   = VALUES(input_schema),
               output_schema  = VALUES(output_schema),
               example_input  = VALUES(example_input),
               example_output = VALUES(example_output),
               tags           = VALUES(tags),
               scope_name     = VALUES(scope_name),
               confidence     = VALUES(confidence),
               updated_at     = NOW()'
        );
        $stmt->execute([
            $name,
            trim($args['title'] ?? $name),
            $args['description'] ?? null,
            $args['language'] ?? null,
            $args['input_schema'] ?? null,
            $args['output_schema'] ?? null,
            $args['example_input'] ?? null,
            $args['example_output'] ?? null,
            $args['tags'] ?? null,
            $args['scope_name'] ?? 'default',
            $args['confidence'] ?? 'draft'
        ]);

        return "✅ บันทึก pattern '$name' สำเร็จ\n💡 ใช้: pattern_apply name=$name";
    }

    /**
     * @param array $args
     */
    private function search(array $args): string
    {
        $query = trim($args['query'] ?? '');
        $lang = trim($args['language'] ?? '');
        $scope = trim($args['scope_name'] ?? '');
        $limit = max(1, min((int) ($args['limit'] ?? 6), 20));

        $conditions = ["status = 'active'"];
        $bind = [];

        if ($lang !== '') {
            $conditions[] = 'language = ?';
            $bind[] = $lang;
        }
        if ($scope !== '') {
            $conditions[] = 'scope_name = ?';
            $bind[] = $scope;
        }

        $where = 'WHERE '.implode(' AND ', $conditions);

        // Full-text
        $terms = $this->queryTerms($query);
        $booleanQuery = implode(' ', array_map(
            static fn(string $term): string => '+'.$term.'*',
            $terms
        ));
        $ftBind = array_merge($bind, [$booleanQuery]);
        $stmt = $this->pdo->prepare(
            "SELECT name, title, description, language, tags, usage_count, confidence, scope_name
             FROM patterns $where
             AND MATCH(name, title, description, tags) AGAINST(? IN BOOLEAN MODE)
             ORDER BY usage_count DESC, updated_at DESC
             LIMIT $limit"
        );
        $stmt->execute($ftBind);
        $rows = $stmt->fetchAll();

        if (empty($rows)) {
            $likeParts = [];
            $likeBind = [];
            foreach ($terms as $term) {
                $likeParts[] = '(name LIKE ? OR title LIKE ? OR description LIKE ?)';
                $likeBind[] = "%$term%";
                $likeBind[] = "%$term%";
                $likeBind[] = "%$term%";
            }
            if (empty($likeParts)) {
                $likeParts[] = '(name LIKE ? OR title LIKE ? OR description LIKE ?)';
                $likeBind = ["%$query%", "%$query%", "%$query%"];
            }
            $stmt = $this->pdo->prepare(
                "SELECT name, title, description, language, tags, usage_count, confidence, scope_name
                 FROM patterns $where
                 AND (".implode(' OR ', $likeParts).")
                 ORDER BY usage_count DESC LIMIT $limit"
            );
            $stmt->execute(array_merge($bind, $likeBind));
            $rows = $stmt->fetchAll();
        }

        if (empty($rows)) {
            return "🔍 ไม่พบ pattern ที่ตรงกับ '$query'";
        }

        $out = "🔍 Patterns ที่ตรงกับ '$query' (".count($rows)." รายการ):\n\n";
        foreach ($rows as $r) {
            $out .= "  📐 {$r['name']} [{$r['language']}] — used {$r['usage_count']}x | {$r['confidence']}\n";
            $out .= "     {$r['title']}\n";
            if (!empty($r['description'])) {
                $desc = mb_substr(trim($r['description']), 0, 100);
                $out .= "     $desc\n";
            }
            $out .= "\n";
        }
        $out .= "💡 ใช้ pattern_apply name=<name> เพื่อดึง pattern มาใช้งาน\n";
        return $out;
    }

    /**
     * @return string[]
     */
    private function queryTerms(string $query): array
    {
        $rawTerms = preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $terms = [];
        foreach ($rawTerms as $rawTerm) {
            $term = trim((string) preg_replace('/[^\p{L}\p{N}_]+/u', ' ', $rawTerm));
            foreach (preg_split('/\s+/u', $term, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                if ($part !== '') {
                    $terms[$part] = true;
                }
            }
        }
        return array_keys($terms);
    }

    /**
     * @param array $args
     */
    private function apply(array $args): string
    {
        $name = trim($args['name'] ?? '');
        if ($name === '') {
            return '❌ กรุณาระบุ name';
        }

        $stmt = $this->pdo->prepare(
            "SELECT * FROM patterns WHERE name = ? AND status = 'active'"
        );
        $stmt->execute([$name]);
        $r = $stmt->fetch();

        if (!$r) {
            return "❌ ไม่พบ pattern '$name'\n💡 ใช้ pattern_search query=$name เพื่อค้นหา";
        }

        // bump usage
        $this->pdo->prepare(
            'UPDATE patterns SET usage_count = usage_count + 1, last_used_at = NOW() WHERE name = ?'
        )->execute([$name]);

        $out = "📐 Pattern: {$r['name']}\n";
        $out .= "   {$r['title']}\n";
        $out .= "   [{$r['language']}] | {$r['confidence']} | used ".($r['usage_count'] + 1)."x\n\n";

        if (!empty($r['description'])) {
            $out .= "📝 Description:\n{$r['description']}\n\n";
        }

        if (!empty($r['input_schema'])) {
            $out .= "📥 Input Schema:\n{$r['input_schema']}\n\n";
        }

        if (!empty($r['output_schema'])) {
            $out .= "📤 Output Schema:\n{$r['output_schema']}\n\n";
        }

        if (!empty($r['example_output'])) {
            $out .= str_repeat('─', 60)."\n";
            $out .= "💻 Example Output:\n";
            $out .= $r['example_output']."\n";
            $out .= str_repeat('─', 60)."\n";
        }

        if (!empty($r['example_input'])) {
            $out .= "\n📋 Example Input: {$r['example_input']}\n";
        }

        $out .= "\n💡 ใช้ code_validate เพื่อตรวจโค้ดก่อน commit\n";
        return $out;
    }

    /**
     * @param array $args
     */
    private function listPatterns(array $args): string
    {
        $lang = trim($args['language'] ?? '');
        $scope = trim($args['scope_name'] ?? '');
        $limit = min((int) ($args['limit'] ?? 20), 50);

        $conditions = ["status = 'active'"];
        $bind = [];

        if ($lang !== '') {
            $conditions[] = 'language = ?';
            $bind[] = $lang;
        }
        if ($scope !== '') {
            $conditions[] = 'scope_name = ?';
            $bind[] = $scope;
        }

        $where = 'WHERE '.implode(' AND ', $conditions);

        $stmt = $this->pdo->prepare(
            "SELECT name, title, language, usage_count, confidence, scope_name, tags
             FROM patterns $where
             ORDER BY usage_count DESC, updated_at DESC
             LIMIT $limit"
        );
        $stmt->execute($bind);
        $rows = $stmt->fetchAll();

        if (empty($rows)) {
            return "📐 ยังไม่มี patterns\n💡 ใช้ pattern_save หรือ pattern_promote เพื่อเพิ่ม";
        }

        $out = "📐 Patterns (".count($rows)." รายการ) — เรียงตาม usage:\n\n";
        foreach ($rows as $r) {
            $out .= sprintf(
                "  %-30s [%-4s] used=%dx | %s\n",
                $r['name'],
                $r['language'] ?? '-',
                $r['usage_count'],
                $r['confidence']
            );
            $out .= "    {$r['title']}\n";
        }
        return $out;
    }

    /**
     * @param array $args
     */
    private function promote(array $args): string
    {
        $sourceType = strtolower(trim($args['source_type'] ?? ''));
        $sourceId = (int) ($args['source_id'] ?? 0);
        $name = trim($args['name'] ?? '');

        if (!in_array($sourceType, ['snippet', 'knowledge'], true) || $sourceId <= 0 || $name === '') {
            return '❌ ระบุ source_type=snippet|knowledge, source_id และ name';
        }

        // ดึงข้อมูล source
        if ($sourceType === 'snippet') {
            $stmt = $this->pdo->prepare(
                'SELECT name AS title, content, language, tags, usage_count FROM snippets WHERE id = ?'
            );
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT title, content, area AS language, tags, usage_count FROM knowledge WHERE id = ?'
            );
        }
        $stmt->execute([$sourceId]);
        $src = $stmt->fetch();

        if (!$src) {
            return "❌ ไม่พบ $sourceType ID $sourceId";
        }

        $title = trim($args['title'] ?? $src['title']);

        $insertStmt = $this->pdo->prepare(
            'INSERT INTO patterns
             (name, title, language, example_output, tags, confidence,
              promoted_from_snippet_id, promoted_from_knowledge_id)
             VALUES (?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               title = VALUES(title),
               example_output = VALUES(example_output),
               tags = VALUES(tags),
               updated_at = NOW()'
        );
        $insertStmt->execute([
            $name,
            $title,
            $src['language'] ?? null,
            $src['content'],
            $src['tags'] ?? null,
            'draft',
            $sourceType === 'snippet' ? $sourceId : null,
            $sourceType === 'knowledge' ? $sourceId : null
        ]);

        return "🚀 Promote $sourceType:$sourceId → pattern '$name' สำเร็จ\n".
            "   usage_count เดิม: {$src['usage_count']}x\n".
            "💡 อัปเดต confidence ด้วย pattern_save name=$name confidence=source-validated";
    }

    /**
     * @param array $args
     */
    private function delete(array $args): string
    {
        $name = trim($args['name'] ?? '');
        if ($name === '') {
            return '❌ กรุณาระบุ name';
        }

        $stmt = $this->pdo->prepare('SELECT name FROM patterns WHERE name = ?');
        $stmt->execute([$name]);
        if (!$stmt->fetch()) {
            return "❌ ไม่พบ pattern '$name'";
        }

        $this->pdo->prepare('DELETE FROM patterns WHERE name = ?')->execute([$name]);
        return "🗑️ ลบ pattern '$name' เรียบร้อย";
    }
}
