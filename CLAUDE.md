# PolyTrans - Claude AI Instructions

This file contains instructions for Claude AI when working on the PolyTrans plugin.

## Project Overview

PolyTrans is a WordPress plugin for AI-powered multilingual translation management. It supports multiple AI providers (OpenAI, Claude, Gemini) and features translation scheduling, workflow automation, and review processes. Google Translate support is available behind the `POLYTRANS_ENABLE_GOOGLE` feature flag (default: false).

## Naming after the WordPress.org rename

The plugin is published as **TreeTank Translation Workflows**, slug and text domain
`treetank-trans`. WordPress.org rejected the old name and slug over the registered
POLYTRANS mark and an existing plugin with a near-identical name.

What carries the new name: the display name, the slug, the directory, the main file
`treetank-trans.php`, the text domain (1306 call sites — `phpcs.xml` pins it, so the
two can only change together), the files in `languages/`, every string a user reads,
log message prefixes, and the CI paths and archive names.

What deliberately keeps `polytrans`, because renaming it would discard existing
installations' data or break integrations:

| Thing | Why |
|---|---|
| Tables, options, post meta `_polytrans_*` | Renaming = data loss |
| `PolyTrans\` namespace, `PolyTrans_*` legacy class names | Internal, PSR-4 |
| `POLYTRANS_*` constants, `POLYTRANS_VERSION` | Internal; CI reads the version by this name |
| `wp_ajax_polytrans_*` actions | External integrations |
| REST namespace `polytrans/v1` | Public API |
| Admin menu slugs (`admin.php?page=polytrans`) | Bookmarked URLs |
| HTTP User-Agent strings, `X-Polytrans-BG` | Protocol; may be on a site's WAF allow-list |
| `polytrans-dev` compose service, `polytrans-*` script/style handles | Local labels |
| GitHub mirror URLs in `.gitlab-ci.yml` | Repository not renamed yet |

The `build` job also produces `polytrans.zip` (registry package `polytrans`): the same
tree with the main file renamed to `polytrans/polytrans.php` and `Plugin Name: PolyTrans`.
It is for our own sites, which have `polytrans/polytrans.php` active — a different
directory or main file would deactivate the plugin on update. Nothing at runtime may
depend on the main file's name.

The second name lives only in the `INTERNAL_PACKAGE_NAME` variable of that job. Code
never spells a product name: it calls `Core\PluginInfo::name()`, which reads the
`Plugin Name:` header the build rewrites. The admin menu is a neutral "Translations",
and help texts point to "Translations → …", so neither needs to know the brand.

**Never run a bare `sed s/polytrans/treetank-trans/g`.** It would rewrite table names,
option keys and meta keys. The text domain pattern needs its context: `'polytrans')`.
`AjaxRegistrationTest` passing unchanged is the evidence that a sed stayed in scope.

`TREETANK_TRANS_ALLOW_UNAUTHENTICATED_ENDPOINTS` is the documented constant;
`POLYTRANS_ALLOW_UNAUTHENTICATED_ENDPOINTS` still works, with no removal date, because
it lives in a `wp-config.php` the plugin must never write to.

## Key Directories

```
polytrans/
├── assets/                 # JS/CSS assets
│   ├── js/scheduler/       # Translation scheduler UI
│   ├── js/settings/        # Settings page JS
│   └── css/                # Stylesheets
├── includes/               # PHP classes
│   ├── Core/               # Core functionality
│   ├── Scheduler/          # Translation scheduling
│   ├── Providers/          # AI provider integrations
│   ├── PostProcessing/     # Workflow steps
│   └── Menu/               # Admin menus
├── templates/              # Twig templates
├── docs/                   # Documentation
│   └── RELEASE.md          # Release process (IMPORTANT!)
└── tests/                  # PHPUnit/Pest tests
```

## Release Process - CRITICAL

**When deploying/releasing a new version, ALWAYS follow these steps IN ORDER:**

### Before Creating a Tag

1. **Update CHANGELOG.md** - Add new version section with all changes:
   ```markdown
   ## [X.Y.Z] - YYYY-MM-DD

   ### Added
   - New features

   ### Changed
   - Changes

   ### Fixed
   - Bug fixes
   ```

   Use `git log vPREVIOUS..HEAD --oneline` to see commits since last tag.

2. **Update version in THREE places** — two in `treetank-trans.php`:
   ```php
   * Version: X.Y.Z
   ```
   ```php
   define('POLYTRANS_VERSION', 'X.Y.Z');
   ```
   and one in `readme.txt`, which is what the WordPress.org directory serves:
   ```
   Stable tag: X.Y.Z
   ```
   The `build` job compares all three against the tag and against the `CHANGELOG.md`
   section, and fails the pipeline on a mismatch — but only after the tag is pushed.

3. **Commit and push**:
   ```bash
   git add -A
   git commit -m "chore: Release version X.Y.Z"
   git push origin main
   ```

4. **Create and push tag**:
   ```bash
   git tag -a vX.Y.Z -m "Release version X.Y.Z"
   git push origin vX.Y.Z
   ```

### After Pushing Tag

GitLab CI will automatically:
- Build the plugin ZIP
- Create a GitLab Release with changelog
- Attach download links

### If Something Went Wrong

**Never delete, move or re-push a tag.** `v*` tags are protected on GitLab, so a
push that deletes one is refused anyway ("You can only delete protected tags using the
web interface"), and a version number someone may already have seen must not change
meaning. When a tagged release goes wrong — wrong version, missing changelog, a failed
pipeline — fix it on `main` and cut the **next patch version**, even if the only change
is in CI or the docs.

The changelog describes what was actually released. A tag whose pipeline produced no
release has no section of its own: move its entries into the section of the version
that ships them, with one line naming the tags that were skipped, e.g.

```markdown
## [1.23.3] - 2026-10-15

