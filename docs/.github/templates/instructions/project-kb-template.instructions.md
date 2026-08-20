---
applyTo: '**'
---
# Project KB and MCP instruction template

Use this template in repositories that want structured framework and project knowledge capture.

## Purpose
- Define which knowledge matters in this repository.
- Define how to choose between official docs, local docs, and source code.
- Align the repository with the local `personal-kb` MCP workflow.

## Knowledge priorities for this repository
Capture and reuse knowledge in these areas first:
- application architecture
- routing and request lifecycle
- framework conventions
- data access and query patterns
- controller/model/view flow
- frontend component patterns
- CSS and layout conventions
- build, deployment, caching, and troubleshooting patterns

## MCP workflow for this stack
Use the local `personal-kb` MCP as the shared knowledge system for this repository.

Knowledge should be classified as:
- `framework / Kotchasan`
- `framework / Now.js`
- `project / <repository-name>`
- `operations / KB Governance` or another operational scope

Before implementing backend behavior, retrieve `Kotchasan` knowledge first.
Before implementing frontend behavior, retrieve `Now.js` knowledge first.
Before storing a reusable pattern, classify it as framework knowledge only if it applies across multiple repositories or modules built on the same framework; otherwise store it as project knowledge for this repository.

## Session continuity (personal-kb MCP)
- Start every session with `project_bootstrap(project=<repository-name>)` or `handoff_get` when resuming work.
- Before ending an incomplete coding session, call `handoff_save` with `goal`, `done`, and `next_steps`.
- When work is complete, call `handoff_clear`.
- For a new repository, run `project_activate(repo_path=<absolute-path>, apply=true)` once to generate `AGENTS.md` and `.github/instructions/` automatically.

## Framework knowledge sources
Use this sequence:
1. Start with official framework documentation for concepts and intended usage.
2. Check imported local documentation for repository-specific notes or explicit overrides.
3. Verify important behavior in source code in the framework or shared library directories.

Precedence rule:
- If source code conflicts with any documentation, trust the source code and update the knowledge base accordingly.
- If source code has not been checked yet and official documentation conflicts with imported local documentation, prefer the official documentation unless the local documentation is explicitly marked as a repository override.

If no relevant knowledge is found in these sources, document the gap and escalate for future resolution.

## What to store as framework knowledge
Store reusable framework-level knowledge such as:
- naming conventions
- routing rules
- request/response patterns
- validation patterns
- templating and rendering patterns
- database/query conventions
- component lifecycle patterns
- CSS system and theming rules

For this environment, framework knowledge must only target `Kotchasan` and `Now.js`.

## What to store as repository knowledge
Store repository-specific knowledge such as:
- folder layout and module boundaries
- repo-specific build entries and scripts
- custom wrappers, helpers, or abstractions
- integration points with third-party services
- local conventions and exceptions to framework defaults

## Documentation-first behavior
- Read existing docs and knowledge first.
- Confirm important behavior in source code before concluding.
- Save reusable findings back to the knowledge base after meaningful work.

## Suggested repository notes to customize
Replace this section with local details:
- project type:
- backend framework:
- frontend framework:
- key entry points:
- routing file(s):
- build commands:
- important docs paths:
- theme/style paths:
- data/config paths:
