<?php
/**
 * Handoff Tools — structured session handoff สำหรับส่งต่องานข้าม editor/session
 */

declare (strict_types = 1);

class HandoffTools
{
    public const STATE_KEY = 'handoff_state';

    private const CODING_TOOL_PREFIXES = ['code_', 'file_', 'pattern_', 'run_code'];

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
                'name' => 'handoff_save',
                'description' => 'บันทึก handoff แบบ structured สำหรับส่งต่องานข้าม session/editor — ใช้ก่อนจบงานที่ยังไม่เสร็จ',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์'],
                        'goal' => ['type' => 'string', 'description' => 'เป้าหมายรวมของงาน'],
                        'done' => [
                            'description' => 'สิ่งที่ทำเสร็จแล้ว (string หรือ array)',
                            'oneOf' => [
                                ['type' => 'string'],
                                ['type' => 'array', 'items' => ['type' => 'string']],
                            ],
                        ],
                        'next_steps' => [
                            'description' => 'งานถัดไปที่เรียงลำดับแล้ว (string หรือ array) — ควรมีอย่างน้อย 1 ข้อถ้างานยังไม่จบ',
                            'oneOf' => [
                                ['type' => 'string'],
                                ['type' => 'array', 'items' => ['type' => 'string']],
                            ],
                        ],
                        'blockers' => ['type' => 'string', 'description' => 'blocker หรือ none (default none)'],
                        'branch' => ['type' => 'string', 'description' => 'git branch ปัจจุบัน (optional)'],
                        'tests' => ['type' => 'string', 'description' => 'สถานะ tests ที่รันแล้ว เช่น npm test — pass'],
                        'decisions' => [
                            'description' => 'การตัดสินใจสำคัญ (string หรือ array)',
                            'oneOf' => [
                                ['type' => 'string'],
                                ['type' => 'array', 'items' => ['type' => 'string']],
                            ],
                        ],
                        'context' => ['type' => 'string', 'description' => 'บริบท/ข้อควรระวังสำหรับ agent ถัดไป'],
                        'copy_paste_prompt' => ['type' => 'string', 'description' => 'prompt สำหรับวางใน session ใหม่ (optional — สร้างให้อัตโนมัติ)'],
                        'session_id' => ['type' => 'string', 'description' => 'session_id ที่บันทึก handoff (optional)'],
                        'merge' => ['type' => 'boolean', 'description' => 'merge กับ handoff เดิม (default true)'],
                        'mark_complete' => ['type' => 'boolean', 'description' => 'true = งานจบแล้ว ล้าง next_steps และตั้ง status=complete'],
                    ],
                    'required' => ['project'],
                ],
            ],
            [
                'name' => 'handoff_get',
                'description' => 'ดึง handoff ล่าสุดของโปรเจกต์ — ใช้ตอนเริ่ม session ใหม่เพื่อทำงานต่อ',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์'],
                    ],
                    'required' => ['project'],
                ],
            ],
            [
                'name' => 'handoff_clear',
                'description' => 'ล้าง handoff เมื่องานจบแล้ว',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์'],
                    ],
                    'required' => ['project'],
                ],
            ],
            [
                'name' => 'handoff_status',
                'description' => 'ตรวจว่า handoff ครบพอส่งต่อได้หรือไม่',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์'],
                    ],
                    'required' => ['project'],
                ],
            ],
        ];
    }

    /**
     * @param string $name
     * @param array $args
     */
    public function handle(string $name, array $args): mixed
    {
        return match ($name) {
            'handoff_save' => $this->save($args),
            'handoff_get' => $this->get($args),
            'handoff_clear' => $this->clear($args),
            'handoff_status' => $this->status($args),
            default => throw new InvalidArgumentException("Unknown handoff tool: $name"),
        };
    }

    /**
     * @param PDO $pdo
     * @param string $project
     */
    public static function formatContextSection(PDO $pdo, string $project): ?string
    {
        $handoff = self::load($pdo, $project);
        if ($handoff === null) {
            return null;
        }

        return self::formatHandoffBlock($project, $handoff, true);
    }

    /**
     * @param PDO $pdo
     * @param string $sessionId
     * @param string $project
     */
    public static function sessionHandoffWarning(PDO $pdo, string $sessionId, string $project): ?string
    {
        if ($project === '' || !self::tableExistsStatic($pdo, 'mcp_request_log')) {
            return null;
        }

        if (!self::sessionLooksLikeCodingWork($pdo, $sessionId)) {
            return null;
        }

        if (self::sessionHasHandoffSave($pdo, $sessionId)) {
            return null;
        }

        $handoff = self::load($pdo, $project);
        if ($handoff !== null && self::isActionable($handoff)) {
            return null;
        }

        return '⚠️ Handoff missing: session นี้มี coding/file activity แต่ยังไม่เรียก handoff_save — '
            ."ใช้ handoff_save project=$project พร้อม next_steps ก่อนจบ session";
    }

    /**
     * @param PDO $pdo
     * @param string $project
     * @return mixed
     */
    public static function load(PDO $pdo, string $project): ?array
    {
        if (!self::tableExistsStatic($pdo, 'project_memory')) {
            return null;
        }

        $stmt = $pdo->prepare(
            'SELECT value, updated_at FROM project_memory WHERE project = ? AND key_name = ?'
        );
        $stmt->execute([$project, self::STATE_KEY]);
        $row = $stmt->fetch();
        if ($row) {
            $decoded = self::decodeState((string) $row['value']);
            if ($decoded !== null) {
                $decoded['_updated_at'] = (string) ($row['updated_at'] ?? '');
                return $decoded;
            }
        }

        return self::loadLegacyKeys($pdo, $project);
    }

    /**
     * @param string $key
     */
    public static function isHandoffMemoryKey(string $key): bool
    {
        $normalized = trim(strtolower($key));
        if ($normalized === self::STATE_KEY) {
            return true;
        }

        return str_starts_with($normalized, 'handoff_');
    }

    /**
     * @param array $args
     */
    private function save(array $args): string
    {
        $this->assertProjectMemoryReady();

        $project = trim((string) ($args['project'] ?? ''));
        if ($project === '') {
            throw new InvalidArgumentException('Missing required param: project');
        }

        $merge = !array_key_exists('merge', $args) || (bool) $args['merge'];
        $markComplete = (bool) ($args['mark_complete'] ?? false);
        $existing = $merge ? self::load($this->pdo, $project) : null;

        $state = is_array($existing) ? $existing : [];
        unset($state['_updated_at']);

        foreach (['goal', 'blockers', 'branch', 'tests', 'context', 'copy_paste_prompt', 'session_id'] as $field) {
            if (array_key_exists($field, $args) && trim((string) $args[$field]) !== '') {
                $state[$field] = trim((string) $args[$field]);
            }
        }

        foreach (['done', 'next_steps', 'decisions'] as $listField) {
            if (array_key_exists($listField, $args)) {
                $state[$listField] = self::normalizeList($args[$listField]);
            }
        }

        if ($markComplete) {
            $state['status'] = 'complete';
            $state['next_steps'] = [];
        } elseif (!empty($state['next_steps'])) {
            $state['status'] = 'active';
        } elseif (($state['status'] ?? '') !== 'complete') {
            $state['status'] = 'active';
        }

        if (empty($state['blockers'])) {
            $state['blockers'] = 'none';
        }

        if (empty($state['copy_paste_prompt']) && !empty($state['next_steps'])) {
            $state['copy_paste_prompt'] = self::buildDefaultPrompt($project, $state['next_steps']);
        }

        $state['saved_at'] = date('Y-m-d H:i:s');

        $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('Failed to encode handoff state');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO project_memory (project, key_name, value)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = CURRENT_TIMESTAMP'
        );
        $stmt->execute([$project, self::STATE_KEY, $json]);

        self::clearLegacyKeys($this->pdo, $project);

        $status = self::assessCompleteness($state);
        $out = "✅ บันทึก handoff ของโปรเจกต์ '$project' แล้ว\n";
        $out .= "  status: {$state['status']}\n";
        $out .= "  completeness: {$status['label']}\n";
        if (!empty($status['missing'])) {
            $out .= '  missing: '.implode(', ', $status['missing'])."\n";
        }

        return $out."\n".self::formatHandoffBlock($project, $state, false);
    }

    /**
     * @param array $args
     */
    private function get(array $args): string
    {
        $project = trim((string) ($args['project'] ?? ''));
        if ($project === '') {
            throw new InvalidArgumentException('Missing required param: project');
        }

        $handoff = self::load($this->pdo, $project);
        if ($handoff === null) {
            return "📋 ยังไม่มี handoff สำหรับโปรเจกต์ '$project'";
        }

        return self::formatHandoffBlock($project, $handoff, true);
    }

    /**
     * @param array $args
     */
    private function clear(array $args): string
    {
        $this->assertProjectMemoryReady();

        $project = trim((string) ($args['project'] ?? ''));
        if ($project === '') {
            throw new InvalidArgumentException('Missing required param: project');
        }

        $stmt = $this->pdo->prepare(
            'DELETE FROM project_memory WHERE project = ? AND key_name = ?'
        );
        $stmt->execute([$project, self::STATE_KEY]);
        self::clearLegacyKeys($this->pdo, $project);

        return "🗑️ ล้าง handoff ของโปรเจกต์ '$project' แล้ว";
    }

    /**
     * @param array $args
     */
    private function status(array $args): string
    {
        $project = trim((string) ($args['project'] ?? ''));
        if ($project === '') {
            throw new InvalidArgumentException('Missing required param: project');
        }

        $handoff = self::load($this->pdo, $project);
        if ($handoff === null) {
            return "📋 ยังไม่มี handoff สำหรับโปรเจกต์ '$project'\n  ready: no";
        }

        $assessment = self::assessCompleteness($handoff);
        $out = "📋 Handoff status: '$project'\n";
        $out .= "  status: ".($handoff['status'] ?? 'active')."\n";
        $out .= "  ready: ".($assessment['ready'] ? 'yes' : 'no')."\n";
        $out .= "  label: {$assessment['label']}\n";
        if (!empty($assessment['missing'])) {
            $out .= '  missing: '.implode(', ', $assessment['missing'])."\n";
        }
        if (!empty($handoff['_updated_at'])) {
            $out .= "  updated_at: {$handoff['_updated_at']}\n";
        }

        return rtrim($out);
    }

    /**
     * @param string $project
     * @param array $state
     * @param bool $forContext
     */
    private static function formatHandoffBlock(string $project, array $state, bool $forContext): string
    {
        $heading = $forContext
            ? "🔁 Active handoff: '$project' (อ่านก่อนลงมือ — ทำต่อจาก Next steps)"
            : "📋 Handoff: '$project'";

        $lines = [$heading];
        $lines[] = '  status: '.($state['status'] ?? 'active');
        if (!empty($state['saved_at'])) {
            $lines[] = '  saved_at: '.$state['saved_at'];
        }
        if (!empty($state['_updated_at'])) {
            $lines[] = '  updated_at: '.$state['_updated_at'];
        }
        if (!empty($state['session_id'])) {
            $lines[] = '  session_id: '.$state['session_id'];
        }
        if (!empty($state['goal'])) {
            $lines[] = '  goal: '.$state['goal'];
        }
        if (!empty($state['branch'])) {
            $lines[] = '  branch: '.$state['branch'];
        }
        if (!empty($state['tests'])) {
            $lines[] = '  tests: '.$state['tests'];
        }
        if (!empty($state['blockers'])) {
            $lines[] = '  blockers: '.$state['blockers'];
        }

        foreach (['done' => 'Done', 'decisions' => 'Decisions', 'next_steps' => 'Next steps'] as $field => $label) {
            $items = self::normalizeList($state[$field] ?? []);
            if (empty($items)) {
                continue;
            }
            $lines[] = "  $label:";
            foreach ($items as $item) {
                $lines[] = '    • '.$item;
            }
        }

        if (!empty($state['context'])) {
            $lines[] = '  context: '.$state['context'];
        }
        if (!empty($state['copy_paste_prompt'])) {
            $lines[] = '  copy_paste_prompt:';
            $lines[] = '    > '.$state['copy_paste_prompt'];
        }

        return implode("\n", $lines);
    }

    /**
     * @param array $state
     * @return mixed
     */
    private static function assessCompleteness(array $state): array
    {
        $missing = [];
        if (trim((string) ($state['goal'] ?? '')) === '') {
            $missing[] = 'goal';
        }
        if (empty(self::normalizeList($state['done'] ?? []))) {
            $missing[] = 'done';
        }

        $status = (string) ($state['status'] ?? 'active');
        if ($status === 'complete') {
            return [
                'ready' => true,
                'missing' => [],
                'label' => 'complete',
            ];
        }

        if (empty(self::normalizeList($state['next_steps'] ?? []))) {
            $missing[] = 'next_steps';
        }

        $ready = empty($missing);

        return [
            'ready' => $ready,
            'missing' => $missing,
            'label' => empty($missing) ? 'complete' : 'partial ('.implode(', ', $missing).' missing)',
        ];
    }

    /**
     * @param array $state
     */
    private static function isActionable(array $state): bool
    {
        if (($state['status'] ?? '') === 'complete') {
            return false;
        }

        return !empty(self::normalizeList($state['next_steps'] ?? []))
            || trim((string) ($state['goal'] ?? '')) !== '';
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function normalizeList(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map(
                static fn(mixed $item): string => trim((string) $item),
                $value
            ), static fn(string $item): bool => $item !== ''));
        }

        $text = trim((string) $value);
        if ($text === '') {
            return [];
        }

        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $items = [];
        foreach ($lines as $line) {
            $line = trim((string) preg_replace('/^\s*[-*]\s+|\s*\d+[.)]\s+/', '', trim($line)));
            if ($line !== '') {
                $items[] = $line;
            }
        }

        return $items ?: [$text];
    }

    /**
     * @param string $project
     * @param array $nextSteps
     */
    private static function buildDefaultPrompt(string $project, array $nextSteps): string
    {
        $first = self::normalizeList($nextSteps)[0] ?? 'ข้อแรกใน Next steps';

        return "ทำต่อจาก handoff ของโปรเจกต์ '$project': เรียก handoff_get project=$project แล้วทำ — $first";
    }

    /**
     * @param string $json
     * @return mixed
     */
    private static function decodeState(string $json): ?array
    {
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param PDO $pdo
     * @param string $project
     * @return mixed
     */
    private static function loadLegacyKeys(PDO $pdo, string $project): ?array
    {
        $legacyMap = [
            'handoff_goal' => 'goal',
            'handoff_done' => 'done',
            'handoff_next' => 'next_steps',
            'handoff_blockers' => 'blockers',
            'handoff_branch' => 'branch',
            'handoff_tests' => 'tests',
            'handoff_decisions' => 'decisions',
            'handoff_context' => 'context',
        ];

        $stmt = $pdo->prepare(
            'SELECT key_name, value FROM project_memory
             WHERE project = ? AND key_name LIKE ?'
        );
        $stmt->execute([$project, 'handoff_%']);
        $rows = $stmt->fetchAll();
        if (empty($rows)) {
            return null;
        }

        $state = ['status' => 'active'];
        foreach ($rows as $row) {
            $target = $legacyMap[(string) $row['key_name']] ?? null;
            if ($target === null) {
                continue;
            }
            if (in_array($target, ['done', 'next_steps', 'decisions'], true)) {
                $state[$target] = self::normalizeList((string) $row['value']);
            } else {
                $state[$target] = trim((string) $row['value']);
            }
        }

        return $state;
    }

    /**
     * @param PDO $pdo
     * @param string $project
     */
    private static function clearLegacyKeys(PDO $pdo, string $project): void
    {
        $stmt = $pdo->prepare(
            'DELETE FROM project_memory
             WHERE project = ? AND key_name LIKE ? AND key_name <> ?'
        );
        $stmt->execute([$project, 'handoff_%', self::STATE_KEY]);
    }

    /**
     * @param PDO $pdo
     * @param string $sessionId
     */
    private static function sessionLooksLikeCodingWork(PDO $pdo, string $sessionId): bool
    {
        $stmt = $pdo->prepare(
            'SELECT tool_name FROM mcp_request_log
             WHERE session_id = ? AND tool_name IS NOT NULL AND tool_name <> ?'
        );
        $stmt->execute([$sessionId, '']);
        $tools = array_column($stmt->fetchAll(), 'tool_name');

        foreach ($tools as $tool) {
            $tool = (string) $tool;
            foreach (self::CODING_TOOL_PREFIXES as $prefix) {
                if (str_starts_with($tool, $prefix) || $tool === 'run_code') {
                    return true;
                }
            }
        }

        return count($tools) >= 5;
    }

    /**
     * @param PDO $pdo
     * @param string $sessionId
     */
    private static function sessionHasHandoffSave(PDO $pdo, string $sessionId): bool
    {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM mcp_request_log
             WHERE session_id = ? AND tool_name = ?'
        );
        $stmt->execute([$sessionId, 'handoff_save']);

        return (int) $stmt->fetchColumn() > 0;
    }

    private function assertProjectMemoryReady(): void
    {
        if (!$this->tableExists('project_memory')) {
            throw new RuntimeException('❌ ไม่พบตาราง project_memory กรุณารัน db/schema.sql');
        }
    }

    /**
     * @param string $table
     */
    private function tableExists(string $table): bool
    {
        if (array_key_exists($table, $this->tableExistsCache)) {
            return $this->tableExistsCache[$table];
        }

        $this->tableExistsCache[$table] = self::tableExistsStatic($this->pdo, $table);

        return $this->tableExistsCache[$table];
    }

    /**
     * @param PDO $pdo
     * @param string $table
     */
    private static function tableExistsStatic(PDO $pdo, string $table): bool
    {
        $stmt = $pdo->prepare('SHOW TABLES LIKE ?');
        $stmt->execute([$table]);

        return $stmt->fetchColumn() !== false;
    }
}