Tags `v1.23.1` and `v1.23.2` exist but were never built; their changes ship here.
```

The `readme.txt` changelog follows the same rule.

## Git Remotes

- `origin` - GitLab (https://gitlab.com/treetank/polytrans) - PRIMARY for releases
- `github` - GitHub mirror (https://github.com/treetank-net/polytrans)

Always push releases to `origin` (GitLab).

GitLab CI mirrors successful `main` pipelines to GitHub using
`GITHUB_TREETANK_TOKEN`, scoped to the `treetank-net/polytrans` GitHub repo.

## Common Tasks

### Syncing to WordPress

Our sites run the plugin as `polytrans/polytrans.php`, so they never get the raw source
tree: a plain copy would bring `treetank-trans.php` instead and deactivate the plugin.
The sync scripts install the `polytrans.zip` shape (see "Naming after the WordPress.org
rename") into the targets listed in `trans-info/polytrans-sync-dirs.txt`:
```bash
cd /home/jm/projects/trans-info
./sync-polytrans-manual.sh 1.24.1   # a released package from the registry (default: latest)
./sync-polytrans-manual.sh --local  # built from this working tree, same shape
./sync-polytrans-watch.sh           # local mode, re-synced on every change
```
Add `--dry-run` to see what would change. To build a package by hand (a hotfix that
cannot wait for the pipeline), start from `git archive vX.Y.Z` and run
`composer install --no-dev` against the archived `composer.lock`. Without the lock Composer
resolves the newest versions instead, and the vendor differs from the tested release. Deploy repos (`transinfo-wp-docker`,
`transinfo-wr-docker`) get release packages only; commit the plugin directory and tag
the repo to deploy to DEV.

### Running Tests

```bash
cd /home/jm/projects/trans-info/plugins/polytrans
composer test
```

Prefer Docker for Pest runs because local PHP may miss PHPUnit extensions such as `dom`/`php-xml`:

```bash
docker compose -f docker-compose.test.yml run --rm polytrans-test ./vendor/bin/pest tests/Unit/AssistantExecutorTest.php
docker compose -f docker-compose.test.yml run --rm polytrans-test composer test
```

Note: `AGENTS.md` is a symlink to `CLAUDE.md`; update either path and the shared instruction file changes.

### Coding-standard gates

CI has five blocking jobs: `unit-tests`, `php-syntax-check`, `phpcs`,
`plugin-check` and `activation-smoke`. They run on merge requests, `main` and version tags; the release
build explicitly needs all five to pass. The last three exist because the WordPress.org reviewer runs them, and
because fixes made for an earlier review silently regressed in code added later —
nothing was checking. `docs/development/plugin-check.md` has both commands and the
warnings that are expected.

Two things worth knowing before adding a `phpcs:ignore`:

- **It covers exactly one line.** Over a multi-line statement it suppresses nothing.
  Assign to a variable first, then annotate the one-line statement.
- **The sniff code has to be the one that actually fires.** `PreparedSQL.NotPrepared`
  and `PreparedSQL.InterpolatedNotPrepared` are different sniffs; naming the wrong one
  is the same as writing no annotation.

`phpcs.xml` deliberately carries **no** formatting or indentation rules — this codebase
uses spaces, `WordPress-Core` mandates tabs, and 35 251 of 35 661 findings used to be
"tabs must be used". `wp-coding-standards/wpcs` is pinned to `^3.1`; version 2.3 fatals
on PHP 8.3 and PHPCS reports that as "checking has been aborted" for every file.

Plugin Check runs PHPCS with its own `PluginCheck.Security.DirectDB` sniffs. A local
`WordPress.DB.*` ignore does not suppress `PluginCheck.Security.DirectDB.UnescapedDBParameter`;
use the exact Plugin Check sniff on the line containing `$wpdb->get_*()`/`query()`, and
only after verifying that the table/SQL fragment is trusted or allow-listed. The same
one-line rule applies to stacked `phpcs:ignore` comments: combine all codes on the
annotation immediately before the statement.

`dom`, `xml`, `xmlwriter`, `SimpleXML` and `xmlreader` mentioned by the Docker/PHPCS
instructions are test-tool extensions only. They are not PolyTrans runtime requirements
and are not bundled into the release ZIP; production Composer dependencies require PHP
8.1, not those extensions.

A workflow's `attribution_user` is credit only: revisions made by its writes carry
that author, nothing else. Whether kses applies follows `Core\ContentWriter` (the person
who last saved the original, only when nobody is logged in), never the attribution
user. `PostprocessingMenu::may_attribute_to()` still limits who can be named (yourself,
or a user you may `edit_user`), so nobody signs changes with someone else's name.

**The plugin never calls `wp_set_current_user()`.** It used to, for credit and for
kses, and that lent the other user's capabilities to the whole write (WordPress.org
review 2026-12: an editor could name an administrator). Everything WordPress derives
from the current user during a post write is supplied by `Core\WriteScope` instead:
kses, footnotes and block custom CSS filters (all three hook `set_current_user`),
revision `post_author`, and the pending-post slug rule in `wp_insert_post()`. A new
user-dependent effect goes there, not into a user switch. The smoke test fails on
stripped embeds, revisions credited to user 0 or a lost pending slug — verified by
turning `WriteScope` into a pass-through.

**Who may do what with workflows** (`PrivilegeBoundariesTest`, smoke `permissions.php`):
defining, testing, migrating or deleting a workflow is site configuration and needs
`manage_options`, the editor screen included. Running a saved workflow needs only
`edit_post` on every post it touches. A workflow's reach is limited regardless of who runs
it: `save_to_option` writes only options starting with
`WorkflowOutputProcessor::OPTION_PREFIX` (`polytrans_wf_`) and the test preview reads
only those; workflow variables carry no e-mail address, admin URL or plugin list. Until
1.28.3 an editor could save a workflow writing `default_role`. Job IDs the browser polls
with are random and bound to the user who started the job (`WorkflowManager::start_job()`),
never `uniqid()`.

TLS is never switched off in code (`TransportAndForeignDataTest`): provider APIs are
always verified (`Http\HttpClient`), loopbacks follow core's `https_local_ssl_verify`
(`Core\Loopback`), remote endpoints `polytrans_remote_sslverify` (`Core\RemoteEndpoint`).
Until 1.28.4 a `WP_ENV=prod` check left verification off on every ordinary site. Another
plugin's data is changed only through that plugin's API (Permalink Manager:
`save_single_uri()`), never by writing its option.

The plugin writes nothing into its own directory at runtime: Twig runs without a file
cache, and the smoke test fails on any file newer than activation under the plugin dir.
Schema checks run once per stored schema version, not on every `admin_init`.

Literal AJAX actions have one canonical owner. Compatibility methods may remain callable
for integrations, but must not register the same `wp_ajax_*` hook a second time. The
Architecture suite checks this invariant.

The shell runner reuses its checkout between jobs. Docker jobs must mount
`${CI_PROJECT_DIR}` read-only and copy work into the container or a job-scoped `/tmp`
staging directory; otherwise a root container can leave files that the next checkout
cannot remove. `CiWorkspacePermissionsTest` guards this invariant.

**The runners' disk is small and shared.** CI runs on two VPSes (74 GB each) that also host
production (registry, k3s, mail, TimeProtect); a full disk takes production down. Every job
must leave nothing behind:

- `docker run --rm` for one-off containers. Remove a named service container with
  `docker rm -fv` (the `-v` matters: `mysql:5.7` declares a volume, and plain `rm -f` left
  an anonymous ~212 MB volume after every job, 70 of them / 15 GB by 11.2026). The same
  goes for `dev.sh` and `tests/Smoke/activation-smoke.sh`.
- Clean up in `after_script` / a `trap ... EXIT`, so failed and cancelled jobs clean up too.
- No named volumes, no `docker build`/image tags or caches kept between jobs unless the
  job deliberately reuses them; job-scoped `/tmp/...-${CI_JOB_ID}` directories are removed
  at the end.
- When adding a job, check afterwards on the runner with `docker volume ls -f dangling=true`
  and `docker images` that it left nothing behind. A weekly/daily `docker-cleanup` timer (role
  `docker_cleanup` in treetank-ansible) is a safety net, not a substitute.

### Checking Version

```bash
grep -E "Version:|POLYTRANS_VERSION" treetank-trans.php
```

## Architecture Notes

- **PSR-4, always**: `composer.json` maps `PolyTrans\` → `includes/`, loaded via
  `includes/Bootstrap.php`. New code goes in a namespaced class under `includes/`.
  Do **not** add procedural functions to `treetank-trans.php` — it holds only the plugin
  header, constants and the WordPress lifecycle hooks.
- **Twig Templates**: All admin UI uses Twig templates in `templates/`
- **Provider System**: Pluggable AI providers via `PolyTrans_Provider_Registry`
- **Workflows**: Post-processing workflows in `includes/PostProcessing/`
- **Settings**: Stored in `polytrans_settings` WordPress option

### Database tables

Each table is owned by its class, which exposes `initialize()` / `create_table()`
using `dbDelta`, and is registered in `polytrans_activate()` in `treetank-trans.php`:

| Table | Owner |
|---|---|
| `polytrans_logs` | `Core\LogsManager` |
| `polytrans_workflows` | `PostProcessing\Managers\WorkflowStorageManager` |
| `polytrans_assistants` | `Assistants\AssistantManager` |
| `polytrans_usage` | `Core\UsageRecorder` |

Migrate with `dbDelta()` only — it adds columns and indexes and never drops. Do not
compare column types yourself: MySQL 8 reports `bigint unsigned` without the display
width, and `LogsManager` took that for corruption and dropped the table on every
reactivation (1.28.1). `ReviewGuidelinesTest` rejects `DROP TABLE` anywhere in the shipped code.

Prefer a lazy `initialize()` before the first write as well, so updating the plugin
without reactivating it does not silently drop data.

**Trap**: `polytrans_create_tables()` in `treetank-trans.php` is dead code — nothing
calls it. Adding table creation there has no effect.

### Extension hooks for add-ons

Add-ons with their own post types (e.g. `treetank-trans-assets`, banners and social
posts) plug in without patches — all documented in `docs/developer/HOOKS_AND_FILTERS.md`:
`polytrans_translation_settings` (per-translation assistant/path, applied in
`TranslationPathExecutor::execute()`; the saved option is untouched),
`polytrans_settings_tabs` + `polytrans_settings_save` (own tab in the settings form; the
add-on keeps its own option), `polytrans_register_data_providers` (workflow variables)
and `polytrans_workflow_change` (veto or trim a workflow write; used to keep hand-made
corrections). The output action `update_post_meta_object` writes a whole `meta` object,
for replies whose keys differ per post.

### Long-running admin actions

Anything that waits on a model must go through `Core\AsyncJobRunner`
(`dispatch()` → transient + loopback worker, then `poll()`), not one held-open AJAX
request. High reasoning effort runs for minutes, which outlives proxy and PHP
limits, and a dropped connection carries no error message. The worker also has a
shutdown handler, so a fatal becomes a reported failure.

Each menu registers its own `dispatch`/`poll` actions with its own nonce and adds a
`polytrans_async_job_execute` filter handling only its own job types, passing
everything else through. Existing users: workflow refinement, assistant tests.

### Model capabilities and cost

- `Core\ModelCapabilities` — which reasoning effort levels and temperature a
  `(model, endpoint)` pair accepts, plus `resolve_surface()` routing between
  OpenAI's `/chat/completions` and `/responses`. See
  `docs/developer/MODEL_CAPABILITIES.md`.
- `Core\ModelPricing` — per-token prices. **No provider publishes prices via its
  API** (verified); the catalogue comes from OpenRouter, cached in a transient.
  Downloading it is **opt-in** (`pricing_catalog_enabled`, Advanced settings, off by
  default — guideline 7). Off, calls are recorded unpriced unless the
  `polytrans_model_pricing` filter prices them; our sites must have it switched on.
  Reasoning tokens are inside the output count for OpenAI/Anthropic but separate
  for Gemini — billing them twice is the easy mistake.
- `Core\UsageRecorder` — writes a row to `polytrans_usage`, post meta on the
  translated post, and a per-language breakdown on the original. Costs are frozen
  at write time, since prices change.

`record()` is called from the places that know both the usage payload and the post
it belongs to:

| Call site | `activity` |
|---|---|
| `Core\TranslationPathExecutor` (per path step) | `translation` |
| `PostProcessing\WorkflowExecutor` (per step) | `workflow_step` |
| `Menu\AssistantsMenu` (test runs) | `assistant_test` |

To make a new AI call show up, return the provider's raw `usage` block — not a
single token total, which cannot be priced — alongside `provider` and `model`, and
let the caller that knows the post record it. `skip_post_meta` writes the row but
leaves post totals alone; use it for test runs, which cost money without producing
a post. Usage is recorded even when the step later fails, because a reply that
could not be parsed was still billed.

**Take the model from the API response, never from the configuration.** An assistant
usually configures no model and inherits the provider default, so the configured field
is an empty string — which `??` does not catch and no price list matches, making every
such call *unpriced*. The response also names the concrete dated build rather than the
alias that was sent, and that is what has a price. `AssistantExecutor::resolve_reported_model()`
is the chain: response → configured → `<provider>_model` setting.

**Relays: `target_language` is the language a call produced, `final_language` the one
the request was for.** They differ on an intermediate hop, and that difference *is* the
definition of a relayed call — there is no separate flag. The row also carries
`source_language`, `translation_path` (`pl>en>de`) and `path_step`, so a report can
present relays per market, per hop or per path without the recorder having chosen for
it. Post meta on the original buckets by `final_language`: the `pl→en` hop was spent
delivering German, and charging it to English credits a market nobody ordered.

Adding a column means raising `UsageRecorder::SCHEMA_VERSION` — `initialize()` re-runs
`dbDelta` and migrates without reactivation. An insert naming a column the table lacks
is dropped by wpdb with nothing but a database error, and **backfill any column a
report filters on**, or the entire history silently drops out of that view.

`UsageReport::$groupable` and `$group_expressions` are the only defence against a
column name arriving from a request: a group term cannot be a prepared value. Add
dimensions there, never at the call site.

`OpenAI\OpenAIProvider::translate()` duplicates the path logic and is effectively
unreachable — any configured assistant makes `$has_paths` true, routing through
`TranslationPathExecutor` instead — so it is deliberately not instrumented.

Reporting: `Core\UsageReport` (SQL aggregations), `Menu\UsageMenu` (dashboard) and
`Core\UsageMetaBox` (per-post panel, reads the meta so no query runs on an edit
screen). A group column cannot be a prepared value, so `UsageReport::by()` takes
only names from its allow-list — the dashboard passes request input into it.

### Cross-cutting single-entry-point classes

Six things in this plugin exist in exactly one place, each enforced by a test in
`tests/Architecture/`. They were consolidated during the WordPress.org review rounds,
because the scattered versions were what the reviewer kept finding.

| Concern | The one place | Guard |
|---|---|---|
| Writing to the PHP error log | `Core\Diagnostics::log()` — silent unless `WP_DEBUG` (and `WP_DEBUG_LOG`) | `NamingConventionsTest` |
| Writing on behalf of a person (kses for one write, revision author, pending slug) — the current user is **never** switched | `Core\WriteScope::run()` | `NamingConventionsTest` (no `wp_set_current_user`), smoke `translate.php` |
| Sanitising prompts and workflow payloads | `Core\InputSanitizer` + the callable form in `includes/Core/sanitizers.php` | `phpcs.xml`, `InputSanitizerTest` |
| Deciding whether unauthenticated endpoints are open | `Core\EndpointAuth` | `EndpointAuthTest` |
| The client address for the endpoints' IP allow-list (`REMOTE_ADDR` only, never forwarding headers) | `Core\IpAllowList` | `ReviewGuidelinesTest`, `IpAllowListTest` |
| A provider's API key in effect: the plugin's own, else the one WordPress 7.0+ keeps under Settings → Connectors (env → constant → option) | `Core\ProviderCredentials::key()` | `ProviderCredentialsTest` (Architecture + Unit), smoke on WP 7.x runs with the key only in Connectors |

`error_log()` outside `Diagnostics` fails a test; the sole exception is `Bootstrap.php`,
which reports a missing Composer autoloader and therefore cannot use an autoloaded class.

`sanitize_prompt_template()` and `sanitize_input_deep()` are **functions**, not just the
static methods behind them, and that is not stylistic: WPCS refuses to treat a call
reached through `::` as sanitisation, so a `customSanitizingFunctions` entry naming a
method never matches. Import them with `use function`. They are loaded by
`Bootstrap::init()` — **never** add the file to Composer's `autoload.files`: it guards
itself on `ABSPATH`, so a `files` entry kills every process that loads
`vendor/autoload.php` outside WordPress, the test suite included, with no output at all.

Anything sanitised this way still needs its `phpcs:ignore` line, and the reason must name
the sanitiser. Plugin Check's ruleset is fixed and cannot be given custom sanitisers, so
removing the annotation converts 0 findings into 56 warnings in the reviewer's report.

### What the reviewer rejects despite an annotation

`tests/Architecture/ReviewGuidelinesTest.php` holds the findings that a `phpcs:ignore` hid
from our own gates but not from the reviewer: no `curl_*()`/stream HTTP, no `$_COOKIE`, no
`echo $var;`, no `wp_add_inline_style()`, and `phpcs:ignore` may not name
`EscapeOutput.OutputNotEscaped`, `curl_*` or `cache_constraints___COOKIE` at all.

The `activation-smoke` CI job (`./dev.sh activation`, `docs/development/plugin-check.md`)
is the reviewer's manual test — fresh WordPress, `WP_DEBUG`, activate, open every screen.
Run it before every submission; `composer test` and Plugin Check cannot see `admin_init`.

### Background dispatch

`Core\BackgroundProcessor::spawn()` always uses a loopback HTTP request. It used to shell
out to the PHP binary with a bootstrap script that included `wp-load.php` — forbidden by
the guidelines, and broken in every release anyway, because that script was excluded from
the distribution ZIP, so any host with `exec()` enabled got a failed dispatch and no
fallback. Do not reintroduce an exec path.

Every request from the site to itself goes through `Core\Loopback::post()`
(`ReviewGuidelinesTest` rejects a `'blocking' => false` anywhere else). On a host that
cannot reach its public URL from inside — trans.info, a container behind a gateway —
a non-blocking loopback is dropped with **no error**, and translations stay "queued"
forever; 1.24.2 shipped that way because `exec()` had been hiding it. Such a site
defines `TREETANK_TRANS_LOOPBACK_URL` (trans.info: `http://127.0.0.1` in both deploy
repos' `wp-config.php`); the request keeps the public name in `Host`. The smoke variant
`SMOKE_UNREACHABLE_HOME=1` reproduces the host and checks a job actually ran.

