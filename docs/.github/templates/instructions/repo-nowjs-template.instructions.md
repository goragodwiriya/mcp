---
applyTo: '**'
---
# Repo-specific instructions template for nowjs-* projects

## Inheritance
- Use `.github/instructions/base-nowjs-kotchasan.instructions.md` as the base guidance.
- Keep only repository-specific additions in this file.

## Big picture architecture
- Frontend shell entry:
- Backend entry points:
- Default controllers:
- Routing file:
- Core framework directories:
- Feature module directories:
- Frontend framework and app code directories:

## Key workflows (JS build)
- Build system and target selection:
- Entry points:
- Output bundles:
- Scripts in package.json:

## Build, run, test, and debug commands
- Build commands:
- Run commands:
- Test strategy:
- Debug switches:

## Routing and request handling conventions
- URL mapping rules:
- API route pattern:
- Module namespace and folder conventions:

## Data and config locations
- Runtime data:
- Settings:
- Language files:
- Theme/template:
- Logging and debug controls:

## External integrations
- Messaging/notifications:
- Third-party services:

## Repository-specific knowledge sources
- Backend docs path:
- Frontend docs path:
- Source-of-truth directories:

## MCP workflow for <repo-name>
- Start session: `project_bootstrap(project=<repo-name>)` or `handoff_get(project=<repo-name>)`
- End incomplete work: `handoff_save` with `goal`, `done`, `next_steps`
- Work complete: `handoff_clear(project=<repo-name>)`
- First-time setup: `project_activate(repo_path=<absolute-path>, apply=true)`
- Project recall scope:
- Framework recall scope:
- Knowledge capture rules:

## Repository-specific frontend styling guidance
- Framework-level CSS location:
- Theme-level CSS location:
- Reuse-first styling rule:

## Editing guidance
- Routing/module rename safety:
- Build-target alignment rule:
- Template and UI convention rule:
