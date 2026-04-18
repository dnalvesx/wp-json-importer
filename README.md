# FTD Importador Dinâmico

WordPress plugin for visual JSON import with dynamic field mapping to Custom Post Types (CPTs) and ACF fields. Production-ready with async queue processing, atomic locking, structured logging, streaming JSON parser, and per-user rate limiting.

## Requirements

| Dependency | Version |
|---|---|
| WordPress | 6.0+ |
| PHP | 8.0+ (`match`, `mixed`, named args, `str_starts_with`) |
| Advanced Custom Fields | Optional (required for ACF field support) |

## Installation

1. Clone or copy the `ftd-importador-obras/` folder into `wp-content/plugins/`
2. Activate the plugin in **WordPress Admin → Plugins**
3. The menu item **Importador FTD** will appear in the sidebar

The first import will create `wp-content/private/ftd-logs/` to store logs outside the public uploads tree. If `wp-content/` is not writable, logs fall back to `wp-content/uploads/ftd-logs/` with hardened directory protection.

## Usage

The import runs in two steps inside **Importador FTD**.

### Step 1 — Upload and map

1. Select the **target Custom Post Type** from the dropdown
2. Upload a `.json` file (max 10 MB)
3. Click **Carregar Campos e Mapear**

The plugin reads the JSON keys and all fields registered for the CPT (native WP fields, taxonomies, ACF fields) and presents a mapping table.

### Step 2 — Configure and import

1. For each **WordPress field** (destination), choose the matching **JSON key** (source)
2. Select the **Upsert key** — the field used to decide whether to create a new post or update an existing one
3. Set the **chunk size** (10–200, default 50) — smaller values are safer on limited hosting
4. Click **Processar Importação**

The import is enqueued as a background job. A progress bar shows real-time status with created/updated/error counts. Import history is displayed below with retry buttons for failed jobs.

### Retrying a failed import

Failed jobs can be retried in two modes via the AJAX `mode` parameter:

| Mode | Behavior |
|---|---|
| `resume` (default) | Keeps existing counters; restart from the last processed offset. Use this when the failure was transient (network blip, memory spike). |
| `restart` | Zeros all counters; reprocess every row from the beginning. Use only when the file or mapping has changed. |

Resume mode is safe because the importer is idempotent on the upsert key — re-running an already-processed row updates the existing post in place rather than creating a duplicate.

## JSON format

The file must be a JSON array of objects. Each object represents one post.

```json
[
  {
    "post_title": "Book title",
    "post_content": "Full description…",
    "codigo_ftd": "F0123",
    "isbn": "9788532245267",
    "imagem_da_capa": "https://example.com/cover.jpg",
    "tax_tema": "Amizade, Fantasia",
    "tax_segmento_escolar": "EFAF - primeira metade",
    "autor_do_texto": "Author Name"
  }
]
```

### Supported field conventions

| JSON key prefix | Destination |
|---|---|
| `post_title` | Native WP post title |
| `post_content` | Native WP post content (HTML allowed) |
| `post_excerpt` | Native WP excerpt |
| `featured_image` | Post thumbnail (URL auto-sideloaded) |
| `tax_<slug>` | WordPress taxonomy (e.g. `tax_tema`) |
| *(any other key)* | ACF field matched by name |

### ACF field types

The plugin auto-detects the registered ACF field type and formats the value accordingly.

| ACF type | Expected input |
|---|---|
| `text` | Plain string |
| `number` | Integer or decimal |
| `url` | Full URL |
| `wysiwyg` | HTML string (sanitized via `wp_kses_post`) |
| `image` | URL (auto-sideloaded) or attachment ID |
| `gallery` | Comma-separated URLs or attachment IDs |
| `relationship` | Comma-separated post IDs or values matched against a meta key (configurable per field via `ftd_lookup_meta_key`, defaults to `codigo_ftd`) |
| `taxonomy` / `acfe_taxonomy_terms` | Comma or semicolon-separated term names (auto-created if missing) |

## Architecture