Long-running admin work goes through `Core\AsyncJobRunner` instead (see below).

### Template escaping

Both Twig environments run with `autoescape => false`; escaping is explicit, via the
WordPress escaping filters registered on the environment (`|esc_html`, `|esc_attr`,
`|esc_url`, `|esc_textarea`). `tests/Architecture/TemplateEscapingTest.php` is the gate: it
requires every `{{ }}` to carry an escaping filter, be a literal, or call a function that
escapes itself. Turning `autoescape` on is a migration, not a flag flip — ~360 places
already escape and would double-escape.

Templates reach the screen only through `TemplateRenderer::display()`, which echoes
`wp_kses($html, AdminMarkup::allowed_html())` — the reviewer wants escaping at the echo,
not a `phpcs:ignore` saying the template escaped it. Never `echo TemplateRenderer::render()`
(`ReviewGuidelinesTest` fails). A template needing an element or attribute that is not in
`Core\AdminMarkup::allowed_html()`, or a CSS property not in `safe_style_css()`, loses it
silently; under `WP_DEBUG` `display()` logs `wp_kses stripped markup`, and the activation
smoke test fails on that line. No `<script>`, `<style>` or `on*=` in templates, and no CSS
functions such as `minmax()` in `style=""` — WordPress before 6.1 strips them; use a class.

