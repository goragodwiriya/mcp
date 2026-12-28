<?php
/**
 * Code Generation Tools
 * code_template_save / code_template_resolve / code_plan / code_validate
 * run_code / error_learn / security_scan / cross_project_insight / code_mode
 */
declare (strict_types = 1);

require_once __DIR__.'/secret_guard.php';

class CodeGenTools
{
    private array $tableExistsCache = [];

    /**
     * @param PDO $pdo
     * @param array $config
     */
    public function __construct(private PDO $pdo, private array $config = [])
    {}

    public function getToolDefinitions(): array
    {
        return [
            [
                'name' => 'code_template_save',
                'description' => 'บันทึก code template เข้า knowledge (kind=pattern, area=template). รองรับ placeholder เช่น {{Entity}}, {{entity}}, {{ENTITY}}, {{table}}, {{Framework}}, {{mem:key}}, {{global:key}}',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'template_name' => ['type' => 'string', 'description' => 'ชื่อ template เช่น php_controller_crud'],
                        'language' => ['type' => 'string', 'description' => 'ภาษา เช่น php, js, sql'],
                        'content' => ['type' => 'string', 'description' => 'โค้ด template พร้อม placeholder'],
                        'description' => ['type' => 'string', 'description' => 'คำอธิบาย template'],
                        'scope_name' => ['type' => 'string', 'description' => 'scope_name เช่น Kotchasan (optional)'],
                        'tags' => ['type' => 'string', 'description' => 'comma-separated tags (optional)']
                    ],
                    'required' => ['template_name', 'language', 'content']
                ]
            ],
            [
                'name' => 'code_template_resolve',
                'description' => 'ดึง template จาก knowledge/pattern/snippet แล้ว inject entity/project/framework/global context. แทนที่ placeholder: {{Entity}}=PascalCase, {{entity}}=camelCase, {{ENTITY}}=UPPER_SNAKE_CASE, {{table}}=plural snake_case, {{mem:key}}, {{global:key}}',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'template' => ['type' => 'string', 'description' => 'ชื่อ template เช่น php_controller_crud'],
                        'entity' => ['type' => 'string', 'description' => 'ชื่อ entity เช่น User, ProductCategory'],
                        'project_name' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์ (optional) เพื่อ merge project_memory'],
                        'framework' => ['type' => 'string', 'description' => 'framework เช่น Kotchasan, Now.js (optional) เพื่อเลือก template/context ที่ตรงกว่า'],
                        'extra' => ['type' => 'string', 'description' => 'JSON object ของ placeholder เพิ่มเติม เช่น {"TABLE":"users"} (optional)']
                    ],
                    'required' => ['template', 'entity']
                ]
            ],
            [
                'name' => 'code_plan',
                'description' => 'วางแผนขั้นตอนก่อนเขียนโค้ด โดยดึง canonical/pattern knowledge ที่เกี่ยวข้องมาประกอบการวางแผน',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'goal' => ['type' => 'string', 'description' => 'เป้าหมาย เช่น "create user CRUD module"'],
                        'project_name' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์ (optional)'],
                        'framework' => ['type' => 'string', 'description' => 'framework เช่น Kotchasan, Laravel (optional)'],
                        'language' => ['type' => 'string', 'description' => 'ภาษา เช่น php, js (optional)']
                    ],
                    'required' => ['goal']
                ]
            ],
            [
                'name' => 'code_validate',
                'description' => 'ตรวจสอบโค้ดเบื้องต้น: PHP syntax check + security scan (SQL injection, XSS, eval, shell_exec)',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'code' => ['type' => 'string', 'description' => 'โค้ดที่ต้องการตรวจ'],
                        'language' => ['type' => 'string', 'description' => 'php, js, sql (default php)'],
                        'framework' => ['type' => 'string', 'description' => 'framework เช่น Kotchasan, Now.js (optional)']
                    ],
                    'required' => ['code']
                ]
            ],
            [
                'name' => 'security_scan',
                'description' => 'สแกน security แบบแยกเฉพาะ: SQL injection, XSS, CSRF, unsafe eval, shell execution และ deserialization risk',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'code' => ['type' => 'string', 'description' => 'โค้ดที่ต้องการสแกน'],
                        'language' => ['type' => 'string', 'description' => 'ภาษา เช่น php, js, html (default php)'],
                        'framework' => ['type' => 'string', 'description' => 'framework เช่น Kotchasan, Now.js (optional)']
                    ],
                    'required' => ['code']
                ]
            ],
            [
                'name' => 'run_code',
                'description' => 'รันโค้ด PHP local แบบ optional ภายใต้ allowed_paths + timeout เพื่อเอา execution feedback กลับมา',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'file' => ['type' => 'string', 'description' => 'absolute path ของไฟล์ที่จะรัน (optional ถ้ามี code)'],
                        'code' => ['type' => 'string', 'description' => 'inline code ที่จะรัน (optional ถ้ามี file)'],
                        'language' => ['type' => 'string', 'description' => 'ตอนนี้รองรับ php (default php)'],
                        'args' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'description' => 'arguments ที่ส่งให้ script (optional)'
                        ],
                        'syntax_only' => ['type' => 'boolean', 'description' => 'true = เช็ค syntax อย่างเดียวโดยไม่ execute'],
                        'timeout_seconds' => ['type' => 'integer', 'description' => 'timeout สูงสุด (default จาก config)']
                    ]
                ]
            ],
            [
                'name' => 'error_learn',
                'description' => 'บันทึก runtime error เป็น knowledge ชนิด gotcha/runtime-verified เพื่อให้ AI ไม่พลาดซ้ำ',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'error' => ['type' => 'string', 'description' => 'error message หรือ stack summary'],
                        'verification' => ['type' => 'string', 'enum' => ['runtime', 'source'], 'description' => 'source สำหรับบทเรียนที่ตรวจจากโค้ดแล้ว'],
                        'project_name' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์ (optional)'],
                        'framework' => ['type' => 'string', 'description' => 'framework เช่น Kotchasan, Now.js (optional)'],
                        'area' => ['type' => 'string', 'description' => 'area เช่น debugging, database, auth (optional)'],
                        'lesson' => ['type' => 'string', 'description' => 'บทเรียน/ข้อควรระวังที่สรุปจาก error (optional)'],
                        'fix' => ['type' => 'string', 'description' => 'แนวทางแก้หรือ patch hint (optional)'],
                        'tags' => ['type' => 'string', 'description' => 'comma-separated tags (optional)']
                    ],
                    'required' => ['error']
                ]
            ],
            [
                'name' => 'cross_project_insight',
                'description' => 'สรุป insight ข้ามโปรเจกต์จาก project_memory, project knowledge และ session digests เพื่อหา pattern ที่ reuse ได้',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'หัวข้อที่ต้องการหา เช่น auth, routing, queue worker'],
                        'framework' => ['type' => 'string', 'description' => 'กรองหรือ boost framework เช่น Kotchasan, Now.js (optional)'],
                        'exclude_project' => ['type' => 'string', 'description' => 'โปรเจกต์ที่ไม่ต้องการนับรวม เช่น โปรเจกต์ปัจจุบัน (optional)'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวนโปรเจกต์สูงสุด (default 5)'],
                        'include_digests' => ['type' => 'boolean', 'description' => 'รวม recent session digests ด้วยหรือไม่ (default true)']
                    ],
                    'required' => ['query']
                ]
            ],
            [
                'name' => 'code_mode',
                'description' => 'โหมด orchestration สำหรับงาน build/debug/refactor/explain โดยรวม plan, context, template, validation และ security scan ให้ใน packet เดียว',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'mode' => ['type' => 'string', 'description' => 'build | debug | refactor | explain'],
                        'goal' => ['type' => 'string', 'description' => 'เป้าหมายของงาน เช่น create auth module, debug login issue'],
                        'project_name' => ['type' => 'string', 'description' => 'ชื่อโปรเจกต์ (optional)'],
                        'framework' => ['type' => 'string', 'description' => 'framework เช่น Kotchasan, Now.js (optional)'],
                        'template' => ['type' => 'string', 'description' => 'template ที่ต้องการใช้เมื่อ mode=build (optional)'],
                        'entity' => ['type' => 'string', 'description' => 'entity เช่น User, ProductCategory (optional)'],
                        'extra' => ['type' => 'string', 'description' => 'JSON placeholders เพิ่มเติมสำหรับ template (optional)'],
                        'error' => ['type' => 'string', 'description' => 'error message สำหรับ mode=debug (optional)'],
                        'code' => ['type' => 'string', 'description' => 'โค้ด inline สำหรับ debug/refactor/explain (optional)'],
                        'file' => ['type' => 'string', 'description' => 'absolute path ของไฟล์สำหรับ refactor/explain (optional)'],
                        'proposed_code' => ['type' => 'string', 'description' => 'โค้ดเวอร์ชันที่ต้องการเปรียบเทียบ/ใช้สร้าง diff packet ใน mode=refactor หรือ explain (optional)'],
                        'language' => ['type' => 'string', 'description' => 'ภาษาของ code/file (optional)'],
                        'remember' => ['type' => 'boolean', 'description' => 'mode=debug: true = บันทึก error ผ่าน error_learn ด้วย']
                    ],
                    'required' => ['mode']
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
            'code_template_save' => $this->templateSave($args),
            'code_template_resolve' => $this->templateResolve($args),
            'code_plan' => $this->plan($args),
            'code_validate' => $this->validate($args),
            'security_scan' => $this->securityScan($args),
            'run_code' => $this->runCode($args),
            'error_learn' => $this->errorLearn($args),
            'cross_project_insight' => $this->crossProjectInsight($args),
            'code_mode' => $this->mode($args),
            default => throw new InvalidArgumentException("Unknown code_gen tool: $name"),
        };
    }

    // ─── Template Save ────────────────────────────────────────────

    /**
     * @param array $args
     */
    private function templateSave(array $args): string
    {
        $name = trim($args['template_name']);
        $lang = trim($args['language']);
        $content = $args['content'];
        $desc = $args['description'] ?? '';
        $scope = $args['scope_name'] ?? 'default';
        $tags = $args['tags'] ?? '';

        // tag auto-include template name + language
        $tagList = array_filter(array_map('trim', explode(',', $tags)));
        $tagList[] = 'template';
        $tagList[] = $lang;
        $tagList[] = $name;
        $tags = implode(',', array_unique($tagList));

        $title = "template:{$name} [{$lang}]";
        $fullContent = $this->prependTemplateDescription($content, $desc, $lang);

        // dedup_key ป้องกัน template ซ้ำ
        $dedupKey = 'template:'.$name;

        $stmt = $this->pdo->prepare(
            'INSERT INTO knowledge
             (title, content, tags, scope_type, scope_name, area, kind, confidence, status, source_type, dedup_key)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               title = VALUES(title),
               content = VALUES(content),
               tags = VALUES(tags),
               updated_at = NOW()'
        );
        $stmt->execute([
            $title, $fullContent, $tags,
            'project', $scope, 'template',
            'pattern', 'draft', 'active', 'user_note',
            $dedupKey
        ]);

        return "✅ บันทึก template '$name' [{$lang}] สำเร็จ\n".
            "💡 ใช้: code_template_resolve template=$name entity=YourEntity";
    }

    // ─── Template Resolve ─────────────────────────────────────────

    /**
     * @param array $args
     */
    private function templateResolve(array $args): string
    {
        $templateName = trim($args['template']);
        $entity = trim($args['entity']);
        $projectName = trim($args['project_name'] ?? '');
        $framework = trim($args['framework'] ?? '');
        $extraJson = trim($args['extra'] ?? '');

        $resolved = $this->resolveTemplateMaterial($templateName, $entity, $projectName, $framework, $extraJson);
        if (($resolved['error'] ?? '') !== '') {
            return (string) $resolved['error'];
        }

        $projectMemory = $resolved['project_memory'];
        $framework = (string) $resolved['framework'];
        $template = $resolved['template'];
        $globalMemory = $resolved['global_memory'];
        $language = (string) $resolved['language'];
        $placeholders = $resolved['placeholders'];
        $code = (string) $resolved['code'];
        $autoAppliedRules = $resolved['auto_applied_rules'];
        $unresolved = $resolved['unresolved'];

        $relatedKnowledge = $this->fetchSupportingKnowledge(
            $templateName,
            $entity,
            $framework,
            $projectName,
            $template['source_type'] === 'knowledge' ? (int) $template['id'] : null
        );
        $relatedPatterns = $this->fetchSupportingPatterns(
            $templateName,
            $entity,
            $framework,
            $template['source_type'] === 'pattern' ? (int) $template['id'] : null
        );
        $relatedSnippets = $this->fetchSupportingSnippets(
            $templateName,
            $entity,
            $template['source_type'] === 'snippet' ? (int) $template['id'] : null
        );

        $this->bumpResolvedTemplateUsage($template);

        $validation = $this->analyzeCode($code, $language === '' ? 'php' : $language, $framework);

        $out = "🧩 Template Resolved: '$templateName' → entity: $entity";
        if ($projectName !== '') {
            $out .= " | project: $projectName";
        }
        if ($framework !== '') {
            $out .= " | framework: $framework";
        }
        $out .= "\n";
        $out .= "Template source: {$template['source_type']}";
        if ($template['source_label'] !== '') {
            $out .= " ({$template['source_label']})";
        }
        $out .= "\n";
        $out .= "Placeholders applied: ".count($placeholders)."\n";
        if (!empty($autoAppliedRules)) {
            $out .= 'Rules auto-applied: '.implode(', ', $autoAppliedRules)."\n";
        }
        if (!empty($projectMemory)) {
            $out .= 'Project memory merged: '.$this->formatContextKeys(array_keys($projectMemory))."\n";
        }
        if (!empty($globalMemory)) {
            $out .= 'Global memory merged: '.$this->formatContextKeys(array_keys($globalMemory))."\n";
        }

        $mergedContext = '';
        $mergedContext .= $this->formatRelatedContext('Relevant knowledge', $relatedKnowledge);
        $mergedContext .= $this->formatRelatedContext('Relevant patterns', $relatedPatterns);
        $mergedContext .= $this->formatRelatedContext('Relevant snippets', $relatedSnippets);
        if ($mergedContext !== '') {
            $out .= "\nMerged Context:\n".$mergedContext;
        }
        if (!empty($unresolved)) {
            $out .= "\n⚠️ Unresolved placeholders: ".implode(', ', $unresolved)."\n";
        }
        $out .= str_repeat('─', 60)."\n";
        $out .= $code;
        $out .= "\n".str_repeat('─', 60)."\n";
        $out .= $this->formatValidationResult($language === '' ? 'php' : $language, $validation);

        return $out;
    }

    // ─── Code Plan ────────────────────────────────────────────────

    /**
     * @param array $args
     */
    private function plan(array $args): string
    {
        $goal = trim($args['goal'] ?? '');
        $projectName = trim($args['project_name'] ?? '');
        $framework = trim($args['framework'] ?? '');
        $language = trim($args['language'] ?? 'php');

        if ($goal === '') {
            return '❌ กรุณาระบุ goal';
        }

        // ── ดึง relevant knowledge ────────────────────────────────
        $stmt = $this->pdo->prepare(
            "SELECT title, kind, confidence, area, LEFT(content, 300) AS preview
             FROM knowledge
             WHERE MATCH(title, content, tags) AGAINST(? IN BOOLEAN MODE)
             AND status = 'active'
             AND kind IN ('canonical','pattern','runbook','gotcha')
             ORDER BY
               CASE confidence
                 WHEN 'runtime-verified' THEN 1
                 WHEN 'source-validated' THEN 2
                 WHEN 'doc-based' THEN 3
                 ELSE 4 END,
               CASE kind
                 WHEN 'canonical' THEN 1
                 WHEN 'pattern'   THEN 2
                 WHEN 'runbook'   THEN 3
                 ELSE 4 END
             LIMIT 6"
        );
        $stmt->execute([$goal.'*']);
        $knowledgeRows = $stmt->fetchAll();

        // ── ดึง project_memory ────────────────────────────────────
        $memRows = [];
        if ($projectName !== '') {
            $memStmt = $this->pdo->prepare(
                'SELECT key_name, value FROM project_memory WHERE project = ? ORDER BY key_name'
            );
            $memStmt->execute([$projectName]);
            $memRows = $memStmt->fetchAll();
        }

        // ── ดึง templates ที่เกี่ยวข้อง ──────────────────────────
        $tplStmt = $this->pdo->prepare(
            "SELECT title, dedup_key FROM knowledge
             WHERE area = 'template' AND status = 'active'
             AND (title LIKE ? OR tags LIKE ?)
             LIMIT 4"
        );
        $tplStmt->execute(["%{$language}%", "%{$language}%"]);
        $templates = $tplStmt->fetchAll();

        // ── Generate plan ─────────────────────────────────────────
        $out = "🧠 Code Plan: $goal\n";
        if ($framework !== '') {
            $out .= "Framework: $framework\n";
        }
        if ($projectName !== '') {
            $out .= "Project: $projectName\n";
        }
        $out .= "\n";

        // Steps — generated from goal keywords
        $steps = $this->inferSteps($goal, $language, $framework);
        $out .= "📋 Steps:\n";
        foreach ($steps as $i => $step) {
            $out .= sprintf("  %d. %s\n", $i + 1, $step);
        }

        // Project context
        if (!empty($memRows)) {
            $out .= "\n📁 Project Memory:\n";
            foreach ($memRows as $m) {
                $out .= "  • {$m['key_name']}: {$m['value']}\n";
            }
        }

        // Relevant knowledge
        if (!empty($knowledgeRows)) {
            $out .= "\n📚 Relevant Knowledge:\n";
            foreach ($knowledgeRows as $r) {
                $preview = mb_substr(trim(preg_replace('/\s+/', ' ', $r['preview'])), 0, 120);
                $out .= "  • [{$r['kind']}|{$r['confidence']}] {$r['title']}\n";
                if ($preview !== '') {
                    $out .= "    $preview\n";
                }
            }
        }

        // Available templates
        if (!empty($templates)) {
            $out .= "\n🧩 Available Templates:\n";
            foreach ($templates as $t) {
                $tName = str_replace('template:', '', $t['dedup_key'] ?? '');
                $out .= "  • code_template_resolve template=$tName entity=YourEntity\n";
            }
        }

        $out .= "\n💡 เริ่มจาก step 1 และเรียก context_rank query=\"<step_name>\" เพื่อดึง knowledge ประกอบแต่ละขั้นตอน\n";

        return $out;
    }

    // ─── Code Validate ────────────────────────────────────────────

    /**
     * @param array $args
     * @return mixed
     */
    private function validate(array $args): string
    {
        $code = $args['code'] ?? '';
        $language = strtolower(trim($args['language'] ?? 'php'));
        $framework = trim((string) ($args['framework'] ?? ''));

        if ($code === '') {
            return '❌ กรุณาระบุ code';
        }

        return $this->formatValidationResult($language, $this->analyzeCode($code, $language, $framework));
    }

    /**
     * @param array $args
     */
    private function securityScan(array $args): string
    {
        $code = $args['code'] ?? '';
        $language = strtolower(trim($args['language'] ?? 'php'));
        $framework = trim((string) ($args['framework'] ?? ''));

        if ($code === '') {
            return '❌ กรุณาระบุ code';
        }

        $findings = $this->collectSecurityFindings($code, $language, $framework);
        $criticalCount = 0;
        $warningCount = 0;

        $out = "🛡️ Security Scan [{$language}]\n";
        $out .= str_repeat('─', 50)."\n";
        if ($framework !== '') {
            $out .= "Framework: {$framework}\n";
        }

        if (empty($findings)) {
            $out .= "✅ ไม่พบ security issue เบื้องต้น\n\n";
            $out .= "✅ Status: PASS\n";
            return $out;
        }

        foreach ($findings as $index => $finding) {
            if ($finding['level'] === 'critical') {
                $criticalCount++;
            } else {
                $warningCount++;
            }

            $out .= sprintf(
                "%d. [%s|%s] %s\n",
                $index + 1,
                strtoupper($finding['level']),
                $finding['category'],
                $finding['message']
            );
            if (($finding['suggestion'] ?? '') !== '') {
                $out .= "   fix: {$finding['suggestion']}\n";
            }
        }

        $out .= "\nSummary: critical={$criticalCount}, warning={$warningCount}\n";
        $out .= $criticalCount > 0
            ? "🚨 Status: FAIL\n"
            : "⚠️  Status: PASS WITH WARNINGS\n";

        return $out;
    }

    /**
     * @param array $args
     */
    private function runCode(array $args): string
    {
        $settings = $this->getRunCodeSettings();
        if (!$settings['enabled']) {
            return '❌ run_code ถูกปิดอยู่ — เปิด config run_code.enabled=true และกำหนด allowed_paths ก่อนใช้งาน';
        }

        $language = strtolower(trim((string) ($args['language'] ?? 'php')));
        if ($language !== 'php') {
            return '❌ run_code ตอนนี้รองรับเฉพาะ php';
        }

        $file = trim((string) ($args['file'] ?? ''));
        $inlineCode = (string) ($args['code'] ?? '');
        $syntaxOnly = ($args['syntax_only'] ?? false) === true;
        $timeout = max(1, min((int) ($args['timeout_seconds'] ?? $settings['timeout_seconds']), 30));
        $tempFile = null;

        if ($file === '' && $inlineCode === '') {
            return '❌ กรุณาระบุ file หรือ code';
        }

        if ($file !== '') {
            $resolved = realpath($file);
            if ($resolved === false || !is_file($resolved)) {
                return "❌ ไม่พบไฟล์: $file";
            }
            if (!$this->isPathAllowed($resolved, $settings['allowed_paths'])) {
                return '❌ path นี้ไม่ได้อยู่ใน run_code.allowed_paths';
            }
            $target = $resolved;
        } else {
            $target = tempnam(sys_get_temp_dir(), 'mcp_run_');
            if ($target === false) {
                return '❌ ไม่สามารถสร้าง temp file สำหรับ run_code ได้';
            }
            $tempFile = $target;
            $payload = str_starts_with(ltrim($inlineCode), '<?php') ? $inlineCode : "<?php\n".$inlineCode;
            file_put_contents($tempFile, $payload);
        }

        $argString = '';
        if (is_array($args['args'] ?? null) && !$syntaxOnly) {
            $argParts = [];
            foreach ($args['args'] as $arg) {
                $argParts[] = escapeshellarg((string) $arg);
            }
            if (!empty($argParts)) {
                $argString = ' '.implode(' ', $argParts);
            }
        }

        $command = $syntaxOnly
            ? 'php -l '.escapeshellarg($target)
            : 'php '.escapeshellarg($target).$argString;

        $result = $this->executeLocalCommand($command, $timeout);

        if ($tempFile !== null && is_file($tempFile)) {
            @unlink($tempFile);
        }

        $out = "▶️ Run Code [{$language}]\n";
        $out .= str_repeat('─', 50)."\n";
        $out .= 'Source: '.($file !== '' ? $target : 'inline code')."\n";
        $out .= 'Mode: '.($syntaxOnly ? 'syntax-check' : 'execute')."\n";
        $out .= "Timeout: {$timeout}s\n";
        $out .= "Duration: {$result['duration_ms']} ms\n";
        $out .= 'Exit code: '.($result['timed_out'] ? 'timeout' : $result['exit_code'])."\n";

        if ($result['timed_out']) {
            $out .= "🚨 Process timed out\n";
        }
        if ($result['stdout'] !== '') {
            $out .= "\nSTDOUT:\n{$result['stdout']}\n";
        }
        if ($result['stderr'] !== '') {
            $out .= "\nSTDERR:\n{$result['stderr']}\n";
        }
        if ($result['stdout'] === '' && $result['stderr'] === '') {
            $out .= "\n(no output)\n";
        }

        return rtrim($out)."\n";
    }

    /**
     * @param array $args
     */
    private function errorLearn(array $args): string
    {
        $error = trim((string) ($args['error'] ?? ''));
        $projectName = trim((string) ($args['project_name'] ?? ''));
        $framework = trim((string) ($args['framework'] ?? ''));
        $area = trim((string) ($args['area'] ?? $this->inferErrorArea($error)));
        $lesson = trim((string) ($args['lesson'] ?? $this->inferErrorLesson($error)));
        $fix = trim((string) ($args['fix'] ?? ''));
        $tags = $this->buildErrorTags($error, $framework, $projectName, (string) ($args['tags'] ?? ''));

        if ($error === '') {
            return '❌ กรุณาระบุ error';
        }

        $scopeType = $projectName !== '' ? 'project' : ($framework !== '' ? 'framework' : 'operations');
        $scopeName = $projectName !== '' ? $projectName : ($framework !== '' ? $framework : 'default');
        $source = ($args['verification'] ?? 'runtime') === 'source';
        if ($source) {
            $tags = str_replace('runtime-error,', 'source-check,', $tags);
        }
        $confidence = $source ? 'source-validated' : 'runtime-verified';
        if ($source && ($fix === '' || $projectName === '')) {
            throw new InvalidArgumentException('source requires project_name and fix');
        }
        $title = ($source ? 'Source gotcha: ' : 'Runtime gotcha: ').mb_substr($error, 0, 120);
        $content = ($source ? 'Source check' : 'Observed runtime error').":\n{$error}";
        if ($lesson !== '') {
            $content .= "\n\nLesson:\n{$lesson}";
        }
        if ($fix !== '') {
            $content .= "\n\nSuggested fix:\n{$fix}";
        }
        if ($framework !== '') {
            $content .= "\n\nFramework:\n{$framework}";
        }

        $dedupKey = ($source ? 'source-error:' : 'runtime-error:').($projectName !== '' ? $projectName : 'global').':'.sha1(strtolower($error));

        $stmt = $this->pdo->prepare(
            'INSERT INTO knowledge
             (title, content, tags, scope_type, scope_name, area, kind, confidence, status, source_type, project_name, dedup_key, last_verified_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE
               title = VALUES(title),
               content = VALUES(content),
               tags = VALUES(tags),
               scope_type = VALUES(scope_type),
               scope_name = VALUES(scope_name),
               area = VALUES(area),
               kind = VALUES(kind),
               confidence = VALUES(confidence),
               status = VALUES(status),
               source_type = VALUES(source_type),
               project_name = VALUES(project_name),
               last_verified_at = NOW(),
               updated_at = NOW()'
        );
        $stmt->execute([
            $title,
            $content,
            $tags,
            $scopeType,
            $scopeName,
            $area,
            'gotcha',
            $confidence,
            'active',
            $source ? 'source_code' : 'runtime_log',
            $projectName !== '' ? $projectName : null,
            $dedupKey
        ]);

        if (!$source && $projectName !== '') {
            $rememberStmt = $this->pdo->prepare(
                'INSERT INTO project_memory (project, key_name, value)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = NOW()'
            );
            $rememberStmt->execute([$projectName, 'last_runtime_error', $error]);
        }

        $out = $source ? "Source lesson saved\n" : "🧠 Runtime error learned\n";
        $out .= str_repeat('─', 50)."\n";
        $out .= "Saved as knowledge kind=gotcha | confidence={$confidence}\n";
        $out .= "Area: {$area}\n";
        if ($projectName !== '') {
            $out .= "Project: {$projectName}\n";
        }
        if ($framework !== '') {
            $out .= "Framework: {$framework}\n";
        }
        $out .= "Tags: {$tags}\n";
        $out .= "Dedup key: {$dedupKey}\n";
        $out .= "\n💡 ใช้ context_rank query=\"".addslashes($error)."\" เพื่อดึง gotcha นี้ในรอบถัดไป\n";

        return $out;
    }

    /**
     * @param array $args
     */
    private function crossProjectInsight(array $args): string
    {
        $query = trim((string) ($args['query'] ?? ''));
        $framework = trim((string) ($args['framework'] ?? ''));
        $excludeProject = trim((string) ($args['exclude_project'] ?? ''));
        $limit = max(1, min((int) ($args['limit'] ?? 5), 10));
        $includeDigests = !array_key_exists('include_digests', $args) || (bool) $args['include_digests'];

        if ($query === '') {
            return '❌ กรุณาระบุ query';
        }

        $frameworkMap = $this->fetchProjectFrameworkMap();
        $projects = [];
        $like = '%'.$query.'%';

        $memorySql = 'SELECT project, key_name, value, updated_at FROM project_memory
                      WHERE (key_name LIKE ? OR value LIKE ?)';
        $memoryBind = [$like, $like];
        if ($excludeProject !== '') {
            $memorySql .= ' AND project <> ?';
            $memoryBind[] = $excludeProject;
        }
        $memorySql .= ' ORDER BY updated_at DESC LIMIT 40';
        $memoryStmt = $this->pdo->prepare($memorySql);
        $memoryStmt->execute($memoryBind);
        foreach ($memoryStmt->fetchAll() as $row) {
            $project = (string) $row['project'];
            if ($this->shouldSkipInsightProject($project, $framework, $frameworkMap)) {
                continue;
            }
            $this->ensureInsightBucket($projects, $project, $frameworkMap);
            if (count($projects[$project]['memory']) < 3) {
                $projects[$project]['memory'][] = $row['key_name'].': '.$row['value'];
            }
            $projects[$project]['score'] += 8;
        }

        $knowledgeSql = "SELECT project_name, title, kind, confidence, updated_at
                         FROM knowledge
                         WHERE project_name IS NOT NULL AND status = 'active'
                           AND (title LIKE ? OR tags LIKE ? OR content LIKE ?)";
        $knowledgeBind = [$like, $like, $like];
        if ($excludeProject !== '') {
            $knowledgeSql .= ' AND project_name <> ?';
            $knowledgeBind[] = $excludeProject;
        }
        $knowledgeSql .= ' ORDER BY updated_at DESC LIMIT 40';
        $knowledgeStmt = $this->pdo->prepare($knowledgeSql);
        $knowledgeStmt->execute($knowledgeBind);
        foreach ($knowledgeStmt->fetchAll() as $row) {
            $project = (string) ($row['project_name'] ?? '');
            if ($project === '' || $this->shouldSkipInsightProject($project, $framework, $frameworkMap)) {
                continue;
            }
            $this->ensureInsightBucket($projects, $project, $frameworkMap);
            if (count($projects[$project]['knowledge']) < 3) {
                $projects[$project]['knowledge'][] = sprintf(
                    '%s [%s | %s]',
                    $row['title'],
                    $row['kind'] ?? '-',
                    $row['confidence'] ?? '-'
                );
            }
            $projects[$project]['score'] += 12 + $this->confidenceBonus((string) ($row['confidence'] ?? 'draft'));
        }

        if ($includeDigests && $this->tableExists('session_digests')) {
            $digestSql = 'SELECT primary_project, summary_text, updated_at
                          FROM session_digests
                          WHERE primary_project IS NOT NULL AND summary_text LIKE ?';
            $digestBind = [$like];
            if ($excludeProject !== '') {
                $digestSql .= ' AND primary_project <> ?';
                $digestBind[] = $excludeProject;
            }
            $digestSql .= ' ORDER BY updated_at DESC LIMIT 20';
            $digestStmt = $this->pdo->prepare($digestSql);
            $digestStmt->execute($digestBind);
            foreach ($digestStmt->fetchAll() as $row) {
                $project = (string) ($row['primary_project'] ?? '');
                if ($project === '' || $this->shouldSkipInsightProject($project, $framework, $frameworkMap)) {
                    continue;
                }
                $this->ensureInsightBucket($projects, $project, $frameworkMap);
                if (count($projects[$project]['digests']) < 2) {
                    $projects[$project]['digests'][] = mb_substr(
                        trim((string) preg_replace('/\s+/', ' ', $row['summary_text'] ?? '')),
                        0,
                        140
                    );
                }
                $projects[$project]['score'] += 5;
            }
        }

        if (empty($projects)) {
            return "🔎 ไม่พบ cross-project insight สำหรับ '$query'".
                ($framework !== '' ? " ใน framework '$framework'" : '');
        }

        uasort($projects, static fn(array $left, array $right): int => $right['score'] <=> $left['score']);
        $projects = array_slice($projects, 0, $limit, true);

        $out = "🌐 Cross Project Insight — '$query'\n";
        if ($framework !== '') {
            $out .= "Framework: $framework\n";
        }
        $out .= str_repeat('─', 50)."\n";

        $rank = 1;
        foreach ($projects as $project => $data) {
            $out .= "#{$rank} {$project} (score={$data['score']})\n";
            if ($data['framework'] !== '') {
                $out .= "  framework: {$data['framework']}\n";
            }
            foreach (['memory' => 'Project memory', 'knowledge' => 'Project knowledge', 'digests' => 'Recent digests'] as $key => $label) {
                if (empty($data[$key])) {
                    continue;
                }
                $out .= "  {$label}:\n";
                foreach ($data[$key] as $item) {
                    $out .= "    - {$item}\n";
                }
            }
            $out .= "\n";
            $rank++;
        }

        return rtrim($out)."\n";
    }

    /**
     * @param array $args
     */
    private function mode(array $args): string
    {
        $mode = strtolower(trim((string) ($args['mode'] ?? '')));
        $projectName = trim((string) ($args['project_name'] ?? ''));
        $framework = trim((string) ($args['framework'] ?? ''));
        $goal = trim((string) ($args['goal'] ?? ''));
        $template = trim((string) ($args['template'] ?? ''));
        $entity = trim((string) ($args['entity'] ?? ''));
        $proposedCode = (string) ($args['proposed_code'] ?? '');
        $error = trim((string) ($args['error'] ?? ''));
        $remember = ($args['remember'] ?? false) === true;

        if (!in_array($mode, ['build', 'debug', 'refactor', 'explain'], true)) {
            return '❌ mode ต้องเป็น build | debug | refactor | explain';
        }

        $out = "🤖 Code Mode [{$mode}]\n";
        if ($projectName !== '') {
            $out .= "Project: {$projectName}\n";
        }
        if ($framework !== '') {
            $out .= "Framework: {$framework}\n";
        }
        $out .= str_repeat('═', 60)."\n";

        if ($mode === 'build') {
            $planGoal = $goal !== '' ? $goal : trim('create '.($entity !== '' ? $entity.' ' : '').'module');
            $out .= "\n=== Plan ===\n";
            $out .= $this->plan([
                'goal' => $planGoal,
                'project_name' => $projectName,
                'framework' => $framework,
                'language' => $args['language'] ?? 'php'
            ]);

            $insightQuery = $goal !== '' ? $goal : ($entity !== '' ? $entity : $template);
            if ($insightQuery !== '') {
                $out .= "\n=== Cross Project Insight ===\n";
                $out .= $this->crossProjectInsight([
                    'query' => $insightQuery,
                    'framework' => $framework,
                    'exclude_project' => $projectName,
                    'limit' => 3,
                    'include_digests' => false
                ]);
            }

            if ($template !== '' && $entity !== '') {
                $out .= "\n=== Starter Code ===\n";
                $out .= $this->templateResolve([
                    'template' => $template,
                    'entity' => $entity,
                    'project_name' => $projectName,
                    'framework' => $framework,
                    'extra' => $args['extra'] ?? ''
                ]);
            } else {
                $out .= "\n💡 ระบุ template + entity เพื่อให้ generate starter code ใน mode=build\n";
            }

            return $out;
        }

        $payload = $this->resolveCodePayload($args);
        if (($payload['error'] ?? '') !== '') {
            return $payload['error'];
        }

        if ($mode === 'debug') {
            if ($error === '' && $payload['code'] === '') {
                return '❌ mode=debug ต้องระบุ error หรือ code/file';
            }

            if ($payload['path'] !== '') {
                $out .= "\n=== File Context ===\n";
                $out .= $this->buildFileContextPacket(
                    $payload['path'],
                    $payload['code'],
                    $payload['language'] ?: 'php'
                );
            }

            if ($error !== '') {
                $out .= "\n=== Related Gotchas ===\n";
                $out .= $this->formatDebugKnowledge($error, $framework, $projectName);
                if ($remember) {
                    $out .= "\n=== Learned Error ===\n";
                    $out .= $this->errorLearn([
                        'error' => $error,
                        'project_name' => $projectName,
                        'framework' => $framework
                    ]);
                } else {
                    $out .= "\n💡 เพิ่ม remember=true ถ้าต้องการบันทึก error ผ่าน error_learn ในคำสั่งเดียวกัน\n";
                }
            }

            if ($payload['code'] !== '') {
                $out .= "\n=== Validation ===\n";
                $out .= $this->validate([
                    'code' => $payload['code'],
                    'language' => $payload['language'] ?: 'php',
                    'framework' => $framework,
                ]);
                $out .= "\n=== Security ===\n";
                $out .= $this->securityScan([
                    'code' => $payload['code'],
                    'language' => $payload['language'] ?: 'php',
                    'framework' => $framework
                ]);
            }

            return $out;
        }

        $autoProposal = ['code' => '', 'error' => ''];
        if ($proposedCode === '' && $payload['code'] !== '') {
            $autoProposal = $this->resolveAutoProposedCandidate(
                $args,
                $payload,
                $projectName,
                $framework,
                $goal,
                $template,
                $entity
            );
            if (($autoProposal['code'] ?? '') !== '') {
                $proposedCode = (string) $autoProposal['code'];
            }
        }

        if ($payload['code'] === '') {
            return "❌ mode={$mode} ต้องระบุ code หรือ file";
        }

        if ($mode === 'refactor') {
            if ($payload['path'] !== '') {
                $out .= "\n=== File Context ===\n";
                $out .= $this->buildFileContextPacket(
                    $payload['path'],
                    $payload['code'],
                    $payload['language'] ?: 'php'
                );
            }
            $out .= "\n=== Current Structure ===\n";
            $out .= $this->summarizeCode($payload['code'], $payload['language'] ?: 'php', $payload['path']);
            if (($autoProposal['code'] ?? '') !== '') {
                $out .= "\n=== Auto Candidate ===\n";
                $out .= $this->formatAutoCandidate($autoProposal);
            }
            $out .= "\n=== Validation ===\n";
            $out .= $this->validate([
                'code' => $payload['code'],
                'language' => $payload['language'] ?: 'php',
                'framework' => $framework,
            ]);
            $out .= "\n=== Security ===\n";
            $out .= $this->securityScan([
                'code' => $payload['code'],
                'language' => $payload['language'] ?: 'php',
                'framework' => $framework
            ]);
            if ($proposedCode !== '') {
                $filename = $payload['path'] !== '' ? basename($payload['path']) : 'inline';
                $out .= "\n=== Suggested Diff ===\n";
                $out .= $this->buildDiffPacket($payload['code'], $proposedCode, $filename);
            } else {
                $out .= "\n💡 ระบุ proposed_code หรือส่ง goal/template/entity ที่ resolve เป็น template ได้ เพื่อให้ code_mode สร้าง diff packet พร้อม patch-ready output\n";
                if (($autoProposal['error'] ?? '') !== '') {
                    $out .= "⚠️ Auto candidate unavailable: {$autoProposal['error']}\n";
                }
            }
            $out .= "\nRecommended workflow:\n";
            $out .= "  1. สร้างโค้ดใหม่หรือ patch candidate\n";
            $out .= "  2. ใช้ code_diff original_code=... new_code=... เพื่อตรวจ diff\n";
            $out .= "  3. ใช้ code_diff_apply original_code=... diff=... เพื่อ merge กลับแบบไม่ rewrite ทั้งไฟล์\n";

            return $out;
        }

        if ($payload['path'] !== '') {
            $out .= "\n=== File Context ===\n";
            $out .= $this->buildFileContextPacket(
                $payload['path'],
                $payload['code'],
                $payload['language'] ?: 'php'
            );
        }
        $out .= "\n=== Explanation ===\n";
        $out .= $this->summarizeCode($payload['code'], $payload['language'] ?: 'php', $payload['path']);
        if (($autoProposal['code'] ?? '') !== '') {
            $out .= "\n=== Auto Candidate ===\n";
            $out .= $this->formatAutoCandidate($autoProposal);
        }
        $out .= "\n=== Validation Snapshot ===\n";
        $out .= $this->validate([
            'code' => $payload['code'],
            'language' => $payload['language'] ?: 'php',
            'framework' => $framework,
        ]);
        if ($proposedCode !== '') {
            $filename = $payload['path'] !== '' ? basename($payload['path']) : 'inline';
            $out .= "\n=== Diff Snapshot ===\n";
            $out .= $this->buildDiffPacket($payload['code'], $proposedCode, $filename);
        }
        if ($proposedCode === '' && ($autoProposal['error'] ?? '') !== '') {
            $out .= "\n⚠️ Auto candidate unavailable: {$autoProposal['error']}\n";
        }

        return $out;
    }

    // ─── Helpers ──────────────────────────────────────────────────

    /**
     * @param string $str
     */
    private function toPascalCase(string $str): string
    {
        $str = trim($str);
        if ($str === '') {
            return '';
        }

        $str = preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $str) ?? $str;
        $str = preg_replace('/[^a-zA-Z0-9]+/', ' ', $str) ?? $str;
        $parts = preg_split('/\s+/', trim($str)) ?: [];

        $parts = array_map(
            static fn(string $part): string => ucfirst(strtolower($part)),
            array_values(array_filter($parts, static fn(string $part): bool => $part !== ''))
        );

        return implode('', $parts);
    }

    /**
     * @param string $str
     */
    private function toSnakeCase(string $str): string
    {
        $str = preg_replace('/([a-z])([A-Z])/', '$1_$2', $str) ?? $str;
        $str = preg_replace('/[^a-zA-Z0-9]+/', '_', $str) ?? $str;
        return strtolower(trim($str, '_'));
    }

    /**
     * @param string $code
     * @param string $language
     */
    private function analyzeCode(string $code, string $language, string $framework = ''): array
    {
        $issues = [];
        $passed = [];
        $criticalCount = 0;
        $warningCount = 0;

        if ($language === 'php') {
            $tmpFile = sys_get_temp_dir().'/mcp_validate_'.bin2hex(random_bytes(8)).'.php';
            $phpCode = str_starts_with(ltrim($code), '<?php') ? $code : "<?php\n".$code;
            file_put_contents($tmpFile, $phpCode);
            $output = shell_exec('php -l '.escapeshellarg($tmpFile).' 2>&1');
            unlink($tmpFile);

            if ($output !== null && str_contains($output, 'No syntax errors')) {
                $passed[] = '✅ PHP syntax: OK';
            } else {
                $syntaxError = trim($output ?? 'unknown error');
                $issues[] = '❌ PHP syntax error: '.$syntaxError;
            }
        }

        foreach ($this->collectSecurityFindings($code, $language, $framework) as $finding) {
            $issues[] = $finding['message'];
            if ($finding['level'] === 'critical') {
                $criticalCount++;
            } else {
                $warningCount++;
            }
        }

        if ($criticalCount === 0 && $warningCount === 0) {
            $passed[] = '✅ Security scan: ไม่พบปัญหาเบื้องต้น';
        }

        if ($language === 'php') {
            if (!str_contains($code, 'declare(strict_types')) {
                $issues[] = '💡 Best practice: เพิ่ม declare(strict_types=1) ที่ต้นไฟล์';
            } else {
                $passed[] = '✅ strict_types: declared';
            }
        }

        return [
            'passed' => $passed,
            'issues' => $issues,
            'critical_count' => $criticalCount,
            'warning_count' => $warningCount
        ];
    }

    /**
     * @param string $language
     * @param array $result
     */
    private function formatValidationResult(string $language, array $result): string
    {
        $out = "🔍 Code Validate [{$language}]\n";
        $out .= str_repeat('─', 50)."\n";

        foreach ($result['passed'] as $passed) {
            $out .= $passed."\n";
        }

        if (!empty($result['issues'])) {
            $out .= "\nIssues found (".count($result['issues'])."):\n";
            foreach ($result['issues'] as $issue) {
                $out .= "  $issue\n";
            }
        }

        $out .= "\n";
        if ($result['critical_count'] > 0) {
            $out .= "🚨 Status: FAIL ({$result['critical_count']} critical, {$result['warning_count']} warning)\n";
        } elseif ($result['warning_count'] > 0) {
            $out .= "⚠️  Status: PASS WITH WARNINGS ({$result['warning_count']} warning)\n";
        } else {
            $out .= "✅ Status: PASS\n";
        }

        return $out;
    }

    /**
     * @param string $code
     * @param string $language
     * @param string $framework
     * @return mixed
     */
    private function collectSecurityFindings(string $code, string $language, string $framework = ''): array
    {
        $findings = [];
        $frameworkKey = strtolower(trim($framework));
        $rules = [
            [
                'category' => 'sql-injection',
                'level' => 'critical',
                'pattern' => '/\$_(GET|POST|REQUEST|COOKIE)\[.*?\].*?(SELECT|INSERT|UPDATE|DELETE|DROP)/is',
                'message' => '⚠️  SQL Injection risk: ใช้ user input โดยตรงใน query',
                'suggestion' => 'ใช้ prepared statements หรือ QueryBuilder แทนการ concat SQL'
            ],
            [
                'category' => 'sql-injection',
                'level' => 'warning',
                'pattern' => '/query\s*\(\s*["\'].*?\$(?!stmt|pdo|db)/is',
                'message' => '⚠️  SQL risk: query แบบ interpolation ยังเสี่ยงอยู่',
                'suggestion' => 'ใช้ prepare/bind หรือ abstraction ที่ parameterized'
            ],
            [
                'category' => 'xss',
                'level' => 'critical',
                'pattern' => '/echo\s+\$_(GET|POST|REQUEST|COOKIE)/is',
                'message' => '⚠️  XSS risk: echo user input โดยตรง',
                'suggestion' => 'escape output ด้วย htmlspecialchars() หรือ template escaping'
            ],
            [
                'category' => 'unsafe-eval',
                'level' => 'critical',
                'pattern' => '/\beval\s*\(/i',
                'message' => '🚨 Dangerous: eval() — อย่าใช้ใน production',
                'suggestion' => 'ใช้ explicit parser หรือ whitelist-based dispatch แทน'
            ],
            [
                'category' => 'command-exec',
                'level' => 'critical',
                'pattern' => '/\b(shell_exec|exec|system|passthru|popen)\s*\(/i',
                'message' => '🚨 Dangerous: shell execution function พบ',
                'suggestion' => 'ลดการ shell out หรือ sanitize input อย่างเข้มงวด'
            ],
            [
                'category' => 'ssrf',
                'level' => 'warning',
                'pattern' => '/file_get_contents\s*\(\s*\$_(GET|POST|REQUEST)/is',
                'message' => '⚠️  SSRF risk: file_get_contents กับ user input',
                'suggestion' => 'validate URL/host หรือใช้ allowlist ก่อน fetch'
            ],
            [
                'category' => 'weak-hash',
                'level' => 'warning',
                'pattern' => '/md5\s*\(\s*\$.*?(pass|password|pwd)/is',
                'message' => '⚠️  Weak hash: md5() ไม่เหมาะกับ password',
                'suggestion' => 'ใช้ password_hash() / password_verify()'
            ]
        ];

        foreach ($rules as $rule) {
            if (preg_match($rule['pattern'], $code)) {
                $findings[] = $rule;
            }
        }

        if (preg_match('/<form\b[^>]*method\s*=\s*["\']?post/i', $code)
            && !preg_match('/csrf|nonce|token/i', $code)) {
            $findings[] = [
                'category' => 'csrf',
                'level' => 'warning',
                'message' => '⚠️  CSRF risk: POST form ไม่พบ token/nonce ชัดเจน',
                'suggestion' => $framework !== ''
                    ? "เพิ่ม CSRF token ให้สอดคล้องกับ {$framework} conventions"
                    : 'เพิ่ม CSRF token หรือ nonce ใน form และ validate ฝั่ง server'
            ];
        }

        if ($language === 'php'
            && preg_match('/unserialize\s*\(/i', $code)
            && preg_match('/\$_(GET|POST|REQUEST|COOKIE)/i', $code)) {
            $findings[] = [
                'category' => 'deserialization',
                'level' => 'critical',
                'message' => '🚨 Unsafe deserialization: unserialize() กับ user input',
                'suggestion' => 'ใช้ json_decode() หรือ whitelist objects ก่อน deserialize'
            ];
        }

        if ($frameworkKey === 'kotchasan') {
            if (preg_match('/\$_(GET|POST|REQUEST|COOKIE)\s*\[/i', $code)) {
                $findings[] = [
                    'category' => 'framework-kotchasan-input',
                    'level' => 'warning',
                    'message' => '⚠️  Kotchasan convention: direct superglobal access bypasses Input/Validator flow',
                    'suggestion' => 'ใช้ Input/Request/Validator helpers ของ Kotchasan ก่อนอ่าน user input',
                ];
            }

            if (preg_match('/->query\s*\(|->exec\s*\(|\bPDO\s*::|mysqli_/i', $code)) {
                $findings[] = [
                    'category' => 'framework-kotchasan-query',
                    'level' => 'warning',
                    'message' => '⚠️  Kotchasan convention: raw DB access bypasses query builder/model patterns',
                    'suggestion' => 'ย้าย query ไป model และใช้ Kotchasan query builder หรือ DB abstraction ที่มีอยู่',
                ];
            }

            if (preg_match('/\bclass\s+\w*Controller\b/is', $code)
                && preg_match('/\b(echo|print)\b/i', $code)) {
                $findings[] = [
                    'category' => 'framework-kotchasan-response',
                    'level' => 'warning',
                    'message' => '⚠️  Kotchasan convention: controllers should prefer request/response abstractions over direct output',
                    'suggestion' => 'ให้ controller coordinate flow แล้ว return framework-compatible response แทนการ echo ตรง ๆ',
                ];
            }
        }

        if ($frameworkKey === 'now.js' || $frameworkKey === 'nowjs') {
            if (preg_match('/\bfetch\s*\(|\baxios\.|new\s+XMLHttpRequest\b/i', $code)) {
                $findings[] = [
                    'category' => 'framework-nowjs-service',
                    'level' => 'warning',
                    'message' => '⚠️  Now.js convention: reuse service/state/security managers instead of ad hoc fetch layers',
                    'suggestion' => 'ย้าย API calls ไปใช้ Now.js service or manager patterns ที่มีอยู่',
                ];
            }

            if (preg_match('/\b(localStorage|sessionStorage)\s*\./i', $code)) {
                $findings[] = [
                    'category' => 'framework-nowjs-storage',
                    'level' => 'warning',
                    'message' => '⚠️  Now.js convention: direct storage access bypasses state/storage managers',
                    'suggestion' => 'ใช้ Now.js state or storage managers เพื่อคุม serialization และ lifecycle',
                ];
            }

            if (preg_match('/\.innerHTML\s*=|insertAdjacentHTML\s*\(/i', $code)) {
                $findings[] = [
                    'category' => 'framework-nowjs-security',
                    'level' => 'critical',
                    'message' => '🚨 Now.js convention: unsafe HTML injection should go through security manager or sanitized rendering path',
                    'suggestion' => 'ใช้ textContent, sanitized templates, หรือ Now.js security managers แทน innerHTML',
                ];
            }

            if (preg_match('/\b(window\.)?location\.(href|assign|replace)\b|history\.(pushState|replaceState)\b/i', $code)) {
                $findings[] = [
                    'category' => 'framework-nowjs-routing',
                    'level' => 'warning',
                    'message' => '⚠️  Now.js convention: direct navigation bypasses routing/guard managers',
                    'suggestion' => 'ใช้ routing และ guard managers ของ Now.js เพื่อคุม redirects และ access rules',
                ];
            }
        }

        foreach ($this->fetchFrameworkSecurityKnowledgeFindings($framework, $code, $language) as $knowledgeFinding) {
            $findings[] = $knowledgeFinding;
        }

        return $findings;
    }

    /**
     * @return mixed
     */
    private function getRunCodeSettings(): array
    {
        $settings = $this->config['run_code'] ?? [];
        $allowedPaths = $settings['allowed_paths'] ?? ($this->config['file_context']['allowed_paths'] ?? []);
        if (!is_array($allowedPaths)) {
            $allowedPaths = [];
        }

        return [
            'enabled' => ($settings['enabled'] ?? false) === true,
            'allowed_paths' => array_values(array_filter(array_map('strval', $allowedPaths), static fn(string $path): bool => trim($path) !== '')),
            'timeout_seconds' => max(1, min((int) ($settings['timeout_seconds'] ?? 5), 30))
        ];
    }

    /**
     * @param string $path
     * @param array $allowedPaths
     */
    private function isPathAllowed(string $path, array $allowedPaths): bool
    {
        $resolvedPath = realpath($path);
        if ($resolvedPath === false) {
            return false;
        }

        foreach ($allowedPaths as $allowedPath) {
            $resolvedAllowed = realpath($allowedPath);
            if ($resolvedAllowed === false) {
                continue;
            }
            $prefix = rtrim($resolvedAllowed, '/').'/';
            if ($resolvedPath === $resolvedAllowed || str_starts_with($resolvedPath, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $command
     * @param int $timeoutSeconds
     * @return mixed
     */
    private function executeLocalCommand(string $command, int $timeoutSeconds): array
    {
        $descriptorSpec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w']
        ];
        $process = proc_open($command, $descriptorSpec, $pipes);
        if (!is_resource($process)) {
            return [
                'stdout' => '',
                'stderr' => 'Unable to start process',
                'exit_code' => 1,
                'timed_out' => false,
                'duration_ms' => 0
            ];
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $timedOut = false;
        $start = microtime(true);
        $exitCode = null;

        while (true) {
            $stdout .= stream_get_contents($pipes[1]);
            $stderr .= stream_get_contents($pipes[2]);

            $status = proc_get_status($process);
            if (!$status['running']) {
                $exitCode = (int) $status['exitcode'];
                break;
            }

            if ((microtime(true) - $start) >= $timeoutSeconds) {
                $timedOut = true;
                proc_terminate($process);
                break;
            }

            usleep(100000);
        }

        $stdout .= stream_get_contents($pipes[1]);
        $stderr .= stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $closeCode = proc_close($process);
        if ($exitCode === null || $exitCode < 0) {
            $exitCode = $closeCode;
        }

        return [
            'stdout' => rtrim($stdout),
            'stderr' => rtrim($stderr),
            'exit_code' => $timedOut ? -1 : $exitCode,
            'timed_out' => $timedOut,
            'duration_ms' => (int) round((microtime(true) - $start) * 1000)
        ];
    }

    /**
     * @param string $error
     */
    private function inferErrorArea(string $error): string
    {
        $error = strtolower($error);
        return match (true) {
            str_contains($error, 'csrf') => 'security',
            str_contains($error, 'sql') || str_contains($error, 'duplicate entry') || str_contains($error, 'constraint') => 'database',
            str_contains($error, 'undefined index') || str_contains($error, 'undefined array key') || str_contains($error, 'missing') => 'validation',
            str_contains($error, 'unauthorized') || str_contains($error, 'forbidden') || str_contains($error, 'permission') => 'auth',
            str_contains($error, 'undefined method') || str_contains($error, 'undefined function') || str_contains($error, 'call to a member function') => 'api',
            default => 'debugging',
        };
    }

    /**
     * @param string $error
     */
    private function inferErrorLesson(string $error): string
    {
        $error = strtolower($error);
        return match (true) {
            str_contains($error, 'undefined index') || str_contains($error, 'undefined array key') => 'Validate required keys before reading array data and normalize payload shape early.',
            str_contains($error, 'undefined method') || str_contains($error, 'undefined function') => 'Re-check API contract, imports, and version-specific method availability before calling into the dependency.',
            str_contains($error, 'duplicate entry') || str_contains($error, 'constraint') => 'Validate uniqueness and referential integrity before writing to the database.',
            str_contains($error, 'csrf') => 'Treat state-changing requests as protected operations and require a verified token on every write path.',
            default => 'Capture the failing assumption, validate inputs earlier, and turn the fix into a reusable gotcha.',
        };
    }

    /**
     * @param string $error
     * @param string $framework
     * @param string $projectName
     * @param string $extraTags
     */
    private function buildErrorTags(string $error, string $framework, string $projectName, string $extraTags): string
    {
        $tags = ['runtime-error', 'gotcha', $this->inferErrorArea($error)];
        if ($framework !== '') {
            $tags[] = $this->toSnakeCase($framework);
        }
        if ($projectName !== '') {
            $tags[] = $this->toSnakeCase($projectName);
        }
        foreach (array_filter(array_map('trim', explode(',', $extraTags))) as $tag) {
            $tags[] = $tag;
        }

        return implode(',', array_values(array_unique(array_filter($tags, static fn(string $tag): bool => $tag !== ''))));
    }

    /**
     * @return mixed
     */
    private function fetchProjectFrameworkMap(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT project, value FROM project_memory WHERE key_name = ? ORDER BY updated_at DESC'
        );
        $stmt->execute(['framework']);

        $frameworkMap = [];
        foreach ($stmt->fetchAll() as $row) {
            $frameworkMap[(string) $row['project']] = (string) $row['value'];
        }

        return $frameworkMap;
    }

    /**
     * @param string $project
     * @param string $framework
     * @param array $frameworkMap
     */
    private function shouldSkipInsightProject(string $project, string $framework, array $frameworkMap): bool
    {
        return $framework !== ''
        && isset($frameworkMap[$project])
        && strcasecmp($frameworkMap[$project], $framework) !== 0;
    }

    /**
     * @param array $projects
     * @param string $project
     * @param array $frameworkMap
     */
    private function ensureInsightBucket(array &$projects, string $project, array $frameworkMap): void
    {
        if (!isset($projects[$project])) {
            $projects[$project] = [
                'score' => 0,
                'framework' => $frameworkMap[$project] ?? '',
                'memory' => [],
                'knowledge' => [],
                'digests' => []
            ];
        }
    }

    /**
     * @param string $confidence
     */
    private function confidenceBonus(string $confidence): int
    {
        return match ($confidence) {
            'runtime-verified' => 8,
            'source-validated' => 6,
            'doc-based' => 4,
            default => 1,
        };
    }

    /**
     * @param array $args
     * @return mixed
     */
    private function resolveCodePayload(array $args): array
    {
        $inlineCode = (string) ($args['code'] ?? '');
        $language = strtolower(trim((string) ($args['language'] ?? '')));
        $file = trim((string) ($args['file'] ?? ''));

        if ($inlineCode !== '') {
            return [
                'code' => $inlineCode,
                'language' => $language !== '' ? $language : $this->inferTemplateLanguage('inline', $inlineCode),
                'path' => '',
                'error' => ''
            ];
        }
        if ($file === '') {
            return ['code' => '', 'language' => $language, 'path' => '', 'error' => ''];
        }

        $resolved = realpath($file);
        $allowedPaths = array_values(array_unique(array_merge(
            $this->config['file_context']['allowed_paths'] ?? [],
            $this->getRunCodeSettings()['allowed_paths']
        )));

        if ($resolved === false || !is_file($resolved)) {
            return ['code' => '', 'language' => $language, 'path' => '', 'error' => "❌ ไม่พบไฟล์: $file"];
        }
        if (empty($allowedPaths)) {
            return ['code' => '', 'language' => $language, 'path' => '', 'error' => '❌ ยังไม่ได้ตั้ง file_context.allowed_paths หรือ run_code.allowed_paths'];
        }
        if (!$this->isPathAllowed($resolved, $allowedPaths)) {
            return ['code' => '', 'language' => $language, 'path' => '', 'error' => '❌ file นี้ไม่ได้อยู่ใน allowed_paths'];
        }

        $content = file_get_contents($resolved);
        if ($content === false) {
            return ['code' => '', 'language' => $language, 'path' => '', 'error' => "❌ อ่านไฟล์ไม่ได้: $resolved"];
        }
        if (($denied = SecretGuard::denyReason($resolved, $content)) !== null) {
            return ['code' => '', 'language' => $language, 'path' => '', 'error' => $denied];
        }

        return [
            'code' => $content,
            'language' => $language !== '' ? $language : $this->inferLanguageFromPath($resolved, $content),
            'path' => $resolved,
            'error' => ''
        ];
    }

    /**
     * @param string $path
     * @param string $code
     * @param string $language
     */
    private function buildFileContextPacket(string $path, string $code, string $language, int $previewLines = 12): string
    {
        $toolError = '';

        if ($path !== '' && class_exists('FileContextTools')) {
            try {
                $fileContext = new FileContextTools($this->pdo, $this->config);
                $result = $fileContext->handle('file_context_get', [
                    'path' => $path,
                    'preview_lines' => $previewLines,
                    'extract_structure' => true,
                ]);
                if (is_string($result) && !str_starts_with($result, '❌')) {
                    return $result;
                }
                if (is_string($result)) {
                    $toolError = $result;
                }
            } catch (Throwable $exception) {
                $toolError = $exception->getMessage();
            }
        }

        $lines = array_slice(explode("\n", $code), 0, $previewLines);
        $out = "📄 File Context (fallback)\n";
        $out .= str_repeat('─', 60)."\n";
        if ($toolError !== '') {
            $out .= "Note: {$toolError}\n";
        }
        $out .= $this->summarizeCode($code, $language, $path);
        $out .= "\nPreview:\n";
        foreach ($lines as $index => $line) {
            $out .= sprintf("%4d | %s\n", $index + 1, $line);
        }

        return $out;
    }

    /**
     * @param string $originalCode
     * @param string $proposedCode
     * @param string $filename
     */
    private function buildDiffPacket(string $originalCode, string $proposedCode, string $filename): string
    {
        if (class_exists('EvolutionTools')) {
            try {
                $evolution = new EvolutionTools($this->pdo);
                $result = $evolution->handle('code_diff', [
                    'original_code' => $originalCode,
                    'new_code' => $proposedCode,
                    'filename' => $filename,
                ]);
                if (is_string($result)) {
                    return $result;
                }
            } catch (Throwable $exception) {
                return "❌ ไม่สามารถสร้าง diff packet ได้: {$exception->getMessage()}\n";
            }
        }

        return "❌ EvolutionTools ยังไม่พร้อมสำหรับ diff packet\n";
    }

    /**
     * @param string $path
     * @param string $content
     */
    private function inferLanguageFromPath(string $path, string $content = ''): string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return match ($extension) {
            'php' => 'php',
            'js' => 'js',
            'ts' => 'ts',
            'tsx' => 'tsx',
            'jsx' => 'jsx',
            'html', 'htm' => 'html',
            'sql' => 'sql',
            default => $this->inferTemplateLanguage($path, $content),
        };
    }

    /**
     * @param string $query
     * @param string $framework
     * @param string $projectName
     */
    private function formatDebugKnowledge(string $query, string $framework, string $projectName): string
    {
        $terms = $this->buildSearchTerms($query, $framework, $projectName);
        $termConditions = [];
        $bind = [];
        foreach ($terms as $term) {
            $like = '%'.$term.'%';
            $termConditions[] = '(title LIKE ? OR tags LIKE ? OR content LIKE ?)';
            array_push($bind, $like, $like, $like);
        }

        if (empty($termConditions)) {
            return "  ไม่พบ query สำหรับค้นหา gotchas\n";
        }

        $sql = "SELECT title, kind, confidence
                FROM knowledge
                WHERE status = 'active' AND kind IN ('gotcha','runbook','pattern','canonical')
                  AND (".implode(' OR ', $termConditions).")
                ORDER BY
                  CASE kind
                    WHEN 'gotcha' THEN 1
                    WHEN 'runbook' THEN 2
                    WHEN 'pattern' THEN 3
                    ELSE 4 END,
                  CASE confidence
                    WHEN 'runtime-verified' THEN 1
                    WHEN 'source-validated' THEN 2
                    WHEN 'doc-based' THEN 3
                    ELSE 4 END,
                  updated_at DESC
                LIMIT 4";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($bind);
        $rows = $stmt->fetchAll();

        if (empty($rows)) {
            return "  ยังไม่พบ gotchas ที่ตรงกับ error นี้\n";
        }

        $out = '';
        foreach ($rows as $row) {
            $out .= sprintf(
                "  • %s [%s | %s]\n",
                $row['title'],
                $row['kind'] ?? '-',
                $row['confidence'] ?? '-'
            );
        }

        return $out;
    }

    /**
     * @param string $code
     * @param string $language
     * @param string $path
     */
    private function summarizeCode(string $code, string $language, string $path = ''): string
    {
        $lines = explode("\n", $code);
        $classMatches = [];
        $functionMatches = [];
        preg_match_all('/\bclass\s+([A-Za-z_][A-Za-z0-9_]*)/', $code, $classMatches);
        preg_match_all('/\bfunction\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $code, $functionMatches);
        $placeholders = $this->findUnresolvedPlaceholders($code);

        $out = '';
        if ($path !== '') {
            $out .= "Path: {$path}\n";
        }
        $out .= "Language: {$language}\n";
        $out .= 'Lines: '.count($lines)."\n";
        $out .= 'Classes: '.(!empty($classMatches[1]) ? implode(', ', array_unique($classMatches[1])) : '-')."\n";
        $out .= 'Functions: '.(!empty($functionMatches[1]) ? implode(', ', array_unique($functionMatches[1])) : '-')."\n";
        $out .= 'Unresolved placeholders: '.(!empty($placeholders) ? implode(', ', $placeholders) : 'none')."\n";

        return $out;
    }

    /**
     * @param string $table
     */
    private function tableExists(string $table): bool
    {
        if (array_key_exists($table, $this->tableExistsCache)) {
            return $this->tableExistsCache[$table];
        }

        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1'
        );
        $stmt->execute([$table]);
        $this->tableExistsCache[$table] = (bool) $stmt->fetchColumn();

        return $this->tableExistsCache[$table];
    }

    /**
     * @param string $projectName
     * @return mixed
     */
    private function fetchProjectMemory(string $projectName): array
    {
        if ($projectName === '') {
            return [];
        }

        $stmt = $this->pdo->prepare(
            'SELECT key_name, value FROM project_memory WHERE project = ? ORDER BY key_name'
        );
        $stmt->execute([$projectName]);

        $memory = [];
        foreach ($stmt->fetchAll() as $row) {
            $memory[$row['key_name']] = (string) $row['value'];
        }

        return $memory;
    }

    /**
     * @param int $limit
     * @return mixed
     */
    private function fetchGlobalMemory(int $limit = 12): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT key_name, value FROM global_memory ORDER BY priority DESC, updated_at DESC LIMIT '.max(1, $limit)
        );
        $stmt->execute();

        $memory = [];
        foreach ($stmt->fetchAll() as $row) {
            $memory[$row['key_name']] = (string) $row['value'];
        }

        return $memory;
    }

    /**
     * @param string $templateName
     * @param string $framework
     * @param string $projectName
     */
    private function loadTemplateCandidate(string $templateName, string $framework, string $projectName): ?array
    {
        $like = '%'.$templateName.'%';
        $candidates = [];

        $stmt = $this->pdo->prepare(
            "SELECT id, title, content, tags, scope_name, project_name, kind, area, dedup_key, updated_at
             FROM knowledge
             WHERE status = 'active'
               AND (dedup_key = ? OR title LIKE ? OR tags LIKE ?)
             LIMIT 12"
        );
        $stmt->execute(["template:{$templateName}", $like, $like]);
        foreach ($stmt->fetchAll() as $row) {
            $content = trim((string) $row['content']);
            if ($content === '') {
                continue;
            }

            $candidate = [
                'id' => (int) $row['id'],
                'content' => $content,
                'language' => $this->inferTemplateLanguage($templateName, $content),
                'source_type' => 'knowledge',
                'source_label' => (string) $row['title'],
                'title' => (string) $row['title'],
                'match_name' => (string) $row['title'],
                'tags' => (string) ($row['tags'] ?? ''),
                'scope_name' => (string) ($row['scope_name'] ?? ''),
                'project_name' => (string) ($row['project_name'] ?? ''),
                'kind' => (string) ($row['kind'] ?? ''),
                'area' => (string) ($row['area'] ?? ''),
                'dedup_key' => (string) ($row['dedup_key'] ?? ''),
                'updated_at' => (string) ($row['updated_at'] ?? '')
            ];
            $candidate['score'] = $this->scoreTemplateCandidate($candidate, $templateName, $framework, $projectName);
            $candidates[] = $candidate;
        }

        try {
            $stmt = $this->pdo->prepare(
                "SELECT id, name, title, example_output, language, tags, scope_name, confidence, updated_at
                 FROM patterns
                 WHERE status = 'active'
                   AND (name = ? OR name LIKE ? OR title LIKE ? OR tags LIKE ?)
                 LIMIT 12"
            );
            $stmt->execute([$templateName, $like, $like, $like]);
            foreach ($stmt->fetchAll() as $row) {
                $content = trim((string) ($row['example_output'] ?? ''));
                if ($content === '') {
                    continue;
                }

                $candidate = [
                    'id' => (int) $row['id'],
                    'content' => $content,
                    'language' => (string) ($row['language'] ?? $this->inferTemplateLanguage($templateName, $content)),
                    'source_type' => 'pattern',
                    'source_label' => (string) $row['name'],
                    'title' => (string) ($row['title'] ?? $row['name']),
                    'match_name' => (string) $row['name'],
                    'tags' => (string) ($row['tags'] ?? ''),
                    'scope_name' => (string) ($row['scope_name'] ?? ''),
                    'project_name' => '',
                    'kind' => 'pattern',
                    'area' => '',
                    'dedup_key' => '',
                    'updated_at' => (string) ($row['updated_at'] ?? '')
                ];
                $candidate['score'] = $this->scoreTemplateCandidate($candidate, $templateName, $framework, $projectName);
                $candidates[] = $candidate;
            }
        } catch (PDOException) {
        }

        $stmt = $this->pdo->prepare(
            "SELECT id, name, content, language, tags, updated_at
             FROM snippets
             WHERE name = ? OR name LIKE ? OR tags LIKE ?
             LIMIT 12"
        );
        $stmt->execute([$templateName, $like, $like]);
        foreach ($stmt->fetchAll() as $row) {
            $content = trim((string) $row['content']);
            if ($content === '') {
                continue;
            }

            $candidate = [
                'id' => (int) $row['id'],
                'content' => $content,
                'language' => (string) ($row['language'] ?? $this->inferTemplateLanguage($templateName, $content)),
                'source_type' => 'snippet',
                'source_label' => (string) $row['name'],
                'title' => (string) $row['name'],
                'match_name' => (string) $row['name'],
                'tags' => (string) ($row['tags'] ?? ''),
                'scope_name' => '',
                'project_name' => '',
                'kind' => 'snippet',
                'area' => '',
                'dedup_key' => '',
                'updated_at' => (string) ($row['updated_at'] ?? '')
            ];
            $candidate['score'] = $this->scoreTemplateCandidate($candidate, $templateName, $framework, $projectName);
            $candidates[] = $candidate;
        }

        if (empty($candidates)) {
            return null;
        }

        usort($candidates, function (array $left, array $right): int {
            if ($left['score'] !== $right['score']) {
                return $right['score'] <=> $left['score'];
            }

            return strcmp((string) $right['updated_at'], (string) $left['updated_at']);
        });

        return $candidates[0];
    }

    /**
     * @param string $templateName
     * @param string $entity
     * @param string $projectName
     * @param string $framework
     * @param string $extraJson
     */
    private function resolveTemplateMaterial(
        string $templateName,
        string $entity,
        string $projectName,
        string $framework,
        string $extraJson = ''
    ): array {
        if ($templateName === '' || $entity === '') {
            return ['error' => '❌ กรุณาระบุ template และ entity'];
        }

        $projectMemory = $this->fetchProjectMemory($projectName);
        if ($framework === '' && isset($projectMemory['framework'])) {
            $framework = trim((string) $projectMemory['framework']);
        }

        $extra = $this->parseTemplateExtra($extraJson);
        if (($extra['error'] ?? '') !== '') {
            return ['error' => (string) $extra['error']];
        }

        $template = $this->loadTemplateCandidate($templateName, $framework, $projectName);
        if ($template === null) {
            return [
                'error' => "❌ ไม่พบ template '$templateName'\n".
                    "💡 ระบบค้นหาจาก knowledge, patterns และ snippets แล้ว\n".
                    "💡 ใช้ code_template_save, pattern_save หรือ snippet_save เพื่อเพิ่ม template"
            ];
        }

        $globalMemory = $this->fetchGlobalMemory();
        $language = $template['language'] !== ''
            ? strtolower((string) $template['language'])
            : $this->inferTemplateLanguage($templateName, $template['content']);

        $placeholders = $this->buildTemplatePlaceholders(
            $entity,
            $projectName,
            $framework,
            $projectMemory,
            $globalMemory,
            $extra['data']
        );

        $code = strtr($template['content'], $placeholders);
        [$code, $autoAppliedRules] = $this->applyTemplateRules($code, $language);

        return [
            'error' => '',
            'framework' => $framework,
            'template' => $template,
            'project_memory' => $projectMemory,
            'global_memory' => $globalMemory,
            'language' => $language,
            'placeholders' => $placeholders,
            'code' => $code,
            'auto_applied_rules' => $autoAppliedRules,
            'unresolved' => $this->findUnresolvedPlaceholders($code),
        ];
    }

    /**
     * @param string $extraJson
     */
    private function parseTemplateExtra(string $extraJson): array
    {
        if ($extraJson === '') {
            return ['error' => '', 'data' => []];
        }

        $decoded = json_decode($extraJson, true);
        if (!is_array($decoded)) {
            return ['error' => '❌ extra ต้องเป็น JSON object ที่ parse ได้', 'data' => []];
        }

        $extra = [];
        foreach ($decoded as $key => $value) {
            if (is_array($value) || is_object($value)) {
                $extra[$key] = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } else {
                $extra[$key] = (string) $value;
            }
        }

        return ['error' => '', 'data' => $extra];
    }

    /**
     * @param array $candidate
     * @param string $templateName
     * @param string $framework
     * @param string $projectName
     * @return mixed
     */
    private function scoreTemplateCandidate(array $candidate, string $templateName, string $framework, string $projectName): int
    {
        $score = 0;
        $needle = strtolower($templateName);
        $title = strtolower((string) ($candidate['title'] ?? ''));
        $matchName = strtolower((string) ($candidate['match_name'] ?? ''));
        $tags = strtolower((string) ($candidate['tags'] ?? ''));

        if (($candidate['dedup_key'] ?? '') === 'template:'.$templateName) {
            $score += 140;
        }
        if ($matchName === $needle) {
            $score += 120;
        }
        if ($title === $needle) {
            $score += 100;
        }
        if ($title !== '' && str_contains($title, $needle)) {
            $score += 50;
        }
        if ($tags !== '' && str_contains($tags, $needle)) {
            $score += 25;
        }
        if (($candidate['area'] ?? '') === 'template') {
            $score += 20;
        }
        $score += match (strtolower((string) ($candidate['kind'] ?? ''))) {
            'canonical' => 18,
            'pattern' => 14,
            'runbook' => 8,
            default => 0,
        };
        $score += match (strtolower((string) ($candidate['source_type'] ?? ''))) {
            'knowledge' => 6,
            'pattern' => 5,
            'snippet' => 4,
            default => 0,
        };

        if ($framework !== '' && strcasecmp((string) ($candidate['scope_name'] ?? ''), $framework) === 0) {
            $score += 24;
        }
        if ($projectName !== '' && strcasecmp((string) ($candidate['project_name'] ?? ''), $projectName) === 0) {
            $score += 16;
        }

        return $score;
    }

    /**
     * @param string $templateName
     * @param string $content
     */
    private function inferTemplateLanguage(string $templateName, string $content): string
    {
        $templateName = strtolower($templateName);
        if (str_contains($templateName, 'php') || str_starts_with(ltrim($content), '<?php')) {
            return 'php';
        }
        if (str_contains($templateName, 'sql')) {
            return 'sql';
        }
        if (str_contains($templateName, 'tsx')) {
            return 'tsx';
        }
        if (str_contains($templateName, 'ts')) {
            return 'ts';
        }
        if (str_contains($templateName, 'jsx')) {
            return 'jsx';
        }
        if (str_contains($templateName, 'js')) {
            return 'js';
        }

        return 'php';
    }

    /**
     * @param string $entity
     * @param string $projectName
     * @param string $framework
     * @param array $projectMemory
     * @param array $globalMemory
     * @param array $extra
     * @return mixed
     */
    private function buildTemplatePlaceholders(
        string $entity,
        string $projectName,
        string $framework,
        array $projectMemory,
        array $globalMemory,
        array $extra
    ): array {
        $pascal = $this->toPascalCase($entity);
        $camel = lcfirst($pascal);
        $snake = $this->toSnakeCase($entity);
        $kebab = str_replace('_', '-', $snake);
        $pluralSnake = $this->pluralizeSnakeCase($snake);
        $pluralPascal = $this->toPascalCase($pluralSnake);
        $pluralCamel = lcfirst($pluralPascal);

        $placeholders = [
            '{{ENTITY}}' => strtoupper($snake),
            '{{Entity}}' => $pascal,
            '{{entity}}' => $camel,
            '{{entity_snake}}' => $snake,
            '{{entity_kebab}}' => $kebab,
            '{{EntityPlural}}' => $pluralPascal,
            '{{entity_plural}}' => $pluralCamel,
            '{{entity_plural_snake}}' => $pluralSnake,
            '{{entity_plural_kebab}}' => str_replace('_', '-', $pluralSnake),
            '{{Table}}' => $pluralPascal,
            '{{table}}' => $pluralSnake,
            '{{TABLE}}' => strtoupper($pluralSnake),
            '{{primary_key}}' => 'id',
            '{{PROJECT}}' => strtoupper($projectName),
            '{{Project}}' => $this->toPascalCase($projectName),
            '{{project}}' => $projectName,
            '{{FRAMEWORK}}' => strtoupper($framework),
            '{{Framework}}' => $this->toPascalCase($framework),
            '{{framework}}' => $framework
        ];

        foreach ($projectMemory as $key => $value) {
            $this->addPlaceholderAliases($placeholders, 'mem', $key, $value);
        }
        foreach ($globalMemory as $key => $value) {
            $this->addPlaceholderAliases($placeholders, 'global', $key, $value);
        }
        foreach ($extra as $key => $value) {
            $placeholders['{{'.$key.'}}'] = (string) $value;
        }

        return $placeholders;
    }

    /**
     * @param $placeholders
     * @param string $prefix
     * @param string $key
     * @param string $value
     */
    private function addPlaceholderAliases(array &$placeholders, string $prefix, string $key, string $value): void
    {
        $placeholders['{{'.$prefix.':'.$key.'}}'] = $value;

        $plain = '{{'.$key.'}}';
        if (!array_key_exists($plain, $placeholders)) {
            $placeholders[$plain] = $value;
        }

        $upper = '{{'.strtoupper($this->toSnakeCase($key)).'}}';
        if ($upper !== '{{}}' && !array_key_exists($upper, $placeholders)) {
            $placeholders[$upper] = $value;
        }
    }

    /**
     * @param string $snake
     * @return mixed
     */
    private function pluralizeSnakeCase(string $snake): string
    {
        if ($snake === '') {
            return '';
        }

        if (preg_match('/[^aeiou]y$/', $snake)) {
            return substr($snake, 0, -1).'ies';
        }
        if (preg_match('/(s|x|z|ch|sh)$/', $snake)) {
            return $snake.'es';
        }

        return $snake.'s';
    }

    /**
     * @param string $code
     * @param string $language
     */
    private function applyTemplateRules(string $code, string $language): array
    {
        $notes = [];

        if ($language === 'php' && preg_match('/^\s*<\?php\b/', $code) !== 1 && str_contains($code, '<?php')) {
            $beforePhp = trim((string) strstr($code, '<?php', true));
            $normalizedComment = trim(preg_replace('/^\s*\/\/\s?/m', '', $beforePhp) ?? $beforePhp);
            $code = substr($code, (int) strpos($code, '<?php'));
            if ($normalizedComment !== '') {
                $commentLine = str_replace(["\r", "\n"], ' ', $normalizedComment);
                $code = preg_replace('/^\s*<\?php\s*/', "<?php\n\n// {$commentLine}\n\n", ltrim($code), 1) ?? $code;
                $notes[] = 'normalized PHP template header';
            }
        }

        if ($language === 'php' && preg_match('/^\s*<\?php\b/', $code) === 1) {
            if (!preg_match('/declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;/', $code)) {
                $code = preg_replace('/^\s*<\?php\s*/', "<?php\n\ndeclare(strict_types=1);\n\n", ltrim($code), 1) ?? $code;
                $notes[] = 'declare(strict_types=1)';
            }
        }

        return [$code, $notes];
    }

    /**
     * @param string $code
     */
    private function findUnresolvedPlaceholders(string $code): array
    {
        preg_match_all('/\{\{[^}]+\}\}/', $code, $matches);
        return array_values(array_unique($matches[0] ?? []));
    }

    /**
     * @param array $args
     * @param array $payload
     * @param string $projectName
     * @param string $framework
     * @param string $goal
     * @param string $template
     * @param string $entity
     */
    private function resolveAutoProposedCandidate(
        array $args,
        array $payload,
        string $projectName,
        string $framework,
        string $goal,
        string $template,
        string $entity
    ): array {
        $entityInferred = false;
        $templateInferred = false;

        if ($entity === '') {
            $entity = $this->inferEntityFromPayload($payload['code'], $payload['path']);
            $entityInferred = $entity !== '';
        }

        if ($template === '' && $goal !== '') {
            $template = $this->suggestTemplateFromGoal(
                $goal,
                $framework,
                strtolower((string) ($payload['language'] ?: ($args['language'] ?? 'php')))
            );
            $templateInferred = $template !== '';
        }

        if ($template === '' || $entity === '') {
            return [
                'code' => '',
                'error' => 'ต้องมี template/entity หรือ goal ที่ infer template ได้จาก knowledge ก่อน',
            ];
        }

        $resolved = $this->resolveTemplateMaterial(
            $template,
            $entity,
            $projectName,
            $framework,
            trim((string) ($args['extra'] ?? ''))
        );
        if (($resolved['error'] ?? '') !== '') {
            return [
                'code' => '',
                'error' => (string) $resolved['error'],
            ];
        }

        return [
            'code' => (string) $resolved['code'],
            'language' => (string) $resolved['language'],
            'template' => $template,
            'entity' => $entity,
            'source_type' => (string) ($resolved['template']['source_type'] ?? ''),
            'source_label' => (string) ($resolved['template']['source_label'] ?? ''),
            'template_inferred' => $templateInferred,
            'entity_inferred' => $entityInferred,
            'unresolved' => $resolved['unresolved'],
            'error' => '',
        ];
    }

    /**
     * @param string $code
     * @param string $path
     */
    private function inferEntityFromPayload(string $code, string $path = ''): string
    {
        if (preg_match('/\bclass\s+([A-Za-z_][A-Za-z0-9_]*)\b/', $code, $matches) === 1) {
            return $this->stripEntitySuffix((string) $matches[1]);
        }

        if ($path !== '') {
            return $this->stripEntitySuffix($this->toPascalCase((string) pathinfo($path, PATHINFO_FILENAME)));
        }

        return '';
    }

    /**
     * @param string $name
     */
    private function stripEntitySuffix(string $name): string
    {
        $stripped = preg_replace('/(Controller|Model|Module|Service|View|Handler|Route|Routes)$/', '', $name) ?? $name;
        return $stripped !== '' ? $stripped : $name;
    }

    /**
     * @param string $goal
     * @param string $framework
     * @param string $language
     */
    private function suggestTemplateFromGoal(string $goal, string $framework, string $language): string
    {
        $terms = $this->buildExpandedSearchTerms($goal, $framework, $language);
        if (empty($terms)) {
            return '';
        }

        $candidates = [];

        $stmt = $this->pdo->query(
            "SELECT dedup_key, title, tags, scope_name, updated_at
             FROM knowledge
             WHERE status = 'active' AND area = 'template'
             ORDER BY updated_at DESC
             LIMIT 30"
        );
        foreach ($stmt->fetchAll() as $row) {
            $name = $this->extractTemplateName((string) ($row['dedup_key'] ?? ''), (string) ($row['title'] ?? ''));
            if ($name === '') {
                continue;
            }

            $score = $this->scoreGoalTemplateSuggestion([
                'name' => $name,
                'title' => (string) ($row['title'] ?? ''),
                'tags' => (string) ($row['tags'] ?? ''),
                'scope_name' => (string) ($row['scope_name'] ?? ''),
            ], $terms, $framework);
            if ($score <= 0) {
                continue;
            }

            $candidates[] = [
                'name' => $name,
                'score' => $score,
                'updated_at' => (string) ($row['updated_at'] ?? ''),
            ];
        }

        try {
            $stmt = $this->pdo->query(
                "SELECT name, title, tags, scope_name, updated_at
                 FROM patterns
                 WHERE status = 'active'
                 ORDER BY usage_count DESC, updated_at DESC
                 LIMIT 30"
            );
            foreach ($stmt->fetchAll() as $row) {
                $name = (string) ($row['name'] ?? '');
                if ($name === '') {
                    continue;
                }

                $score = $this->scoreGoalTemplateSuggestion([
                    'name' => $name,
                    'title' => (string) ($row['title'] ?? ''),
                    'tags' => (string) ($row['tags'] ?? ''),
                    'scope_name' => (string) ($row['scope_name'] ?? ''),
                ], $terms, $framework);
                if ($score <= 0) {
                    continue;
                }

                $candidates[] = [
                    'name' => $name,
                    'score' => $score,
                    'updated_at' => (string) ($row['updated_at'] ?? ''),
                ];
            }
        } catch (PDOException) {
        }

        if (empty($candidates)) {
            return '';
        }

        usort($candidates, static function (array $left, array $right): int {
            if ($left['score'] !== $right['score']) {
                return $right['score'] <=> $left['score'];
            }

            return strcmp((string) $right['updated_at'], (string) $left['updated_at']);
        });

        return (string) $candidates[0]['name'];
    }

    /**
     * @param string ...$terms
     */
    private function buildExpandedSearchTerms(string ...$terms): array
    {
        $expanded = $this->buildSearchTerms(...$terms);
        foreach ($terms as $term) {
            foreach (preg_split('/[^a-zA-Z0-9_]+/', strtolower($term)) ?: [] as $token) {
                $token = trim($token);
                if ($token !== '' && strlen($token) >= 3) {
                    $expanded[] = $token;
                }
            }
        }

        return $this->buildSearchTerms(...$expanded);
    }

    /**
     * @param string $dedupKey
     * @param string $title
     */
    private function extractTemplateName(string $dedupKey, string $title): string
    {
        if (str_starts_with($dedupKey, 'template:')) {
            return substr($dedupKey, 9);
        }

        if (preg_match('/template:([^\s\[]+)/i', $title, $matches) === 1) {
            return (string) $matches[1];
        }

        return '';
    }

    /**
     * @param array $candidate
     * @param array $terms
     * @param string $framework
     */
    private function scoreGoalTemplateSuggestion(array $candidate, array $terms, string $framework): int
    {
        $score = 0;
        $name = strtolower((string) ($candidate['name'] ?? ''));
        $title = strtolower((string) ($candidate['title'] ?? ''));
        $tags = strtolower((string) ($candidate['tags'] ?? ''));
        $scopeName = (string) ($candidate['scope_name'] ?? '');
        $haystack = trim($name.' '.$title.' '.$tags);

        foreach ($terms as $term) {
            $needle = strtolower(trim($term));
            if ($needle === '') {
                continue;
            }
            if ($needle === $name) {
                $score += 30;
            }
            if ($needle !== '' && str_contains($haystack, $needle)) {
                $score += 8;
            }
        }

        if (str_contains($tags, 'template')) {
            $score += 10;
        }
        if ($framework !== '' && strcasecmp($scopeName, $framework) === 0) {
            $score += 14;
        }

        return $score;
    }

    /**
     * @param array $candidate
     */
    private function formatAutoCandidate(array $candidate): string
    {
        $out = 'Source: '.($candidate['source_type'] !== '' ? $candidate['source_type'] : 'template')."\n";
        if (($candidate['source_label'] ?? '') !== '') {
            $out .= "Source label: {$candidate['source_label']}\n";
        }
        if (($candidate['template'] ?? '') !== '') {
            $out .= "Template: {$candidate['template']}\n";
        }
        if (($candidate['entity'] ?? '') !== '') {
            $out .= "Entity: {$candidate['entity']}\n";
        }
        if (($candidate['template_inferred'] ?? false) === true) {
            $out .= "Template selection: inferred from goal\n";
        }
        if (($candidate['entity_inferred'] ?? false) === true) {
            $out .= "Entity selection: inferred from file context\n";
        }
        if (!empty($candidate['unresolved'])) {
            $out .= 'Unresolved placeholders: '.implode(', ', $candidate['unresolved'])."\n";
        }

        $out .= $this->summarizeCode(
            (string) ($candidate['code'] ?? ''),
            (string) ($candidate['language'] ?? 'php')
        );

        return $out;
    }

    /**
     * @param string $framework
     * @param string $code
     * @param string $language
     */
    private function fetchFrameworkSecurityKnowledgeFindings(string $framework, string $code, string $language): array
    {
        $signals = $this->detectFrameworkSecuritySignals($code, $language);
        if ($framework === '' || empty($signals)) {
            return [];
        }

        $topicTags = $this->buildFrameworkSecurityTopicTags($signals);

        $conditions = ["status = 'active'", "scope_type = 'framework'", 'scope_name = ?'];
        $bind = [$framework];
        $matchConditions = [];

        foreach ($topicTags as $tag) {
            $matchConditions[] = "LOWER(CONCAT(',', COALESCE(tags, ''), ',')) LIKE ?";
            $bind[] = '%,'.$tag.',%';
        }

        $termConditions = [];

        foreach ($signals as $signal) {
            $like = '%'.$signal.'%';
            $termConditions[] = '(area = ? OR title LIKE ? OR tags LIKE ? OR content LIKE ?)';
            array_push($bind, $signal, $like, $like, $like);
        }

        $allConditions = array_merge($matchConditions, $termConditions);

        $sql =
        "SELECT title, area, kind, confidence, source_type, tags, LEFT(content, 220) AS preview
             FROM knowledge
             WHERE ".implode(' AND ', $conditions).
        ' AND ('.implode(' OR ', $allConditions).")\n".
            "             ORDER BY updated_at DESC
             LIMIT 12";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($bind);

        $rows = $stmt->fetchAll();
        usort($rows, function (array $left, array $right) use ($topicTags, $signals): int {
            $leftScore = $this->scoreFrameworkSecurityKnowledgeRow($left, $topicTags, $signals);
            $rightScore = $this->scoreFrameworkSecurityKnowledgeRow($right, $topicTags, $signals);
            if ($leftScore !== $rightScore) {
                return $rightScore <=> $leftScore;
            }

            return strcmp((string) ($right['title'] ?? ''), (string) ($left['title'] ?? ''));
        });
        $rows = array_slice($rows, 0, 3);

        $findings = [];
        foreach ($rows as $row) {
            $preview = trim((string) preg_replace('/\s+/', ' ', (string) ($row['preview'] ?? '')));
            $kind = (string) ($row['kind'] ?? 'reference');
            $confidence = (string) ($row['confidence'] ?? 'doc-based');
            $area = trim((string) ($row['area'] ?? 'guidance'));

            $findings[] = [
                'category' => 'framework-'.($area !== '' ? $this->toSnakeCase($area) : 'guidance'),
                'level' => 'warning',
                'message' => sprintf(
                    'ℹ️  %s reference: %s [%s | %s]',
                    $framework,
                    (string) ($row['title'] ?? 'Framework guidance'),
                    $kind,
                    $confidence
                ),
                'suggestion' => $preview !== '' ? $preview : 'Review the framework reference entry for the safer pattern.',
            ];
        }

        return $findings;
    }

    /**
     * @param array $signals
     */
    private function buildFrameworkSecurityTopicTags(array $signals): array
    {
        $tags = [];
        foreach ($signals as $signal) {
            $tags[] = 'topic:'.$this->toSnakeCase($signal);
        }

        return array_values(array_unique(array_filter($tags, static fn(string $tag): bool => $tag !== '')));
    }

    /**
     * @param array $row
     * @param array $topicTags
     * @param array $signals
     */
    private function scoreFrameworkSecurityKnowledgeRow(array $row, array $topicTags, array $signals): int
    {
        $tags = ','.strtolower((string) ($row['tags'] ?? '')).',';
        $area = strtolower((string) ($row['area'] ?? ''));
        $title = strtolower((string) ($row['title'] ?? ''));
        $preview = strtolower((string) ($row['preview'] ?? ''));
        $score = 0;

        foreach ($topicTags as $tag) {
            if (str_contains($tags, ','.strtolower($tag).',')) {
                $score += 12;
            }
        }

        foreach ($signals as $signal) {
            $normalized = $this->toSnakeCase($signal);
            if ($normalized !== '' && $area === $normalized) {
                $score += 6;
            }
            if ($normalized !== '' && (str_contains($title, strtolower($signal)) || str_contains($preview, strtolower($signal)))) {
                $score += 2;
            }
        }

        $score += match ((string) ($row['source_type'] ?? '')) {
            'source_code' => 6,
            'reference' => 5,
            'doc' => 4,
            default => 1,
        };

        $score += match ((string) ($row['confidence'] ?? '')) {
            'source-validated' => 5,
            'runtime-verified' => 4,
            'doc-based' => 3,
            default => 1,
        };

        $score += match ((string) ($row['kind'] ?? '')) {
            'reference' => 3,
            'pattern' => 2,
            'canonical' => 1,
            default => 0,
        };

        return $score;
    }

    /**
     * @param string $code
     * @param string $language
     */
    private function detectFrameworkSecuritySignals(string $code, string $language): array
    {
        $signals = [];

        if (preg_match('/\$_(GET|POST|REQUEST|COOKIE)\s*\[/i', $code)) {
            $signals[] = 'input';
            $signals[] = 'validation';
            $signals[] = 'sanitization';
        }
        if (preg_match('/<form\b[^>]*method\s*=\s*["\']?post/i', $code)) {
            $signals[] = 'csrf';
            $signals[] = 'token';
        }
        if (preg_match('/->query\s*\(|\b(SELECT|INSERT|UPDATE|DELETE)\b|mysqli_|PDO::/i', $code)) {
            $signals[] = 'query';
            $signals[] = 'db';
        }
        if (preg_match('/\b(echo|print)\b/i', $code)) {
            $signals[] = 'response';
            $signals[] = 'view';
        }
        if (preg_match('/\b(fetch|axios\.|XMLHttpRequest)\b/i', $code)) {
            $signals[] = 'api';
            $signals[] = 'service';
        }
        if (preg_match('/\b(localStorage|sessionStorage)\b/i', $code)) {
            $signals[] = 'storage';
            $signals[] = 'state';
        }
        if (preg_match('/\.innerHTML\s*=|insertAdjacentHTML\s*\(/i', $code)) {
            $signals[] = 'security';
            $signals[] = 'sanitization';
        }
        if (preg_match('/\b(window\.)?location\.(href|assign|replace)\b|history\.(pushState|replaceState)\b/i', $code)) {
            $signals[] = 'routing';
            $signals[] = 'guard';
        }
        if ($language === 'php' && preg_match('/\b(session|auth|login|permission)\b/i', $code)) {
            $signals[] = 'auth';
            $signals[] = 'session';
        }

        return array_values(array_unique(array_filter($signals, static fn(string $signal): bool => $signal !== '')));
    }

    /**
     * @param string $content
     * @param string $description
     * @param string $language
     * @return mixed
     */
    private function prependTemplateDescription(string $content, string $description, string $language): string
    {
        $description = trim($description);
        if ($description === '') {
            return $content;
        }

        return match (strtolower($language)) {
            'php' => preg_match('/^\s*<\?php\b/', $content) === 1
                ? (preg_replace('/^\s*<\?php\s*/', "<?php\n\n// {$description}\n\n", ltrim($content), 1) ?? $content)
                : "// {$description}\n\n{$content}",
            'js', 'ts', 'jsx', 'tsx', 'css', 'sql' => "/* {$description} */\n\n{$content}",
            'html', 'htm', 'xml' => "<!-- {$description} -->\n\n{$content}",
            default => "# {$description}\n\n{$content}",
        };
    }

    /**
     * @param string $templateName
     * @param string $entity
     * @param string $framework
     * @param string $projectName
     * @param int|null $excludeId
     * @param int $limit
     */
    private function fetchSupportingKnowledge(
        string $templateName,
        string $entity,
        string $framework,
        string $projectName,
        ?int $excludeId = null,
        int $limit = 4
    ): array {
        $terms = $this->buildSearchTerms($templateName, $entity, $framework, $projectName);
        if (empty($terms)) {
            return [];
        }

        $conditions = ["status = 'active'"];
        $bind = [];
        if ($excludeId !== null) {
            $conditions[] = 'id <> ?';
            $bind[] = $excludeId;
        }

        $termConditions = [];
        foreach ($terms as $term) {
            $like = '%'.$term.'%';
            $termConditions[] = '(title LIKE ? OR tags LIKE ? OR content LIKE ?)';
            array_push($bind, $like, $like, $like);
        }

        $sql =
        "SELECT id, title, kind, confidence
             FROM knowledge
             WHERE ".implode(' AND ', $conditions).
        ' AND ('.implode(' OR ', $termConditions).")\n".
            "             ORDER BY
               CASE confidence
                 WHEN 'runtime-verified' THEN 1
                 WHEN 'source-validated' THEN 2
                 WHEN 'doc-based' THEN 3
                 ELSE 4 END,
               CASE kind
                 WHEN 'canonical' THEN 1
                 WHEN 'pattern' THEN 2
                 WHEN 'runbook' THEN 3
                 ELSE 4 END,
               updated_at DESC
             LIMIT $limit";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($bind);

        return array_map(
            static fn(array $row): array=> [
                'label' => $row['title'],
                'meta' => trim(($row['kind'] ?? '').' | '.($row['confidence'] ?? ''), ' |')
            ],
            $stmt->fetchAll()
        );
    }

    /**
     * @param string $templateName
     * @param string $entity
     * @param string $framework
     * @param int|null $excludeId
     * @param int $limit
     */
    private function fetchSupportingPatterns(
        string $templateName,
        string $entity,
        string $framework,
        ?int $excludeId = null,
        int $limit = 3
    ): array {
        $terms = $this->buildSearchTerms($templateName, $entity, $framework);
        if (empty($terms)) {
            return [];
        }

        try {
            $conditions = ["status = 'active'"];
            $bind = [];
            if ($excludeId !== null) {
                $conditions[] = 'id <> ?';
                $bind[] = $excludeId;
            }

            $termConditions = [];
            foreach ($terms as $term) {
                $like = '%'.$term.'%';
                $termConditions[] = '(name LIKE ? OR title LIKE ? OR tags LIKE ?)';
                array_push($bind, $like, $like, $like);
            }

            $sql =
            "SELECT id, name, confidence
                 FROM patterns
                 WHERE ".implode(' AND ', $conditions).
            ' AND ('.implode(' OR ', $termConditions).")\n".
                "                 ORDER BY usage_count DESC, updated_at DESC
                 LIMIT $limit";

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bind);

            return array_map(
                static fn(array $row): array=> [
                    'label' => $row['name'],
                    'meta' => (string) ($row['confidence'] ?? '')
                ],
                $stmt->fetchAll()
            );
        } catch (PDOException) {
            return [];
        }
    }

    /**
     * @param string $templateName
     * @param string $entity
     * @param int|null $excludeId
     * @param int $limit
     */
    private function fetchSupportingSnippets(
        string $templateName,
        string $entity,
        ?int $excludeId = null,
        int $limit = 3
    ): array {
        $terms = $this->buildSearchTerms($templateName, $entity);
        if (empty($terms)) {
            return [];
        }

        $conditions = ['1 = 1'];
        $bind = [];
        if ($excludeId !== null) {
            $conditions[] = 'id <> ?';
            $bind[] = $excludeId;
        }

        $termConditions = [];
        foreach ($terms as $term) {
            $like = '%'.$term.'%';
            $termConditions[] = '(name LIKE ? OR tags LIKE ? OR content LIKE ?)';
            array_push($bind, $like, $like, $like);
        }

        $sql =
        'SELECT id, name, language FROM snippets WHERE '.implode(' AND ', $conditions).
        ' AND ('.implode(' OR ', $termConditions).')'.
            ' ORDER BY updated_at DESC LIMIT '.$limit;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($bind);

        return array_map(
            static fn(array $row): array=> [
                'label' => $row['name'],
                'meta' => (string) ($row['language'] ?? '')
            ],
            $stmt->fetchAll()
        );
    }

    /**
     * @param string $terms
     */
    private function buildSearchTerms(string ...$terms): array
    {
        $unique = [];
        foreach ($terms as $term) {
            $term = trim($term);
            if ($term === '') {
                continue;
            }

            $normalized = strtolower($term);
            if (!isset($unique[$normalized])) {
                $unique[$normalized] = $term;
            }
        }

        return array_values($unique);
    }

    /**
     * @param array $keys
     * @param int $limit
     */
    private function formatContextKeys(array $keys, int $limit = 5): string
    {
        if (empty($keys)) {
            return '-';
        }

        $shown = array_slice($keys, 0, $limit);
        $suffix = count($keys) > $limit ? ' +'.(count($keys) - $limit).' more' : '';

        return implode(', ', $shown).$suffix;
    }

    /**
     * @param string $label
     * @param array $items
     * @return mixed
     */
    private function formatRelatedContext(string $label, array $items): string
    {
        if (empty($items)) {
            return '';
        }

        $out = '  • '.$label.":\n";
        foreach ($items as $item) {
            $out .= '    - '.$item['label'];
            if (($item['meta'] ?? '') !== '') {
                $out .= ' ['.$item['meta'].']';
            }
            $out .= "\n";
        }

        return $out;
    }

    /**
     * @param array $template
     */
    private function bumpResolvedTemplateUsage(array $template): void
    {
        try {
            match ($template['source_type']) {
                'knowledge' => $this->pdo->prepare(
                    'UPDATE knowledge SET usage_count = usage_count + 1, last_used_at = NOW() WHERE id = ?'
                )->execute([$template['id']]),
                'pattern' => $this->pdo->prepare(
                    'UPDATE patterns SET usage_count = usage_count + 1, last_used_at = NOW() WHERE id = ?'
                )->execute([$template['id']]),
                'snippet' => $this->pdo->prepare(
                    'UPDATE snippets SET usage_count = usage_count + 1, last_used_at = NOW() WHERE id = ?'
                )->execute([$template['id']]),
                default => null,
            };
        } catch (PDOException) {
        }
    }

    /**
     * @param string $goal
     * @param string $language
     * @param string $framework
     * @return mixed
     */
    private function inferSteps(string $goal, string $language, string $framework): array
    {
        $goal = strtolower($goal);
        $steps = [];

        // CRUD detection
        $isCrud = str_contains($goal, 'crud') ||
            (str_contains($goal, 'creat') && str_contains($goal, 'list'));

        $entity = '';
        if (preg_match('/(?:for|of|module|entity)\s+([a-z_]+)/i', $goal, $m)) {
            $entity = ucfirst($m[1]);
        }
        $entityLabel = $entity !== '' ? " ($entity)" : '';

        if ($isCrud) {
            $steps = [
                "วิเคราะห์ requirements และ data model".$entityLabel,
                "สร้าง database schema / migration",
                $language === 'php' ? "สร้าง Model".$entityLabel : "สร้าง Data Layer".$entityLabel,
                "สร้าง Controller / Handler".$entityLabel." พร้อม CRUD methods",
                "สร้าง Routes / API endpoints",
                "สร้าง Validation rules",
                "สร้าง View / Response template",
                "เขียน unit test เบื้องต้น",
                "ตรวจ security ด้วย code_validate"
            ];
        } elseif (str_contains($goal, 'auth') || str_contains($goal, 'login')) {
            $steps = [
                "ออกแบบ auth flow (session/token/JWT)",
                "สร้าง User model + password hashing",
                "สร้าง Login / Logout controller",
                "สร้าง middleware / guard ตรวจ authentication",
                "สร้าง registration + email verification (ถ้าต้องการ)",
                "ทดสอบ brute-force protection",
                "ตรวจ security ด้วย code_validate"
            ];
        } elseif (str_contains($goal, 'api')) {
            $steps = [
                "ออกแบบ API contract (endpoints, request/response schema)",
                "สร้าง Router / Route definitions",
                "สร้าง Controller พร้อม validation",
                "สร้าง Service layer (business logic)",
                "ใส่ error handling + HTTP status codes",
                "ทดสอบด้วย Postman/curl",
                "เพิ่ม rate limiting + auth guard"
            ];
        } else {
            // Generic
            $steps = [
                "วิเคราะห์ requirements: $goal",
                "ค้นหา existing patterns: context_rank query=\"$goal\"",
                "วางแผน data structure",
                "สร้าง core logic",
                "ตรวจ error handling",
                "ตรวจ security ด้วย code_validate",
                "ทดสอบ"
            ];
        }

        if ($framework !== '') {
            array_unshift($steps, "ตรวจสอบ $framework conventions: context_rank query=\"$framework conventions\"");
        }

        return $steps;
    }
}