```
ftd-importador-obras/
├── ftd-importador-obras.php       Entry point (v3.1.0)
├── uninstall.php                  Cleanup hook (options, transients, cron, logs)
├── phpunit.xml                    PHPUnit config
├── src/
│   ├── Autoloader.php             PSR-4 style class autoloader
│   ├── Contracts/
│   │   ├── LoggerInterface.php    Structured logger contract
│   │   └── ImporterInterface.php  Row-level importer contract
│   ├── Admin/
│   │   ├── AdminPage.php          Registers WP admin menu page
│   │   ├── assets/
│   │   │   ├── admin-style.css    Admin styles
│   │   │   └── admin-import.js    Import flow + progress polling
│   │   └── views/
│   │       └── main-page.php      Admin UI template
│   ├── Common/
│   │   ├── Sanitizer.php          Shared sanitization utilities (incl. SSRF-blocking sideload)
│   │   └── ImportLogger.php       JSON-lines structured logger
│   ├── Importer/
│   │   ├── AjaxHandler.php        AJAX endpoints (6 actions, rate-limited)
│   │   ├── DynamicImporter.php    Per-row import logic (CPT-agnostic)
│   │   ├── FieldTypeResolver.php  ACF schema loader + type resolvers
│   │   └── JsonStreamReader.php   Streaming JSON tokenizer (O(chunk) memory)
│   └── Queue/
│       ├── ImportJob.php           Job value object
│       ├── ImportQueue.php         Option-based job queue
│       └── QueueWorker.php         WP-Cron background worker (atomic-locked)
└── tests/
    ├── bootstrap.php
    ├── smoke.php                   Standalone runner — `php tests/smoke.php`
    └── Unit/
        ├── JsonStreamReaderTest.php
        ├── SanitizerTest.php
        ├── FieldTypeResolverTest.php
        └── ImportJobTest.php
```

### AJAX endpoints

All endpoints require the `manage_options` capability, a valid nonce (`ftd_upload_json` action, `nonce` field), and pass through a per-user rate limiter.

| Action | Handler | Rate limit (per user/min) |
|---|---|---|
| `ftd_prepare_mapping` | `AjaxHandler::handlePrepareMapping` | 10 |
| `ftd_execute_import` | `AjaxHandler::handleExecuteImport` | 120 |
| `ftd_process_chunk` | `AjaxHandler::handleProcessChunk` | 600 |
| `ftd_check_import_status` | `AjaxHandler::handleCheckStatus` | 120 |
| `ftd_retry_import` | `AjaxHandler::handleRetryImport` | 120 |
| `ftd_get_import_history` | `AjaxHandler::handleGetHistory` | 120 |

## Async Processing

Imports run as background jobs via WP-Cron with browser-driven progress over AJAX:

- **Streaming JSON parser** — `JsonStreamReader` tokenizes the file in a single pass, holding only one element in memory at a time. Memory usage is `O(chunk_size)`, not `O(file_size)` — a 10MB JSON with 50k rows uses kilobytes during processing, not megabytes.
- **Chunked processing** — configurable chunk size (default 50 rows per cycle).
- **Time guard** — each chunk stops after 25 seconds to avoid PHP timeouts.
- **Memory guard** — stops at 85% of `WP_MEMORY_LIMIT` to prevent OOM.
- **Atomic locking** — each job gets an exclusive lock via `INSERT IGNORE` on `wp_options`, preventing concurrent AJAX calls or cron runs from processing the same chunk twice.
- **Auto-reschedule** — remaining rows are automatically processed in the next cron run.
- **Retry support** — failed jobs can be retried in `resume` (continue) or `restart` (zero counters) mode.

## Idempotency

When using a meta field (e.g. `codigo_ftd`) as the upsert key, the plugin stores the value in `_ftd_external_id` post meta. This provides a reliable canonical key for deduplication regardless of the original field name. A pre-loaded upsert cache (one query per chunk instead of per row) eliminates the N+1 lookup pattern.

## Logging

Each import job writes structured JSON-lines logs. The plugin prefers `wp-content/private/ftd-logs/` (outside the public uploads URL) and falls back to `wp-content/uploads/ftd-logs/` if `wp-content/` is not writable.

The log directory is hardened with:
- `chmod 0700` on creation
- `.htaccess` for Apache 2.2 (`Deny from all`) and Apache 2.4 (`Require all denied`)
- `web.config` for IIS
- `index.php` returning HTTP 403 as a defense-in-depth fallback

