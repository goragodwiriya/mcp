<?php
/**
 * Context Rank Tools — Context Ranking Engine
 *
 * score = confidence_score (40)
 *       + kind_score       (30)
 *       + recency_score    (15)
 *       + usage_score      (10)
 *       + project_match    (5)
 *
 * Max possible score = 100
 */

declare (strict_types = 1);

class ContextRankTools
{
    // ─── Score weights ────────────────────────────────────────────
    private const CONFIDENCE_WEIGHT = 40;
    private const KIND_WEIGHT = 30;
    private const RECENCY_WEIGHT = 15;
    private const USAGE_WEIGHT = 10;
    private const PROJECT_WEIGHT = 5;

    /** confidence → points (out of CONFIDENCE_WEIGHT) */
    private const CONFIDENCE_SCORES = [
        'runtime-verified' => 40,
        'source-validated' => 30,
        'doc-based' => 20,
        'draft' => 10
    ];

    /** kind → points (out of KIND_WEIGHT) */
    private const KIND_SCORES = [
        'canonical' => 30,
        'pattern' => 24,
        'runbook' => 20,
        'gotcha' => 18,
        'reference' => 10
    ];

    public function __construct(private PDO $pdo)
    {}

    // ─── Tool definitions ─────────────────────────────────────────

    public function getToolDefinitions(): array
    {
        return [
            [
                'name' => 'context_rank',
                'description' =>
                'ค้นหา knowledge + snippet พร้อม score และ rank สูงสุด '.
                'score = confidence(40) + kind(30) + recency(15) + usage(10) + project_match(5). '.
                'ใช้แทน knowledge_search เมื่อต้องการให้ AI เลือกของที่ "ดีที่สุด" ก่อน',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'คำค้นหา'],
                        'project_name' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์เพื่อ boost project_match score (optional)'],
                        'scope_type' => ['type' => 'string', 'enum' => ['framework', 'project', 'operations'], 'description' => 'กรองตามขอบเขต (optional)'],
                        'scope_name' => ['type' => 'string', 'description' => 'เช่น Kotchasan, Now.js (optional)'],
                        'area' => ['type' => 'string', 'description' => 'area filter (optional)'],
                        'kind' => ['type' => 'string', 'description' => 'kind filter (optional)'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวนผลลัพธ์ (default 8, max 20)'],
                        'include_snippets' => ['type' => 'boolean', 'description' => 'รวม snippets ในผลลัพธ์ด้วย (default true)'],
                        'min_score' => ['type' => 'number', 'description' => 'กรองเฉพาะ score >= ค่านี้ (default 0)'],
                        'track_usage' => ['type' => 'boolean', 'description' => 'บันทึก usage_count เมื่อดึงข้อมูล (default true)']
                    ],
                    'required' => ['query']
                ]
            ],
            [
                'name' => 'context_rank_explain',
                'description' => 'อธิบาย score ของ knowledge หรือ snippet เฉพาะ ID — ใช้ debug ว่าทำไม item นั้นได้ score เท่านั้น',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => ['type' => 'string', 'enum' => ['knowledge', 'snippet'], 'description' => 'ชนิดของ item'],
                        'id' => ['type' => 'integer', 'description' => 'ID ของ item'],
                        'project_name' => ['type' => 'string', 'description' => 'โปรเจกต์ที่ใช้เป็น context (optional)']
                    ],
                    'required' => ['type', 'id']
                ]
            ],
            [
                'name' => 'context_usage_bump',
                'description' => 'เพิ่ม usage_count ให้ knowledge หรือ snippet — เรียกหลังจาก AI นำข้อมูลไปใช้จริง',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => ['type' => 'string', 'enum' => ['knowledge', 'snippet'], 'description' => 'ชนิดของ item'],
                        'id' => ['type' => 'integer', 'description' => 'ID ของ item']
                    ],
                    'required' => ['type', 'id']
                ]
            ],
            [
                'name' => 'context_top',
                'description' => 'ดึง top-ranked items ของโปรเจกต์โดยไม่ต้องค้นหา — ใช้ตอน bootstrap เพื่อโหลด context ที่ดีที่สุดก่อน',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_name' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์'],
                        'scope_name' => ['type' => 'string', 'description' => 'framework scope_name เช่น Kotchasan (optional)'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวนผลลัพธ์ (default 10)'],
                        'kind' => ['type' => 'string', 'description' => 'กรอง kind (optional)']
                    ],
                    'required' => ['project_name']
                ]
            ]
        ];
    }

    // ─── Router ───────────────────────────────────────────────────

    /**
     * @param string $name
     * @param array $args
     */
    public function handle(string $name, array $args): mixed
    {
        return match ($name) {
            'context_rank' => $this->rank($args),
            'context_rank_explain' => $this->explain($args),
            'context_usage_bump' => $this->usageBump($args),
            'context_top' => $this->top($args),
            default => throw new InvalidArgumentException("Unknown context_rank tool: $name"),
        };
    }

    // ─── rank() ───────────────────────────────────────────────────

    /**
     * @param array $args
     */
    private function rank(array $args): string
    {
        $query = trim((string) ($args['query'] ?? ''));
        $projectName = trim((string) ($args['project_name'] ?? ''));
        $limit = max(1, min((int) ($args['limit'] ?? 8), 20));
        $minScore = (float) ($args['min_score'] ?? 0);
        $trackUsage = ($args['track_usage'] ?? true) !== false;
        $incSnippets = ($args['include_snippets'] ?? true) !== false;

        if ($query === '') {
            return '❌ กรุณาระบุ query';
        }

        // ── ดึง knowledge ──────────────────────────────────────────
        $knowledgeRows = $this->fetchKnowledge($query, $args, $limit * 3);

        // ── ดึง snippet (optional) ─────────────────────────────────
        $snippetRows = [];
        if ($incSnippets) {
            $snippetRows = $this->fetchSnippets($query, $limit * 2);
        }

        // ── คำนวณ score ───────────────────────────────────────────
        $items = [];

        foreach ($knowledgeRows as $r) {
            $score = $this->scoreKnowledge($r, $projectName);
            $items[] = [
                'type' => 'knowledge',
                'id' => (int) $r['id'],
                'title' => $r['title'],
                'kind' => $r['kind'],
                'confidence' => $r['confidence'],
                'area' => $r['area'] ?? '',
                'project' => $r['project_name'] ?? '',
                'score' => $score,
                'preview' => $r['preview'],
                'usage_count' => (int) ($r['usage_count'] ?? 0),
                'updated_at' => $r['updated_at'] ?? ''
            ];
        }

        foreach ($snippetRows as $r) {
            $score = $this->scoreSnippet($r);
            $items[] = [
                'type' => 'snippet',
                'id' => (int) $r['id'],
                'title' => $r['name'],
                'kind' => 'snippet',
                'confidence' => 'n/a',
                'area' => $r['language'] ?? '',
                'project' => '',
                'score' => $score,
                'preview' => $r['preview'],
                'usage_count' => (int) ($r['usage_count'] ?? 0),
                'updated_at' => $r['updated_at'] ?? ''
            ];
        }

        // ── sort by score DESC ─────────────────────────────────────
        usort($items, fn($a, $b) => $b['score'] <=> $a['score']);

        // ── filter min_score ───────────────────────────────────────
        if ($minScore > 0) {
            $items = array_filter($items, fn($i) => $i['score'] >= $minScore);
        }

        // ── slice ──────────────────────────────────────────────────
        $items = array_values(array_slice($items, 0, $limit));

        if (empty($items)) {
            return "🔍 ไม่พบผลลัพธ์สำหรับ '$query'".
                ($minScore > 0 ? " (min_score=$minScore)" : '');
        }

        // ── track usage ────────────────────────────────────────────
        if ($trackUsage) {
            foreach ($items as $item) {
                $this->bumpUsage($item['type'], $item['id']);
            }
        }

        // ── format output ──────────────────────────────────────────
        $out = "🏆 Context Rank — '$query'";
        if ($projectName !== '') {
            $out .= " | project: $projectName";
        }
        $out .= "\n";
        $out .= "score = confidence(40) + kind(30) + recency(15) + usage(10) + project_match(5)\n\n";

        foreach ($items as $i => $item) {
            $rank = $i + 1;
            $badge = match (true) {
                $item['score'] >= 80 => '🥇',
                $item['score'] >= 60 => '🥈',
                $item['score'] >= 40 => '🥉',
                default => '📄',
            };
            $typeIcon = $item['type'] === 'snippet' ? '📦' : '📚';
            $out .= "═══════════════════════\n";
            $out .= "$badge #{$rank} [{$item['type']}:{$item['id']}] {$item['title']}\n";
            $out .= "   Score: {$item['score']}/100 | {$item['kind']} | {$item['confidence']}";
            if ($item['area'] !== '') {
                $out .= " | {$item['area']}";
            }
            if ($item['project'] !== '') {
                $out .= " | project={$item['project']}";
            }
            $out .= "\n";
            $out .= "   Usage: {$item['usage_count']}x";
            if ($item['updated_at'] !== '') {
                $out .= " | updated: {$item['updated_at']}";
            }
            $out .= "\n";
            $preview = mb_substr(trim((string) preg_replace('/\s+/', ' ', $item['preview'])), 0, 200);
            if ($preview !== '') {
                $out .= "   $preview\n";
            }
            $out .= "\n";
        }

        $out .= "💡 Tips: ใช้ context_rank_explain type=knowledge id=X เพื่อดู score breakdown\n";
        $out .= "💡 ใช้ context_usage_bump type=knowledge id=X หลังนำข้อมูลไปใช้จริง\n";

        return $out;
    }

    // ─── explain() ────────────────────────────────────────────────

    /**
     * @param array $args
     */
    private function explain(array $args): string
    {
        $type = strtolower(trim((string) ($args['type'] ?? '')));
        $id = (int) ($args['id'] ?? 0);
        $projectName = trim((string) ($args['project_name'] ?? ''));

        if (!in_array($type, ['knowledge', 'snippet'], true) || $id <= 0) {
            return '❌ ระบุ type=knowledge|snippet และ id ให้ถูกต้อง';
        }

        if ($type === 'knowledge') {
            $stmt = $this->pdo->prepare(
                'SELECT id, title, kind, confidence, source_type, project_name, usage_count, updated_at, last_used_at
                 FROM knowledge WHERE id = ?'
            );
            $stmt->execute([$id]);
            $r = $stmt->fetch();
            if (!$r) {
                return "❌ ไม่พบ knowledge ID $id";
            }

            $cScore = self::CONFIDENCE_SCORES[$r['confidence']] ?? 5;
            $kScore = self::KIND_SCORES[$r['kind']] ?? 5;
            $rScore = $this->recencyScore($r['updated_at']);
            $uScore = $this->usageScore((int) $r['usage_count']);
            $pScore = ($projectName !== '' && $r['project_name'] === $projectName)
                ? self::PROJECT_WEIGHT : 0;
            $total = $cScore + $kScore + $rScore + $uScore + $pScore;

            $out = "🔬 Score Explain — knowledge:{$id} [{$r['title']}]\n\n";
            $out .= sprintf("  confidence (%s)  → %d / %d pts\n", $r['confidence'], $cScore, self::CONFIDENCE_WEIGHT);
            $out .= sprintf("  kind       (%s)  → %d / %d pts\n", $r['kind'], $kScore, self::KIND_WEIGHT);
            $out .= sprintf("  recency    (%s) → %d / %d pts\n", $r['updated_at'], $rScore, self::RECENCY_WEIGHT);
            $out .= sprintf("  usage      (%dx)   → %d / %d pts\n", (int) $r['usage_count'], $uScore, self::USAGE_WEIGHT);
            $out .= sprintf("  project_match      → %d / %d pts\n", $pScore, self::PROJECT_WEIGHT);
            $out .= "  ─────────────────────────────\n";
            $out .= sprintf("  TOTAL              → %d / 100\n", $total);

            if (!empty($r['last_used_at'])) {
                $out .= "\n  Last used: {$r['last_used_at']}";
            }

            return $out;
        }

        // snippet
        $stmt = $this->pdo->prepare(
            'SELECT id, name, language, usage_count, updated_at, last_used_at FROM snippets WHERE id = ?'
        );
        $stmt->execute([$id]);
        $r = $stmt->fetch();
        if (!$r) {
            return "❌ ไม่พบ snippet ID $id";
        }

        $rScore = $this->recencyScore($r['updated_at']);
        $uScore = $this->usageScore((int) $r['usage_count']);
        // snippets ไม่มี confidence/kind score — base = 20
        $base = 20;
        $total = $base + $rScore + $uScore;

        $out = "🔬 Score Explain — snippet:{$id} [{$r['name']}]\n\n";
        $out .= sprintf("  base (snippet type)  → %d pts\n", $base);
        $out .= sprintf("  recency (%s) → %d / %d pts\n", $r['updated_at'], $rScore, self::RECENCY_WEIGHT);
        $out .= sprintf("  usage   (%dx)   → %d / %d pts\n", (int) $r['usage_count'], $uScore, self::USAGE_WEIGHT);
        $out .= "  ─────────────────────────────\n";
        $out .= sprintf("  TOTAL              → %d pts\n", $total);

        return $out;
    }

    // ─── usageBump() ──────────────────────────────────────────────

    /**
     * @param array $args
     */
    private function usageBump(array $args): string
    {
        $type = strtolower(trim((string) ($args['type'] ?? '')));
        $id = (int) ($args['id'] ?? 0);

        if (!in_array($type, ['knowledge', 'snippet'], true) || $id <= 0) {
            return '❌ ระบุ type=knowledge|snippet และ id ให้ถูกต้อง';
        }

        $this->bumpUsage($type, $id);
        return "✅ เพิ่ม usage_count สำหรับ $type ID $id แล้ว";
    }

    // ─── top() ────────────────────────────────────────────────────

    /**
     * @param array $args
     */
    private function top(array $args): string
    {
        $projectName = trim((string) ($args['project_name'] ?? ''));
        $scopeName = trim((string) ($args['scope_name'] ?? ''));
        $limit = max(1, min((int) ($args['limit'] ?? 10), 30));
        $kindFilter = trim((string) ($args['kind'] ?? ''));

        if ($projectName === '') {
            return '❌ กรุณาระบุ project_name';
        }

        $conditions = ["status = 'active'"];
        $bind = [];

        $conditions[] = '(project_name = ? OR scope_name = ?)';
        $bind[] = $projectName;
        $bind[] = $scopeName !== '' ? $scopeName : $projectName;

        if ($kindFilter !== '') {
            $conditions[] = 'kind = ?';
            $bind[] = $kindFilter;
        }

        $where = 'WHERE '.implode(' AND ', $conditions);

        $stmt = $this->pdo->prepare(
            "SELECT id, title, kind, confidence, area, project_name, usage_count, updated_at,
                    LEFT(content, 200) AS preview
             FROM knowledge
             $where
             ORDER BY
               CASE confidence
                   WHEN 'runtime-verified' THEN 1
                   WHEN 'source-validated' THEN 2
                   WHEN 'doc-based'        THEN 3
                   ELSE 4
               END,
               CASE kind
                   WHEN 'canonical' THEN 1
                   WHEN 'pattern'   THEN 2
                   WHEN 'runbook'   THEN 3
                   WHEN 'gotcha'    THEN 4
                   ELSE 5
               END,
               usage_count DESC,
               updated_at DESC
             LIMIT $limit"
        );
        $stmt->execute($bind);
        $rows = $stmt->fetchAll();

        if (empty($rows)) {
            return "🏆 ไม่พบ top knowledge สำหรับ project '$projectName'";
        }

        $out = "🏆 Top Context — project: $projectName";
        if ($scopeName !== '') {
            $out .= " | scope: $scopeName";
        }
        $out .= " (".count($rows)." รายการ)\n\n";

        foreach ($rows as $i => $r) {
            $score = $this->scoreKnowledge($r, $projectName);
            $out .= sprintf("#%d [%d] %s\n", $i + 1, $r['id'], $r['title']);
            $out .= sprintf("   score=%d | %s | %s", $score, $r['kind'], $r['confidence']);
            if (!empty($r['area'])) {
                $out .= " | {$r['area']}";
            }
            $out .= " | used={$r['usage_count']}x\n";
            $preview = mb_substr(trim((string) preg_replace('/\s+/', ' ', $r['preview'])), 0, 160);
            if ($preview !== '') {
                $out .= "   $preview\n";
            }
            $out .= "\n";
        }

        return $out;
    }

    // ─── Score helpers ─────────────────────────────────────────────

    /**
     * @param array $r
     * @param string $projectName
     * @return mixed
     */
    private function scoreKnowledge(array $r, string $projectName): int
    {
        $cScore = self::CONFIDENCE_SCORES[$r['confidence'] ?? ''] ?? 5;
        $kScore = self::KIND_SCORES[$r['kind'] ?? ''] ?? 5;
        $rScore = $this->recencyScore($r['updated_at'] ?? '');
        $uScore = $this->usageScore((int) ($r['usage_count'] ?? 0));
        $pScore = ($projectName !== '' &&
            isset($r['project_name']) &&
            $r['project_name'] === $projectName)
            ? self::PROJECT_WEIGHT : 0;

        return $cScore + $kScore + $rScore + $uScore + $pScore;
    }

    /**
     * @param array $r
     * @return int
     */
    private function scoreSnippet(array $r): int
    {
        // snippets ไม่มี confidence/kind — ให้ base score = 20
        $rScore = $this->recencyScore($r['updated_at'] ?? '');
        $uScore = $this->usageScore((int) ($r['usage_count'] ?? 0));
        return 20 + $rScore + $uScore;
    }

    /**
     * Recency score (out of RECENCY_WEIGHT = 15)
     * ใหม่กว่า → score สูงกว่า
     */
    private function recencyScore(string $updatedAt): int
    {
        if ($updatedAt === '') {
            return 0;
        }

        try {
            $ts = new DateTimeImmutable($updatedAt);
            $now = new DateTimeImmutable();
            $days = (int) $ts->diff($now)->days;
        } catch (\Throwable) {
            return 0;
        }

        return match (true) {
            $days <= 7 => 15,
            $days <= 30 => 12,
            $days <= 90 => 9,
            $days <= 180 => 6,
            $days <= 365 => 3,
            default => 1,
        };
    }

    /**
     * Usage score (out of USAGE_WEIGHT = 10)
     * ใช้บ่อยกว่า → score สูงกว่า
     */
    private function usageScore(int $count): int
    {
        return match (true) {
            $count >= 50 => 10,
            $count >= 20 => 8,
            $count >= 10 => 6,
            $count >= 5 => 4,
            $count >= 1 => 2,
            default => 0,
        };
    }

    // ─── DB helpers ───────────────────────────────────────────────

    /**
     * @param string $query
     * @param array $args
     * @param int $rawLimit
     * @return mixed
     */
    private function fetchKnowledge(string $query, array $args, int $rawLimit): array
    {
        $conditions = ["status = 'active'"];
        $bind = [];

        foreach (['scope_type', 'scope_name', 'area', 'kind', 'project_name'] as $field) {
            if (!empty($args[$field])) {
                $conditions[] = "$field = ?";
                $bind[] = $args[$field];
            }
        }

        $where = 'WHERE '.implode(' AND ', $conditions);

        // Full-text search
        $booleanQuery = $this->buildBooleanQuery($query);
        $ftBind = array_merge($bind, [$booleanQuery, $booleanQuery]);
        $stmt = $this->pdo->prepare(
            "SELECT id, title, kind, confidence, area, project_name, source_type,
                    usage_count, updated_at, LEFT(content, 300) AS preview
             FROM knowledge
             $where
             AND MATCH(title, content, tags) AGAINST(? IN BOOLEAN MODE)
             ORDER BY MATCH(title, content, tags) AGAINST(? IN BOOLEAN MODE) DESC
             LIMIT $rawLimit"
        );
        $stmt->execute($ftBind);
        $rows = $stmt->fetchAll();

        if (!empty($rows)) {
            return $rows;
        }

        // Fallback LIKE
        $terms = $this->queryTerms($query);
        $likeParts = [];
        $likeBind = [];
        foreach ($terms as $term) {
            $likeParts[] = '(title LIKE ? OR content LIKE ? OR tags LIKE ?)';
            $likeBind[] = "%$term%";
            $likeBind[] = "%$term%";
            $likeBind[] = "%$term%";
        }
        if (empty($likeParts)) {
            $likeParts[] = '(title LIKE ? OR content LIKE ? OR tags LIKE ?)';
            $likeBind = ["%$query%", "%$query%", "%$query%"];
        }
        $stmt = $this->pdo->prepare(
            "SELECT id, title, kind, confidence, area, project_name, source_type,
                    usage_count, updated_at, LEFT(content, 300) AS preview
             FROM knowledge
             $where
             AND (".implode(' OR ', $likeParts).")
             LIMIT $rawLimit"
        );
        $stmt->execute(array_merge($bind, $likeBind));
        return $stmt->fetchAll();
    }

    /**
     * @param string $query
     * @param int $rawLimit
     * @return mixed
     */
    private function fetchSnippets(string $query, int $rawLimit): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, name, language, tags, usage_count, updated_at,
                    LEFT(content, 300) AS preview
             FROM snippets
             WHERE MATCH(name, content, tags) AGAINST(? IN BOOLEAN MODE)
             LIMIT $rawLimit"
        );
        $stmt->execute([$this->buildBooleanQuery($query)]);
        $rows = $stmt->fetchAll();

        if (!empty($rows)) {
            return $rows;
        }

        $terms = $this->queryTerms($query);
        $likeParts = [];
        $likeBind = [];
        foreach ($terms as $term) {
            $likeParts[] = '(name LIKE ? OR content LIKE ? OR tags LIKE ?)';
            $likeBind[] = "%$term%";
            $likeBind[] = "%$term%";
            $likeBind[] = "%$term%";
        }
        if (empty($likeParts)) {
            $likeParts[] = '(name LIKE ? OR content LIKE ? OR tags LIKE ?)';
            $likeBind = ["%$query%", "%$query%", "%$query%"];
        }
        $stmt = $this->pdo->prepare(
            "SELECT id, name, language, tags, usage_count, updated_at,
                    LEFT(content, 300) AS preview
             FROM snippets
             WHERE ".implode(' OR ', $likeParts)."
             LIMIT $rawLimit"
        );
        $stmt->execute($likeBind);
        return $stmt->fetchAll();
    }

    /**
     * Convert a natural-language query into safe boolean full-text terms.
     * Multi-word searches must be tokenized; passing the entire phrase with a
     * trailing wildcard can otherwise return no rows in MariaDB BOOLEAN MODE.
     */
    private function buildBooleanQuery(string $query): string
    {
        return implode(' ', array_map(
            static fn(string $term): string => '+'.$term.'*',
            $this->queryTerms($query)
        ));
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
     * @param string $type
     * @param int $id
     */
    private function bumpUsage(string $type, int $id): void
    {
        try {
            $table = $type === 'snippet' ? 'snippets' : 'knowledge';
            $this->pdo->prepare(
                "UPDATE $table
                 SET usage_count = usage_count + 1, last_used_at = NOW()
                 WHERE id = ?"
            )->execute([$id]);
        } catch (\Throwable $e) {
            // silent — usage tracking ไม่ควร crash server
            fwrite(STDERR, "[MCP] usage bump error: ".$e->getMessage()."\n");
        }
    }
}
