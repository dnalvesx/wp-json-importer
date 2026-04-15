# Source Map — FTD Importador Dinâmico

## File tree

```
ftd-importador-obras/
│
├── ftd-importador-obras.php        Entry point — bootstraps autoloader, registers hooks
│
├── src/
│   ├── Autoloader.php              PSR-4 class autoloader (no Composer dependency)
│   │
│   ├── Admin/
│   │   ├── AdminPage.php           Registers WP menu page + enqueues assets
│   │   └── views/
│   │       └── main-page.php       Admin UI + inline JS (two-step import flow)
│   │
│   ├── Common/
│   │   └── Sanitizer.php           Static sanitization helpers, image sideload, SSRF guard
│   │
│   └── Importer/
│       ├── AjaxHandler.php         AJAX endpoints: prepare mapping + execute import
│       ├── DynamicImporter.php     CPT-agnostic per-row import logic (upsert)
│       ├── FieldTypeResolver.php   Loads ACF schema, converts raw values to correct types
│       ├── ObraImporter.php        Legacy fixed importer for the `obra` CPT
│       ├── BatchProcessor.php      Legacy batch CSV handler (not registered, dead code)
│       ├── CsvParser.php           Memory-efficient CSV row generator
│       └── JsonParser.php          JSON file row generator
│
├── tests/
│   ├── TestSanitizer.php
│   ├── TestCsvParser.php
│   ├── sample-import.json          Full FTD field structure sample (3 books)
│   └── sample-import-claude.json
│
├── Makefile                        `make zip` — builds distributable archive
└── README.md
```

---

## Class dependency graph

```mermaid
graph TD
    EP["ftd-importador-obras.php<br/><i>entry point</i>"]

    subgraph Admin
        AP["AdminPage"]
        VIEW["views/main-page.php<br/><i>HTML + JS</i>"]
    end

    subgraph Core Import
        AH["AjaxHandler"]
        DI["DynamicImporter"]
        FTR["FieldTypeResolver"]
    end

    subgraph Shared
        SAN["Sanitizer"]
    end

    subgraph Legacy
        OI["ObraImporter"]
        BP["BatchProcessor"]
        CSV["CsvParser"]
        JSON["JsonParser"]
    end

    EP -->|new + registerHooks| AP
    EP -->|new + registerHooks| AH
    AP -->|require| VIEW
    AH -->|new| FTR
    AH -->|new| DI
    DI -->|setResolver| FTR
    DI -->|static calls| SAN
    FTR -->|static calls| SAN
    OI -->|static calls| SAN
    BP -->|new| CSV
    BP -->|new| OI

    style BP stroke-dasharray: 5 5
    style OI stroke-dasharray: 5 5
    style CSV stroke-dasharray: 5 5
    style JSON stroke-dasharray: 5 5
```

> Dashed borders = legacy / not wired into the active plugin lifecycle.

---

## Import data flow

```mermaid
flowchart TD
    A([User opens Importador FTD]) --> B[Select CPT + upload .json]
    B --> C[JS POST → wp_ajax_ftd_prepare_mapping]

    subgraph handlePrepareMapping
        C --> D{nonce + capability\ncheck}
        D -->|fail| ERR1([Error returned])
        D -->|pass| E[Validate file size ≤ 10MB\n+ MIME type via finfo]
        E -->|invalid| ERR1
        E -->|valid| F[json_decode file contents]
        F --> G[wp_tempnam → store JSON\nin system temp dir]
        G --> H[set_transient pointer to temp file]
        H --> I[Load ACF field groups\nfor selected CPT]
        I --> J[Return json_keys + wp_fields to JS]
    end

    J --> K[JS renders mapping table\nusing safe DOM nodes]
    K --> L[User maps JSON keys → WP fields\nand picks upsert key]
    L --> M[JS POST → wp_ajax_ftd_execute_import]

    subgraph handleExecuteImport
        M --> N{nonce + capability\ncheck}
        N -->|fail| ERR2([Error returned])
        N -->|pass| O[get_transient → read temp file]
        O --> P[Build field allowlist\nnative + tax_ + ACF field names]
        P --> Q[Filter mapping keys\nthrough allowlist]
        Q --> R[FieldTypeResolver::loadFromAcf]
        R --> S[Loop rows → DynamicImporter::importRow]
    end

    subgraph importRow
        S --> T{Find existing post\nby upsert key}
        T -->|found| U[wp_update_post]
        T -->|not found| V[wp_insert_post]
        U --> W[Process mapped fields]
        V --> W
        W --> X{Field type?}
        X -->|post_title/content/excerpt| Y[sanitize_text_field / wp_kses_post]
        X -->|featured_image| Z[Sanitizer::sideloadImage\nSSRF-guarded]
        X -->|tax_ prefix| AA[wp_set_object_terms]
        X -->|ACF field| AB[FieldTypeResolver::resolve\n→ update_field]
    end

    AB --> AC[clean_post_cache]
    AC --> AD[unlink temp file\n+ delete_transient]
    AD --> AE([Return processed count + errors to JS])
```

---

## AJAX endpoints

| Hook | Handler | Auth | Key inputs | Returns |
|---|---|---|---|---|
| `wp_ajax_ftd_prepare_mapping` | `AjaxHandler::handlePrepareMapping` | nonce `ftd_upload_json` + `manage_options` | `$_FILES['import_file']`, `$_POST['target_cpt']` | `json_keys[]`, `wp_fields[]` |
| `wp_ajax_ftd_execute_import` | `AjaxHandler::handleExecuteImport` | nonce `ftd_upload_json` + `manage_options` | `$_POST['mapping']`, `$_POST['upsert_key']`, `$_POST['target_cpt']` | `processed` count, `errors[]` |

---

## FieldTypeResolver — type dispatch table

| ACF type | Resolver method | Output |
|---|---|---|
| `text` | `resolveText` | `string` via `sanitize_text_field` |
| `number` | `resolveNumber` | `int\|float` |
| `url` | `resolveUrl` | `string` via `esc_url_raw` |
| `wysiwyg` | `resolveWysiwyg` | `string` via `wp_kses_post` |
| `image` | `resolveImage` | `int` attachment ID (sideloads URL) |
| `gallery` | `resolveGallery` | `int[]` attachment IDs |
| `relationship` | `resolveRelationship` | `int[]` post IDs |
| `taxonomy` | `resolveTaxonomy` | `int\|int[]` term IDs (auto-creates terms) |
| `acfe_taxonomy_terms` | `resolveTaxonomyTerms` | `int\|int[]` term IDs (auto-creates terms) |
| *(unknown)* | *(default)* | raw value or `sanitize_text_field` |

---

## Sanitizer — method reference

| Method | Signature | Purpose |
|---|---|---|
| `cleanHtml` | `string → string` | Strips unsafe HTML via `wp_kses_post` |
| `parseBoolean` | `string → int` | Converts SIM/S/YES/1/TRUE → 1, else 0 |
| `formatTerms` | `string → array` | Splits comma/semicolon-separated term names |
| `formatRelationships` | `string → int[]` | Splits and casts IDs to int |
| `resolveOrCreateTerm` | `(name, taxonomy) → int` | Looks up or creates a taxonomy term |
| `sideloadImage` | `(url, postId) → int` | Downloads image, attaches to post; SSRF-guarded |
| `isUrlAllowed` *(private)* | `string → bool` | Blocks private IPs, non-HTTP(S) schemes |
