<?php
/**
 * Session Digest Tools — สรุป continuity จาก MCP logs
 */

declare (strict_types = 1);

require_once __DIR__.'/handoff.php';

class SessionDigestTools
{
    private array $tableExistsCache = [];
    private int $highlightLimit;

    /**
     * @param PDO $pdo
     * @param array $config
     */
    public function __construct(private PDO $pdo, array $config = [])
    {
        $this->highlightLimit = max(3, min((int) ($config['continuity']['digest_highlight_limit'] ?? 8), 20));
    }

    public function getToolDefinitions(): array
    {
        return [
            [
                'name' => 'session_digest_generate',
                'description' => 'สร้างหรือรีเฟรช session digest จาก MCP logs แบบ on-demand',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'session_id' => ['type' => 'string', 'description' => 'session_id ที่ต้องการ digest (optional ถ้าระบุ project)'],
                        'project' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์เพื่อ digest session ล่าสุดที่เกี่ยวข้อง (optional ถ้าระบุ session_id)'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวน sessions เมื่อ generate ตาม project (default 3)'],
                        'persist_project_memory' => ['type' => 'boolean', 'description' => 'บันทึก digest กลับเข้า project_memory หรือไม่ (default false)'],
                        'project_memory_key' => ['type' => 'string', 'description' => 'ชื่อ key สำหรับ project_memory (default last_session_digest)']
                    ]
                ]
            ],
            [
                'name' => 'session_digest_get',
                'description' => 'ดู digest ของ session เดี่ยวตาม session_id',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'session_id' => ['type' => 'string', 'description' => 'session_id ที่ต้องการดู']
                    ],
                    'required' => ['session_id']
                ]
            ],
            [
                'name' => 'session_digest_list',
                'description' => 'ดูรายการ session digests ล่าสุดทั้งหมดหรือกรองตาม project',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์ (optional)'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวนรายการ (default 10)']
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
            'session_digest_generate' => $this->generate($args),
            'session_digest_get' => $this->get($args),
            'session_digest_list' => $this->list($args),
            default => throw new InvalidArgumentException("Unknown session tool: $name"),
        };
    }

    /**
     * @param array $args
     */
    private function generate(array $args): string
    {
        if (!$this->tableExists('mcp_request_log')) {
            return '❌ ไม่พบตาราง mcp_request_log กรุณารัน db/schema.sql เพื่อสร้างฐานข้อมูลชุดเดียวของโปรเจ็ค';
        }
        if (!$this->tableExists('session_digests')) {
            return '❌ ไม่พบตาราง session_digests กรุณารัน db/schema.sql เพื่อสร้างฐานข้อมูลชุดเดียวของโปรเจ็ค';
        }

        $persistProjectMemory = (bool) ($args['persist_project_memory'] ?? false);
        $projectMemoryKey = trim((string) ($args['project_memory_key'] ?? 'last_session_digest')) ?: 'last_session_digest';
        $records = [];

        $sessionId = trim((string) ($args['session_id'] ?? ''));
        if ($sessionId !== '') {
            $record = self::ensureDigestRecord($this->pdo, $sessionId, '', '', $this->highlightLimit);
            if ($record === null) {
                return "📘 ไม่พบ logs ของ session '$sessionId'";
            }
            $records[] = $record;
        } else {
            $project = trim((string) ($args['project'] ?? ''));
            if ($project === '') {
                throw new InvalidArgumentException('Missing required param: session_id or project');
            }

            $limit = $this->normalizeLimit($args['limit'] ?? 3, 3, 20);
            $sessionIds = $this->findSessionIdsByProject($project, $limit);
            if (empty($sessionIds)) {
                return "📘 ไม่พบ session logs ที่เกี่ยวข้องกับโปรเจกต์ '$project'";
            }

            foreach ($sessionIds as $matchSessionId) {
                $record = self::ensureDigestRecord($this->pdo, $matchSessionId, '', '', $this->highlightLimit);
                if ($record !== null) {
                    $records[] = $record;
                }
            }
        }

        if ($persistProjectMemory) {
            foreach ($records as $record) {
                if (!empty($record['primary_project'])) {
                    $stmt = $this->pdo->prepare(
                        'INSERT INTO project_memory (project, key_name, value)
                         VALUES (?, ?, ?)
                         ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = CURRENT_TIMESTAMP'
                    );
                    $stmt->execute([
                        $record['primary_project'],
                        $projectMemoryKey,
                        $record['summary_text']
                    ]);
                }
            }
        }

        if (count($records) === 1) {
            $out = $this->formatDigestRecord($records[0], true);
            $warning = HandoffTools::sessionHandoffWarning(
                $this->pdo,
                (string) $records[0]['session_id'],
                (string) ($records[0]['primary_project'] ?? '')
            );
            if ($warning !== null) {
                $out .= "\n\n".$warning;
            }

            return $out;
        }

        $out = "📘 Session digests ที่สร้างใหม่:\n\n";
        foreach ($records as $record) {
            $out .= $this->formatDigestRecord($record, false)."\n\n";
        }
        return rtrim($out);
    }

    /**
     * @param array $args
     */
    private function get(array $args): string
    {
        if (!$this->tableExists('session_digests')) {
            return '❌ ไม่พบตาราง session_digests กรุณารัน db/schema.sql เพื่อสร้างฐานข้อมูลชุดเดียวของโปรเจ็ค';
        }

        $sessionId = trim((string) ($args['session_id'] ?? ''));
        if ($sessionId === '') {
            throw new InvalidArgumentException('Missing required param: session_id');
        }

        $stmt = $this->pdo->prepare('SELECT * FROM session_digests WHERE session_id = ?');
        $stmt->execute([$sessionId]);
        $record = $stmt->fetch();

        if (!$record && $this->tableExists('mcp_request_log')) {
            $record = self::ensureDigestRecord($this->pdo, $sessionId, '', '', $this->highlightLimit);
        }

        if (!$record) {
            return "📘 ไม่พบ session digest ของ '$sessionId'";
        }

        return $this->formatDigestRecord($record, true);
    }

    /**
     * @param array $args
     */
    private function list(array $args): string
    {
        if (!$this->tableExists('session_digests')) {
            return '❌ ไม่พบตาราง session_digests กรุณารัน db/schema.sql เพื่อสร้างฐานข้อมูลชุดเดียวของโปรเจ็ค';
        }

        $project = trim((string) ($args['project'] ?? ''));
        $limit = $this->normalizeLimit($args['limit'] ?? 10, 10, 50);
        $sql = 'SELECT * FROM session_digests';
        $bind = [];
        if ($project !== '') {
            $sql .= ' WHERE primary_project = ? OR project_names LIKE ?';
            $bind[] = $project;
            $bind[] = '%'.$project.'%';
        }
        $sql .= " ORDER BY COALESCE(ended_at, updated_at) DESC LIMIT $limit";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($bind);
        $rows = $stmt->fetchAll();

        if (empty($rows)) {
            return $project === ''
                ? '📘 ยังไม่มี session digests'
                : "📘 ยังไม่มี session digests ของโปรเจกต์ '$project'";
        }

        $heading = $project === '' ? '📘 Session digests ล่าสุด' : "📘 Session digests ของโปรเจกต์ '$project'";
        $out = $heading.":\n\n";
        foreach ($rows as $row) {
            $out .= $this->formatDigestRecord($row, false)."\n\n";
        }
        return rtrim($out);
    }

    /**
     * @param PDO $pdo
     * @param string $sessionId
     * @param string $clientName
     * @param string $clientVersion
     * @param array $config
     * @return null
     */
    public static function autoGenerateForSession(
        PDO $pdo,
        string $sessionId,
        string $clientName = '',
        string $clientVersion = '',
        array $config = []
    ): void {
        try {
            if (!self::tableExistsStatic($pdo, 'mcp_request_log') || !self::tableExistsStatic($pdo, 'session_digests')) {
                return;
            }

            $highlightLimit = max(3, min((int) ($config['continuity']['digest_highlight_limit'] ?? 8), 20));
            self::ensureDigestRecord($pdo, $sessionId, $clientName, $clientVersion, $highlightLimit);
        } catch (Throwable $e) {
            fwrite(STDERR, "[MCP] DIGEST ERROR: ".$e->getMessage()."\n");
        }
    }

    /**
     * @param PDO $pdo
     * @param string $sessionId
     * @param string $clientName
     * @param string $clientVersion
     * @param int $highlightLimit
     * @return mixed
     */
    public static function ensureDigestRecord(
        PDO $pdo,
        string $sessionId,
        string $clientName = '',
        string $clientVersion = '',
        int $highlightLimit = 8
    ): ?array {
        if (!self::tableExistsStatic($pdo, 'mcp_request_log') || !self::tableExistsStatic($pdo, 'session_digests')) {
            return null;
        }

        $rows = self::fetchLogRows($pdo, $sessionId);
        if (empty($rows)) {
            return null;
        }

        $record = self::buildDigestRecord($pdo, $sessionId, $rows, $clientName, $clientVersion, $highlightLimit);

        $stmt = $pdo->prepare(
            'INSERT INTO session_digests
             (session_id, client_name, client_version, primary_project, project_names, tool_summary,
              highlights, summary_text, total_calls, tool_calls, error_count,
              started_at, ended_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                client_name = VALUES(client_name),
                client_version = VALUES(client_version),
                primary_project = VALUES(primary_project),
                project_names = VALUES(project_names),
                tool_summary = VALUES(tool_summary),
                highlights = VALUES(highlights),
                summary_text = VALUES(summary_text),
                total_calls = VALUES(total_calls),
                tool_calls = VALUES(tool_calls),
                error_count = VALUES(error_count),
                started_at = VALUES(started_at),
                ended_at = VALUES(ended_at),
                updated_at = CURRENT_TIMESTAMP'
        );
        $stmt->execute([
            $record['session_id'],
            $record['client_name'],
            $record['client_version'],
            $record['primary_project'],
            $record['project_names'],
            $record['tool_summary'],
            $record['highlights'],
            $record['summary_text'],
            $record['total_calls'],
            $record['tool_calls'],
            $record['error_count'],
            $record['started_at'],
            $record['ended_at']
        ]);

        return $record;
    }

    /**
     * @param PDO $pdo
     * @param string $sessionId
     * @return mixed
     */
    private static function fetchLogRows(PDO $pdo, string $sessionId): array
    {
        $stmt = $pdo->prepare(
            'SELECT session_id, method, tool_name, request_params, response_data, duration_ms,
                    status, error_msg, client_name, client_version, created_at
             FROM mcp_request_log
             WHERE session_id = ?
             ORDER BY id ASC'
        );
        $stmt->execute([$sessionId]);
        return $stmt->fetchAll();
    }

    /**
     * @param PDO $pdo
     * @param string $sessionId
     * @param array $rows
     * @param string $clientName
     * @param string $clientVersion
     * @param int $highlightLimit
     */
    private static function buildDigestRecord(
        PDO $pdo,
        string $sessionId,
        array $rows,
        string $clientName,
        string $clientVersion,
        int $highlightLimit
    ): array {
        $toolCounts = [];
        $projects = [];
        $highlights = [];
        $seenHighlights = [];
        $totalCalls = count($rows);
        $toolCalls = 0;
        $errorCount = 0;
        $startedAt = $rows[0]['created_at'] ?? null;
        $endedAt = $rows[$totalCalls - 1]['created_at'] ?? null;
        $lastSuccess = null;
        $lastError = null;

        foreach ($rows as $row) {
            $resolvedClientName = trim((string) ($row['client_name'] ?? ''));
            $resolvedClientVersion = trim((string) ($row['client_version'] ?? ''));
            if ($clientName === '' && $resolvedClientName !== '') {
                $clientName = $resolvedClientName;
            }
            if ($clientVersion === '' && $resolvedClientVersion !== '') {
                $clientVersion = $resolvedClientVersion;
            }

            $toolName = (string) ($row['tool_name'] ?? '');
            if ($toolName !== '') {
                $toolCalls++;
                $toolCounts[$toolName] = ($toolCounts[$toolName] ?? 0) + 1;
            }

            if (($row['status'] ?? 'ok') !== 'ok') {
                $errorCount++;
                $lastError = self::buildErrorHighlight($row);
                self::pushHighlight($highlights, $seenHighlights, $lastError, $highlightLimit);
            } elseif ($toolName !== '') {
                $lastSuccess = $toolName;
            }

            $params = self::decodeJson((string) ($row['request_params'] ?? ''));
            foreach (self::extractProjectNames($params, $toolName) as $project) {
                $projects[$project] = true;
            }

            $highlight = self::summarizeRow($row, $params);
            if ($highlight !== null) {
                self::pushHighlight($highlights, $seenHighlights, $highlight, $highlightLimit);
            }
        }

        $toolSummary = self::formatTopTools($toolCounts);
        $projectNames = implode(', ', array_keys($projects));
        $primaryProject = array_key_first($projects);
        $highlightsText = implode("\n", array_map(static fn(string $text): string => '  • '.$text, $highlights));

        $summaryLines = [
            "Session $sessionId digest",
            "Calls: $totalCalls total / $toolCalls tools / $errorCount errors"
        ];
        if ($projectNames !== '') {
            $summaryLines[] = 'Projects: '.$projectNames;
        }
        if ($toolSummary !== '') {
            $summaryLines[] = 'Top tools: '.$toolSummary;
        }
        if ($lastSuccess !== null) {
            $summaryLines[] = 'Last success: '.$lastSuccess;
        }
        if ($lastError !== null) {
            $summaryLines[] = 'Last error: '.$lastError;
        }
        if (!empty($highlights)) {
            $summaryLines[] = 'Highlights:';
            foreach ($highlights as $highlight) {
                $summaryLines[] = '  • '.$highlight;
            }
        }

        return [
            'session_id' => $sessionId,
            'client_name' => $clientName !== '' ? $clientName : null,
            'client_version' => $clientVersion !== '' ? $clientVersion : null,
            'primary_project' => $primaryProject,
            'project_names' => $projectNames !== '' ? $projectNames : null,
            'tool_summary' => $toolSummary !== '' ? $toolSummary : null,
            'highlights' => $highlightsText !== '' ? $highlightsText : null,
            'summary_text' => implode("\n", $summaryLines),
            'total_calls' => $totalCalls,
            'tool_calls' => $toolCalls,
            'error_count' => $errorCount,
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
            'updated_at' => $endedAt ?: $startedAt
        ];
    }

    /**
     * @param array $row
     */
    private static function buildErrorHighlight(array $row): string
    {
        $tool = $row['tool_name'] ?: $row['method'];
        if ($tool === 'db_query' && empty($row['error_msg'])) {
            return 'error on db_query';
        }
        $msg = trim((string) ($row['error_msg'] ?? 'unknown error'));
        return "error on $tool: ".mb_substr($msg, 0, 140).(mb_strlen($msg) > 140 ? '…' : '');
    }

    /**
     * @param array $row
     * @param array $params
     */
    private static function summarizeRow(array $row, array $params): ?string
    {
        $tool = (string) ($row['tool_name'] ?? '');
        if ($tool === '') {
            return null;
        }

        return match ($tool) {
            'project_remember' => self::summarizeKeyValueAction('remembered', $params),
            'global_remember' => self::summarizeGlobalRemember($params),
            'knowledge_add', 'knowledge_update' => self::summarizeKnowledgeAction($tool, $params),
            'knowledge_deprecate' => !empty($params['id']) ? 'deprecated knowledge id='.(int) $params['id'] : 'deprecated knowledge entry',
            'import_file' => !empty($params['path']) ? 'imported file '.basename((string) $params['path']) : 'imported file',
            'import_directory' => !empty($params['path']) ? 'imported directory '.rtrim((string) $params['path'], '/') : 'imported directory',
            'db_query' => self::summarizeDbAction('query', $params),
            'db_explain' => self::summarizeDbAction('explain', $params),
            'session_digest_generate' => 'generated session digest',
            'handoff_save' => self::summarizeHandoffAction($params),
            default => null,
        };
    }

    /**
     * @param array $params
     */
    private static function summarizeHandoffAction(array $params): ?string
    {
        $project = trim((string) ($params['project'] ?? ''));
        if ($project === '') {
            return 'saved handoff';
        }

        $steps = $params['next_steps'] ?? [];
        if (is_string($steps) && trim($steps) !== '') {
            $preview = mb_substr(trim($steps), 0, 60);
        } elseif (is_array($steps) && !empty($steps)) {
            $preview = mb_substr(trim((string) $steps[0]), 0, 60);
        } elseif (!empty($params['goal'])) {
            $preview = mb_substr(trim((string) $params['goal']), 0, 60);
        } else {
            $preview = 'updated';
        }

        if (mb_strlen($preview) >= 60) {
            $preview .= '…';
        }

        return "saved handoff for $project: $preview";
    }

    /**
     * @param string $verb
     * @param array $params
     */
    private static function summarizeKeyValueAction(string $verb, array $params): ?string
    {
        if (empty($params['project']) || empty($params['key'])) {
            return null;
        }

        $value = '';
        if (array_key_exists('value', $params) && is_scalar($params['value'])) {
            $value = ' = '.mb_substr(trim((string) $params['value']), 0, 80).(mb_strlen((string) $params['value']) > 80 ? '…' : '');
        }

        return "$verb {$params['project']}.{$params['key']}$value";
    }

    /**
     * @param array $params
     */
    private static function summarizeGlobalRemember(array $params): ?string
    {
        if (empty($params['key'])) {
            return null;
        }

        $category = trim((string) ($params['category'] ?? 'standard'));
        return "updated global rule {$params['key']} [$category]";
    }

    /**
     * @param string $tool
     * @param array $params
     * @return mixed
     */
    private static function summarizeKnowledgeAction(string $tool, array $params): ?string
    {
        $title = trim((string) ($params['title'] ?? ''));
        if ($title === '') {
            $title = !empty($params['id']) ? 'id='.(int) $params['id'] : 'knowledge entry';
        }

        $scope = trim((string) ($params['scope_type'] ?? ''));
        $scopeName = trim((string) ($params['scope_name'] ?? ''));
        $scopeLabel = $scope !== '' ? ' ['.$scope.($scopeName !== '' ? ':'.$scopeName : '').']' : '';
        $action = $tool === 'knowledge_add' ? 'added knowledge' : 'updated knowledge';

        return $action.' '.$title.$scopeLabel;
    }

    /**
     * @param string $action
     * @param array $params
     */
    private static function summarizeDbAction(string $action, array $params): string
    {
        $profile = trim((string) ($params['profile'] ?? 'default'));
        $schema = trim((string) ($params['schema'] ?? $params['database'] ?? $params['databaseOrSchemaName'] ?? ''));
        if ($action === 'query' && !isset($params['query'])) {
            return $schema === '' ? 'database query' : 'database query on '.$schema;
        }
        $query = trim((string) ($params['query'] ?? ''));
        $preview = mb_substr(preg_replace('/\s+/', ' ', $query), 0, 80);
        $suffix = $schema !== '' ? " on $schema" : '';
        return "$action db profile=$profile$suffix: $preview";
    }

    /**
     * @param array $payload
     * @param string $toolName
     */
    private static function extractProjectNames(array $payload, string $toolName = ''): array
    {
        $projects = [];

        if (!empty($payload['project'])) {
            $projects[] = trim((string) $payload['project']);
        }
        if (!empty($payload['project_name'])) {
            $projects[] = trim((string) $payload['project_name']);
        }
        if (($toolName === 'knowledge_add' || $toolName === 'knowledge_update')
            && (($payload['scope_type'] ?? null) === 'project')
            && !empty($payload['scope_name'])) {
            $projects[] = trim((string) $payload['scope_name']);
        }

        return array_values(array_filter(array_unique($projects)));
    }

    /**
     * @param string $json
     */
    private static function decodeJson(string $json): array
    {
        if ($json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array $toolCounts
     */
    private static function formatTopTools(array $toolCounts): string
    {
        if (empty($toolCounts)) {
            return '';
        }

        arsort($toolCounts);
        $parts = [];
        foreach (array_slice($toolCounts, 0, 6, true) as $tool => $count) {
            $parts[] = $tool.' x'.$count;
        }

        return implode(', ', $parts);
    }

    /**
     * @param $highlights
     * @param $seen
     * @param string $text
     * @param int $limit
     * @return null
     */
    private static function pushHighlight(array &$highlights, array &$seen, ?string $text, int $limit): void
    {
        $text = trim((string) $text);
        if ($text === '' || isset($seen[$text]) || count($highlights) >= $limit) {
            return;
        }

        $highlights[] = $text;
        $seen[$text] = true;
    }

    /**
     * @param PDO $pdo
     * @param string $table
     * @return mixed
     */
    private static function tableExistsStatic(PDO $pdo, string $table): bool
    {
        $stmt = $pdo->prepare('SHOW TABLES LIKE ?');
        $stmt->execute([$table]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param array $record
     * @param bool $full
     */
    private function formatDigestRecord(array $record, bool $full): string
    {
        $sessionShort = substr((string) $record['session_id'], 0, 12);
        $summary = "  • $sessionShort";
        if (!empty($record['primary_project'])) {
            $summary .= " [{$record['primary_project']}]";
        }
        $summary .= " calls={$record['total_calls']} tools={$record['tool_calls']} errors={$record['error_count']}";
        if (!empty($record['ended_at'])) {
            $summary .= " — {$record['ended_at']}";
        }
        if (!empty($record['tool_summary'])) {
            $summary .= "\n    tools: {$record['tool_summary']}";
        }

        if (!$full) {
            return $summary;
        }

        $out = "📘 Session digest: {$record['session_id']}\n";
        if (!empty($record['primary_project'])) {
            $out .= "  primary_project: {$record['primary_project']}\n";
        }
        if (!empty($record['project_names'])) {
            $out .= "  projects: {$record['project_names']}\n";
        }
        if (!empty($record['client_name'])) {
            $out .= "  client: {$record['client_name']}";
            if (!empty($record['client_version'])) {
                $out .= " v{$record['client_version']}";
            }
            $out .= "\n";
        }
        $out .= "  calls: {$record['total_calls']} total / {$record['tool_calls']} tools / {$record['error_count']} errors\n";
        if (!empty($record['started_at']) || !empty($record['ended_at'])) {
            $out .= "  time: ".($record['started_at'] ?: '—').' → '.($record['ended_at'] ?: '—')."\n";
        }
        if (!empty($record['tool_summary'])) {
            $out .= "  top_tools: {$record['tool_summary']}\n";
        }
        $out .= "\n".trim((string) $record['summary_text']);

        return $out;
    }

    /**
     * @param string $project
     * @param int $limit
     */
    private function findSessionIdsByProject(string $project, int $limit): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT session_id, MAX(id) AS last_id
             FROM mcp_request_log
             WHERE request_params LIKE ? OR response_data LIKE ?
             GROUP BY session_id
             ORDER BY last_id DESC
             LIMIT $limit"
        );
        $pattern = '%'.$project.'%';
        $stmt->execute([$pattern, $pattern]);
        return array_values(array_filter(array_map('strval', array_column($stmt->fetchAll(), 'session_id'))));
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

        $this->tableExistsCache[$table] = self::tableExistsStatic($this->pdo, $table);
        return $this->tableExistsCache[$table];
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
