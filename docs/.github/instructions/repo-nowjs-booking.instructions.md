---
applyTo: '**'
---
# Repo-specific instructions for nowjs-booking

## Inheritance
- Use `.github/instructions/base-nowjs-kotchasan.instructions.md` as the base guidance for Now.js + Kotchasan projects.
- This file contains repo-specific additions and overrides for `nowjs-booking`.

## Big picture architecture
- Frontend shell is `index.html`, which loads built Now.js assets from `Now/dist/`, project styles from `css/styles.css`, app routing from `js/main.js`, and module UI code.
- Backend PHP entry points are `api.php`, `export.php`, and `line/webhook.php`, each of which includes `load.php` and boots `Kotchasan::createWebApplication('Gcms\Config')`.
- `export.php` sets `Index\Export\Controller` as the default controller for download/export requests, and `line/webhook.php` sets `Index\Linewebhook\Controller` for Messaging API callbacks.
- There is no root `index.php` entry point in this repository, so web-entry changes should be treated as frontend-shell or router work centered on `index.html` and `js/main.js`.
- Core framework lives in `Kotchasan/` with routing in `Kotchasan/Router.php`.
- GCMS app configuration and app-specific classes live in `Gcms/`.
- Feature modules are organized under `modules/` such as `modules/car`, `modules/download`, `modules/export`, and `modules/index`.
- Frontend framework assets are in `Now/`; app-level UI code also exists in `js/`.

## Key workflows (JS build)
- JS builds are Vite-based and target-specific via `BUILD_TARGET` in `vite.config.js`.
- Entry points are `Now/core-entry.js`, `Now/entry-table.js`, `Now/entry-graph.js`, `Now/entry-serviceworker.js`, `Now/entry-queue.js`, `Now/entry-eventcalendar.js`, `Now/entry-product.js`, `Now/entry-checkout.js`, `js/components/editor/entry-editor.js`, `Now/entry-formbuilder.js`, and `Now/entry-syntaxhighlighter.js`.
- Output bundles go to `Now/dist/` with names such as `now.core.min.js`, `now.table.min.js`, and `richtext-editor.min.js`.
- Scripts in `package.json`:
  - `npm run dev` for the Vite dev server.
  - `npm run build` for the full asset build.
  - `npm run build:<target>` for individual bundles.

## Build, run, test, and debug commands
- Build frontend assets with `npm run build` or a focused target such as `npm run build:core`, `npm run build:table`, `npm run build:graph`, `npm run build:serviceworker`, `npm run build:queue`, `npm run build:eventcalendar`, `npm run build:editor`, `npm run build:formbuilder`, `npm run build:syntaxhighlighter`, `npm run build:product`, or `npm run build:checkout`.
- Use `npm run dev` for Vite-based frontend work and `npm run watch:formbuilder` when iterating only on the formbuilder bundle.
- Run the application from the local PHP web stack that serves this workspace root. The browser shell is `index.html`, API requests enter through `api.php`, exports through `export.php`, and LINE callbacks through `line/webhook.php`.
- No dedicated automated test runner or test configuration is currently present in this repository. Prefer targeted smoke testing plus `php -l` on changed PHP files.
- `vite.config.js` keeps sourcemaps enabled for built JS bundles. PHP debug verbosity is controlled by `DEBUG` in `load.php`; treat `DEBUG = 2` as development-only behavior.

## Routing and request handling conventions
- URL patterns are mapped in `Kotchasan/Router.php` using regex rules for module/controller/model dispatch.
- API routes match `/api/<module>/<method>/<action>` and dispatch through `Kotchasan\ApiController`.
- `line/webhook.php` sets `Index\Linewebhook\Controller` as the default controller for Messaging API webhooks.
- Module classes should continue to follow router-compatible namespace and folder conventions.

## Data and config locations
- Runtime data and cached content live in `datas/`.
- System settings are in `settings/` and language files are in `language/`.
- Theme and template files live in `templates/` and project presentation styles live in `css/styles.css`.
- Debug and logging behavior is controlled in `load.php`.

## External integrations
- Messaging integrations are configured in `Gcms/Config.php` and handled by `Gcms/Line.php`, `Gcms/Telegram.php`, `Gcms/Sms.php`, and the `line/` webhook entry points.

## Repository-specific knowledge sources
- For backend/framework questions about Kotchasan, prefer `/mnt/Server/htdocs/Kotchasan.docs/docs` first, then confirm against the source in `Kotchasan/`.
- For frontend questions, prefer `docs/en` first for technical semantics, use `docs/th` as supporting context, and verify behavior against the source in `Now/` and `js/` when needed.
- Use the local `personal-kb` MCP as the first reusable knowledge source for `nowjs-booking`, `Kotchasan`, and `Now.js`.

## MCP workflow for nowjs-booking
- Start session: `project_bootstrap(project=nowjs-booking)` or `handoff_get(project=nowjs-booking)`
- End incomplete work: `handoff_save` with `goal`, `done`, `next_steps`
- Work complete: `handoff_clear(project=nowjs-booking)`
- Retrieve `scope_type=project` knowledge for `nowjs-booking` first when working on repo-specific behavior.
- Retrieve `scope_type=framework, scope_name=Kotchasan` for backend, routing, model, and controller work.
- Retrieve `scope_type=framework, scope_name=Now.js` for frontend, component, CSS, and build work.
- Store reusable findings that apply across repositories back into framework knowledge instead of keeping them only as repo-specific notes.

## Repository-specific frontend styling guidance
- Keep generic reusable framework-level utilities in `Now/css/`.
- Keep project/theme-specific presentation in `css/styles.css` and template-specific markup.
- When adding UI in this repo, start from existing Now.js classes and patterns before introducing custom CSS or JavaScript.

## Editing guidance
- When changing routing or module locations, keep router-compatible class names and folder paths aligned with `Kotchasan/Router.php`.
- Keep JS changes aligned with the correct Vite entry file and build target.
- When editing templates, prefer existing Now.js CSS classes and `data-*` conventions already used in `Now/` and current templates.