Do not use `{{ selected(...) }}` / `{{ checked(...) }}` in new templates: the WordPress
functions echo *and* return, so in a Twig expression the value can land twice. A ternary
over string literals is what the gate recognises as safe.

### Gotchas

- **Recognise admin screens with `Core\AdminPage::is($hook, '<page-slug>')`.** WordPress
  names a submenu screen `{prefix}_page_{slug}`, and the prefix is sanitize_title() of the
  *translated menu title* — it went `polytrans_` → `treetank_` → `translations_`/`tlumaczenia_`,
  and each rename silently stopped the settings, logs, tags and costs screens loading their
  scripts. `NamingConventionsTest` rejects a literal prefix.
- **OpenAI settings are saved through an explicit key list**, not a merge
  (`Core\TranslationSettings`). A new `openai_*` setting is silently discarded
  until it is added to that list. Claude and Gemini use `array_merge`.
- `ChatClientFactory` only knows the provider, not the model, so
  `OpenAIChatClientAdapter` is the single entry point for OpenAI and delegates to
  the `/responses` adapter when the model or effort requires it.
- Reasoning models reject `max_tokens` (they want `max_completion_tokens`), and on
  `/responses` the token budget covers reasoning tokens, so a limit carried over
  from Chat Completions can starve the answer entirely.

