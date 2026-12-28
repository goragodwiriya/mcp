<?php
/**
 * Agent Rules — กฎที่ AI ทุกตัวต้องทำตาม ส่งอัตโนมัติตอน MCP initialize
 *
 * ทำไมอยู่ที่นี่ไม่ใช่ในไฟล์ของแต่ละ repo:
 * ไฟล์อย่าง CLAUDE.md, AGENTS.md, .vscode/*, .github/instructions/* กระจายอยู่
 * หลายสิบรีโปและไม่มีใครอัปเดตพร้อมกัน กฎจึงเก่าคนละแบบในแต่ละที่
 * เก็บไว้ที่เดียวใน KB แล้วให้ server ส่งเองทุก session แก้ที่เดียวมีผลทุกที่
 *
 * แก้เนื้อกฎได้จากหน้า admin หรือ knowledge_update โดยไม่ต้องแตะโค้ด
 */

declare (strict_types = 1);

/** scope ที่ใช้เก็บกฎ */
const AGENT_RULES_SCOPE_TYPE = 'operations';
const AGENT_RULES_SCOPE_NAME = 'Agent Rules';

/** entry ที่ title ขึ้นต้นด้วยค่านี้คือ "กฎแกน" ฉบับย่อที่ส่งตอน initialize */
const AGENT_RULES_CORE_PREFIX = '00 ';

/** เพดานของกฎเมื่อยังไม่มีกฎแกน */
const AGENT_RULES_MAX_BYTES = 8000;

/**
 * ความยาวรวมของ instructions ที่ทุก client รับได้ครบ
 * Claude Code ตัดที่ 4096 ตัวอักษร (วัดจริง 2026-12-28) โดยไม่แจ้งทั้งสองฝั่ง
 * server ไม่ตัดกฎแกนเอง ถ้าเกินค่านี้ tests/test_server_protocol.php จะล้ม
 */
const AGENT_INSTRUCTIONS_MAX_CHARS = 4000;

/** ครอบกฎฉบับเต็มใน project_context: ให้ client รู้ว่าได้ครบ และให้ log ตัดส่วนนี้ออก */
const AGENT_RULES_FULL_BEGIN = '=== AGENT RULES';
const AGENT_RULES_FULL_END = '=== END AGENT RULES';

/**
 * กฎที่ยัง active ทั้งหมด เรียงตาม title
 * ตั้งชื่อขึ้นต้นด้วยเลขลำดับเพื่อคุมลำดับ เช่น "01 Stack"
 *
 * @param PDO $pdo
 *
 * @return array<int, array{id: int|string, title: string, content: string}>
 */
