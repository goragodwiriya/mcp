<?php
/**
 * Project Rules Tools — เขียนไฟล์ชี้ทางมาที่ KB ลงใน repo และ bootstrap project memory
 *
 * ไฟล์ที่เขียนไม่มีเนื้อกฎ บอกแค่ให้ไปอ่านกฎจาก KB สำเนากฎใน repo จะเก่าโดยไม่มีใครรู้
 */

declare (strict_types = 1);

class ProjectRulesTools
{
    private array $allowedPaths;

    /**
     * @param PDO $pdo
     * @param array $config
     */
    public function __construct(private PDO $pdo, array $config = [])
    {
        $this->allowedPaths = $config['file_context']['allowed_paths'] ?? [];
    }

    public function getToolDefinitions(): array
    {
        return [
            [
                'name' => 'project_activate',
                'description' =>
                    'เขียนไฟล์ชี้ทาง (AGENTS.md และ .github/copilot-instructions.md) ลง repo สำหรับ editor ที่ไม่ส่งกฎจาก MCP ให้โมเดลเอง ' .
                    'พร้อม bootstrap project_memory — ไฟล์ไม่มีเนื้อกฎ กฎตัวจริงมาจาก initialize และ project_context',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'repo_path' => [
                            'type' => 'string',
                            'description' => 'absolute path ของ repository (ต้องอยู่ใน file_context.allowed_paths)',
                        ],
                        'project' => [
                            'type' => 'string',
                            'description' => 'ชื่อโปรเจกต์ใน MCP (default = ชื่อโฟลเดอร์ repo)',
                        ],
                        'apply' => [
                            'type' => 'boolean',
                            'description' => 'true = เขียนไฟล์ลง repo; false = preview plan เท่านั้น (default false)',
                        ],
                        'overwrite' => [
                            'type' => 'boolean',
                            'description' => 'true = เขียนทับไฟล์ที่มีอยู่ (default false)',
                        ],
                        'bootstrap_memory' => [
                            'type' => 'boolean',
                            'description' => 'true = บันทึก project_remember หลัง apply (default true)',
                        ],
                    ],
                    'required' => ['repo_path'],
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
            'project_activate' => $this->activate($args),
            default => throw new InvalidArgumentException("Unknown project_rules tool: $name"),
        };
    }

    /**
     * @param array $args
     */
    private function activate(array $args): string
    {
        $repoPath = trim((string) ($args['repo_path'] ?? ''));
        if ($repoPath === '') {
            throw new InvalidArgumentException('Missing required param: repo_path');
        }

        $guard = $this->guardRepoPath($repoPath);
        if ($guard !== null) {
            return $guard;
        }

        $realRepo = realpath($repoPath);
        if ($realRepo === false || !is_dir($realRepo)) {
            return "❌ ไม่พบ directory: $repoPath";
        }

        $project = trim((string) ($args['project'] ?? ''));
        if ($project === '') {
            $project = basename($realRepo);
        }

        $apply = (bool) ($args['apply'] ?? false);
        $overwrite = (bool) ($args['overwrite'] ?? false);
        $bootstrapMemory = !array_key_exists('bootstrap_memory', $args) || (bool) $args['bootstrap_memory'];

        $facts = $this->detectRepoFacts($realRepo);
        $files = $this->buildFilePlan($project);

        if (!$apply) {
            return $this->formatPlanPreview($project, $realRepo, $files, $facts);
        }

        return $this->applyFilePlan($project, $realRepo, $files, $overwrite, $bootstrapMemory, $facts);
    }

