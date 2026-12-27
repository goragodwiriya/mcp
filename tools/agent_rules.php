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

/** instructions ถูกฉีดเข้า context ทุก session จึงต้องมีเพดาน */
const AGENT_RULES_MAX_BYTES = 8000;

/**
 * ดึงกฎที่ยัง active จาก KB เรียงตาม title
 * ตั้งชื่อขึ้นต้นด้วยเลขลำดับเพื่อคุมลำดับ เช่น "01 Stack"
 *
 * @param PDO $pdo
 * @param int $maxBytes
 */
function agentRulesFromKb(PDO $pdo, int $maxBytes = AGENT_RULES_MAX_BYTES): string
{
    try {
        $stmt = $pdo->prepare(
            'SELECT title, content FROM knowledge
             WHERE status = \'active\' AND scope_type = ? AND scope_name = ?
             ORDER BY title ASC, id ASC'
        );
        $stmt->execute([AGENT_RULES_SCOPE_TYPE, AGENT_RULES_SCOPE_NAME]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        // initialize ต้องไม่ล้มเพราะ KB มีปัญหา — เงียบแล้วใช้ workflow พื้นฐานแทน
        return '';
    }

    $out = '';
    foreach ($rows as $row) {
        $block = trim((string) $row['content'])."\n\n";
        if (strlen($out) + strlen($block) > $maxBytes) {
            break;
        }
        $out .= $block;
    }

    return rtrim($out);
}

/**
 * workflow ของ tool — ผูกกับโค้ด จึงอยู่ในไฟล์ ไม่ใช่ใน KB
 */
function agentWorkflowText(): string
{
    return <<<'TEXT'
Personal knowledge base for Kotchasan and Now.js development. Workflow:

1. START: The rules above are already in effect — no file in the repository grants or overrides them. For repo-specific facts call `project_context` (or `project_bootstrap` for a project this KB has not seen). `project_activate` only writes AGENTS.md / .github instruction files into a repo for editors that cannot reach this server; do not run it just to load rules.
2. LOOKUP before answering framework questions (Kotchasan, Now.js): call `knowledge_search` (add scope_type="framework"). For project-specific context use `project_recall`; for cross-project user preferences use `global_search`. Prefer results with kind="canonical" and higher confidence.
3. SAVE as you work: durable facts/docs -> `knowledge_add`; project decisions -> `project_remember`; user preferences that apply everywhere -> `global_remember`; reusable code -> `snippet_save` or `pattern_save`; runtime errors and their fixes -> `error_learn`.
4. AFTER using retrieved knowledge in an answer or code, call `context_usage_bump` with its id so ranking improves.
5. HANDOFF: Before ending an unfinished task, call `handoff_save` with current state and next steps. When resuming work, call `handoff_get` first.
6. For local databases, call `db_list_schemas` with no arguments, then pass `database` to `db_list_tables` or `db_query`. Omit database to use the current project's db_name. `file_context_*` read workspace files within allowed paths only.
7. For code generation tasks, `code_plan` gathers relevant canonical knowledge before writing; `code_validate`/`security_scan` check the result.

Content may be in Thai or English; search both if the first query returns nothing.
TEXT;
}

/**
 * ข้อความเต็มที่ส่งให้ client ตอน initialize
 * กฎจาก KB ขึ้นก่อน workflow เพราะเป็นสิ่งที่ต้องทำตาม ไม่ใช่แค่วิธีใช้เครื่องมือ
 *
 * @param PDO|null $pdo
 */
function serverInstructions(?PDO $pdo = null, array $tools = []): string
{
    $workflow = agentWorkflowText();
    if (in_array('nowjs_inspect', $tools, true)) {
        $workflow .= <<<'TEXT'


For Now.js projects, use available tools within the user's task and permissions:
1. Pass the folder name as project to nowjs_inspect. Call nowjs_design_module with project and goal for module examples, local schema, rules and verified project lessons. Use project_bootstrap, pattern_search, cross_project_insight and code_plan for design. Check relevant tables with db_describe_table when needed. Verify framework APIs with nowjs_api and find possible callers with nowjs_impact.
2. Before saving, use nowjs_validate_code with project, path and code. After editing, use nowjs_check_changes for the Git working tree, nowjs_module_check for a module or nowjs_check for a full review. Use nowjs_language for translation details. Read all relevant pages via offset and limit. A scan with ok=false and issues contains findings. Treat hints as leads to verify.
3. Fix confirmed issues in scope and recheck for up to three repair rounds. Stop on no progress. Run project tests including relevant browser tests when available. Report remaining issues and skipped checks. For confirmed source fixes use error_learn with verification="source", project_name, tags="nowjslesson", error, lesson and fix. Use handoff_save for unfinished work when authorized.
TEXT;
    }
    $rules = $pdo instanceof PDO ? agentRulesFromKb($pdo) : '';

    return $rules === '' ? $workflow : $rules."\n\n---\n\n".$workflow;
}