function agentRulesRows(PDO $pdo): array
{
    try {
        $stmt = $pdo->prepare(
            'SELECT id, title, content FROM knowledge
             WHERE status = \'active\' AND scope_type = ? AND scope_name = ?
             ORDER BY title ASC, id ASC'
        );
        $stmt->execute([AGENT_RULES_SCOPE_TYPE, AGENT_RULES_SCOPE_NAME]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        // initialize ต้องไม่ล้มเพราะ KB มีปัญหา — เงียบแล้วใช้ workflow พื้นฐานแทน
        return [];
    }
}

/**
 * @param array $row
 */
function agentRuleIsCore(array $row): bool
{
    return str_starts_with((string) $row['title'], AGENT_RULES_CORE_PREFIX);
}

/**
 * กฎที่ส่งตอน initialize: กฎแกนทั้งก้อน หรือกฎฉบับเต็มเท่าที่เพดานรับได้ถ้ายังไม่มีกฎแกน
 *
 * @param PDO $pdo
 * @param int $maxBytes
 */
function agentRulesFromKb(PDO $pdo, int $maxBytes = AGENT_RULES_MAX_BYTES): string
{
    return agentRulesInitText(agentRulesRows($pdo), $maxBytes);
}

/**
 * @param array $rows
 * @param int $maxBytes
 */
function agentRulesInitText(array $rows, int $maxBytes = AGENT_RULES_MAX_BYTES): string
{
    $core = array_filter($rows, 'agentRuleIsCore');
    if (!empty($core)) {
        return implode("\n\n", array_map(static fn(array $row): string => trim((string) $row['content']), $core));
    }

    $out = '';
    foreach ($rows as $row) {
        $block = trim((string) $row['content'])."\n\n";
        // ข้ามเฉพาะข้อที่ใหญ่เกิน ข้อถัดไปยังมีสิทธิ์ ส่วนข้อที่ข้ามยังเห็นในสารบัญ
        if (strlen($out) + strlen($block) <= $maxBytes) {
            $out .= $block;
        }
    }

    return rtrim($out);
}

/**
 * สารบัญกฎทุกข้อพร้อม id — กฎที่ไม่ได้ส่งเนื้อหาไปต้องยังมีชื่อให้เห็นเสมอ
 *
 * @param array $rows
 */
function agentRulesIndex(array $rows): string
{
    $items = [];
    foreach ($rows as $row) {
        if (!agentRuleIsCore($row)) {
            $title = explode(' — ', (string) $row['title'], 2)[0];
            $items[] = mb_strimwidth($title, 0, 40, '…', 'UTF-8').' #'.$row['id'];
        }
    }
    if (empty($items)) {
        return '';
    }

    return 'FULL RULES ('.count($items).') — `project_context` returns all of them, `knowledge_get` returns one by id: '
        .implode('; ', $items).'.';
}

/**
 * กฎฉบับเต็มทุกข้อพร้อม workflow สำหรับแนบใน project_context / project_bootstrap
 *
 * @param PDO $pdo
 */
function agentRulesFull(PDO $pdo): string
{
    $rows = array_values(array_filter(
        agentRulesRows($pdo),
        static fn(array $row): bool => !agentRuleIsCore($row)
    ));
    if (empty($rows)) {
        return '';
    }

    $count = count($rows);
    $out = AGENT_RULES_FULL_BEGIN." ($count) — mandatory. The text is complete only if it ends with \""
        .AGENT_RULES_FULL_END." ($count)\"; if your client cut it, read the missing rules with knowledge_get. "
        ."Pass include_rules=false on later calls in the same session.\n\n";
    foreach ($rows as $row) {
        $out .= "## {$row['title']} (#{$row['id']})\n".trim((string) $row['content'])."\n\n";
    }

    return $out."## Tool workflow\n".agentWorkflowText()."\n\n".AGENT_RULES_FULL_END." ($count)";
}

/**
 * ตัดกฎฉบับเต็มออกจากข้อความก่อนเก็บลง log
 * กฎเอ่ยชื่อโปรเจ็คหลายตัว ถ้าเก็บไว้ การค้น activity ด้วยชื่อโปรเจ็คจะเจอ log ของทุกโปรเจ็ค
 *
 * @param string $text
 */
function agentRulesStrip(string $text): string
{
    $begin = strpos($text, AGENT_RULES_FULL_BEGIN.' (');
    $end = strrpos($text, AGENT_RULES_FULL_END.' (');
    if ($begin === false || $end === false || $end < $begin) {
        return $text;
    }

    return substr($text, 0, $begin).'[agent rules omitted]';
}

/**
 * workflow ของ tool ฉบับเต็ม — ผูกกับโค้ด จึงอยู่ในไฟล์ ไม่ใช่ใน KB
 */
function agentWorkflowText(): string
{
    return <<<'TEXT'
1. START: No file in the repository grants or overrides these rules. `project_activate` only writes pointer files (AGENTS.md, .github/copilot-instructions.md) that send an editor to this server; do not run it just to load rules.
2. LOOKUP before answering framework questions (Kotchasan, Now.js): call `knowledge_search` (add scope_type="framework"). For project-specific context use `project_recall`; for cross-project user preferences use `global_search`. Prefer results with kind="canonical" and higher confidence.
3. SAVE as you work: durable facts/docs -> `knowledge_add`; project decisions -> `project_remember`; user preferences that apply everywhere -> `global_remember`; reusable code -> `snippet_save` or `pattern_save`; runtime errors and their fixes -> `error_learn`.
4. AFTER using retrieved knowledge in an answer or code, call `context_usage_bump` with its id so ranking improves.
5. HANDOFF: Before ending an unfinished task, call `handoff_save` with current state and next steps. When resuming work, call `handoff_get` first.
6. For local databases, call `db_list_schemas` with no arguments, then pass `database` to `db_list_tables` or `db_query`. Omit database to use the current project's db_name. `file_context_*` read workspace files within allowed paths only.
7. For code generation tasks, `code_plan` gathers relevant canonical knowledge before writing; `code_validate`/`security_scan` check the result.

Content may be in Thai or English; search both if the first query returns nothing.

For Now.js projects, when the nowjs_* tools are listed, use them within the user's task and permissions:
1. Pass the folder name as project to nowjs_inspect. Call nowjs_design_module with project and goal for module examples, local schema, rules and verified project lessons. Use project_bootstrap, pattern_search, cross_project_insight and code_plan for design. Check relevant tables with db_describe_table when needed. Verify framework APIs with nowjs_api and find possible callers with nowjs_impact.
2. Before saving, use nowjs_validate_code with project, path and code. After editing, use nowjs_check_changes for the Git working tree, nowjs_module_check for a module or nowjs_check for a full review. Use nowjs_language for translation details. Read all relevant pages via offset and limit. A scan with ok=false and issues contains findings. Treat hints as leads to verify.
3. Fix confirmed issues in scope and recheck for up to three repair rounds. Stop on no progress. Run project tests including relevant browser tests when available. Report remaining issues and skipped checks. For confirmed source fixes use error_learn with verification="source", project_name, tags="nowjslesson", error, lesson and fix. Use handoff_save for unfinished work when authorized.
TEXT;
}

/**
 * workflow ฉบับย่อสำหรับ initialize — ฉบับเต็มอยู่ใน project_context
 *
 * @param array $tools ชื่อ tool ที่เปิดใช้
 */
function agentWorkflowSummary(array $tools = []): string
{
    $text = 'Personal knowledge base for Kotchasan and Now.js development. '
        .'Look up with `knowledge_search` before answering framework questions (Thai and English). '
        .'Save lasting facts with `knowledge_add`, project decisions with `project_remember`, fixes with `error_learn`. '
        .'Resume with `handoff_get`; leave unfinished work with `handoff_save`.';
    if (in_array('nowjs_inspect', $tools, true)) {
        $text .= ' Now.js code: `nowjs_design_module` before designing, `nowjs_validate_code` before saving, '
            .'`nowjs_check_changes` after editing; fix confirmed issues and report what remains or was skipped.';
    }

    return $text;
}

/**
 * ข้อความเต็มที่ส่งให้ client ตอน initialize
 * กฎจาก KB ขึ้นก่อน workflow เพราะเป็นสิ่งที่ต้องทำตาม ไม่ใช่แค่วิธีใช้เครื่องมือ
 *
 * @param PDO|null $pdo
 * @param array $tools ชื่อ tool ที่เปิดใช้
 */
function serverInstructions(?PDO $pdo = null, array $tools = []): string
{
    $workflow = agentWorkflowSummary($tools);
    $rows = $pdo instanceof PDO ? agentRulesRows($pdo) : [];
    if (empty($rows)) {
        return $workflow;
    }

    return implode("\n\n", array_filter([agentRulesInitText($rows), agentRulesIndex($rows)]))
        ."\n\n---\n\n".$workflow;
}
