<?php
/**
 * Global Memory Tools — จัดเก็บมาตรฐาน/ข้อกำหนด/decision ระดับข้ามโปรเจกต์
 */

declare (strict_types = 1);

class GlobalMemoryTools
{
    private array $allowedCategories = [
        'standard',
        'workflow',
        'preference',
        'constraint',
        'decision',
        'pattern',
        'glossary',
        'checklist'
    ];

    private array $tableExistsCache = [];

    /**
     * @param PDO $pdo
     */
    public function __construct(private PDO $pdo)
    {}

    public function getToolDefinitions(): array
    {
        return [
            [
                'name' => 'global_remember',
                'description' => 'บันทึกมาตรฐานหรือข้อกำหนดระดับ global ที่ต้องใช้ข้ามทุกโปรเจกต์',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'key' => ['type' => 'string', 'description' => 'ชื่อ key เช่น php_style, git_rules, deployment_policy'],
                        'value' => ['type' => 'string', 'description' => 'ค่าหรือ guideline ที่ต้องการจำ'],
                        'category' => ['type' => 'string', 'description' => 'standard, workflow, preference, constraint, decision, pattern, glossary, checklist'],
                        'tags' => ['type' => 'string', 'description' => 'comma-separated tags (optional)'],
                        'priority' => ['type' => 'integer', 'description' => 'ตัวเลขมาก = สำคัญกว่า (default 100)']
                    ],
                    'required' => ['key', 'value']
                ]
            ],
            [
                'name' => 'global_recall',
                'description' => 'ดึง global memory แบบ exact key หรือแบบรายการตาม category',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'key' => ['type' => 'string', 'description' => 'exact key (optional)'],
                        'category' => ['type' => 'string', 'description' => 'กรองตาม category (optional)'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวนผลลัพธ์ (default 10)']
                    ]
                ]
            ],
            [
                'name' => 'global_search',
                'description' => 'ค้นหา global memory ด้วย full-text + LIKE fallback',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'คำค้นหา'],
                        'category' => ['type' => 'string', 'description' => 'กรองตาม category (optional)'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวนผลลัพธ์ (default 8)']
                    ],
                    'required' => ['query']
                ]
            ],
            [
                'name' => 'global_list',
                'description' => 'แสดง global memory ทั้งหมดหรือกรองตาม category',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'category' => ['type' => 'string', 'description' => 'กรองตาม category (optional)'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวนผลลัพธ์ (default 20)']
                    ]
                ]
            ],
            [
                'name' => 'global_forget',
                'description' => 'ลบ global memory ตาม key หรือทั้ง category',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'key' => ['type' => 'string', 'description' => 'exact key ที่ต้องการลบ (optional)'],
                        'category' => ['type' => 'string', 'description' => 'category ที่ต้องการลบทั้งหมด (optional)']
                    ]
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
            'global_remember' => $this->remember($args),
            'global_recall' => $this->recall($args),
            'global_search' => $this->search($args),
            'global_list' => $this->list($args),
            'global_forget' => $this->forget($args),
            default => throw new InvalidArgumentException("Unknown global tool: $name"),
        };
    }

    /**
     * @param array $args
     */
    private function remember(array $args): string
    {
        if (!$this->tableExists('global_memory')) {
            return $this->missingTableMessage();
        }

        $key = trim((string) ($args['key'] ?? ''));
        $value = trim((string) ($args['value'] ?? ''));
        if ($key === '' || $value === '') {
            throw new InvalidArgumentException('Missing required params: key, value');
        }

        $category = $this->normalizeCategory((string) ($args['category'] ?? 'standard'));
        $priority = $this->normalizePriority($args['priority'] ?? 100);

        $stmt = $this->pdo->prepare(
            'INSERT INTO global_memory (key_name, value, category, tags, priority)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                value = VALUES(value),
                category = VALUES(category),
                tags = VALUES(tags),
                priority = VALUES(priority),
                updated_at = CURRENT_TIMESTAMP'
        );
        $stmt->execute([
            $key,
            $value,
            $category,
            $this->nullableString($args['tags'] ?? null),
            $priority
        ]);

        return "✅ จำ global memory [$category] $key แล้ว";
    }

    /**
     * @param array $args
     */
    private function recall(array $args): string
    {
        if (!$this->tableExists('global_memory')) {
            return $this->missingTableMessage();
        }

        $key = trim((string) ($args['key'] ?? ''));
        if ($key !== '') {
            $stmt = $this->pdo->prepare(
                'SELECT key_name, value, category, tags, priority, updated_at
                 FROM global_memory WHERE key_name = ?'
            );
            $stmt->execute([$key]);
            $row = $stmt->fetch();
            if (!$row) {
                return "📘 ไม่พบ global memory key '$key'";
            }

            $out = "📘 Global memory: {$row['key_name']}\n";
            $out .= "  category: {$row['category']}\n";
            $out .= "  priority: {$row['priority']}\n";
            if (!empty($row['tags'])) {
                $out .= "  tags: {$row['tags']}\n";
            }
            $out .= "  updated: {$row['updated_at']}\n\n";
            $out .= trim((string) $row['value']);
            return $out;
        }

        return $this->list($args, '📘 Global memory');
    }

    /**
     * @param array $args
     */
    private function search(array $args): string
    {
        if (!$this->tableExists('global_memory')) {
            return $this->missingTableMessage();
        }

        $query = trim((string) ($args['query'] ?? ''));
        if ($query === '') {
            throw new InvalidArgumentException('Missing required param: query');
        }

        $limit = $this->normalizeLimit($args['limit'] ?? 8, 8, 50);
        $category = isset($args['category']) ? $this->normalizeCategory((string) $args['category']) : null;

        $where = 'WHERE MATCH(key_name, value, tags) AGAINST(? IN BOOLEAN MODE)';
        $bind = [$query.'*'];
        if ($category !== null) {
            $where .= ' AND category = ?';
            $bind[] = $category;
        }

        $stmt = $this->pdo->prepare(
            "SELECT key_name, category, tags, priority, updated_at,
                    LEFT(value, 500) AS preview
             FROM global_memory
             $where
             ORDER BY priority DESC, updated_at DESC
             LIMIT $limit"
        );
        $stmt->execute($bind);
        $rows = $stmt->fetchAll();

        if (empty($rows)) {
            $like = '%'.$query.'%';
            $where = 'WHERE (key_name LIKE ? OR value LIKE ? OR tags LIKE ?)';
            $bind = [$like, $like, $like];
            if ($category !== null) {
                $where .= ' AND category = ?';
                $bind[] = $category;
            }

            $stmt = $this->pdo->prepare(
                "SELECT key_name, category, tags, priority, updated_at,
                        LEFT(value, 500) AS preview
                 FROM global_memory
                 $where
                 ORDER BY priority DESC, updated_at DESC
                 LIMIT $limit"
            );
            $stmt->execute($bind);
            $rows = $stmt->fetchAll();
        }

        if (empty($rows)) {
            return "🔎 ไม่พบ global memory ที่ตรงกับ '$query'";
        }

        return $this->formatRows("🔎 Global search: '$query'", $rows, true);
    }

    /**
     * @param array $args
     */
    private function list(array $args, string $heading = '📘 Global memory list'): string
    {
        if (!$this->tableExists('global_memory')) {
            return $this->missingTableMessage();
        }

        $limit = $this->normalizeLimit($args['limit'] ?? 20, 20, 100);
        $category = isset($args['category']) ? $this->normalizeCategory((string) $args['category']) : null;

        $sql = 'SELECT key_name, category, tags, priority, updated_at, LEFT(value, 500) AS preview FROM global_memory';
        $bind = [];
        if ($category !== null) {
            $sql .= ' WHERE category = ?';
            $bind[] = $category;
        }
        $sql .= " ORDER BY priority DESC, updated_at DESC LIMIT $limit";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($bind);
        $rows = $stmt->fetchAll();

        if (empty($rows)) {
            return $category === null
                ? '📘 ยังไม่มี global memory'
                : "📘 ยังไม่มี global memory ใน category '$category'";
        }

        return $this->formatRows($heading, $rows, false);
    }

    /**
     * @param array $args
     */
    private function forget(array $args): string
    {
        if (!$this->tableExists('global_memory')) {
            return $this->missingTableMessage();
        }

        $key = trim((string) ($args['key'] ?? ''));
        $category = trim((string) ($args['category'] ?? ''));

        if ($key === '' && $category === '') {
            throw new InvalidArgumentException('Provide key or category for global_forget');
        }

        if ($key !== '') {
            $stmt = $this->pdo->prepare('DELETE FROM global_memory WHERE key_name = ?');
            $stmt->execute([$key]);
            return $stmt->rowCount() > 0
                ? "🗑️ ลบ global memory key '$key' แล้ว"
                : "📘 ไม่พบ global memory key '$key'";
        }

        $category = $this->normalizeCategory($category);
        $stmt = $this->pdo->prepare('DELETE FROM global_memory WHERE category = ?');
        $stmt->execute([$category]);
        return "🗑️ ลบ global memory category '$category' แล้ว ({$stmt->rowCount()} entries)";
    }

    private function missingTableMessage(): string
    {
        return '❌ ไม่พบตาราง global_memory กรุณารัน db/schema.sql เพื่อสร้างฐานข้อมูลชุดเดียวของโปรเจ็ค';
    }

    /**
     * @param string $table
     * @return mixed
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

    /**
     * @param mixed $value
     */
    private function normalizePriority(mixed $value): int
    {
        $priority = (int) $value;
        return max(0, min($priority, 1000));
    }

    /**
     * @param mixed $value
     */
    private function normalizeLimit(mixed $value, int $default, int $max): int
    {
        $limit = (int) $value;
        if ($limit <= 0) {
            $limit = $default;
        }

        return min($limit, $max);
    }

    /**
     * @param string $category
     * @return mixed
     */
    private function normalizeCategory(string $category): string
    {
        $category = trim(strtolower($category));
        if ($category === '') {
            return 'standard';
        }

        if (!in_array($category, $this->allowedCategories, true)) {
            throw new InvalidArgumentException(
                'Invalid category. Allowed: '.implode(', ', $this->allowedCategories)
            );
        }

        return $category;
    }

    /**
     * @param mixed $value
     */
    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        return $value === '' ? null : $value;
    }

    /**
     * @param string $heading
     * @param array $rows
     * @param bool $withPreview
     */
    private function formatRows(string $heading, array $rows, bool $withPreview): string
    {
        $out = $heading.":\n\n";
        foreach ($rows as $row) {
            $out .= "  • {$row['key_name']} [{$row['category']}] priority={$row['priority']} — {$row['updated_at']}\n";
            if (!empty($row['tags'])) {
                $out .= "    tags: {$row['tags']}\n";
            }
            if ($withPreview) {
                $preview = trim(preg_replace('/\s+/', ' ', (string) $row['preview']));
                if ($preview !== '') {
                    $out .= '    '.mb_substr($preview, 0, 220).(mb_strlen($preview) > 220 ? '…' : '')."\n";
                }
            }
        }

        return rtrim($out);
    }
}
