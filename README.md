# Event Importer (event-importer)

WordPress plugin that collects Costa Blanca events from several sources, rewrites and translates them
with AI (en/es/ru), removes duplicates and publishes them to Modern Events Calendar (MEC).

## Project layout

```
event-importer/        the plugin itself (mounted into wp-content/plugins/event-importer)
docker/                local dev: php.ini, mu-plugins, plugins/ (local zips, git-ignored)
bin/setup.sh           first-time / repeatable local install
bin/wp                 WP-CLI wrapper
bin/setup-content.php  Polylang languages + test MEC categories (run by setup.sh)
research/              source reconnaissance (SOURCES.md + response samples)
```

## Requirements

- Docker with the Compose plugin (`docker compose`)
- Free ports 8080 (WordPress) and 8081 (Adminer); both can be changed in `.env`

## Modern Events Calendar zip (one-time)

> The dev environment currently runs **MEC Lite 6.5.6** (2022), built from the official wordpress.org SVN
> (`tags/6.5.6`, GPL) because the plugin can no longer be downloaded there. Replace it with the client's
> version: put that zip into `docker/plugins/`, remove the 6.5.6 zip, run `bin/wp plugin delete modern-events-calendar-lite`,
> then `bin/setup.sh`.


MEC Lite was removed from wordpress.org (closed on 2022-05-11), so `wp plugin install` cannot fetch it.

1. Download MEC Lite from https://webnus.net/modern-events-calendar/ ("Register & Download"),
   or take the MEC (Lite/Pro) zip that is installed on the client's site. Matching the client's version is preferred.
2. Put the zip into `docker/plugins/`. The file name must start with `modern-events-calendar`,
   e.g. `docker/plugins/modern-events-calendar-lite.zip`.

`setup.sh` still works without the zip. It skips MEC and prints a warning; re-run it after adding the zip.

## Start

```bash
bin/setup.sh            # starts containers, installs WP, Polylang, MEC, languages, test categories
```

The script is idempotent, so it can be re-run at any time.

| What | URL | Credentials |
|---|---|---|
| WordPress | http://localhost:8080 | — |
| WP admin | http://localhost:8080/wp-admin | admin / admin |
| Adminer | http://localhost:8081 | server `db`, user `wordpress`, password `wordpress`, db `wordpress` |

What `setup.sh` configures:
- timezone Europe/Madrid, date format `d/m/Y`, time format `H:i`, permalinks `/%postname%/`;
- core languages es_ES and ru_RU;
- Polylang with languages en (default), es, ru; `mec-events` and `mec_category` are translatable;
- MEC with 8 test categories in 3 languages, linked as translations
  (Concerts, Festivals, Exhibitions, Theatre, Sports, Family, Gastronomy, Guided tours).

## Everyday commands

```bash
docker compose up -d              # start
docker compose stop               # stop (data is kept)
docker compose down -v            # remove everything, including DB and WP volumes
docker compose logs -f wordpress  # Apache/PHP logs

bin/wp plugin list                # any WP-CLI command
bin/wp action-scheduler run       # run queued Action Scheduler jobs now (after stage 2)
docker compose exec wordpress tail -f wp-content/debug.log   # WP_DEBUG_LOG
```

## Plugin development

```bash
cd event-importer
composer install          # runtime: Action Scheduler; dev: PHPStan + WordPress stubs
composer analyse          # PHPStan, level 6
```

`setup.sh` runs `composer install` automatically if `event-importer/vendor/` is missing.
It uses the host `composer` if available, otherwise the `composer:2` Docker image.
A release zip must include `vendor/` built with `composer install --no-dev`; the client's hosting does not need Composer.

### Plugin structure

