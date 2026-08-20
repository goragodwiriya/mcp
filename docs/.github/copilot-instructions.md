# Copilot instructions index

Active instruction files (loaded automatically by VS Code via `.github/instructions/`):

1. `.github/instructions/base-nowjs-kotchasan.instructions.md`
   - Reusable base guidance for projects built on Now.js + Kotchasan + GCMS.
   - Covers docs-first workflow, MCP continuity/handoff, knowledge capture, and stack conventions.

2. `.github/instructions/repo-{{PROJECT_NAME}}.instructions.md`
   - Repository-specific guidance for `{{PROJECT_NAME}}`.
   - Covers local architecture, build commands, routing, docs paths, and repo-specific conventions.

Supporting activation:
- `.github/prompts/activate-project.prompt.md` — repair or refresh Copilot setup for this repo.
- `AGENTS.md` (repo root) — editor-agnostic rules for Cursor, Claude Code, Copilot, and other MCP clients.

Generate or refresh this setup with MCP:
```
project_activate repo_path=<absolute-path> apply=true
```

Working rule:
- Apply base instructions first, then repo-specific instructions.
- If base and repo rules conflict, the repo-specific rule wins.
- For continuity across sessions, follow MCP handoff rules in the base file — not chat history alone.
