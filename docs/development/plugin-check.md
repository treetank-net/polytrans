# Running the checks a WordPress.org reviewer runs

Two independent gates, both wired into CI (`phpcs` and `plugin-check` jobs in
`.gitlab-ci.yml`). This page is how to run them by hand while fixing something.

## PHPCS

```bash
docker compose -f docker-compose.test.yml run --rm polytrans-test \
  php -d memory_limit=1G vendor/bin/phpcs --standard=phpcs.xml --report=full --no-colors
```

Errors only (what CI blocks on):

```bash
docker compose -f docker-compose.test.yml run --rm polytrans-test \
  php -d memory_limit=1G vendor/bin/phpcs --standard=phpcs.xml --report=source --no-colors --warning-severity=0
```

Run it in the container, not on the host: the host PHP is missing `xmlwriter`/`SimpleXML`
and PHPCS refuses to start without them.

These extensions are requirements of the development gates, not of the PolyTrans
runtime. `dom`, `xml`, `xmlwriter`, `SimpleXML` and `xmlreader` are pulled in by
PHPUnit, PHPCS and WordPress Coding Standards. The test `Dockerfile` installs them
for that purpose. A production `composer install --no-dev` for this plugin has no
such platform requirement, and the release ZIP does not bundle PHP extensions;
the site's normal PHP/WordPress requirements remain the ones declared in
`polytrans.php` and `readme.txt`.

**Why the ruleset looks the way it does.** It carries no formatting or indentation rules.
The earlier one referenced `WordPress-Core` wholesale, which mandates tabs while this
codebase uses spaces — 35 251 of 35 661 findings were "tabs must be used", which is not a
gate anyone reads. Worse, `wp-coding-standards/wpcs` 2.3 crashes on PHP 8.3
(`PrefixAllGlobalsSniff.php:280`, `trim(): Passing null`), and PHPCS reports that as
*"An error occurred during processing; checking has been aborted"* — per file, for all 121
of them. So the old profile also silently stopped checking. WPCS is pinned to `^3.1` for
that reason; do not lower it.

## Plugin Check

### The short way: `./dev.sh smoke`

```bash
./dev.sh smoke        # current WordPress release — what the reviewer runs
./dev.sh smoke 6.8    # a specific version
```

It stages the plugin in distribution shape (`.distignore` applied), installs WordPress and
Plugin Check in Docker, activates the plugin and reports the error/warning counts. Use this
before every submission and before every release build: `composer test` runs without
WordPress, so it cannot see an activation fatal, a missing table, a broken admin template,
or `outdated_tested_upto_header` — which turns into an ERROR the day WordPress ships a
release. The WordPress tree is left behind for inspection and the path is printed; it lives
outside the checkout, so a root container cannot leave files the next checkout can't remove.

Verified on 2026-12-14 against WordPress 7.2 with Plugin Check 2.2.0 (1.28.3): **0 errors,
36 warnings**, all in the families listed at the bottom of this page — 28 `AIProvider`,
5 `SlowDBQuery`, 1 `PostNotIn`, 1 `DirectDatabaseQuery`, 1 `error_log` (`Bootstrap.php`).
It was 56 before the activation-time diagnostic that queried the posts table was removed,
51 before 1.28.3 moved the SQL onto prepared queries and per-version schema checks, and the
Claude/Gemini settings providers stopped probing endpoints that do not exist.

### Activation smoke: `./dev.sh activation`

```bash
./dev.sh activation            # current WordPress, PHP 8.2
./dev.sh activation 6.0 8.1    # the declared minimums (Requires at least / Requires PHP)
```

Plugin Check never runs `admin_init`, so it cannot see what a reviewer sees after clicking
"Activate" — the 2026-10-16 round was rejected over an `Undefined array key` warning on the
first admin screen, with Plugin Check at 0 errors. `tests/Smoke/activation-smoke.sh` (CI job
`activation-smoke`, both configurations above) does the reviewer's steps:

1. fresh WordPress, `WP_DEBUG`, `WP_DEBUG_LOG`, `WP_DEBUG_DISPLAY`, table prefix `smk_`;
2. log in, open the core screens with the plugin **inactive** — the baseline, because an
   old core on a newer PHP logs deprecations of its own;
3. activate from the link on `plugins.php` (WordPress reports activation output there);
4. open the dashboard, the core screens and every `admin.php?page=…` in the menu;
5. deactivate and reactivate;
6. a background translation the way trans.info runs one (`seed-translation.php`,
   `translate.php`): Polylang with `en`/`de`, internal transport, a managed assistant,
   and a workflow triggered on completion. The translation is scheduled through the
   meta box's admin-ajax call and must end `completed`, assigned to `de`, with the
   workflow's `smoke_workflow_marker` on the translated post, within 60 s.