```
event-importer.php          bootstrap: PHP check, autoload, Action Scheduler, activation hooks
uninstall.php               drops tables/options and the plugin's Action Scheduler jobs (MEC posts are kept)
src/Plugin.php              composition root: builds services, registers hooks
src/Activator.php           activation / deactivation
src/Database/               Schema (dbDelta, versioned), RunRepository, LogRepository
src/Logging/                Logger (writes to eia_logs), LogLevel
src/Settings/Settings.php   one option "eia_settings" with defaults
src/Queue/Scheduler.php     Action Scheduler hooks and helpers
src/Http/                   HttpClient (wp_safe_remote_get, per-host throttling, honest User-Agent)
src/Sources/                SourceConfig, SourceRepository, Presets, AdapterRegistry, EventRef, RawEvent
src/Sources/Adapters/       MecFeedAdapter, JsonApiAdapter, HtmlAdapter
src/Sources/Support/        ICalParser, JsonPath, Dom (CSS subset -> XPath), JsonLd, DateText
src/Normalization/          Normalizer, RecurrenceExpander, CityDirectory, TextKey, NormalizedEvent
src/Dedup/                  Deduplicator, TitleSimilarity, ReviewService
src/AI/                     AiClient (retries, usage), providers, ContentGenerator (prompt/schema/validation), CopyGuard
src/Publishing/             MecPublisher, CategoryMapper, TranslationLinker (Polylang / WPML / none)
src/Banner/                 BannerGenerator (GD), DateLabel (localized date ranges)
src/Pipeline/               Collector, EventProcessor, SourceTester (dry run), Maintenance
src/Cli/Commands.php        `wp eia ...`
tests/run.php               checks without PHPUnit (not shipped)
src/Domain/EventStatus.php  event lifecycle statuses
src/Admin/                  AdminPage (tabs, "Run now"), Tabs/*
```

Tables: `{prefix}eia_events` (collected events), `{prefix}eia_runs` (one row per source run with counters),
`{prefix}eia_logs` (detailed log).

Background jobs (group `event-importer`, see Tools → Scheduled Actions):

| Hook | When | What |
|---|---|---|
| `eia_tick` | every 15 min (setting) | queues sources whose own interval has passed |
| `eia_run_all` | "Run now" button | queues all enabled sources |
| `eia_collect_source` | per source | fetches the list and queues per-event jobs |
| `eia_process_event` | per event | fetch details → normalize → dedup → AI → banner → MEC |
| `eia_continue_event` | review decision "different events" | dedup again → the rest of the pipeline |
| `eia_cleanup` | daily 03:00 UTC | purges old logs and runs |

### Sources and adapters

A source is a record in the admin (Event Importer → Sources) or the option `eia_sources`.
Its adapter type determines how events are fetched:

| Adapter | For | How |
|---|---|---|
| `mec_feed` | any WordPress + MEC site | list: `/wp-json/wp/v2/mec-events`; details: `/?method=ical&id=ID`; fallback mode: RSS |
| `json_api` | JSON APIs (costablanca.org) | URL template + field map (`a.b`, `list[0].x`, `list[].x`, `a\|b`, `https://x/{{slug}}`) |
| `html` | server-rendered HTML sites | link selector on the list page; event page via JSON-LD + CSS/XPath selectors |

New adapter types can be registered with the `eia_adapter_types` filter (see `src/Sources/AdapterRegistry.php`).

Normalization (`src/Normalization/`):
- times are converted to Europe/Madrid; a midnight time means "no time";
- recurring events: dense rules with an end date (every day, or 5+ days a week) become one multi-day event;
  other rules give the nearest occurrence that has not ended yet;
- events are rejected if they are past, beyond `horizon_days` (60), or longer than `max_duration_days` (31).
  Exhibitions are allowed up to `exhibition_max_days` (366). An event counts as an exhibition when its title or categories
  contain a word starting with exposici/exhibit/muestra/mostra;
- the city comes from the source value, else the address (postal code first), else the venue, else the source's default city.
  `CityDirectory` canonicalizes Spanish/Valencian names.

### Deduplication (`src/Dedup/`)