    /**
     * @param string $repoPath
     */
    private function detectRepoFacts(string $repoPath): array
    {
        $backendEntries = [];
        foreach (['api.php', 'export.php', 'line/webhook.php', 'load.php', 'index.php'] as $file) {
            if (is_file($repoPath.'/'.$file)) {
                $backendEntries[] = $file;
            }
        }

        $frontendEntry = is_file($repoPath.'/index.html') ? 'index.html' : '(not detected — verify manually)';

        $buildCommands = 'npm run build (if package.json exists)';
        $devCommand = 'npm run dev';
        $packageScripts = [];
        if (is_file($repoPath.'/package.json')) {
            $pkg = json_decode((string) file_get_contents($repoPath.'/package.json'), true);
            if (is_array($pkg['scripts'] ?? null)) {
                $packageScripts = $pkg['scripts'];
                if (!empty($pkg['scripts']['build'])) {
                    $buildCommands = 'npm run build';
                }
                if (!empty($pkg['scripts']['dev'])) {
                    $devCommand = 'npm run dev';
                }
            }
        }

        $dirs = [];
        foreach (['Kotchasan', 'Now', 'Gcms', 'modules', 'js', 'css', 'templates'] as $dir) {
            if (is_dir($repoPath.'/'.$dir)) {
                $dirs[] = $dir.'/';
            }
        }

        $runNotes = 'Serve from local PHP web stack at repo root.';
        if ($frontendEntry === 'index.html') {
            $runNotes .= ' Browser shell: index.html.';
        }
        if (in_array('api.php', $backendEntries, true)) {
            $runNotes .= ' API: api.php.';
        }
        $runNotes .= " Frontend dev: $devCommand.";

        return [
            'frontend_entry' => $frontendEntry,
            'backend_entries' => $backendEntries,
            'backend_entries_text' => empty($backendEntries)
                ? '(not detected — verify manually)'
                : implode(', ', $backendEntries),
            'build_commands' => $buildCommands,
            'dev_command' => $devCommand,
            'run_notes' => $runNotes,
            'package_scripts' => $packageScripts,
            'directories' => $dirs,
            'has_vite' => is_file($repoPath.'/vite.config.js'),
            'has_router' => is_file($repoPath.'/Kotchasan/Router.php'),
        ];
    }

    /**
     * @param string $project
     *
     * @return array<string, string> path ใน repo => เนื้อหา
     */
    private function buildFilePlan(string $project): array
    {
        $server = dirname(__DIR__).'/server.php';
        $pointer = <<<MD
        # {$project}

        The rules for this project live in the `personal-kb` MCP server, not in this file.

        1. At the start of every session, and again after the context is summarized, call `project_context` with project="{$project}". It returns the full text of every rule and what is known about this project.
        2. Follow those rules for the whole task. Where this file and the KB differ, the KB wins.
        3. When work is left unfinished, call `handoff_save`.

        If the `personal-kb` tools are missing, start the server over stdio (`php {$server}`) with MCP `initialize` and `tools/call`. If that fails too, tell the user before doing work that depends on the rules.

        Do not copy rules into this file.

        MD;

        return ['AGENTS.md' => $pointer, '.github/copilot-instructions.md' => $pointer];
    }

    /**
     * @param string $project
     * @param string $repoPath
     * @param array $files
     * @param array $facts
     */
    private function formatPlanPreview(string $project, string $repoPath, array $files, array $facts): string
    {
        $out = "📋 Project activate plan: '$project'\n";
        $out .= "  repo_path: $repoPath\n";
        $out .= "  mode: preview (apply=false)\n\n";
        $out .= "Detected:\n";
        $out .= '  frontend: '.$facts['frontend_entry']."\n";
        $out .= '  backend: '.$facts['backend_entries_text']."\n";
        $out .= '  build: '.$facts['build_commands']."\n\n";
        $out .= "Files to create:\n";
        foreach ($files as $rel => $content) {
            $preview = mb_substr(trim(preg_replace('/\s+/', ' ', $content)), 0, 120);
            $out .= "  • $rel (".strlen($content)." bytes)\n    {$preview}...\n";
        }
        $out .= "\nTo write files, rerun with apply=true (and overwrite=true to replace existing files).\n";
        $out .= "\nไฟล์เหล่านี้ชี้ทางมาที่ KB เท่านั้น กฎตัวจริงอยู่ใน knowledge scope operations:Agent Rules\n";

        return $out;
    }

