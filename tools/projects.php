<?php
/**
 * Project Memory Tools — จัดการ Project-specific Context
 */

declare (strict_types = 1);

require_once __DIR__.'/agent_rules.php';
require_once __DIR__.'/handoff.php';
require_once __DIR__.'/project_match.php';

class ProjectTools
{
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
                'name' => 'project_remember',
                'description' => 'บันทึก context/ข้อมูลสำคัญของโปรเจกต์ เช่น framework, conventions, gotchas',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์'],
                        'key' => ['type' => 'string', 'description' => 'ชื่อ key เช่น framework, db_name, deploy_path'],
                        'value' => ['type' => 'string', 'description' => 'ค่าที่ต้องการจำ']
                    ],
                    'required' => ['project', 'key', 'value']
                ]
            ],
            [
                'name' => 'project_recall',
                'description' => 'ดึง context ทั้งหมดของโปรเจกต์ที่บันทึกไว้',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์']
                    ],
                    'required' => ['project']
                ]
            ],
            [
                'name' => 'project_list',
                'description' => 'แสดงรายชื่อโปรเจกต์ทั้งหมดที่มี memory',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => (object) []
                ]
            ],
            [
                'name' => 'project_forget',
                'description' => 'ลบ key ใด key หนึ่ง หรือลบ memory ทั้งโปรเจกต์',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์'],
                        'key' => ['type' => 'string', 'description' => 'ชื่อ key ที่ต้องการลบ (optional — ถ้าไม่ระบุจะลบทั้งโปรเจกต์)']
                    ],
                    'required' => ['project']
                ]
            ],
            [
                'name' => 'project_context',
                'description' => 'เรียกก่อนเริ่มงานในโปรเจกต์ทุกครั้ง: คืนกฎฉบับเต็มที่ต้องทำตาม พร้อม context แบบ summary-first จาก memory, knowledge, session digests และ recent activity',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์'],
                        'framework' => ['type' => 'string', 'description' => 'เช่น Kotchasan หรือ Now.js (optional)'],
                        'knowledge_limit' => ['type' => 'integer', 'description' => 'จำนวน knowledge highlights ต่อ section (default 4)'],
                        'digest_limit' => ['type' => 'integer', 'description' => 'จำนวน digests ล่าสุด (default 2)'],
                        'activity_limit' => ['type' => 'integer', 'description' => 'จำนวน activity ล่าสุด (default 4)'],
                        'include_rules' => ['type' => 'boolean', 'description' => 'แนบกฎฉบับเต็มทุกข้อ (default true) — ส่ง false เมื่ออ่านแล้วใน session นี้']
                    ],
                    'required' => ['project']
                ]
            ],
            [
                'name' => 'project_bootstrap',
                'description' => 'เริ่มงานกับโปรเจกต์ที่ KB ยังไม่รู้จัก: คืนกฎฉบับเต็มที่ต้องทำตาม พร้อม context จาก global memory, project memory, knowledge, session digests และ recent activity',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์'],
                        'framework' => ['type' => 'string', 'description' => 'เช่น Kotchasan หรือ Now.js (optional)'],
                        'knowledge_limit' => ['type' => 'integer', 'description' => 'จำนวน knowledge highlights ต่อ section (default 5)'],
                        'recent_digest_limit' => ['type' => 'integer', 'description' => 'จำนวน digests ล่าสุด (default 3)'],
                        'recent_activity_limit' => ['type' => 'integer', 'description' => 'จำนวน activity ล่าสุด (default 8)'],
                        'include_recent_digests' => ['type' => 'boolean', 'description' => 'รวม recent session digests หรือไม่ (default true)'],
                        'include_recent_activity' => ['type' => 'boolean', 'description' => 'รวม recent activity จาก mcp logs หรือไม่ (default true)'],
                        'include_rules' => ['type' => 'boolean', 'description' => 'แนบกฎฉบับเต็มทุกข้อ (default true) — ส่ง false เมื่ออ่านแล้วใน session นี้']
                    ],
                    'required' => ['project']
                ]
            ],
            [
                'name' => 'project_activity',
                'description' => 'ดึง recent MCP activity ที่เกี่ยวข้องกับโปรเจกต์จาก logs เพื่อดู continuity ข้าม session',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวนรายการ (default 10)']
                    ],
                    'required' => ['project']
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
            'project_remember' => $this->remember($args),
            'project_recall' => $this->recall($args),
            'project_list' => $this->listProjects(),
            'project_forget' => $this->forget($args),
            'project_context' => $this->context($args),
            'project_bootstrap' => $this->bootstrap($args),
            'project_activity' => $this->activity($args),
            default => throw new InvalidArgumentException("Unknown project tool: $name"),
        };
    }

    /**
     * @param array $args
     */
    private function remember(array $args): string
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO project_memory (project, key_name, value)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = NOW()'
        );
        $stmt->execute([$args['project'], $args['key'], $args['value']]);
        return "✅ จำ [{$args['project']}] {$args['key']} = \"{$args['value']}\" แล้ว";
    }

    /**
     * @param array $args
     */
    private function recall(array $args): string
    {
        $project = $args['project'];
        $rows = $this->fetchProjectMemoryRows($project);

        if (empty($rows)) {
            return "📁 ไม่มี memory ของโปรเจกต์ '$project'";
        }

        $stmt = $this->pdo->prepare('SELECT MAX(updated_at) AS last_updated FROM project_memory WHERE project = ?');
        $stmt->execute([$project]);
        $lastUpdated = $stmt->fetchColumn() ?: null;

        $out = "📁 Memory ของโปรเจกต์ '$project':\n\n";
        foreach ($rows as $row) {
            $out .= "  🔑 {$row['key_name']}: {$row['value']}\n";
        }
        if ($lastUpdated !== null) {
            $out .= "\n(อัปเดตล่าสุด: $lastUpdated)";
        }

        return $out;
    }

    private function listProjects(): string
    {
        $stmt = $this->pdo->query(
            'SELECT project, COUNT(*) AS keys_count, MAX(updated_at) AS last_updated
             FROM project_memory GROUP BY project ORDER BY last_updated DESC'
        );
        $rows = $stmt->fetchAll();

        if (empty($rows)) {
            return '📁 ยังไม่มีโปรเจกต์ใดใน memory';
        }

        $out = "📁 โปรเจกต์ทั้งหมด:\n\n";
        foreach ($rows as $row) {
            $out .= "  • {$row['project']} ({$row['keys_count']} keys) — {$row['last_updated']}\n";
        }
        return rtrim($out);
    }

    /**
     * @param array $args
     */
    private function forget(array $args): string
    {
        $project = $args['project'];
        $key = $args['key'] ?? null;

        if ($key) {
            $stmt = $this->pdo->prepare('DELETE FROM project_memory WHERE project = ? AND key_name = ?');
            $stmt->execute([$project, $key]);
            return "🗑️ ลบ key '$key' ของโปรเจกต์ '$project' เรียบร้อย";
        }

        $stmt = $this->pdo->prepare('DELETE FROM project_memory WHERE project = ?');
        $stmt->execute([$project]);
        $count = $stmt->rowCount();
        return "🗑️ ลบ memory ทั้งหมด ($count keys) ของโปรเจกต์ '$project' เรียบร้อย";
    }

    /**
     * @param array $args
     */
    private function bootstrap(array $args): string
    {
        $project = trim((string) ($args['project'] ?? ''));
        if ($project === '') {
            throw new InvalidArgumentException('Missing required param: project');
        }

        $framework = trim((string) ($args['framework'] ?? ''));
        $knowledgeLimit = $this->normalizeLimit($args['knowledge_limit'] ?? 5, 5, 12);
        $digestLimit = $this->normalizeLimit($args['recent_digest_limit'] ?? 3, 3, 10);
        $recentLimit = $this->normalizeLimit($args['recent_activity_limit'] ?? 8, 8, 20);
        $includeRecentDigests = !array_key_exists('include_recent_digests', $args)
        || (bool) $args['include_recent_digests'];
        $includeRecentActivity = !array_key_exists('include_recent_activity', $args)
        || (bool) $args['include_recent_activity'];

        $sections = [];

        $handoffSection = HandoffTools::formatContextSection($this->pdo, $project);
        if ($handoffSection !== null) {
            $sections[] = $handoffSection;
        }

        $globalRows = $this->fetchGlobalRows(10);
        if (!empty($globalRows)) {
            $sections[] = $this->formatGlobalSection('Global standards', $globalRows);
        } elseif (!$this->tableExists('global_memory')) {
            $sections[] = "Global standards\n  • global_memory table ยังไม่พร้อม — รัน db/schema.sql เพื่อสร้างฐานข้อมูลชุดเดียวของโปรเจ็ค";
        }

        $projectMemory = $this->filterProjectMemoryRowsForContext($this->fetchProjectMemoryRows($project));
        if (!empty($projectMemory)) {
            $sections[] = $this->formatProjectMemorySection("Project memory: '$project'", $projectMemory);
        }

        // กฎฉบับเต็มแนบท้ายอยู่แล้ว ไม่ให้ตัวอย่างสั้น ๆ ของกฎมากินที่ของ operations ข้ออื่น
        $operationsRows = $this->fetchKnowledgeHighlights(
            "scope_type = ? AND (scope_name IS NULL OR scope_name <> ?)
             AND status = 'active' AND kind IN ('canonical','pattern','runbook','gotcha')",
            [AGENT_RULES_SCOPE_TYPE, AGENT_RULES_SCOPE_NAME],
            $knowledgeLimit
        );
        if (!empty($operationsRows)) {
            $sections[] = $this->formatKnowledgeSection('Operations guidance', $operationsRows);
        }

        if ($framework !== '') {
            $frameworkRows = $this->fetchKnowledgeHighlights(
                "scope_type = ? AND scope_name = ? AND status = 'active'",
                ['framework', $framework],
                $knowledgeLimit
            );
            if (!empty($frameworkRows)) {
                $sections[] = $this->formatKnowledgeSection("Framework guidance: '$framework'", $frameworkRows);
            }
        }

        $projectKnowledgeRows = $this->fetchKnowledgeHighlights(
            "scope_type = ? AND status = 'active' AND (scope_name = ? OR project_name = ?)",
            ['project', $project, $project],
            $knowledgeLimit
        );
        if (!empty($projectKnowledgeRows)) {
            $sections[] = $this->formatKnowledgeSection("Project knowledge: '$project'", $projectKnowledgeRows);
        }

        if ($includeRecentDigests) {
            if ($this->tableExists('session_digests')) {
                $digestRows = $this->fetchRecentDigestRows($project, $digestLimit);
                if (!empty($digestRows)) {
                    $sections[] = $this->formatDigestSection("Recent digests: '$project'", $digestRows);
                } else {
                    $sections[] = "Recent digests: '$project'\n  • ยังไม่มี session digests ของโปรเจกต์นี้";
                }
            } else {
                $sections[] = "Recent digests\n  • session_digests table ยังไม่พร้อม — รัน db/schema.sql เพื่อสร้างฐานข้อมูลชุดเดียวของโปรเจ็ค";
            }
        }

        if ($includeRecentActivity) {
            if ($this->tableExists('mcp_request_log')) {
                $activityRows = $this->fetchRecentActivityRows($project, $recentLimit);
                if (!empty($activityRows)) {
                    $sections[] = $this->formatActivitySection("Recent activity: '$project'", $activityRows);
                } else {
                    $sections[] = "Recent activity: '$project'\n  • ยังไม่พบ activity ที่ match ชื่อโปรเจกต์นี้ใน MCP logs";
                }
            } else {
                $sections[] = "Recent activity\n  • mcp_request_log table ยังไม่พร้อม — รัน db/schema.sql เพื่อสร้างฐานข้อมูลชุดเดียวของโปรเจ็ค";
            }
        }

        $out = "🧭 Bootstrap context สำหรับโปรเจกต์ '$project'";
        if ($framework !== '') {
            $out .= " (framework: $framework)";
        }

        if (empty($sections)) {
            return $out."\n\nยังไม่มี context ที่เกี่ยวข้อง".$this->rulesSection($args);
        }

        return $out."\n\n".implode("\n\n", $sections).$this->rulesSection($args);
    }

    /**
     * @param array $args
     */
    private function context(array $args): string
    {
        $project = trim((string) ($args['project'] ?? ''));
        if ($project === '') {
            throw new InvalidArgumentException('Missing required param: project');
        }

        $framework = trim((string) ($args['framework'] ?? ''));
        $knowledgeLimit = $this->normalizeLimit($args['knowledge_limit'] ?? 4, 4, 10);
        $digestLimit = $this->normalizeLimit($args['digest_limit'] ?? 2, 2, 6);
        $activityLimit = $this->normalizeLimit($args['activity_limit'] ?? 4, 4, 10);

        $sections = [];

        $handoffSection = HandoffTools::formatContextSection($this->pdo, $project);
        if ($handoffSection !== null) {
            $sections[] = $handoffSection;
        }

        $globalRows = $this->fetchGlobalRows(6);
        if (!empty($globalRows)) {
            $sections[] = $this->formatGlobalSection('Global standards', $globalRows);
        } elseif (!$this->tableExists('global_memory')) {
            $sections[] = "Global standards\n  • global_memory table ยังไม่พร้อม — รัน db/schema.sql เพื่อสร้างฐานข้อมูลชุดเดียวของโปรเจ็ค";
        }

        $projectMemory = $this->filterProjectMemoryRowsForContext($this->fetchProjectMemoryRows($project));
        if (!empty($projectMemory)) {
            $sections[] = $this->formatProjectMemorySection("Project memory: '$project'", $projectMemory);
        }

        if ($framework !== '') {
            $frameworkRows = $this->fetchKnowledgeHighlights(
                "scope_type = ? AND scope_name = ? AND status = 'active'",
                ['framework', $framework],
                $knowledgeLimit
            );
            if (!empty($frameworkRows)) {
                $sections[] = $this->formatKnowledgeSection("Framework guidance: '$framework'", $frameworkRows);
            }
        }

        $projectKnowledgeRows = $this->fetchKnowledgeHighlights(
            "scope_type = ? AND status = 'active' AND (scope_name = ? OR project_name = ?)",
            ['project', $project, $project],
            $knowledgeLimit
        );
        if (!empty($projectKnowledgeRows)) {
            $sections[] = $this->formatKnowledgeSection("Project knowledge: '$project'", $projectKnowledgeRows);
        }

        if ($this->tableExists('session_digests')) {
            $digestRows = $this->fetchRecentDigestRows($project, $digestLimit);
            if (!empty($digestRows)) {
                $sections[] = $this->formatDigestSection("Recent digests: '$project'", $digestRows);
            }
        } else {
            $sections[] = "Recent digests\n  • session_digests table ยังไม่พร้อม — รัน db/schema.sql เพื่อสร้างฐานข้อมูลชุดเดียวของโปรเจ็ค";
        }

        if ($this->tableExists('mcp_request_log')) {
            $activityRows = $this->fetchRecentActivityRows($project, $activityLimit);
            if (!empty($activityRows)) {
                $sections[] = $this->formatActivitySection("Recent activity: '$project'", $activityRows);
            }
        } else {
            $sections[] = "Recent activity\n  • mcp_request_log table ยังไม่พร้อม — รัน db/schema.sql เพื่อสร้างฐานข้อมูลชุดเดียวของโปรเจ็ค";
        }

        $out = "🧭 Context packet สำหรับโปรเจกต์ '$project'";
        if ($framework !== '') {
            $out .= " (framework: $framework)";
        }

        $policy = 'โหมดนี้สรุปจาก memory, knowledge, digests และ activity ล่าสุด โดยไม่ดึง transcript จาก MCP database';

        if (empty($sections)) {
            return $out."\n\n$policy\n\nยังไม่มี context ที่เกี่ยวข้อง".$this->rulesSection($args);
        }

        return $out."\n\n$policy\n\n".implode("\n\n", $sections).$this->rulesSection($args);
    }

    /**
     * กฎฉบับเต็มต่อท้าย context — initialize ส่งได้แค่ฉบับย่อเพราะบาง client ตัดข้อความยาว
     *
     * @param array $args
     */
    private function rulesSection(array $args): string
    {
        if (array_key_exists('include_rules', $args) && !$args['include_rules']) {
            return '';
        }
        $rules = agentRulesFull($this->pdo);

        return $rules === '' ? '' : "\n\n".$rules;
    }

    /**
     * @param array $args
     */
    private function activity(array $args): string
    {
        $project = trim((string) ($args['project'] ?? ''));
        if ($project === '') {
            throw new InvalidArgumentException('Missing required param: project');
        }

        if (!$this->tableExists('mcp_request_log')) {
            return '❌ ไม่พบตาราง mcp_request_log กรุณารัน db/schema.sql เพื่อสร้างฐานข้อมูลชุดเดียวของโปรเจ็ค';
        }

        $limit = $this->normalizeLimit($args['limit'] ?? 10, 10, 50);
        $rows = $this->fetchRecentActivityRows($project, $limit);
        if (empty($rows)) {
            return "🕘 ไม่พบ activity ล่าสุดของโปรเจกต์ '$project'";
        }

        return $this->formatActivitySection("🕘 Activity ของโปรเจกต์ '$project'", $rows);
    }

    /**
     * @param string $project
     * @return mixed
     */
    private function fetchProjectMemoryRows(string $project): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT key_name, value, updated_at
             FROM project_memory WHERE project = ? ORDER BY key_name'
        );
        $stmt->execute([$project]);
        return $stmt->fetchAll();
    }

    /**
     * @param int $limit
     * @return mixed
     */
    private function fetchGlobalRows(int $limit): array
    {
        if (!$this->tableExists('global_memory')) {
            return [];
        }

        $stmt = $this->pdo->prepare(
            "SELECT key_name, value, category, priority, tags, updated_at
             FROM global_memory
             ORDER BY priority DESC, updated_at DESC
             LIMIT $limit"
        );
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * @param array $rows
     */
    private function filterProjectMemoryRowsForContext(array $rows): array
    {
        return array_values(array_filter(
            $rows,
            fn(array $row): bool => !$this->isDigestProjectMemoryRow(
                (string) ($row['key_name'] ?? ''),
                $row['value'] ?? null
            ) && !HandoffTools::isHandoffMemoryKey((string) ($row['key_name'] ?? ''))
        ));
    }

    /**
     * @param mixed $value
     */
    private function isDigestProjectMemoryRow(string $key, mixed $value): bool
    {
        $normalizedKey = trim(strtolower($key));
        if ($normalizedKey === 'last_session_digest' || str_ends_with($normalizedKey, '_session_digest')) {
            return true;
        }

        $preview = trim((string) ($value ?? ''));
        return str_contains($normalizedKey, 'digest') && str_starts_with($preview, 'Session ');
    }

    /**
     * @param string $whereSql
     * @param array $bind
     * @param int $limit
     * @return mixed
     */
    private function fetchKnowledgeHighlights(string $whereSql, array $bind, int $limit): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT title, area, kind, confidence, updated_at, LEFT(content, 260) AS preview
             FROM knowledge
             WHERE $whereSql
             ORDER BY
                CASE kind
                    WHEN 'canonical' THEN 1
                    WHEN 'pattern' THEN 2
                    WHEN 'runbook' THEN 3
                    WHEN 'gotcha' THEN 4
                    ELSE 5
                END,
                CASE confidence
                    WHEN 'runtime-verified' THEN 1
                    WHEN 'source-validated' THEN 2
                    WHEN 'doc-based' THEN 3
                    WHEN 'draft' THEN 4
                    ELSE 5
                END,
                updated_at DESC
             LIMIT $limit"
        );
        $stmt->execute($bind);
        return $stmt->fetchAll();
    }

    /**
     * @param string $project
     * @param int $limit
     * @return mixed
     */
    private function fetchRecentActivityRows(string $project, int $limit): array
    {
        [$condition, $bind] = projectLogCondition($project);
        $stmt = $this->pdo->prepare(
            "SELECT session_id, method, tool_name, request_params, response_data, status, error_msg, created_at
             FROM mcp_request_log
             WHERE $condition
             ORDER BY id DESC
             LIMIT $limit"
        );
        $stmt->execute($bind);
        return $stmt->fetchAll();
    }

    /**
     * @param string $project
     * @param int $limit
     */
    private function fetchRecentDigestRows(string $project, int $limit): array
    {
        [$condition, $bind] = projectDigestCondition($project);
        $stmt = $this->pdo->prepare(
            "SELECT session_id, primary_project, project_names, tool_summary, total_calls, tool_calls,
                    error_count, started_at, ended_at
             FROM session_digests
             WHERE $condition
             ORDER BY COALESCE(ended_at, updated_at) DESC
             LIMIT $limit"
        );
        $stmt->execute($bind);
        return $stmt->fetchAll();
    }

    /**
     * @param string $heading
     * @param array $rows
     */
    private function formatGlobalSection(string $heading, array $rows): string
    {
        $out = $heading."\n";
        foreach ($rows as $row) {
            $preview = trim((string) preg_replace('/\s+/', ' ', (string) $row['value']));
            $preview = mb_substr($preview, 0, 180).(mb_strlen($preview) > 180 ? '…' : '');
            $out .= "  • {$row['key_name']} [{$row['category']}, p={$row['priority']}]";
            if (!empty($row['tags'])) {
                $out .= " tags={$row['tags']}";
            }
            $out .= "\n    $preview\n";
        }

        return rtrim($out);
    }

    /**
     * @param string $heading
     * @param array $rows
     */
    private function formatProjectMemorySection(string $heading, array $rows): string
    {
        $out = $heading."\n";
        foreach ($rows as $row) {
            $out .= "  • {$row['key_name']}: {$row['value']}\n";
        }

        return rtrim($out);
    }

    /**
     * @param string $heading
     * @param array $rows
     */
    private function formatKnowledgeSection(string $heading, array $rows): string
    {
        $out = $heading."\n";
        foreach ($rows as $row) {
            $preview = trim((string) preg_replace('/\s+/', ' ', (string) $row['preview']));
            $preview = mb_substr($preview, 0, 180).(mb_strlen($preview) > 180 ? '…' : '');
            $label = implode('/', array_filter([$row['kind'], $row['area'], $row['confidence']]));
            $out .= "  • [{$label}] {$row['title']}\n";
            if ($preview !== '') {
                $out .= "    $preview\n";
            }
        }

        return rtrim($out);
    }

    /**
     * @param string $heading
     * @param array $rows
     */
    private function formatActivitySection(string $heading, array $rows): string
    {
        $out = $heading."\n";
        foreach ($rows as $row) {
            $tool = $row['tool_name'] ?: $row['method'];
            $preview = $this->formatActivityPreview($row['request_params'] ?? null, $row['response_data'] ?? null);
            $session = substr((string) $row['session_id'], 0, 8);
            $out .= "  • {$row['created_at']} [$session] {$tool}";
            if ($preview !== '') {
                $out .= " — $preview";
            }
            if (($row['status'] ?? 'ok') !== 'ok' && !empty($row['error_msg'])) {
                $out .= " [error: {$row['error_msg']}]";
            }
            $out .= "\n";
        }

        return rtrim($out);
    }

    /**
     * @param string $heading
     * @param array $rows
     */
    private function formatDigestSection(string $heading, array $rows): string
    {
        $out = $heading."\n";
        foreach ($rows as $row) {
            $session = substr((string) $row['session_id'], 0, 8);
            $out .= "  • [{$session}] calls={$row['total_calls']} tools={$row['tool_calls']} errors={$row['error_count']}";
            if (!empty($row['ended_at'])) {
                $out .= " — {$row['ended_at']}";
            }
            $out .= "\n";
            if (!empty($row['tool_summary'])) {
                $out .= "    tools: {$row['tool_summary']}\n";
            }
        }

        return rtrim($out);
    }

    /**
     * @param string $requestParams
     * @param string $responseData
     */
    private function formatActivityPreview(?string $requestParams, ?string $responseData): string
    {
        $decoded = is_string($requestParams) ? json_decode($requestParams, true) : null;
        if (is_array($decoded)) {
            if (!empty($decoded['key'])) {
                $value = trim((string) preg_replace('/\s+/', ' ', (string) $decoded['key']));
                if (array_key_exists('value', $decoded) && is_scalar($decoded['value'])) {
                    $pair = $value.'='.(string) $decoded['value'];
                    return mb_substr($pair, 0, 140).(mb_strlen($pair) > 140 ? '…' : '');
                }

                return mb_substr($value, 0, 140).(mb_strlen($value) > 140 ? '…' : '');
            }

            foreach (['title', 'query', 'name', 'path', 'source', 'project_name', 'project'] as $field) {
                if (!empty($decoded[$field])) {
                    $value = trim((string) preg_replace('/\s+/', ' ', (string) $decoded[$field]));
                    return mb_substr($value, 0, 140).(mb_strlen($value) > 140 ? '…' : '');
                }
            }

            if (!empty($decoded)) {
                $first = reset($decoded);
                if (is_scalar($first)) {
                    $value = trim((string) preg_replace('/\s+/', ' ', (string) $first));
                    return mb_substr($value, 0, 140).(mb_strlen($value) > 140 ? '…' : '');
                }
            }
        }

        $response = is_string($responseData) ? json_decode($responseData, true) : null;
        if (is_array($response) && !empty($response['content'][0]['text'])) {
            $value = trim((string) preg_replace('/\s+/', ' ', (string) $response['content'][0]['text']));
            return mb_substr($value, 0, 140).(mb_strlen($value) > 140 ? '…' : '');
        }

        return '';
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
    private function normalizeLimit(mixed $value, int $default, int $max): int
    {
        $limit = (int) $value;
        if ($limit <= 0) {
            $limit = $default;
        }

        return min($limit, $max);
    }
}
