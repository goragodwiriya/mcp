<?php
/**
 * Snippet Tools — จัดการ Code Snippets
 */

declare (strict_types = 1);

class SnippetTools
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
                'name' => 'snippet_save',
                'description' => 'บันทึก code snippet พร้อม language และ tags',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'ชื่อ snippet'],
                        'content' => ['type' => 'string', 'description' => 'เนื้อหาโค้ด'],
                        'language' => ['type' => 'string', 'description' => 'ภาษา เช่น php, js, sql (optional)'],
                        'tags' => ['type' => 'string', 'description' => 'comma-separated tags (optional)']
                    ],
                    'required' => ['name', 'content']
                ]
            ],
            [
                'name' => 'snippet_search',
                'description' => 'ค้นหา snippet ด้วย keyword หรือ full-text search',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'คำค้นหา'],
                        'language' => ['type' => 'string', 'description' => 'กรอง language (optional)'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวนผลลัพธ์สูงสุด (default 10)']
                    ],
                    'required' => ['query']
                ]
            ],
            [
                'name' => 'snippet_list',
                'description' => 'แสดง snippets ทั้งหมด หรือกรองตาม language',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'language' => ['type' => 'string', 'description' => 'กรอง language (optional)'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวนผลลัพธ์ (default 20)']
                    ]
                ]
            ],
            [
                'name' => 'snippet_delete',
                'description' => 'ลบ snippet ตาม ID',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'ID ของ snippet']
                    ],
                    'required' => ['id']
                ]
            ],
            [
                'name' => 'snippet_get',
                'description' => 'ดึง content เต็มของ snippet ตาม ID',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'ID ของ snippet']
                    ],
                    'required' => ['id']
                ]
            ],
            [
                'name' => 'snippet_update',
                'description' => 'แก้ไข snippet ที่มีอยู่แล้วตาม ID',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'ID ของ snippet ที่ต้องการแก้ไข'],
                        'name' => ['type' => 'string', 'description' => 'ชื่อใหม่ (optional)'],
                        'content' => ['type' => 'string', 'description' => 'โค้ดใหม่ (optional)'],
                        'language' => ['type' => 'string', 'description' => 'ภาษาใหม่ (optional)'],
                        'tags' => ['type' => 'string', 'description' => 'tags ใหม่ comma-separated (optional)']
                    ],
                    'required' => ['id']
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
            'snippet_save' => $this->save($args),
            'snippet_search' => $this->search($args),
            'snippet_list' => $this->list($args),
            'snippet_delete' => $this->delete($args),
            'snippet_get' => $this->get($args),
            'snippet_update' => $this->update($args),
            default => throw new InvalidArgumentException("Unknown snippet tool: $name"),
        };
    }

    /**
     * @param array $args
     */
    private function save(array $args): string
    {
        // ไม่มี UNIQUE บน name — แต่ละ snippet มี ID เป็น identifier หลัก
        // ใช้ INSERT ธรรมดา (snippet ชื่อซ้ำได้ เพื่อรองรับหลาย version)
        $stmt = $this->pdo->prepare(
            'INSERT INTO snippets (name, content, language, tags) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([
            $args['name'],
            $args['content'],
            $args['language'] ?? null,
            $args['tags'] ?? null
        ]);
        $id = $this->pdo->lastInsertId();
        return "✅ บันทึก snippet '$args[name]' สำเร็จ (ID: $id)";
    }

    /**
     * @param array $args
     */
    private function search(array $args): string
    {
        $query = $args['query'];
        $language = $args['language'] ?? null;
        $limit = (int) ($args['limit'] ?? 10);

        $sql = 'SELECT id, name, language, tags, LEFT(content,300) AS preview, created_at
                 FROM snippets
                 WHERE MATCH(name, content, tags) AGAINST(? IN BOOLEAN MODE)';
        $bind = [$query.'*'];

        if ($language) {
            $sql .= ' AND language = ?';
            $bind[] = $language;
        }
        $sql .= " LIMIT $limit";

        $rows = $this->pdo->prepare($sql);
        $rows->execute($bind);
        $results = $rows->fetchAll();

        if (empty($results)) {
            // Fallback: LIKE search
            $sql = 'SELECT id, name, language, tags, LEFT(content,300) AS preview, created_at
                     FROM snippets WHERE name LIKE ? OR content LIKE ? OR tags LIKE ?';
            $bind = ["%$query%", "%$query%", "%$query%"];
            if ($language) {
                $sql .= ' AND language = ?';
                $bind[] = $language;
            }
            $sql .= " LIMIT $limit";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bind);
            $results = $stmt->fetchAll();
        }

        if (empty($results)) {
            return "🔍 ไม่พบ snippet ที่ตรงกับ '$query'";
        }

        $out = "🔍 พบ ".count($results)." snippet(s) สำหรับ '$query':\n\n";
        foreach ($results as $r) {
            $out .= "─────────────────────\n";
            $out .= "ID: {$r['id']} | {$r['name']}";
            if ($r['language']) {
                $out .= " [{$r['language']}]";
            }

            if ($r['tags']) {
                $out .= " #{$r['tags']}";
            }

            $out .= "\n{$r['preview']}";
            if (strlen($r['preview']) >= 300) {
                $out .= "\n...";
            }

            $out .= "\n";
        }
        return $out;
    }

    private function list(array $args): string
    {
        $language = $args['language'] ?? null;
        $limit = (int) ($args['limit'] ?? 20);

        $sql = 'SELECT id, name, language, tags, created_at FROM snippets';
        $bind = [];
        if ($language) {
            $sql .= ' WHERE language = ?';
            $bind[] = $language;
        }
        $sql .= " ORDER BY created_at DESC LIMIT $limit";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($bind);
        $results = $stmt->fetchAll();

        if (empty($results)) {
            return "📦 ยังไม่มี snippets";
        }

        $out = "📦 Snippets (".count($results)."):\n\n";
        foreach ($results as $r) {
            $out .= "  #{$r['id']} {$r['name']}";
            if ($r['language']) {
                $out .= " [{$r['language']}]";
            }

            if ($r['tags']) {
                $out .= " — {$r['tags']}";
            }

            $out .= "\n";
        }
        return $out;
    }

    /**
     * @param array $args
     */
    private function delete(array $args): string
    {
        $id = (int) $args['id'];
        $stmt = $this->pdo->prepare('SELECT name FROM snippets WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            return "❌ ไม่พบ snippet ID $id";
        }

        $this->pdo->prepare('DELETE FROM snippets WHERE id = ?')->execute([$id]);
        return "🗑️ ลบ snippet '{$row['name']}' (ID: $id) เรียบร้อย";
    }

    /**
     * @param array $args
     */
    private function get(array $args): string
    {
        $id = (int) $args['id'];
        $stmt = $this->pdo->prepare(
            'SELECT id, name, content, language, tags, created_at, updated_at FROM snippets WHERE id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            return "❌ ไม่พบ snippet ID $id";
        }

        $out = "📦 [{$row['id']}] {$row['name']}";
        if ($row['language']) {
            $out .= " [{$row['language']}]";
        }

        if ($row['tags']) {
            $out .= " #{$row['tags']}";
        }

        $out .= "\n🕐 {$row['created_at']}\n\n";
        $out .= $row['content'];
        return $out;
    }

    /**
     * @param array $args
     */
    private function update(array $args): string
    {
        $id = (int) $args['id'];
        $stmt = $this->pdo->prepare('SELECT name FROM snippets WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            return "❌ ไม่พบ snippet ID $id";
        }

        $sets = [];
        $binds = [];
        foreach (['name', 'content', 'language', 'tags'] as $field) {
            if (array_key_exists($field, $args)) {
                $sets[] = "$field = ?";
                $binds[] = $args[$field];
            }
        }
        if (empty($sets)) {
            return "⚠️ ไม่มีฟิลด์ที่ต้องการอัปเดต";
        }

        $binds[] = $id;
        $this->pdo->prepare('UPDATE snippets SET '.implode(', ', $sets).' WHERE id = ?')->execute($binds);
        return "✅ อัปเดต snippet ID $id เรียบร้อย";
    }
}
