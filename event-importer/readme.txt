=== Event Importer ===
Tags: events, modern events calendar, import, ai, polylang
Requires at least: 6.5
Tested up to: 6.9
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Collects regional events from external sources, writes original texts with AI in several languages, removes duplicates and publishes the events to Modern Events Calendar.

== Description ==

* Sources: any WordPress site running Modern Events Calendar (REST API + iCal), JSON APIs (URL template + field map), HTML pages (JSON-LD + CSS/XPath selectors).
* Normalization: Europe/Madrid times, multi-day and recurring events, city detection for the Alicante province.
* Duplicates: exact (source item) and fuzzy (title similarity + dates + city/venue); doubtful pairs go to manual review.
* AI: one request per event, original title / excerpt / description per language (Anthropic or OpenAI), retries and usage accounting.
* Publishing: one Modern Events Calendar post per language, linked as Polylang translations; generated banner as the featured image; drafts for review or immediate publishing.
* Background processing with Action Scheduler; admin page with sources, settings, review queue and run log.

== Installation ==

1. Install and activate Modern Events Calendar and Polylang.
2. Upload the plugin zip (Plugins → Add New → Upload) and activate it.
3. Add the AI API key: `define('EIA_AI_API_KEY', '...');` in wp-config.php, or on Event Importer → AI.
4. Event Importer → Sources: add or enable sources, press "Test", then map categories and choose the publishing mode.

== Frequently Asked Questions ==

= Nothing is published =

Check Event Importer → Publishing (environment) and AI. Events wait as "ready" until AI is configured and as "generated" until Modern Events Calendar is active.

= Collection does not run on schedule =

Background jobs run on WP-Cron, which needs site traffic. On low-traffic sites call wp-cron.php from a system cron every 5 minutes.

== Changelog ==

= 0.1.0 =
* First release: MEC / JSON API / HTML sources, normalization, deduplication with review, AI texts (en/es/ru), MEC publishing with Polylang, banners, admin page and WP-CLI commands.

== Third-party resources ==

* Action Scheduler (GPLv3) — bundled in vendor/woocommerce/action-scheduler.
* Liberation Sans font (SIL Open Font License 1.1) — assets/fonts, license in assets/fonts/OFL.txt.
* External services: the configured AI provider (api.anthropic.com or api.openai.com) receives event facts; source websites are requested with a User-Agent that names this plugin and the site URL.
