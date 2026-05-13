<?php
/**
 * Dispatcher — Route MCP tool calls to the correct handler
 */

declare (strict_types = 1);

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

class Dispatcher
{
    private PDO $pdo;
    private array $config;

    private SnippetTools $snippets;
    private KnowledgeTools $knowledge;
    private ProjectTools $projects;
    private GlobalMemoryTools $globalMemory;
    private SessionDigestTools $sessionDigests;
    private ImporterTools $importer;
    private DatabaseTools $database;
    private ContextRankTools $contextRank;
    private CodeGenTools $codeGen;
    private PatternTools $patterns2;
    private FileContextTools $fileContext;
    private EvolutionTools $evolution;

    /**
     * @param PDO $pdo
     * @param array $config
     */
    public function __construct(PDO $pdo, array $config)
    {
        $this->pdo = $pdo;
        $this->config = $config;
        $this->snippets = new SnippetTools($pdo);
        $this->knowledge = new KnowledgeTools($pdo, $config);
        $this->projects = new ProjectTools($pdo);
        $this->globalMemory = new GlobalMemoryTools($pdo);
        $this->sessionDigests = new SessionDigestTools($pdo, $config);
        $this->importer = new ImporterTools($pdo, $config);
        $this->database = new DatabaseTools($config);
        $this->contextRank = new ContextRankTools($pdo);
        $this->codeGen = new CodeGenTools($pdo, $config);
        $this->patterns2 = new PatternTools($pdo);
        $this->fileContext = new FileContextTools($pdo, $config);
        $this->evolution = new EvolutionTools($pdo);
    }

    /** คืนรายการ tools ทั้งหมดตาม MCP spec */
    public function listTools(): array
    {
        return array_merge(
            $this->snippets->getToolDefinitions(),
            $this->knowledge->getToolDefinitions(),
            $this->projects->getToolDefinitions(),
            $this->globalMemory->getToolDefinitions(),
            $this->sessionDigests->getToolDefinitions(),
            $this->importer->getToolDefinitions(),
            $this->database->getToolDefinitions(),
            $this->contextRank->getToolDefinitions(),
            $this->codeGen->getToolDefinitions(),
            $this->patterns2->getToolDefinitions(),
            $this->fileContext->getToolDefinitions(),
            $this->evolution->getToolDefinitions()
        );
    }

    /** Route tool call ไปยัง handler ที่ถูกต้อง */
    public function callTool(string $name, array $args): array
    {
        $evolutionTools = ['auto_promote', 'evolution_report', 'code_diff', 'code_diff_apply'];
        $codeToolAliases = ['run_code', 'error_learn', 'security_scan', 'cross_project_insight'];

        if (in_array($name, $evolutionTools, true)) {
            $result = $this->evolution->handle($name, $args);
        } elseif (in_array($name, $codeToolAliases, true)) {
            $result = $this->codeGen->handle($name, $args);
        } else {
            $prefix = explode('_', $name)[0];

            $result = match ($prefix) {
                'snippet' => $this->snippets->handle($name, $args),
                'knowledge' => $this->knowledge->handle($name, $args),
                'project' => $this->projects->handle($name, $args),
                'global' => $this->globalMemory->handle($name, $args),
                'session' => $this->sessionDigests->handle($name, $args),
                'import' => $this->importer->handle($name, $args),
                'db' => $this->database->handle($name, $args),
                'context' => $this->contextRank->handle($name, $args),
                'code' => $this->codeGen->handle($name, $args),
                'pattern' => $this->patterns2->handle($name, $args),
                'file' => $this->fileContext->handle($name, $args),
                default => throw new InvalidArgumentException("Unknown tool: $name"),
            };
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