Each log entry contains: timestamp (UTC ISO-8601), level (info/warning/error), message, and context data (row index, post ID, field name, etc.).

## Security

- **Nonce + capability** checked on every AJAX request
- **Per-user rate limiting** on every AJAX endpoint via transients
- **File size** capped at 10 MB; **MIME type** validated via `finfo` before parsing
- **Temp files** written to the system temp directory (`wp_tempnam`), with `realpath()` validation against `sys_get_temp_dir()` before reading (prevents path traversal via tampered transients)
- **Per-user transient scoping** — upload context is keyed by `user_id` so concurrent admins cannot collide
- **Atomic job locking** prevents race conditions and duplicate post creation under concurrent processing
- **SSRF protection** — image URLs are resolved to IP before sideloading; private/reserved ranges, `localhost`, and non-HTTP(S) schemes are blocked
- **Field name allowlist** — mapping keys are validated against the live ACF schema and registered taxonomies; arbitrary post-meta keys are rejected
- **XSS-safe admin UI** — field labels and keys are inserted via `textContent`/`createElement`, never `innerHTML`
- **Logs outside web root** — primary log directory is `wp-content/private/ftd-logs/`, not URL-routable in default server configurations

## Testing

The plugin ships with a smoke test runner that exercises the testable units without requiring PHPUnit or a WordPress runtime:

```bash
php tests/smoke.php
```

Expected output: `30 passed, 0 failed`.

For full test coverage with PHPUnit:

```bash
composer require --dev phpunit/phpunit:^10
vendor/bin/phpunit
```

The test suite lives in `tests/Unit/` and covers:
- `JsonStreamReader` — streaming parser, skip/limit windows, nested structures, escaped quotes, memory bounds on 50k-element files
- `Sanitizer` — boolean parsing, term/relationship formatting, SSRF URL validation
- `FieldTypeResolver` — schema loading, multi-field-per-taxonomy resolution, type-specific value resolvers
- `ImportJob` — value object construction, serialization roundtrip, progress calculation

## Uninstallation

Deleting the plugin via **WordPress Admin → Plugins → Delete** runs `uninstall.php`, which removes:

- All job options (`ftd_import_job_*`, `ftd_import_job_index`)
- All plugin transients (per-user uploads, job locks, rate-limit counters)
- Network transients (multisite-aware)
- Scheduled cron events (`ftd_process_import_queue`)
- Log directories (`wp-content/private/ftd-logs/` and the uploads fallback)
- Stranded temp files (`sys_get_temp_dir()/ftd_import_*`)

The recursive directory removal is safety-scoped to `WP_CONTENT_DIR` and refuses to follow symlinks.

## Distribution

```bash
make zip
```

Creates `../ftd-importador-obras.zip`, ready to upload via **WordPress Admin → Plugins → Add New → Upload Plugin**. The archive excludes `.git/`, `tests/`, `tools/`, and `.DS_Store`.

## Changelog

### 3.1.0 (production-ready release)

- **Security**: per-user transient scoping (prevents admin-vs-admin collisions); `realpath()` validation of temp file paths; rate limiting on every AJAX endpoint; logs moved to `wp-content/private/` (outside web root); IIS `web.config` and Apache 2.4 directives added to log directory; `chmod 0700` on log directory.
- **Reliability**: atomic job lock via `INSERT IGNORE` (replaces the racy status-check mutex); `processNextJob` cron path also acquires the lock; retry now supports `resume` mode that preserves progress.
- **Performance**: new `JsonStreamReader` with single-pass tokenizer — memory usage is `O(chunk_size)` instead of `O(file_size)`; full-file `json_decode` per chunk eliminated.
- **Correctness**: `resolveRelationship` now reads target post type and lookup meta key from the ACF field definition (was hardcoded to `obra` / `codigo_ftd`); nonce field name standardized as `nonce` across all endpoints.
- **Quality**: PHPUnit suite + 30-assertion smoke test runner; `uninstall.php` for full cleanup; dynamic asset versioning via `filemtime()`; dead `CsvParser`/`JsonParser`/`ParserInterface` removed.
