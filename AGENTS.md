# MailPoet – Agent Guidelines

MailPoet is a WordPress email marketing plugin (PHP 7.4+, Doctrine ORM, React 18 + TypeScript, pnpm monorepo). The free plugin lives in `mailpoet/`, shared JS packages in `packages/js/`.

The premium plugin is a **separate git repository** cloned into `mailpoet-premium/` (gitignored here). It has its own `AGENTS.md`, branches, commits and PRs. A change spanning both plugins needs a branch and PR in each repo, released together. Run `git` from the directory you mean to commit in.

## Commands

| Task                                    | Command                                                         |
| --------------------------------------- | --------------------------------------------------------------- |
| Start / stop dev site                   | `pnpm env:start` / `pnpm env:stop`                              |
| All lint checks                         | `pnpm lint` (`lint:php`, `lint:phpstan`, `lint:js`, `lint:css`) |
| Format                                  | `pnpm format`                                                   |
| Everything CI checks without a database | `pnpm qa`                                                       |
| Tests                                   | `pnpm test:php`, `pnpm test:js`, `pnpm test:e2e`                |

- Use the Node version in `.nvmrc` (`nvm use`).
- `pnpm bootstrap` sets up the repo. `pnpm setup` is a pnpm built-in, not ours.
- The dev site runs on wp-env: WordPress at http://localhost:8888 (`admin` / `password`), Mailpit at http://localhost:8082.
- Run `pnpm compile` after JS/CSS changes before testing in the browser.
- Migrations and templates need a live WordPress, so run them with `pnpm migrations:*` / `pnpm templates`, not `./do` on the host.
- `pnpm qa` runs `lint` (with PHPStan, so it is slow), the Prettier check and the JS tests. CI also runs the PHP test suites, PHP 7.4 lint and Semgrep.
- `test:php` (unit) and `test:js` run on the host. `test:e2e` (acceptance) and `test:integration` run in the separate `tests_env/` Docker stack. See the `running-tests` skill.
- For premium changes, also run `pnpm qa` from `mailpoet-premium/`.
- `.claude/settings.json` lets Claude Code run the env, lint, format, qa, test and build scripts without asking.

## Git hooks

On commit, Husky runs lint-staged on staged files. To turn checks off, set these in `mailpoet/.env` (gitignored): `MP_GIT_HOOKS_ENABLE=false` turns off all hooks; `MP_GIT_HOOKS_ESLINT`, `MP_GIT_HOOKS_STYLELINT`, `MP_GIT_HOOKS_PHPLINT`, `MP_GIT_HOOKS_CODE_SNIFFER` and `MP_GIT_HOOKS_PHPSTAN` turn off one check each. Hooks only see staged files, so still run `pnpm qa` before pushing. Do not use `--no-verify`.

`MP_GIT_HOOKS_INSTALL_JS=true` and `MP_GIT_HOOKS_INSTALL_PHP=true` reinstall dependencies after a checkout, merge or rebase that changes a lockfile. Both are off by default.

## Architecture

Paths are relative to `mailpoet/`.

- `lib/` – PHP, namespace `MailPoet\`. `Config/Initializer.php` boots the plugin; services are registered in `DI/ContainerConfigurator.php`.
- `lib/Entities/` – Doctrine entities. Migrations live in `lib/Migrations/Db/` and `lib/Migrations/App/` (`pnpm migrations:new db|app`).
- `lib/Automation/` – the automation engine. `lib/EmailEditor/` – the block email editor integration.
- `assets/js/src/` – admin and public frontend, compiled to `assets/dist/`. `views/` – Twig templates.
- `tests/` – `unit/`, `integration/`, `acceptance/`, `javascript/`, `performance/`; data factories in `tests/DataFactories/`.

## Settings page

The Settings page (`assets/js/src/settings/`) is moving to one page of sections and collapsible cards behind the `settings_one_page` feature flag; the tabbed page is still the default. See “Settings page” in the root `README.md` for the structure.

- Settings are DataForm fields declared in `one-page/form/sections/`. Put a new setting in the card where users would look for it, grouped by task, not by how technical it is. Use Advanced only for settings most sites never change.
- Build fields with the helpers in `one-page/form/fields.ts`; validate with field rules, not `setErrorFlag()`.
- While the flag exists, add it to the matching tab component in `pages/` too.
- A new card needs an id in `one-page/navigation.ts` (`CARD_IDS`), a description, and a `Status` or `Value` when its value helps at a glance. Link to settings with `admin.php?page=mailpoet-settings#/<card-id>`, not old tab names.

## Code rules

Paths are relative to `mailpoet/`.

