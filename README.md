# FTD Importador Dinâmico

WordPress plugin for visual JSON import with dynamic field mapping to Custom Post Types (CPTs) and ACF fields.

## Requirements

| Dependency | Version |
|---|---|
| WordPress | 6.0+ |
| PHP | 7.4+ |
| Advanced Custom Fields | Optional (required for ACF field support) |

## Installation

1. Clone or copy the `ftd-importador-obras/` folder into `wp-content/plugins/`
2. Activate the plugin in **WordPress Admin → Plugins**
3. The menu item **Importador FTD** will appear in the sidebar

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
3. Click **Processar Importação**

The plugin creates or updates posts and reports how many were processed along with any per-row errors.

## JSON format

The file must be a JSON array of objects. Each object represents one post.

```json
[
  {
    "post_title": "Book title",
    "post_content": "Full description…",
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
| `relationship` | Comma-separated post IDs |
| `taxonomy` / `acfe_taxonomy_terms` | Comma or semicolon-separated term names (auto-created if missing) |

## Architecture

```
ftd-importador-obras/
├── ftd-importador-obras.php   Plugin entry point, bootstraps autoloader
├── Makefile                   Distribution helpers (make zip)
├── src/
│   ├── Autoloader.php         PSR-4 style class autoloader
│   ├── Admin/
│   │   ├── AdminPage.php      Registers WP admin menu page
│   │   └── views/
│   │       └── main-page.php  Admin UI + JavaScript (two-step import flow)
│   ├── Common/
│   │   └── Sanitizer.php      Shared sanitization utilities
│   └── Importer/
│       ├── AjaxHandler.php    AJAX endpoints: prepare mapping + execute import
│       ├── DynamicImporter.php Per-row import logic (CPT-agnostic)
│       ├── FieldTypeResolver.php ACF schema loader, maps types to correct values
│       ├── ObraImporter.php   Legacy fixed importer for the `obra` CPT
│       ├── BatchProcessor.php Legacy batch CSV importer
│       ├── CsvParser.php      Memory-efficient CSV row generator
│       └── JsonParser.php     JSON file row generator
└── tests/
    ├── TestSanitizer.php
    ├── TestCsvParser.php
    ├── sample-import.json     Sample with real FTD field structure
    └── sample-import-claude.json
```

### AJAX endpoints

| Action | Handler | Description |
|---|---|---|
| `ftd_prepare_mapping` | `AjaxHandler::handlePrepareMapping` | Receives file + CPT, returns JSON keys and WP fields |
| `ftd_execute_import` | `AjaxHandler::handleExecuteImport` | Receives mapping + upsert key, processes all rows |

Both endpoints require the `manage_options` capability and a valid nonce (`ftd_upload_json`).

## Security

- **Nonce + capability** checked on every AJAX request
- **File size** capped at 10 MB; **MIME type** validated via `finfo` before parsing
- **Temp files** written to the system temp directory (`wp_tempnam`), never to the public uploads folder
- **SSRF protection** — image URLs are resolved to IP before sideloading; private/reserved ranges are blocked
- **Field name allowlist** — mapping keys are validated against the live ACF schema and registered taxonomies; arbitrary post-meta keys are rejected
- **XSS-safe admin UI** — field labels and keys are inserted via `textContent`/`createElement`, never `innerHTML`

## Distribution

```bash
make zip
```

Creates `../ftd-importador-obras.zip`, ready to upload via **WordPress Admin → Plugins → Add New → Upload Plugin**. The archive excludes `.git/`, `tests/`, `tools/`, and `.DS_Store`.