## Translation Flow

The translation execution flow has several key stages:

1. **Translation Request** → REST endpoint `/polytrans/v1/translation/translate`
2. **Translation Execution** → `TranslationPathExecutor` dispatches to provider or managed assistant
   - Managed assistants (`managed_XXX`) → `AssistantExecutor` → AI returns JSON
   - Provider assistants (`asst_XXX`, `project_XXX`) → provider-specific client
   - Standard providers → `provider->translate()`
3. **Post Creation** → `TranslationCoordinator` → `PostCreator::create_post()`
   - Uses `$translated['title']`, `$translated['content']`, `$translated['excerpt']`
   - Optionally uses `$translated['slug']` for transliterated slugs
   - WordPress generates slug from title if none provided
4. **Post Setup** → metadata, taxonomies (Polylang-based), language assignment, featured image
5. **Post-Processing Workflows** → triggered via `polytrans_translation_completed` action
   - `WorkflowManager` → `WorkflowExecutor` → step-by-step execution
   - Each step can have `output_actions` (configured in UI) processed by `WorkflowOutputProcessor`
   - `ManagedAssistantStep` generates `auto_actions` from schema mappings (informational)

### Create or update

`Receiver\Managers\TargetPostResolver` decides whether step 3 creates a post or
updates the translation the Polylang group already holds for the target language
(setting `translation_target_mode`, default `create`; filter
`polytrans_translation_target_mode` per post). Update writes title, content, excerpt,
translated meta and the markers, re-links the group, and leaves status, slug, author,
taxonomies and featured image alone. Ephemeral posts (after-workflows dispatch) and
receivers without the original locally always create. After an update the target's
`polytrans_translation_source` names the post of *that* run, so translating the
Polish original from English makes it a translation target — and the scheduler meta
box refuses to translate from a translation target.

