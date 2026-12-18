=== TreeTank Translation Workflows ===
Contributors: jmarianski
Tags: translation, multilingual, ai, openai, polylang
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.28.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Translate posts with your own OpenAI, Claude or Gemini account. Scheduling, AI post-processing workflows and a review flow, built on Polylang.

== Description ==

TreeTank Translation Workflows manages multilingual content by sending your posts to an AI provider you already have an account with. You supply the API key, the provider bills you for the tokens the translation consumed, and the translations live in your own database as ordinary WordPress posts.

The plugin does not translate anything by itself and does not include any translation service. Nothing leaves your site until you have configured a provider and asked for a translation.

**What it does**

* **Translation scheduler** — request translations into several languages straight from the post editor, immediately or in the background.
* **Three providers** — OpenAI, Anthropic Claude and Google Gemini. Each is configured with your own API key.
* **Translation paths** — route a language pair through an intermediate language (for example `pl → en → de`) when that produces better results than translating directly.
* **Post-processing workflows** — chain further AI steps after a translation completes: rewrite an excerpt, generate SEO fields, adjust tone. Each step's output is mapped to a post field you choose.
* **AI cost accounting** — every call is recorded with its token breakdown and an estimated cost, per post, per language, per model and per workflow, on a dashboard and in a post editor panel.
* **Review workflow** — assign a reviewer per language, notify them by email, and track translation status on the original post.
* **Taxonomy translation** — manage translated categories and tags, with CSV import and export.
* **Polylang integration** — languages, translation relationships and term translations are read from Polylang.
* **Multi-server mode** — optionally split the work across WordPress installations you control: one schedules, one translates, one receives the result.

**What you need**

* Polylang (strongly recommended — without it the plugin falls back to a limited language list and cannot link a translation to its original).
* An API key for OpenAI, Anthropic or Google, depending on which provider you choose.

**Trademarks and affiliation**

This plugin is an independent project. It is not affiliated with, endorsed by or sponsored by the Polylang project or WP SYNTEX, nor by OpenAI, Anthropic or Google. Those names are used only to describe which software the plugin reads from and which providers it can be configured to call. All trademarks belong to their respective owners.

== External services ==

This plugin sends content to an external AI provider in order to translate and edit it. Nothing is sent to any provider until a site administrator has entered that provider's API key. The plugin itself collects no analytics, sends no telemetry and contacts no service of its own.

**When requests are made**

* When a translation runs — requested by hand in the post editor, or by a rule an administrator configured.
* When a post-processing workflow step runs on a post, automatically after a translation or by hand.
* On the settings screens, once a key is saved: the plugin asks that provider for its list of available models, and checks the key when you press "Validate". Only the API key is sent.
* On the AI assistant and workflow screens, when an administrator runs a test.

**What is sent**

For a translation: the post title, slug, body and excerpt; the featured image's alt text, title, caption, description and file name; the SEO title, description and focus keyword stored by Yoast SEO or Rank Math, if the post has them; and the text fields of ACF/Flynt flexible-content components. The prompt and instructions configured by the administrator are sent along with it.

For a post-processing step: whatever its prompt template contains. An administrator writes the template and chooses its variables, which can include the post and its metadata, the original post, the author's display name, the site name, address, description, language and time zone, and recent posts in the same language.

No user accounts, passwords, e-mail addresses or visitor data are sent.

**OpenAI**

Used when OpenAI is the selected provider. Requests go to api.openai.com.

* Service: https://openai.com
* Terms of use (API): https://openai.com/policies/services-agreement
* Privacy policy: https://openai.com/policies/privacy-policy

**Anthropic (Claude)**

Used when Claude is the selected provider. Requests go to api.anthropic.com.

* Service: https://www.anthropic.com
* Terms of use (API): https://www.anthropic.com/legal/commercial-terms
* Privacy policy: https://www.anthropic.com/legal/privacy

**Google (Gemini)**

Used when Gemini is the selected provider. Requests go to generativelanguage.googleapis.com.

* Service: https://ai.google.dev
* Terms of service (API): https://ai.google.dev/gemini-api/terms
* Privacy policy: https://policies.google.com/privacy

**OpenRouter (price list only)**

To show an estimated cost per call, the plugin can fetch a public model price list from openrouter.ai and cache it for a day. This is off by default: nothing is requested until an administrator enables "Download model prices from OpenRouter" under Translations → Settings → Advanced. The request carries no API key, no post content and no site identifier (it sends its own User-Agent, not the WordPress one with the site URL); OpenRouter sees the server's IP address. No provider publishes prices through its own API, which is why a separate source is used. Cost estimation is the only feature affected if the request fails.

