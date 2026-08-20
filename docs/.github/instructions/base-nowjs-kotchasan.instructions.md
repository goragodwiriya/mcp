---
applyTo: '**'
---
# Base instructions for Now.js + Kotchasan + GCMS projects

## Stack assumptions

This stack has 4 tiers. Each tier is separate and reusable:

| Tier | Scope in KB | Language | What it is |
|------|-------------|----------|------------|
| **Kotchasan** | `framework:Kotchasan` | PHP | PHP MVC framework — routing, controller, model, query builder, validation, template |
| **Now.js** | `framework:Now.js` | JavaScript | Frontend JS framework — managers, components, `data-*` directives, CSS, build |
| **GCMS** | `project:GCMS` | PHP + JS | CMS platform built on Kotchasan + Now.js — module structure, admin controllers, view patterns, JSON-LD |
| **Project** | `project:<repo-name>` | PHP + JS | Repo-specific modules, themes, integrations, and custom additions on top of GCMS |

Rules:
- Kotchasan and Now.js knowledge is pure framework — no GCMS concepts belong here
- GCMS knowledge is shared across **all** GCMS-based repos — store here if the pattern applies to any GCMS project, not just one repo
- Project knowledge is repo-specific only — unique modules, local integrations, theme choices
- Treat this file as reusable base guidance across projects on this stack
- Keep repo-specific paths, modules, themes, and integrations in the local repo instruction file

## Documentation-first workflow
- Read available documentation and stored knowledge sources first before making assumptions.
- Validate important behavior against the real source code before concluding.
- If documentation and source code differ, trust the source code.
- When a mismatch is found, update the documentation and the knowledge base/project memory so future work stays aligned.
- In repositories on this stack, prefer retrieving canonical knowledge from the local `personal-kb` MCP before designing new backend or frontend patterns.

## personal-kb MCP workflow

### Retrieval order (follow this sequence every time)

0. `project_bootstrap(<current-repo>)` or `handoff_get(<current-repo>)` — continuity and active handoff first
1. `project_recall(<current-repo>)` — repo-specific context and memory
2. `knowledge_search` with `scope_type=project, scope_name=GCMS` — CMS platform patterns (module structure, admin controllers, view/model patterns)
3. `knowledge_search` with `scope_type=framework, scope_name=Kotchasan` — PHP framework patterns
4. `knowledge_search` with `scope_type=framework, scope_name=Now.js` — frontend patterns
5. `knowledge_search` with `scope_type=operations` — build, deploy, debug runbooks

## Session continuity (personal-kb MCP)

Use MCP as the cross-session source of truth — not chat transcripts alone.

### Start of session
- Call `project_bootstrap(project=<current-repo>)` before implementing anything.
- If continuing unfinished work, call `handoff_get(project=<current-repo>)` and follow **Next steps** first.

### End of session (incomplete work)
- After coding or using `code_*` / `file_*` tools, call `handoff_save` with at least: `goal`, `done`, `next_steps`.
- Include `branch` and `tests` status when relevant.

### Work complete
- Call `handoff_clear(project=<current-repo>)` so the next session does not resume stale tasks.

### Quick start for a new repository
- Run `project_activate(repo_path=<absolute-path>, apply=true)` once to generate editor rules (`AGENTS.md`, `.github/instructions/`) and bootstrap project memory automatically.

### `mcp_personal-kb_knowledge_search` and `mcp_personal-kb_project_recall`
You **MUST** always use these tools when:
- Starting any new task or feature implementation — retrieve project context first
- Before making architectural, routing, CSS, or template decisions
- Before creating new components, managers, modules, or backend patterns
- When debugging issues — check for previous solutions in KB
- Working with an unfamiliar part of the codebase

### `mcp_personal-kb_knowledge_add` and `mcp_personal-kb_project_remember`
You **MUST** always use these tools when:
- Discovering new patterns, conventions, or architectural decisions from the codebase
- Solving a bug or error that took research to find — save the solution
- Completing any significant implementation task
- Standardizing a recurring pattern that should apply across future work
- Finding that existing knowledge is outdated or incorrect — update it with `mcp_personal-kb_knowledge_update`

## Knowledge capture
- Save reusable implementation knowledge whenever discovered.
- Before storing, decide which tier the knowledge belongs to — use the table above.
- Kotchasan patterns (pure PHP framework): `scope_type=framework, scope_name=Kotchasan`
- Now.js patterns (pure JS framework): `scope_type=framework, scope_name=Now.js`
- GCMS patterns (module structure, MVC wiring, admin controller roles, view/model patterns, gotchas that apply across all GCMS repos): `scope_type=project, scope_name=GCMS`
- Repo-specific (local module, theme, integration unique to this repo): `scope_type=project, scope_name=<repo-name>`
- Do not store GCMS-layer patterns under a specific project name — they should be reusable across all GCMS-based repos

## Kotchasan guidance
- Kotchasan is the pure PHP framework layer — routing, request/response, controller base classes, model/query builder, validation, and template rendering.
- Prefer Kotchasan documentation as the primary conceptual reference for backend/framework behavior, then confirm against the actual source code when behavior matters.
- Follow Kotchasan MVC conventions consistently: controller, model, view, routing, request/response, validation, and database/query builder usage should align with framework patterns.
- When implementing backend features, prefer existing Kotchasan abstractions and helpers before introducing custom infrastructure.
- Retrieve `Kotchasan` canonical knowledge from `personal-kb` before changing routing, controllers, models, validation, or form-save flows.

## GCMS guidance
- GCMS is the CMS platform layer that wires Kotchasan and Now.js together into a multi-module CMS.
- GCMS-specific patterns (module folder structure, admin controller roles, frontend routing convention, model patterns, view/template wiring, JSON-LD, breadcrumb) are stored under `project:GCMS` in the KB.
- Always retrieve `project:GCMS` knowledge before creating a new module or changing module structure, admin controller logic, or frontend routing.
- `Gcms\Controller`, `Gcms\Api`, `Gcms\Table` are the admin controller base classes — use the correct base class for each role (see KB).
- Module namespace convention: `<Module>\<Subfolder>\Controller` / `Model` / `View` — never cross-reference another module's namespace.
- `Model::get()` returns `null` when not found — always check `!== null`, never `!== false`.

## Now.js frontend guidance
- Prefer imported technical docs in English first for framework semantics and API behavior; use localized docs as supplementary context.
- Verify significant frontend behavior against the real source code in `Now/` when needed.
- Prefer existing Now.js managers, `data-*` conventions, and component patterns before introducing custom JavaScript patterns.
- Retrieve `Now.js` canonical knowledge from `personal-kb` before creating new components, managers, API integrations, or frontend state patterns.

## Now.js CSS framework guidance
- Prefer the built-in Now.js CSS framework before creating new custom CSS.
- Use the framework CSS entry point and existing framework layers instead of bypassing them with ad hoc styles.
- Treat `variables.css` as the design-token source of truth for colors, spacing, typography, radii, shadows, z-index, and component variables.
- Prefer variable-based theming over hard-coded colors.
- Use existing layout utilities, shared utility classes, and component styles before adding new CSS.
- Prefer existing `icon-*` classes from the framework icon set instead of introducing new icon libraries, unless a project explicitly requires it.
- Keep generic reusable utilities in framework-level CSS. Keep project/theme presentation in theme-specific CSS.

## Editing guidance
- Prefer existing framework conventions over inventing parallel abstractions.
- When creating new pages or modules, start from established patterns already present in the stack.
- If you discover a recurring pattern that should be standardized, capture it in project knowledge.