### Key Files in Translation Flow

- `includes/Core/TranslationPathExecutor.php` - Routes to provider/assistant
- `includes/Receiver/TranslationCoordinator.php` - Orchestrates post creation
- `includes/Receiver/Managers/PostCreator.php` - Creates WP post
- `includes/Receiver/Managers/TaxonomyManager.php` - Assigns categories/tags via Polylang term translations
- `includes/PostProcessing/WorkflowExecutor.php` - Runs workflow steps
- `includes/PostProcessing/WorkflowOutputProcessor.php` - Applies step outputs to posts
- `includes/PostProcessing/Steps/ManagedAssistantStep.php` - AI assistant workflow step

### Slug Handling

- `PostCreator` accepts optional `slug` field from translated data for explicit slug control
- If no slug provided, WordPress auto-generates from title (problematic for Cyrillic/non-Latin scripts)
- `WorkflowOutputProcessor` supports `update_post_slug` action for workflow-based slug updates
- Schema mapping target `"post.slug"` is supported

### Taxonomy Assignment

- Categories/tags are assigned via **Polylang term translation relationships**, NOT name matching
- Uses `pll_get_term_translations($term_id)` to find translated terms
- Falls back to original term ID if Polylang unavailable
- Missing translations are logged but not assigned

### Post meta ownership