Step 6 exists because 1.24.2 and 1.24.3 each shipped a translation that silently never
finished — the loopback could not reach the public URL, then the endpoint ran before
the workflow hooks — while the dispatch reported success and every other check passed.
OpenAI is answered by a stub in `smoke-observer.php` (`pre_http_request`), which only
answers requests carrying the smoke's fake key, so the Guideline 7 check above still sees
every unconfigured request. Polylang is pinned (3.7.3, which trans.info runs; 3.5.4 on
WordPress before 6.2) and stays inactive until this step, and its own `debug.log` lines
are ignored. `SMOKE_UNREACHABLE_HOME=1` without `SMOKE_LOOPBACK_URL` fails this step by
design: it reproduces the 1.24.2 failure.

It fails on any PHP error that was not in the baseline (in the page or in `debug.log`),
activation output, a missing `smk_polytrans_*` table, a plugin style/script on a screen that
is not ours or the post editor, an external HTTP request made by the plugin (Guideline 7),
or a `wp_kses stripped markup` line — `TemplateRenderer::display()` logs one under
`WP_DEBUG` when escaping removed an element, attribute or CSS declaration, which would
otherwise silently break a form. `SMOKE_KEEP=1` leaves the WordPress tree behind.

### The long way, step by step

The official tool, requiring a WordPress install and a database.

```bash
# 1. database
docker run -d --name pt-mysql -e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=wp mysql:5.7

# 2. WordPress + Plugin Check, into a throwaway directory
WP=$(mktemp -d) && chmod 777 "$WP"
docker run --rm --link pt-mysql:mysql -v "$WP":/var/www/html -w /var/www/html --user root \
  wordpress:cli-php8.2 sh -c '
    php -d memory_limit=1G /usr/local/bin/wp core download --version=6.8 --allow-root &&
    php -d memory_limit=1G /usr/local/bin/wp config create --allow-root --dbname=wp --dbuser=root --dbpass=root --dbhost=mysql --skip-check &&
    php -d memory_limit=1G /usr/local/bin/wp core install --allow-root --url=http://example.test --title=T --admin_user=a --admin_password=a --admin_email=a@b.co --skip-email &&
    php -d memory_limit=1G /usr/local/bin/wp plugin install plugin-check --version=2.0.0 --allow-root --activate'

# 3. the plugin, exactly as it ships
docker run --rm -v "$WP":/wp --user root alpine chmod -R 777 /wp/wp-content
rsync -a --exclude-from=.distignore ./ "$WP/wp-content/plugins/polytrans/"

# 4. the scan
docker run --rm --link pt-mysql:mysql -v "$WP":/var/www/html -w /var/www/html --user root \
  wordpress:cli-php8.2 php -d memory_limit=2G /usr/local/bin/wp plugin check polytrans \
  --allow-root --exclude-directories=vendor,node_modules --format=csv

# 5. cleanup
docker rm -f pt-mysql
```

Errors only, with the file each belongs to:

```bash
awk '/^FILE:/{f=$2} /,ERROR,/{print f" :: "$0}' report.csv
```

**Always copy through `.distignore`.** Scanning the working tree directly hides the
packaging failures — a `hidden_files` error for `.codex`, a dangling `AGENTS.md` symlink —
that only appear in what actually ships.

### PHPCS annotations and Plugin Check

Plugin Check runs PHP_CodeSniffer with its own standards. A `phpcs:ignore` is honored,
but only when both the sniff code and the target line are correct. For example, the
direct-database sniff uses:

```php
// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- The table name is built from $wpdb->prefix and values are prepared.
$rows = $wpdb->get_results($query, ARRAY_A);
```

`WordPress.DB.PreparedSQL.*` and `PluginCheck.Security.DirectDB.*` are different sniff
families. Also, an annotation on an inner `prepare()` line does not suppress a finding
attached to the outer `$wpdb->get_*()` call. When several codes apply to one statement,
put them on one annotation immediately before that statement.

**Plugin Check's ruleset is fixed, and this is why the sanitiser annotations are still
there.** Its PHPCS runs come from `plugin-check/phpcs-rulesets/plugin-check.ruleset.xml`;
there is no hook for a plugin to contribute sniff *properties*, so the
`customSanitizingFunctions` entry in our `phpcs.xml` — which makes
`PolyTrans\Core\sanitize_prompt_template()` and `sanitize_input_deep()` count as real
sanitisation — reaches our own runs and nothing else. Inline annotations are the only thing
both runs honour.

So prompt and workflow input **is** sanitised, and the line above each call still carries a
`ValidatedSanitizedInput.InputNotSanitized` annotation. Two things follow. Removing those
annotations does not make the package cleaner: it turns 0 findings into 56 warnings in the
report a reviewer generates, in the exact section that was flagged. And the annotation must
keep naming the sanitiser on the line below it — an annotation whose stated reason is
"trusted admin input" is what the March and August rounds both rejected, because capability
and nonce checks decide *who* may post, never *what* arrives.

