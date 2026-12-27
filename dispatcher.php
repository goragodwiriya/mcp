<?php
/**
 * Dispatcher — Route MCP tool calls to the correct handler
 */

declare (strict_types = 1);

// Shared utility (ไม่ใช่ tool group) — normalize inputSchema + validate/coerce args ก่อน dispatch
require_once __DIR__.'/tools/schema_guard.php';

require_once __DIR__.'/tools/snippets.php';
require_once __DIR__.'/tools/knowledge.php';
require_once __DIR__.'/tools/projects.php';
require_once __DIR__.'/tools/global_memory.php';
require_once __DIR__.'/tools/session_digests.php';
require_once __DIR__.'/tools/importer.php';
require_once __DIR__.'/tools/database.php';
require_once __DIR__.'/tools/context_rank.php';
require_once __DIR__.'/tools/code_gen.php';
require_once __DIR__.'/tools/patterns.php';
require_once __DIR__.'/tools/file_context.php';
require_once __DIR__.'/tools/evolution.php';
require_once __DIR__.'/tools/handoff.php';
require_once __DIR__.'/tools/project_rules.php';
require_once __DIR__.'/tools/api_contract.php';
require_once __DIR__.'/tools/nowjs.php';

/**
 * เรียก tool ที่ไม่มีอยู่ (หรือถูกปิดผ่าน config) — server ตอบเป็น protocol error
 * ต่างจาก error ระหว่างรัน tool ซึ่งตอบเป็น result + isError
 */
class UnknownToolException extends InvalidArgumentException
{
}

class Dispatcher
{
    private array $config;

    /** @var array<string, object> group name => handler instance */
    private array $handlers;

    /** @var array<int, array> tool definitions (annotated) ของกลุ่มที่เปิดใช้งาน */
    private array $toolDefinitions = [];

    /** @var array<string, string> tool name => group name */
    private array $toolIndex = [];

    /** @var array<string, array> tool name => normalized inputSchema (ดู ToolSchemaNormalizer) */
    private array $toolSchemas = [];

    /** เปิด/ปิดการ validate args ก่อน dispatch (config['tools']['validate_args'], default true) */
    private bool $validateArgs;

    /**
     * Tools ที่อ่านอย่างเดียว ไม่แก้ไขข้อมูลใด ๆ
     */
    private const READ_ONLY_TOOLS = [
        'snippet_get', 'snippet_list', 'snippet_search',
        'knowledge_get', 'knowledge_list', 'knowledge_search',
        'knowledge_related', 'knowledge_report',
        'project_list', 'project_context', 'project_activity',
        'project_recall', 'project_bootstrap',
        'global_recall', 'global_list', 'global_search',
        'session_digest_get', 'session_digest_list',
        // Opening a schema may provision its local SELECT-only account.
        'db_list_profiles', 'db_list_schemas',
        'context_rank', 'context_rank_explain', 'context_top',
        'code_plan', 'code_validate', 'security_scan', 'cross_project_insight',
        'file_context_get', 'file_context_search', 'file_context_summary',
        'evolution_report', 'code_diff',
        'handoff_get', 'handoff_status',
        'nowjs_project_context', 'nowjs_api_lookup', 'nowjs_design_module', 'nowjs_find_example',
        'nowjs_validate_code', 'nowjs_check_project', 'nowjs_check_language', 'nowjs_check_impact', 'nowjs_get_guide',
        'nowjs_inspect', 'nowjs_api', 'nowjs_check', 'nowjs_language',
        'nowjs_module_check', 'nowjs_impact', 'nowjs_check_changes',
        'api_contract_check', 'api_contract_kb_impact', 'php_contract_check', 'docs_worklist'
    ];

    /**
     * Tools ที่ลบข้อมูล เขียนไฟล์ลง repo หรือรันโค้ด — client ควรขอ confirm
     */
    private const DESTRUCTIVE_TOOLS = [
        'snippet_delete', 'knowledge_delete', 'knowledge_delete_source',
        'pattern_delete', 'global_forget', 'project_forget',
        'handoff_clear', 'code_diff_apply', 'run_code', 'project_activate',
        'api_contract_sync', 'api_surface_sync', 'docs_scaffold'
    ];