Two different filters decide what meta reaches a translation, and they work in
opposite directions — confusing them is what hid a bug for a long time:

| Path | Class | Direction |
|---|---|---|
| Post meta → AI | `Receiver\TranslationHandler::filter_meta_for_translation` | **allow**-list (SEO keys + ACF/Flynt patterns) |
| Original's meta → translated post | `Receiver\Managers\MetadataManager::should_skip_meta_key` | **deny**-list |

Because the model only ever sees an allow-list, translated *content* stays correct
even when the copy step is broken — so a bug there shows up somewhere else entirely.

**Everything under the `_polytrans_` prefix is per-post state, and all of it lives on
the original**, with a language suffix: `_polytrans_translation_status_<lang>`,
`_polytrans_translation_log_<lang>`, `_polytrans_translation_post_id_<lang>`,
`_polytrans_author_notified`, `_polytrans_usage_summary`. It is written by the class
that owns it (`TranslationExtension`, `StatusManager`, `BackgroundProcessor`,
`LanguageManager`, `UsageRecorder`) on the post it belongs to. Never copy it, and
never add a `_polytrans_` key expecting the copy step to enumerate it — the deny-list
matches the prefix, deliberately.

**Why it matters**: `handle_check_stuck_translations` (`class-polytrans.php`) and
`fix_stuck_translations` (`TranslationHandler`) query
`meta_key LIKE '_polytrans_translation_status_%'` across the **whole** table. A stray
copy reading `translating` is indistinguishable from a real stuck translation, and
gets marked `failed` after 24 h.

`Core\MetaCleanup` cleans up what earlier versions copied. It decides **per language
group**, by checking the pointer: `_polytrans_translation_post_id_<lang>` either names
a post whose `polytrans_translation_source` is this post — a legitimate relay hub
(`pl → en → de`), kept — or it names someone else's translation, so it was inherited.
No pointer means comparing the group against the original: identical is a copy,
anything else is reported and left. Keys for one language are one indivisible group;
deleting a status while leaving its pointer makes the post look like it commissioned a
translation it did not.

**The obvious criterion does not work, and this was measured, not guessed**: "delete
keys naming the post's own language" removes nothing (dry-run on 72 real translations:
0 deleted, 462 left), because the copy is taken *before* the original records the
status for the language being produced. A copy therefore never carries its own
language — the real orphans are keys for *other* languages.

Where the post's own language is still needed, it comes from the pointer on its
original, with Polylang as fallback — **`polytrans_translation_lang` holds the SOURCE
language**, so acting on it deletes the wrong keys.

## Important Files

- `treetank-trans.php` - Main plugin file, version definition
- `CHANGELOG.md` - Version history (update before each release!)
- `docs/RELEASE.md` - Full release process documentation
- `.gitlab-ci.yml` - CI/CD pipeline configuration