    /**
     * @param string $project
     * @param string $repoPath
     * @param array $files
     * @param bool $overwrite
     * @param bool $bootstrapMemory
     * @param array $facts
     */
    private function applyFilePlan(
        string $project,
        string $repoPath,
        array $files,
        bool $overwrite,
        bool $bootstrapMemory,
        array $facts
    ): string {
        $written = [];
        $skipped = [];

        foreach ($files as $relative => $content) {
            $target = $repoPath.'/'.ltrim($relative, '/');
            if (!$this->isAllowedOutputPath($relative)) {
                $skipped[] = "$relative (path not allowed)";

                continue;
            }
            if (is_file($target) && !$overwrite) {
                $skipped[] = "$relative (exists)";

                continue;
            }

            $dir = dirname($target);
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new RuntimeException("Failed to create directory: $dir");
            }

            if (file_put_contents($target, $content) === false) {
                throw new RuntimeException("Failed to write: $target");
            }

            $written[] = $relative;
        }

        $memoryNotes = [];
        if ($bootstrapMemory && !empty($written)) {
            $memoryNotes = $this->bootstrapProjectMemory($project, $repoPath, $facts);
        }

        $out = "✅ Project activated: '$project'\n";
        $out .= "  repo_path: $repoPath\n";
        if (!empty($written)) {
            $out .= "  written:\n";
            foreach ($written as $path) {
                $out .= "    • $path\n";
            }
        }
        if (!empty($skipped)) {
            $out .= "  skipped:\n";
            foreach ($skipped as $note) {
                $out .= "    • $note\n";
            }
        }
        if (!empty($memoryNotes)) {
            $out .= "  memory:\n";
            foreach ($memoryNotes as $note) {
                $out .= "    • $note\n";
            }
        }
        $out .= "\nNext: project_context(project=$project) — then start coding.";

        return $out;
    }

    /**
     * @param string $project
     * @param string $repoPath
     * @param array $facts
     * @return mixed
     */
    private function bootstrapProjectMemory(string $project, string $repoPath, array $facts): array
    {
        $notes = [];
        $pairs = [
            'stack' => 'Now.js + Kotchasan + GCMS',
            'repo_path' => $repoPath,
            'frontend_entry' => (string) $facts['frontend_entry'],
            'backend_entries' => (string) $facts['backend_entries_text'],
            'build_commands' => (string) $facts['build_commands'],
            'run_notes' => (string) $facts['run_notes'],
            'rules_generated_at' => date('Y-m-d H:i:s'),
        ];

        $stmt = $this->pdo->prepare(
            'INSERT INTO project_memory (project, key_name, value)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = CURRENT_TIMESTAMP'
        );

        foreach ($pairs as $key => $value) {
            $stmt->execute([$project, $key, $value]);
            $notes[] = "project_remember.$key";
        }

        return $notes;
    }

    /**
     * @param string $relative
     */
    private function isAllowedOutputPath(string $relative): bool
    {
        $relative = ltrim($relative, '/');
        if ($relative === 'AGENTS.md') {
            return true;
        }

        return str_starts_with($relative, '.github/');
    }

    /**
     * @param string $repoPath
     */
    private function guardRepoPath(string $repoPath): ?string
    {
        if (empty($this->allowedPaths)) {
            return "❌ project_activate ต้องการ file_context.allowed_paths ใน config.php\n".
                '💡 เพิ่ม repo root path ใน allowed_paths ก่อน';
        }

        $realRepo = realpath($repoPath) ?: $repoPath;
        foreach ($this->allowedPaths as $allowed) {
            $realAllowed = realpath($allowed) ?: $allowed;
            if (str_starts_with($realRepo.'/', rtrim($realAllowed, '/').'/')) {
                return null;
            }
        }

        return "❌ repo_path ไม่ได้รับอนุญาต: $repoPath\n".
            '💡 เพิ่ม path ใน config.php → file_context.allowed_paths';
    }
}