1. Exact: one row per source item (unique hash of source + external id). A changed item updates its row.
2. Fuzzy (`Deduplicator`): a new event is compared with events of **other** sources that are ready/draft/published
   and whose dates overlap (by whole days):
   - both cities known and different → not a duplicate, unless the venues match;
   - score = title similarity (`TitleSimilarity`, word based, city names/years/editions ignored)
     + 10 for the same start date and time, + 5 for the same day, + 5 for the same venue, − 10 if a city is unknown;
   - ≥ `dedup.title_similarity` (85) → `duplicate`; ≥ `dedup.review_similarity` (65) → `review`; otherwise unique.
3. Review tab / `wp eia review`: "duplicate" keeps the event out of publishing. "Different events" remembers the pair
   (`dedup_ignore`) and resumes processing (job `eia_continue_event`).

The check and the status update run under a lock, so two sources processed in parallel cannot both end up "unique".
The first event that arrives is the original; later ones point to it via `duplicate_of`.

### AI texts (`src/AI/`)

One request per event: the extracted facts (`ContentGenerator::facts()`) go in, and a JSON object with
`title / excerpt / description` per language (`publishing.languages`, default en, es, ru) comes back.

- Providers: `AnthropicProvider` (default, model `claude-opus-5-5`) and `OpenAiProvider`. Both use plain
  `wp_remote_post`, no SDK. Add more with the `eia_ai_providers` filter.
- The answer format is enforced by the provider's structured outputs (JSON schema) and checked again in
  `ContentGenerator::validate()`: all languages present, minimum description length, Russian in Cyrillic,
  tags stripped. An invalid answer is retried once.
- No copying: the prompt tells the model to write in its own words, and `CopyGuard` measures how many 5-word
  sequences come from the source text. Above 25% the request is repeated once with a rewrite note; if the
  text still reuses the source, it is kept with a warning.
- Errors: 429, 5xx/529 and network errors are retried immediately (`ai.max_retries`, honouring `retry-after`
  up to 30 s). After that the event is retried in 10 and 20 minutes, then marked `error`. A bad key or model,
  a spend cap or a refusal is not retried. Anthropic: refusal fallback (`fallbacks: "default"`) is on for
  Opus/Sonnet/Fable models.
- Texts are stored in `ai_data` together with the hash of the facts. Re-processing an event whose facts
  did not change costs nothing.
- Usage: monthly counters in option `eia_ai_usage` (requests, errors, tokens, ≈ cost), shown on the AI tab;
  per-run `ai_requests` in `eia_runs`.
- API key: the `EIA_AI_API_KEY` constant in wp-config.php (recommended), or the AI tab.
  Locally: `EIA_AI_API_KEY=...` in `.env`, then `docker compose up -d`.

Event statuses: `new` → `processing` → `ready` (unique, waiting for AI) → `generated` (texts ready) → `draft` / `published` (MEC posts).
Side exits: `rejected`, `duplicate`, `review`, `error`.

### Publishing to MEC (`src/Publishing/`, `src/Banner/`)

`MecPublisher` creates one `mec-events` post per language and links them as translations.

- Posts are saved with MEC's own `MEC_main::save_event()`, the same call MEC's importers use. It writes the
  `mec_*` meta and MEC's tables (`mec_events`, `mec_dates`) that the calendar views read. Post meta alone would
  leave the event invisible in calendars. This was studied against MEC Lite 6.5.6 and must be re-checked
  against the client's version.
- Locations are created as `mec_location` terms with `address`/`latitude`/`longitude` meta, not with
  `save_location()`: that function geocodes through Google and a plain-HTTP third-party service.
- Categories: source category → MEC category of the default language (Categories tab). The translation in each
  language is found through the multilingual plugin.
- Multilingual: `TranslationLinker` with `PolylangLinker` (tested), `WpmlLinker` (documented WPML hooks,
  **untested**) and `NullLinker` (single-language site: only the site language is published).
- Mode: new posts as drafts (default) or published. Existing posts keep their status. Titles and texts edited
  by an editor are kept on updates; only dates, place, categories and image are refreshed.
- Editor actions are synced: a published draft → event `published`; a trashed post → event `rejected` /
  `removed_by_editor`, never recreated (restoring from trash re-enables it).