## Two traps worth knowing

**A `phpcs:ignore` covers exactly one line.** Over a statement spanning several lines it
suppresses nothing, and the violations get reported against the inner lines. That is how
seven escaping errors survived in `UsageMetaBox.php` with an annotation sitting right above
them. If a statement is multi-line, assign it to a variable first and annotate the
one-line statement.

**The sniff code in the annotation has to be the one that fires.** `PreparedSQL.NotPrepared`
and `PreparedSQL.InterpolatedNotPrepared` are different sniffs; naming the wrong one is the
same as writing no annotation at all.

## Warnings that are expected

* `WordPress.DB.DirectDatabaseQuery.*` — the plugin owns four custom tables
  (`polytrans_logs`, `polytrans_workflows`, `polytrans_assistants`, `polytrans_usage`), and
  `WP_Query` does not reach custom tables.
* `WordPress.DB.PreparedSQL.InterpolatedNotPrepared` on table names — a table name cannot
  be a prepared value; it is built from `$wpdb->prefix`, never from a request.
* `PluginCheck.Security.DirectDB.UnescapedDBParameter` should be treated as a code
  review trigger, not as a baseline warning. The current package has zero of these:
  trusted table/SQL fragments are annotated with the exact sniff, while request-derived
  fragments must be prepared or rejected.
* `WordPress.Security.NonceVerification.Recommended` on read-only admin query parameters
  used while deciding whether to enqueue UI assets.
* `WordPress.PHP.DevelopmentFunctions.error_log_error_log` — exactly one, in
  `Core\Diagnostics`, the plugin's only route to the PHP error log. It is silent unless
  `WP_DEBUG` is on. A second one appearing anywhere else is a regression, and
  `tests/Architecture/NamingConventionsTest.php` fails on it.
* `WordPress.DB.SlowDBQuery.*` and `WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_*`
  on search/report queries whose performance trade-off is intentional.
* `WordPress.DB.DirectDatabaseQuery.SchemaChange` for lazy plugin-table migrations.
* `Squiz.PHP.DiscouragedFunctions.Discouraged` for the best-effort time limit used by the
  long-running async worker.
* `WordPress.WP.AlternativeFunctions.json_encode_json_encode` where the result is sent to a
  provider API rather than to the browser.
* `PluginCheck.CodeAnalysis.AIProvider.DirectIntegration` — appeared with the Plugin Check
  release that shipped alongside WordPress 7.0, and fires on every provider base URL
  (`api.openai.com`, `api.anthropic.com`, `generativelanguage.googleapis.com`, plus
  `openrouter.ai` in `Core\ModelPricing`). It is a recommendation to move to the core
  AI Client (`wp_ai_client_prompt()`). We do not, for now. Checked against WordPress 7.2:
  - The core client sends nothing by itself. Each provider is a separate plugin
    (`ai-provider-for-openai`, `-anthropic`, `-google`). Without one, the builder has no
    model to run.
  - Usage is normalised to prompt, completion and thought tokens. There is no cached-token
    count, which `Core\UsageRecorder` needs to price OpenAI and Anthropic calls correctly.
  - Reasoning effort and other provider parameters go only through provider-specific
    `customOptions`. Provider-side assistants and managed prompts are not covered.
  - The plugin declares `Requires at least: 6.0`.

  What 1.28.4 does take from core is the key: `Core\ProviderCredentials` uses the key
  under Settings → Connectors when the plugin has none. The planned next step is a "WordPress
  AI" provider next to ours, used for plain chat steps when a provider plugin is active.

## `Tested up to` is a moving ERROR

`outdated_tested_upto_header` is an **ERROR**, not a warning, and it re-appears on its own
every time WordPress ships a release — the value has to equal the current version, so a
package that passed last month fails today with no code change. Check it right before every
submission and before every release build; 7.0 became an error the moment 7.1 shipped.

## WordPress 7.2: `wp_kses()` parses with the HTML API

7.2 rewrote `wp_kses()` on `WP_HTML_Tag_Processor` (opt-out filter
`wp_kses_force_legacy_parser`, which core's `default-filters.php` sets to false). Two
visible consequences for us:

- The output is normalised: attributes come back sorted and double-quoted, and the
  trailing `;` of a `style` is dropped. `$html === $escaped` is therefore almost never
  true any more, so `TemplateRenderer::report_stripped_markup()` compares fingerprints
  (element and attribute names), not strings.
- A lone `<textarea …>` or `<title>` opening tag is an unfinished token — the parser reads
  everything after it as text up to the closing tag — and comes back as `""`. The detector
  probes one opening tag at a time, so on 7.2 it reported every textarea as stripped, and
  the activation smoke failed while the forms themselves rendered intact.
  `TemplateRenderer::kses_probe()` closes such a tag before probing.

