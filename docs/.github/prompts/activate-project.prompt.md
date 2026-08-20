---
description: "Activate or refresh AI setup for {{PROJECT_NAME}} — instructions, AGENTS.md, and MCP memory bootstrap."
name: "Activate Project"
argument-hint: "Optional focus area for activation or first task"
agent: "agent"
---
Activate this repository for AI-assisted development (any editor with personal-kb MCP).

Tasks:
- Identify the repository as `{{PROJECT_NAME}}` and the stack as Now.js + Kotchasan with GCMS-style PHP modules.
- Call `project_bootstrap(project={{PROJECT_NAME}})` or `handoff_get(project={{PROJECT_NAME}})` before making assumptions.
- Prefer `project_activate(repo_path=<this-repo-absolute-path>, apply=true)` when `.github/instructions/` or `AGENTS.md` is missing — this generates rules editor-agnostically via MCP.
- Inspect real entry files before deciding: `AGENTS.md`, `.github/copilot-instructions.md`, `.github/instructions/*.instructions.md`, `package.json`, `vite.config.js`, `index.html`, `api.php`, `export.php`, `line/webhook.php`, and `load.php`.
- Create or repair only activation-related files when missing or clearly wrong:
  - `AGENTS.md`
  - `.github/copilot-instructions.md`
  - `.github/instructions/repo-{{PROJECT_NAME}}.instructions.md`
  - `.github/prompts/activate-project.prompt.md`
- Confirm build, run, test, and debug commands from real repo files — not from assumptions.
- Save bootstrap notes to MCP with `project_remember` (stack, entry points, commands).
- If work remains incomplete after activation, call `handoff_save` with `next_steps`.

Constraints:
- Limit edits to activation, instructions, prompts, AGENTS.md, and documentation files.
- Preserve repo-specific conventions when improving existing files.
- Do not modify unrelated application code during activation.

Return:
1. Project identity and stack
2. Build, run, test, and debug commands
3. Which setup files were created or updated
4. Important repo conventions or instructions
5. Missing setup or blockers