- PHP must stay compatible with PHP 7.4. Two-space indentation.
- Call WordPress functions through `MailPoet\WP\Functions` (`$this->wp->…`), never directly, so code stays mockable. PHPStan enforces this in `lib/`; translation, escaping and sanitizing functions stay direct.
- Get services from the DI container (`lib/DI/`); don’t instantiate them directly.
- New frontend files are TypeScript; prefer named exports.
- Avoid regular expressions when string/array functions will do; if a regex is necessary, document it.
- Avoid `eslint-disable` / `phpcs:ignore`; when unavoidable, add a comment explaining why.
- Do not add features to the legacy Backbone newsletter editor (`assets/js/src/newsletter-editor/`); build on the block email editor.
- Feature flags live in `FeaturesController` (toggle at `/wp-admin/admin.php?page=mailpoet-experimental`).
- For queries over subscriber, sending or stats tables, see the `sql-performance` skill.

## Strings and names

- Reuse the names the UI already has. Before writing a string, check what MailPoet already calls that thing, and use the same word. Don’t add a new term for something that already has a name. If a change really needs a new term, ask first and name it in the PR’s Code review notes.
- Give translators context. When a string has a word with several meanings (issue, post, list, send…) or points outside the sentence (“this one”, “the next one”), add a `translators:` comment: `/* translators: … */` in PHP, `// translators: …` in JS. Use `_x()` only when one English word needs two different translations.
- In JS, put the comment inside the expression, on its own line directly above `__(` (after `return (` or `const x =`, or inside the `{}` of a JSX child or prop). A comment above a `return`, a `const` or a JSX prop is lost, because the `.pot` is built from the minified bundle.
- Tick the PR template’s translations checkbox only after checking every new or changed string against these rules. It means you checked, not that the PR has strings.

## Backward compatibility

A change to an externally exposed surface must state its BC impact in the PR description. If you cannot establish the impact, stop and flag it.

That surface is:

- the public API `MailPoet\API\MP\v1\API` (`mailpoet/lib/API/MP/`) – not the internal JSON API in `mailpoet/lib/API/JSON/`;
- `mailpoet_*` actions and filters – renaming, dropping, or changing or reordering their arguments is a break; retire them with `do_action_deprecated()` / `apply_filters_deprecated()`;
- REST routes under `MailPoet\API\REST\`, including request/response shapes and auth expectations;
- classes documented as extension points, and the `window.MailPoet` JS object.

Internal `public` classes (e.g. `MailPoet\Services\Bridge`) are not third-party contracts, but Premium calls some of them, so keep such changes in lockstep with Premium.

- Prefer the additive path: a new optional method, an appended hook argument, a new symbol plus deprecation.
- Never add or remove a required method on an interface outside code can implement.
- Deprecate, don’t rename or remove: keep the old symbol working next to the new one.
- Don’t implement or type-hint WooCommerce `Internal\` classes; if unavoidable, guard with `class_exists()` / `interface_exists()` / `method_exists()`. (A required method added to core’s internal `FeedInterface` once fataled older Stripe Gateway versions.)
- Guard reads of globals and `WC()` state that may not exist in cron, CLI or REST requests.
- Say whether site-state changes work on multisite. Derive paths and URLs (`plugins_url()`, `wp_upload_dir()`), never concatenate them.

## Abilities

`AbilitiesRegistrar` (`mailpoet/lib/Abilities/`) registers the abilities that AI agents use. Agents, MCP clients and the WordPress.com list of reviewed abilities depend on an ability’s name, input schema, annotations and error codes. Change them for an existing ability only when the task asks for it, and state the BC impact in the PR.

- Add a new input as optional, with a default that keeps the current behavior. Add output fields; don’t rename or remove them.
- Name error codes `mailpoet_<reason>`.
- Keep the description at most 500 characters. MCP clients load every description into the model’s context.
- Use `getReadOnlyMeta()` for an ability that does not write, and `getWriteMeta()` for one that does. Pass `true` to `getWriteMeta()` when a call can overwrite or delete existing data.

## WordPress.org guidelines

Free MailPoet is hosted on WordPress.org, so [guideline 8](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/#8-plugins-may-not-send-executable-code-via-third-party-systems) applies: the free plugin must never download, install, activate, or update another plugin, MailPoet Premium included. We broke this twice (2020, and 2022–23 with the upsell modal). Forbidden in `mailpoet/`:

- `Plugin_Upgrader` or any other `WP_Upgrader` that installs or updates a plugin (`Language_Pack_Upgrader` for MailPoet’s own translations is fine);
- `activate_plugin()` or `activate_plugins()` on another plugin, or writing the `active_plugins` option;
- adding other plugins to WordPress’s update list or plugin information: `pre_set_site_transient_update_plugins`, `plugins_api`, `update_plugins_{hostname}` and similar hooks;
- copying, unzipping or linking files into the plugins folder;
- installing or activating a plugin from JS through WordPress’s `/wp/v2/plugins` REST endpoint or `wp.updates`.

Allowed: upsells, a download the user saves in the browser, a link to WordPress’s own activate action, version checks and notices. If a request needs one of the forbidden actions, say so and propose the allowed flow. MailPoet Premium updates itself. `lib/Config/Updater.php` and the `plugins_api` filter in `lib/Config/Installer.php` still offer Premium updates until the release of 26 January 2027 removes them; don’t extend them.

PHPStan (`mailpoet.pluginInstall`, in `lib/`) and ESLint (`mailpoet/no-plugin-installs`, in `assets/js/src/`) enforce this. They don’t check other folders (such as `mailpoet.php`, `views/` and `packages/js/`), a path held in a variable or a hook name built at runtime, so reviewers still check. Don’t suppress either rule or the Semgrep `arbitrary-plugin-install` warning, and don’t add a baseline entry or an exception for it; change the design instead.

## Verify in the context the feature runs in

WordPress loads differently per request type (front end, wp-admin, REST, AJAX, cron, WP-CLI), and plugins skip work in some of them – WooCommerce 11.1+ does not register its blocks on cron or AJAX requests. Emails are rendered and sent from cron; checkout hooks run in front-end or Store API requests.

Verify through the real flow when you can, letting WP-Cron or Action Scheduler process the work through a web request. If you use WP-CLI to save time, match the real context (e.g. `wp --exec='define("DOING_CRON", true);' eval-file ...` for cron code) and report which context you tested. “Works in the editor preview” or “works in WP-CLI” is a partial check, not proof.

## Dependencies

- PHP packages may need prefixer configuration, so ask before adding Composer or npm dependencies.
- All pnpm settings, including `overrides`, live in `pnpm-workspace.yaml`. pnpm 11 ignores a `pnpm` field in `package.json` and reads only registry and auth settings from `.npmrc`.
- For `pnpm audit` fixes, prefer a lockfile bump (`pnpm -r update <pkg>`); add an override only when a parent’s range excludes the patched version. Removing an override does not move a locked version that still satisfies its parents; pair the removal with the update command.

## Gotchas

- Running `./do test:integration` or `./do test:acceptance` without `--skip-deps` can wipe `mailpoet/vendor-prefixed/`. The `pnpm test:*` wrappers pass it; recover with `pnpm bootstrap`.
- Run Prettier on the host, never through Docker’s `./do run`: Docker can resolve a different Prettier version than CI’s 2.6.2. See the `code-quality` skill.
- `pnpm wp` is `wp-env run cli wp`, which can swallow WP-CLI flags. Use `pnpm exec wp-env run cli -- wp …` when passing flags.

## Git and pull requests

Branch from `trunk`; never commit to it. Start branches with the `starting-branch` skill. Open PRs with the `creating-pull-requests` skill; never run `gh pr create` directly. PRs follow `.github/pull_request_template.md`; write `_N/A_` in sections that don’t apply. User-facing changes need a changelog file: `pnpm changelog:add --type=<type> --description=<description>` (see `writing-changelog`). Development-only changes (CI, linting, tests, dev dependencies, docs) get one with `--type=Dev`, which the release notes leave out. Don’t put experimental features in the public changelog: skip the entry, or use `--type=Dev` when other developers should see the change.

- Commit subject: imperative, max 50 characters, no trailing period. Body lines max 72 characters. Include the Linear issue ID.
- Open PRs ready for review. Open a draft only when asked.

## Skills

Skills live in `.ai/skills/` (`.claude/skills` links there). Claude Code loads them as skills. Other agents read `.ai/skills/<name>/SKILL.md` when the task matches. After reading one, also apply `~/.ai/skills/<name>-personal/SKILL.md` if it exists; it wins on conflict.

- `starting-branch` – name and create a branch from `trunk` for a Linear issue.
- `creating-pull-requests` – run QA, add the changelog, push and open a PR from the template.
- `code-quality` – lint, format and `qa` commands, single-file fixes, hook switches, what CI runs.
- `running-tests` – run a suite, one file or one test, on the host or in Docker.
- `writing-tests` – decide whether a change needs a test, pick the suite, write it and prove it catches a regression.
- `debugging-failed-tests` – investigate a failing GitHub Actions job or a local run.
- `reviewing-code` – review a PR or local changes against these rules.
- `writing-changelog` – write the changelog file for a user-facing or development-only change.
- `beta-compat-test` – test the released plugin against a WordPress or WooCommerce beta/RC.
- `sql-performance` – keep queries fast on large subscriber and stats tables.
- `sql-collation-safety` – avoid collation errors in cross-table text comparisons.

## Boundaries

- **Always:** run `pnpm qa` and the tests for the code you touched before pushing; sanitize input and escape output; follow the PR template; validate input; keep PHP 7.4 compatible; use the `mailpoet` text domain (`mailpoet-premium` in Premium).
- **Ask first:** new Composer or npm dependencies; a new user-facing term; CI workflow changes; changes to a surface listed under Backward compatibility; changes to `.wp-env.json`, `tests_env/` or the DB schema.
- **Never:** commit to `trunk`; commit `.env`, secrets or API keys; edit generated or vendored files (`vendor/`, `vendor-prefixed/`, `lib-3rd-party/`, `generated/`, `assets/dist/`); skip hooks with `--no-verify`; make free MailPoet install, activate or update another plugin (see WordPress.org guidelines).