* Service: https://openrouter.ai
* Terms of service: https://openrouter.ai/terms
* Privacy policy: https://openrouter.ai/privacy

**Translation endpoints you configure yourself (multi-server mode)**

If you enable multi-server mode, post content is sent to the WordPress REST endpoints you enter in the settings. Those URLs are entirely yours; no third party is involved. This mode is off by default.

== Installation ==

1. Upload the `treetank-trans` folder to `/wp-content/plugins/`, or install the ZIP through Plugins → Add New → Upload Plugin.
2. Activate the plugin through the Plugins menu.
3. Install and activate [Polylang](https://wordpress.org/plugins/polylang/) and define your languages.
4. Go to **Translations → Settings**, choose a provider and enter your own API key.
5. Open any post and use the **Translation Scheduler** panel to request a translation.

== Frequently Asked Questions ==

= Do I need an API key? =

Yes. The plugin has no translation service of its own. You use your own account with OpenAI, Anthropic or Google, and that provider bills you directly.

= What does a translation cost? =

The plugin is free; you pay only your provider's token charges. A typical blog post costs on the order of a few cents with a small model. The AI Costs dashboard records what each translation actually cost, so you are not estimating from guesswork.

= Is Polylang required? =

It is strongly recommended. Polylang provides the languages and the relationship between an original and its translation. Without it the plugin falls back to a limited built-in language list and cannot link translations to their originals.

= Can I use different providers for different tasks? =

Yes. Translation and each post-processing step can use a different provider and model.

= Does it work with the block editor? =

Yes, with both the block editor and the classic editor.

= What is multi-server mode? =

An optional setup where translation work is distributed across several WordPress installations you control — one schedules the work, one performs it, one receives the result. It is off by default and single-server mode suits most sites.

= Can the REST endpoints accept unauthenticated requests? =

Only if the site owner deliberately enables it in `wp-config.php` with `define('TREETANK_TRANS_ALLOW_UNAUTHENTICATED_ENDPOINTS', true);`. This exists for multi-server setups on an internal network, where the translator and the receiver are only reachable from fixed addresses. Without that constant both endpoints require the shared secret configured under Translations → Settings → Advanced, and a request without a valid secret is rejected. Use the IP allow-list on the same screen as a second condition.

= Translations stay queued and nothing happens =

Background work starts with a request from your server to your own site. If the server cannot reach the site under its public address — common for containers behind a load balancer or gateway — that request is lost without an error. Tell the plugin the address the server answers on locally, in `wp-config.php`: `define('TREETANK_TRANS_LOOPBACK_URL', 'http://127.0.0.1');`. Tools → Site Health shows whether loopback requests work.

= Which data is sent to the AI provider? =

The post being translated or edited — its text, SEO fields and featured image texts — and the prompts your administrator configured. No user accounts or e-mail addresses. See the External services section for the full list.

== Screenshots ==

1. Translation Scheduler in the post editor
2. Settings page with provider configuration
3. Post-processing workflow editor
4. AI assistant management
5. AI Costs dashboard
6. Translation log viewer

== Changelog ==

= 1.28.5 =
* Fixed: a new installation starts in Single server transport mode; it used to start in multi-server mode without endpoints, so the first translation failed with "No endpoint configured".

= 1.28.4 =
* Security: TLS certificates of the AI providers and of remote translation endpoints are always verified.
* Permalink Manager URIs of translations are saved through Permalink Manager's own API.
* On WordPress 7.0+, the API key saved under Settings → Connectors (or set as `OPENAI_API_KEY`, `ANTHROPIC_API_KEY`, `GOOGLE_API_KEY` in wp-config.php) is used when no key is entered in the plugin.

= 1.28.3 =
* Security: creating, testing and changing workflows requires administrator rights (`manage_options`); running a saved workflow still needs only permission to edit the post.
* Security: the "Save to option" workflow action writes only options named `polytrans_wf_…`, and the test preview shows only those.
* Security: background job results can be read only by the user who started them; the tag CSV export always checks its nonce; scripts escape text from the server and AI providers.
* Workflow variables no longer include the admin e-mail, admin URL, active plugins or author e-mail.
* New sites default to single-server transport. The Gemini API key is sent in a header, not the URL.
* The plugin writes nothing into its own directory; schema checks run once per version.
* The readme lists exactly what is sent to AI providers, and when.
* A workflow step whose output action fails now fails the workflow instead of being reported as a success.

= 1.28.2 =
* Workflow attribution only credits the revisions; the plugin no longer switches the current user, and you can name only yourself or a user you may edit.
* The IP allow-list for the translation endpoints uses the connecting address only, applies to both endpoints, accepts IPv6 and CIDR ranges and has a settings field.
* Model prices are downloaded from OpenRouter only after you switch on "Cost Estimates" in Advanced settings.
* Reactivating on MySQL 8 no longer empties the log table. The "Update post slug" workflow action works outside test mode.

= 1.28.1 =
* Tested up to WordPress 7.2. With WP_DEBUG on, WordPress 7.2 no longer logs a false "wp_kses stripped markup" warning for screens with text areas; the forms themselves were not affected.

= 1.28.0 =
* Settings → Advanced → "Meta Keys in Revisions": listed post meta keys are kept in post revisions (WordPress 6.4+), shown on the revision comparison screen and restored with a revision. A workflow that writes a listed key saves a revision right away.
* Prompts written with `{% elif %}`, `{% elsif %}` or `{% else if %}` now render; before, the whole raw template went to the model. A template that still fails to render is logged as a warning.

= 1.27.0 =
* Language Paths: a path rule can name a translator, used for every translation the rule covers. One rule "All → All" with a translator is enough; the per-pair mapping can stay empty and still overrides the rule where set.

= 1.26.2 =
* Translations keep video embeds (YouTube, Facebook, Vimeo, LinkedIn iframes) and the scripts behind X, Instagram and TikTok embeds. Translated content is now saved as the person who last saved the original, so it keeps what that person may save.

= 1.26.1 =
* GPT-6 models and the Claude 5 family (including Fable) appear in the model lists again.

= 1.26.0 =
* Hooks for add-ons: per-translation settings (assistant and path for one post type or language pair), extra settings tabs, workflow variables, and a last check on workflow changes before they are written. New workflow output action that updates several meta fields from one object. Workflows can be limited to chosen post types in the editor.

= 1.25.0 =
* New setting (Advanced → Existing Translations): translating a post into a language it already has can update that translation instead of creating a new post. Status, slug, author, categories and featured image are kept. The default is unchanged.

= 1.24.5 =
* An assistant that cannot be used for translation (provider not enabled, or no OpenAI API key) is shown disabled in the assistant mapping with the reason, instead of disappearing. Background workflows no longer fail on WordPress before 6.x, and long log source names are stored again.

= 1.24.4 =
* Post-processing workflows start again after a background translation.

= 1.24.3 =
* Background translations no longer stay queued on servers that cannot reach their own public URL. Set `TREETANK_TRANS_LOOPBACK_URL` (for example `http://127.0.0.1`) in wp-config.php on such hosts.

= 1.24.2 =
* The plugin package no longer includes the developer documentation.

= 1.24.1 =
* Saving an assistant no longer strips HTML tags and comments (such as <!--more-->) from its prompts. Version 1.24.0 was never released; its changes ship here: activates cleanly on a fresh site with WP_DEBUG on; admin screens are escaped with wp_kses() at output; background requests use only the WordPress HTTP API and no longer forward cookies; plugin styles moved to stylesheet files.

= 1.23.4 =
* Fixed scripts not loading on the Settings, Logs, Tag Translations and AI Costs screens.

= 1.23.3 =
* The admin menu is called "Translations", and the product name on its screens is read from the plugin header.

= 1.23.0 =
* Every change to the plugin settings is recorded in the plugin log, with the old and new value and the user who made it. API keys and other secrets are never logged by value.

= 1.19.2 =
* Maintenance release: hardened the shell-runner CI workspace and added a regression guard for Docker permissions. No runtime behavior changed.

= 1.19.1 =
* Added a translation-run ledger grouping relay hops and workflow calls into one process per article and target language.
* Added source-text metrics and cost-per-1,000-characters projections to the AI Costs dashboard.
* Direct provider calls are now recorded in the usage ledger as well as configured path calls.

= 1.18.0 =
* Relayed translations are recorded per hop, with the language read, the language produced and the language the request was for.
* Fixed translations recording no model, which left every one of them unpriced.
* Fixed translations inheriting the original's translation state, which caused successful translations to be marked failed after 24 hours.

= 1.17.0 =
* Added token and cost accounting for every AI call, with an AI Costs dashboard and a per-post panel.

For the complete history see CHANGELOG.md in the plugin folder.

== Upgrade Notice ==

= 1.28.3 =
Workflows that save to an option must use a name starting with `polytrans_wf_`; others are refused when run. Only administrators can edit workflows. Prompts using admin e-mail, admin URL, plugin list or author e-mail variables now get empty values.

= 1.28.2 =
Model prices are no longer downloaded by default: switch on Advanced → "Cost Estimates" to keep cost estimates. Workflow attribution now only credits revisions.

= 1.19.2 =
Maintenance release; no runtime behavior changed.

= 1.19.1 =
Adds per-process cost reporting. The AI Costs dashboard changed its period parameters; saved links using the old `?days=` parameter fall back to the default period.