- Banner (`BannerGenerator`, GD): gradient in the configured colours, title (auto-sized), date range and city
  in the post's language, brand line. Font: Liberation Sans, bundled (OFL, `assets/fonts/OFL.txt`).
  JPEG in `uploads/eia-banners/` as the featured image. A replaced banner made by the plugin is deleted.

### WP-CLI

```bash
bin/wp eia sources seed            # add presets: alicanteturismo, costablanca (enabled), torrevieja (disabled)
bin/wp eia sources list
bin/wp eia test costablanca --limit=10      # dry run: fetch + normalize, writes nothing
bin/wp eia collect costablanca --sync       # real collection, processed in this process
bin/wp eia events --status=ready --limit=50
bin/wp eia log --limit=30
bin/wp eia reset costablanca --yes          # delete collected rows of a source
bin/wp eia reprocess --status=rejected --reason=too_long --sync   # after changing settings (re-fetches)
bin/wp eia reprocess --status=ready --no-fetch --sync             # re-run dedup only
bin/wp eia review                           # pairs waiting for a decision; `review duplicates` = auto-detected
bin/wp eia review distinct 136              # or: review duplicate 136
bin/wp eia ai prompt 3                      # show the exact AI request for event #3 (free)
bin/wp eia ai test 3 [--save]               # paid request; prints the texts
bin/wp eia ai usage
bin/wp eia publish 3                        # run dedup -> AI (if needed) -> MEC for event #3
bin/wp eia reprocess --status=ready --no-fetch --sync   # generate texts for all waiting events
bin/wp eval-file wp-content/plugins/event-importer/tests/run.php   # parsing/normalization checks
```

### Testing jobs from the CLI

```bash
bin/wp eval 'EventImporter\Plugin::instance()->scheduler->enqueueRunAll("manual");'
bin/wp action-scheduler run --group=event-importer
```

On a fresh install, Action Scheduler schedules its own storage migration for about one minute later.
Until that migration finishes, `wp action-scheduler run --group=...` fails with "group does not exist".
Either wait a minute or run `bin/wp action-scheduler migrate`. Regular WP-Cron runs are not affected.

Never run `bin/wp plugin uninstall event-importer` without `--skip-delete`:
the plugin folder is the bind-mounted project source.

## Release

```bash
bin/build.sh          # -> dist/event-importer-<version>.zip (no dev files, composer --no-dev, PHP 8.1 lint)
bin/release-test.sh   # installs that zip on a clean WordPress + PHP 8.1 with Polylang + MEC, smoke test, cleanup
                      # --keep leaves it on http://localhost:8095 (EIA_TEST_PORT to change)
```

The version comes from the `Version:` header in `event-importer.php` (also update `Stable tag` in `readme.txt`).
User guide for the client (Russian): [docs/GUIDE-ru.md](docs/GUIDE-ru.md).

### Known limitations

- WPML support (`WpmlLinker`) uses documented WPML hooks but is untested.
- Publishing was verified against MEC Lite 6.5.6; re-check with the client's MEC version.
- Recurring events are published on their nearest date (no MEC repeat rules).
- Sources that need JavaScript to render are supported only through the JSON API they call.
- The admin UI is in English (translation-ready, text domain `event-importer`).

## Notes on the dev stack

- Images: `wordpress:php8.2-apache` (gd + FreeType, imagick, intl, mbstring), `mariadb:11.4`,
  `wordpress:cli-php8.2`, `adminer:4`.
- `WP_ENVIRONMENT_TYPE=local`, `WP_DEBUG` on, errors go to `wp-content/debug.log`, not to the screen.
- `docker/mu-plugins/eia-dev-loopback.php` (local only) reroutes HTTP calls to `localhost:8080`
  to the `wordpress` container. Without it, WP-Cron and the Action Scheduler async runner
  cannot reach the site from inside Docker.
- WP-CLI runs as uid 33 (`www-data` of the Apache image), so file ownership in the shared volume stays consistent.
