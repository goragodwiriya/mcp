<?php
/**
 * Project Rules Tools — สร้าง editor-agnostic rules และ bootstrap โปรเจกต์ใหม่ผ่าน MCP
 */

declare (strict_types = 1);

class ProjectRulesTools
{
    private string $templatesRoot;
    private array $allowedPaths;

    /**
     * @param PDO $pdo
     * @param array $config
     */
    public function __construct(private PDO $pdo, array $config = [])
    {
        $this->templatesRoot = rtrim(
            (string) ($config['project_rules']['templates_dir'] ?? dirname(__DIR__).'/docs/.github'),
            '/'
        );
        $this->allowedPaths = $config['file_context']['allowed_paths'] ?? [];
    }

    public function getToolDefinitions(): array
    {
        return [
            [
                'name' => 'project_activate',
                'description' =>
                    'เขียนไฟล์ AGENTS.md + .github/instructions/ ลง repo สำหรับ editor ที่ต่อ MCP นี้ไม่ได้ เช่น GitHub Copilot ' .
                    'พร้อม bootstrap project_memory — ไม่ใช่วิธีโหลดกฎ กฎถูกส่งให้ client ทุกตัวตอน initialize อยู่แล้ว ' .
                    'ไฟล์ที่ tool นี้สร้างเป็นสำเนาที่เก่าได้ ไม่ใช่แหล่งความจริง',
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
                        'stack' => [
                            'type' => 'string',
                            'description' => 'nowjs-kotchasan (default) — stack profile สำหรับ template',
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

        $stack = trim((string) ($args['stack'] ?? 'nowjs-kotchasan')) ?: 'nowjs-kotchasan';
        if ($stack !== 'nowjs-kotchasan') {
            return "❌ stack '$stack' ยังไม่รองรับ — ใช้ nowjs-kotchasan";
        }

        $project = trim((string) ($args['project'] ?? ''));
        if ($project === '') {
            $project = basename($realRepo);
        }

        $apply = (bool) ($args['apply'] ?? false);
        $overwrite = (bool) ($args['overwrite'] ?? false);
        $bootstrapMemory = !array_key_exists('bootstrap_memory', $args) || (bool) $args['bootstrap_memory'];

        $facts = $this->detectRepoFacts($realRepo);
        $vars = $this->buildTemplateVars($project, $realRepo, $facts);
        $files = $this->buildFilePlan($project, $vars);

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
     * @param string $repoPath
     * @param array $facts
     */
    private function buildTemplateVars(string $project, string $repoPath, array $facts): array
    {
        return [
            'PROJECT_NAME' => $project,
            'REPO_PATH' => $repoPath,
            'FRONTEND_ENTRY' => (string) $facts['frontend_entry'],
            'BACKEND_ENTRIES' => (string) $facts['backend_entries_text'],
            'BUILD_COMMANDS' => (string) $facts['build_commands'],
            'RUN_NOTES' => (string) $facts['run_notes'],
            'DEV_COMMAND' => (string) $facts['dev_command'],
            'DETECTED_DIRS' => empty($facts['directories'])
                ? '(none detected)'
                : implode(', ', $facts['directories']),
        ];
    }

    /**
     * @param string $project
     * @param array $vars
     * @return mixed
     */
    private function buildFilePlan(string $project, array $vars): array
    {
        $repoTemplate = $this->renderRepoInstructions($project, $vars);
        $files = [
            'AGENTS.md' => $this->renderTemplate('templates/AGENTS.md.template', $vars),
            '.github/copilot-instructions.md' => $this->renderTemplate('copilot-instructions.md', $vars),
            '.github/instructions/base-nowjs-kotchasan.instructions.md' => $this->readMasterFile(
                'instructions/base-nowjs-kotchasan.instructions.md'
            ),
            '.github/instructions/repo-'.$project.'.instructions.md' => $repoTemplate,
            '.github/prompts/activate-project.prompt.md' => $this->renderTemplate(
                'prompts/activate-project.prompt.md',
                $vars
            ),
        ];

        return $files;
    }

    /**
     * @param string $project
     * @param array $vars
     */
    private function renderRepoInstructions(string $project, array $vars): string
    {
        $template = $this->readMasterFile('templates/instructions/repo-nowjs-template.instructions.md');
        $rendered = $this->applyVars($template, $vars);
        $rendered = str_replace('<repo-name>', $project, $rendered);

        $sections = [
            '## Big picture architecture',
            '- Frontend shell entry: '.$vars['FRONTEND_ENTRY'],
            '- Backend entry points: '.$vars['BACKEND_ENTRIES'],
            '- Core framework directories: '.($vars['DETECTED_DIRS'] ?? ''),
            '- Routing file: '.(str_contains($vars['DETECTED_DIRS'] ?? '', 'Kotchasan/') ? 'Kotchasan/Router.php' : '(verify manually)'),
            '',
            '## Build, run, test, and debug commands',
            '- Build commands: '.$vars['BUILD_COMMANDS'],
            '- Run commands: '.$vars['RUN_NOTES'],
            '- Dev command: '.$vars['DEV_COMMAND'],
            '- Test strategy: targeted smoke testing; `php -l` on changed PHP files when no test runner is present',
            '',
        ];

        $marker = '## Big picture architecture';
        if (str_contains($rendered, $marker)) {
            $parts = explode($marker, $rendered, 2);
            $rest = $parts[1] ?? '';
            $nextMarkerPos = strpos($rest, "\n## ");
            $tail = $nextMarkerPos !== false ? substr($rest, $nextMarkerPos) : '';

            return $parts[0].implode("\n", $sections).ltrim($tail);
        }

        return $rendered."\n\n".implode("\n", $sections);
    }

    /**
     * @param string $relative
     */
    private function readMasterFile(string $relative): string
    {
        $path = $this->templatesRoot.'/'.ltrim($relative, '/');
        if (!is_file($path)) {
            throw new RuntimeException("Template not found: $path");
        }

        return (string) file_get_contents($path);
    }

    /**
     * @param string $relative
     * @param array $vars
     */
    private function renderTemplate(string $relative, array $vars): string
    {
        return $this->applyVars($this->readMasterFile($relative), $vars);
    }

    /**
     * @param string $content
     * @param array $vars
     */
    private function applyVars(string $content, array $vars): string
    {
        $search = [];
        $replace = [];
        foreach ($vars as $key => $value) {
            $search[] = '{{'.$key.'}}';
            $replace[] = (string) $value;
        }

        return str_replace($search, $replace, $content);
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
        $out .= "\n⚠️ ไฟล์เหล่านี้เป็นสำเนาสำหรับ editor ที่ต่อ MCP ไม่ได้ ไม่ใช่แหล่งความจริง\n";
        $out .= "   กฎตัวจริงอยู่ใน knowledge scope operations:Agent Rules และถูกส่งตอน initialize\n";
        $out .= "   สร้างเมื่อจำเป็นเท่านั้น ทุกสำเนาที่เพิ่มคือจุดที่กฎจะเก่าแยกจากกันได้อีกจุด";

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
        $out .= "\nNext: project_bootstrap(project=$project) — then start coding.";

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
            if (str_starts_with($realRepo, $realAllowed)) {
                return null;
            }
        }

        return "❌ repo_path ไม่ได้รับอนุญาต: $repoPath\n".
            '💡 เพิ่ม path ใน config.php → file_context.allowed_paths';
    }
}