    /**
     * @param PDO $pdo
     * @param array $config
     */
    public function __construct(PDO $pdo, array $config)
    {
        $this->config = $config;
        $this->validateArgs = ($config['tools']['validate_args'] ?? true) !== false;

        $this->handlers = [
            'snippets' => new SnippetTools($pdo),
            'knowledge' => new KnowledgeTools($pdo, $config),
            'projects' => new ProjectTools($pdo),
            'global_memory' => new GlobalMemoryTools($pdo),
            'session_digests' => new SessionDigestTools($pdo, $config),
            'importer' => new ImporterTools($pdo, $config),
            'database' => new DatabaseTools($config, $pdo),
            'context_rank' => new ContextRankTools($pdo),
            'code_gen' => new CodeGenTools($pdo, $config),
            'patterns' => new PatternTools($pdo),
            'file_context' => new FileContextTools($pdo, $config),
            'evolution' => new EvolutionTools($pdo),
            'handoff' => new HandoffTools($pdo),
            'project_rules' => new ProjectRulesTools($pdo, $config),
            'api_contract' => new ApiContractTools($pdo, $config),
            'nowjs' => new NowjsTools($config)
        ];

        $this->buildToolIndex();
    }

    /**
     * สร้าง index ของ tool ทุกตัวจาก getToolDefinitions() ของแต่ละ handler
     * กลุ่มที่ถูกปิดผ่าน config['tools'] จะไม่ถูก list และเรียกใช้ไม่ได้
     */
    private function buildToolIndex(): void
    {
        $toolsConfig = $this->config['tools'] ?? [];
        $enabledGroups = $toolsConfig['enabled_groups'] ?? null;
        $disabledGroups = $toolsConfig['disabled_groups'] ?? [];

        foreach ($this->handlers as $group => $handler) {
            if (is_array($enabledGroups) && !in_array($group, $enabledGroups, true)) {
                continue;
            }
            if (in_array($group, $disabledGroups, true)) {
                continue;
            }
            foreach ($handler->getToolDefinitions() as $definition) {
                $name = $definition['name'];
                if (isset($definition['inputSchema']) && is_array($definition['inputSchema'])) {
                    $definition['inputSchema'] = ToolSchemaNormalizer::normalize($definition['inputSchema']);
                    $this->toolSchemas[$name] = $definition['inputSchema'];
                }
                $definition['annotations'] = $this->buildAnnotations($name, $definition);
                $this->toolDefinitions[] = $definition;
                $this->toolIndex[$name] = $group;
            }
        }
    }

    /**
     * MCP tool annotations — ช่วยให้ client ลดการถาม confirm สำหรับ tool ที่อ่านอย่างเดียว
     * และเตือนก่อนใช้ tool ที่ลบข้อมูล/เขียนไฟล์/รันโค้ด
     */
    private function buildAnnotations(string $name, array $definition): array
    {
        $readOnly = in_array($name, self::READ_ONLY_TOOLS, true);
        $annotations = array_merge(
            [
                'readOnlyHint' => $readOnly,
                'openWorldHint' => false
            ],
            $definition['annotations'] ?? []
        );
        if (!$readOnly) {
            $annotations['destructiveHint'] = $annotations['destructiveHint'] ?? in_array($name, self::DESTRUCTIVE_TOOLS, true);
        }
        return $annotations;
    }

    /** คืนรายการ tools ทั้งหมดตาม MCP spec (เฉพาะกลุ่มที่เปิดใช้งาน) */
    public function listTools(): array
    {
        return $this->toolDefinitions;
    }

    /** คืนรายชื่อกลุ่ม tool ทั้งหมดที่รองรับ */
    public function listGroups(): array
    {
        return array_keys($this->handlers);
    }

    /** Route tool call ไปยัง handler ที่ถูกต้อง */
    public function callTool(string $name, array $args, ?array &$queryStats = null): array
    {
        $queryStats = null;
        $group = $this->toolIndex[$name] ?? null;
        if ($group === null) {
            throw new UnknownToolException("Unknown tool: $name");
        }

        if ($this->validateArgs && isset($this->toolSchemas[$name])) {
            // ตรวจ/coerce args กับ inputSchema ก่อนถึง handler — ผิด schema จะ throw
            // ToolValidationException (ไม่ใช่ UnknownToolException) ทำให้ server.php
            // ตอบเป็น tool result isError=true พร้อมรายละเอียดให้ agent แก้เองได้
            $args = ToolArgsValidator::validate($name, $this->toolSchemas[$name], $args);
        }

        $result = $group === 'database'
            ? $this->handlers[$group]->handle($name, $args, $queryStats)
            : $this->handlers[$group]->handle($name, $args);

        if (in_array($name, ['project_context', 'project_bootstrap'], true)) {
            $this->handlers['database']->setActiveProject($args['project']);
        }

        if ($name === 'nowjs_design_module' && isset($this->toolIndex['knowledge_search'])) {
            $result['lessons'] = $this->handlers['knowledge']->handle('knowledge_search', [
                'query' => 'nowjslesson', 'kind' => 'gotcha', 'project_name' => $args['project'], 'limit' => 8
            ]);
        }
        // MCP content format
        return [
            'content' => [
                [
                    'type' => 'text',
                    'text' => is_string($result) ? $result : json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
                ]
            ]
        ];
    }
}
