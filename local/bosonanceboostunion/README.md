# Bosonance Boost Union manager

`local_bosonanceboostunion` provides a single administration page and guarded
web-service configuration for Boost Union. Alpha release **0.2.0** targets
Moodle **5.3** (minimum build `2026100501`) and Boost Union **v5.3-r3**
(`2026100504`) or later compatible 5.3 releases. New theme versions still
require staging validation.

## Coverage

The manager discovers settings from Moodle's native administration tree
instead of maintaining a second hard-coded settings inventory. It combines
Boost Union's compact navigation tree and full settings tree.

| Area | Management |
| --- | --- |
| Settings overview | Native overview link |
| Look, Feel, Content, Functionality, Accessibility | Discover saved settings, inspect values/types/choices/defaults, preview/apply supported values, open full native forms |
| Flavours | Reviewed resource operations for creation, editing, assignment, files and ordering; native editor remains available |
| SCSS snippets | Inspect, enable/disable and order individual snippets; use the native upload setting for custom snippet files |
| Smart menus | Reviewed menu/menu-item management, visibility and ordering |
| Recommendations | Inspect, mute/unmute and separately confirmed, single-recommendation autofixes |

See the [specialised resource API guide](docs/resources.md) for action schemas,
native semantics and limitations. Recommendation autofixes can affect
core/third-party settings and require a separate explicit confirmation; they
are never run by ordinary settings patches. This plugin does not replace the
theme or make native editors subject to its write gate.

Supported settings include text, HTML, colours, SCSS, checkboxes, select,
multiselect, multicheckbox, theme datetime and stored-file controls. Headings
and other non-saving controls are excluded. Forced settings are read-only;
unrecognised setting classes remain available through their native editors.

## Installation

1. Back up the database and `moodledata`; rehearse on an isolated staging site.
2. Install the required Boost Union theme first. Copy `bosonanceboostunion/`
   into the Moodle web root's `local/` directory (`public/local/` in Moodle 5.3).
3. Run Moodle's normal plugin upgrade **on the intended site**.
4. Open **Site administration > Appearance > Bosonance Boost Union manager**.
   The plugin's write controls are also under **Plugins > Local plugins**.
5. Writes default to disabled. Enable only after reviewing and testing.

Access requires a **site administrator**, `moodle/site:config`,
`theme/boost_union:configure` and `local/bosonanceboostunion:manage`.
Delegating the capability to an ordinary user does not grant access.

For web services, enable Moodle REST and create a restricted external service
containing only the required functions below. Authorise a dedicated site
administrator and protect its token like an administrator password; use
Moodle's token restrictions. Remote applies require an HTTPS site URL;
loopback development URLs are allowed. There is no anonymous or student API.

The sibling Python CLI supports catalog inspection, saved reviews, verified
applies, private draft uploads, portable settings backups/restores, resource
management and slider shortcuts. See its
[CLI guide](https://github.com/tuhinkhanrah/bosonance-moodle-cli/blob/main/docs/moodle-boost-union-cli.md)
for commands and disposable local REST tests.

## Web services

### `local_bosonanceboostunion_get_catalog`

Parameters: `offset=0`, `limit=100` (1-200).
Returns `{"json":"..."}`. Decode `json` to obtain `themeversion`,
`enablewrites`, `total`, `pages` and the paginated `settings` list.
Each setting includes its full `name`, label, description, native class,
page/URL, current `value`, `default`, `choices`, `readonly`, `input` and
`apiwritable`. Theme select controls additionally expose their effective
`courseoverride` flag. Descriptions contain native HTML, not plain text.

### `local_bosonanceboostunion_configure`

Parameters:

- `payload`: JSON object containing 1-1000 changes, maximum 1 MiB.
- `dryrun=true`: preview only; no setting writes or update callbacks.
- `expectedhash=""`: use the exact `planhash` from the preview for apply.
- `backupconfirmed=false`: must be true for apply, with manager writes enabled.

Example payload:

```json
{
  "settings": [
    {"name": "theme_boost_union/scss", "value": "body { color: #222; }"},
    {"name": "theme_boost_union/scsspre", "value": "$primary: #245c98;"}
  ]
}
```

First call with `dryrun=true`. Review `changesjson`, then submit the **same**
payload with `dryrun=false`, `expectedhash=<returned planhash>` and
`backupconfirmed=true`. Returns `dryrun`, `planhash`, and JSON `changesjson`
keyed by setting name, containing `before`, `after` and, on apply, `saved`.
Use `saved` to inspect native normalisation.

Input shapes:

- `scalar`: string or integer; use exact catalog choice keys for selects.
  Checkbox values are native string/integer values, not JSON booleans.
- `choice-list`: JSON array of multiselect choice keys; `[]` clears it.
- `choice-map`: JSON object mapping multicheckbox choice keys to `0` or `1`;
  omitted choices are unchecked.
- `timestamp`: non-negative integer Unix timestamp; `0` clears a date.
- `draft-item-id`: positive integer identifying an existing draft area in the
  **calling administrator's user context**. Upload through Moodle's native
  file facilities first. Paths, URLs and arbitrary file IDs are not accepted.
  Native file constraints apply.

For theme selects supporting course overrides, an optional boolean
`courseoverride` explicitly updates that flag. Omitting it preserves the
existing flag. Other setting flags are not changed by patches.

Instead of `value`, supply `"action":"reset"` to restore a native setting's
default (including its default course-override flag, where supported).
For file controls the native default is an empty area. Supply
`"action":"clear"` to explicitly remove all files in that control's area.
Both actions omit `value` and `courseoverride`; mixing them is rejected.
Their previews create no files or drafts. An empty owned draft is created
only during apply, then passed to the native writer and update callback.

```json
{"settings":[
  {"name":"theme_boost_union/scss","action":"reset"},
  {"name":"theme_boost_union/logo","action":"clear"}
]}
```

### `local_bosonanceboostunion_export_settings`

Parameter: `namesjson="[]"`: JSON list of up to 1000 full setting names;
an empty list exports every API-writable setting. Returns `{"json":"..."}`.
The portable document has `schema_version=1`,
`document_type="bosonance-boost-union-settings-backup"`, `themeversion`,
`source_url`, `settings` and `excluded`. Each entry includes `name`, `input`,
effective `value`, optional `courseoverride`, and for file controls a `files`
list with filename/path/MIME, byte count, SHA-256 and base64 content.
Forced/native-only settings are listed in `excluded`, not silently dropped.
Absent stored scalar values are exported as their effective native defaults,
not as a raw database snapshot.

Export reads native file areas without preparing drafts or writing settings.
The version-pinned `stored_files` subclass exposes inherited protected area
metadata because Moodle 5.3 provides no public accessor; it never reflects
private fields or guesses file-area names. Staging tests must be rerun when
upgrading Moodle's stored-file control.

Limits: 8 MiB per file, 32 MiB total binary content per export. Use selections
for larger sites. Restore uses ordinary owned drafts and a single reviewed
settings patch (1000 settings/1 MiB patch limit); native file and HTTP upload
limits also apply. The CLI validates file hashes before upload and requires
the same native theme version. A restore preview can create private drafts
but does not change theme settings. Treat backup and review files as private.

**Scope:** settings and their associated files, including slider images
and uploaded snippet files. This is not a full Moodle backup: it does
not include Flavour/menu records, individual snippet enabled/order records,
course assignments, recommendation side effects, core settings or third-party configuration. Use the resource APIs
to inspect those records and full database + `moodledata` backups for disaster
recovery. Portable settings files do not remove the apply backup requirement.

### Specialised resource functions

- `local_bosonanceboostunion_get_resources`: paginated inventory and operation
  schemas for `menus`, `menuitems`, `flavours`, `snippets`, `recommendations`.
- `local_bosonanceboostunion_manage_resource`: preview/apply one operation
  using a saved hash, the administrator/write gates and backup confirmation.

See [resource operations and examples](docs/resources.md). Use a separate
resource review rather than submitting a resource operation to `configure`.

## Safety and limitations

- Unknown, duplicate, out-of-scope and forced settings are rejected. Select
  values are checked before native writers can silently discard bad choices.
- Preview is a preflight, **not** an SCSS compilation, rendering check or
  complete native write-time validation. Native date dependencies and other
  write-time checks run on apply in native administration order. Colour
  syntax and normalisation use the native colour-picker writer on apply.
- A SHA-256 preview binds the payload, administrator, site URL, all stored
  resolved defaults, theme configuration, system-context theme files and submitted draft
  contents. Changes require a new preview. The hash is not an expiring or
  one-use authorisation token: normal administrator/write gates still apply.
- Manager operations share a lock. Native editors do not honour that lock;
  avoid concurrent edits, especially between the apply check and write.
- Native writers execute in one database transaction. A write-time failure
  rolls back database changes and clears the theme configuration cache.
  File-content blobs and external side effects are not database transactions.
- Native post-write callbacks run **after commit**. If one fails, the API
  still attempts the remaining settings callbacks and explicitly reports that
  settings were saved; purge caches and review the native editor. Do not
  assume a reported callback failure means rollback.
- The plugin audit event contains setting names only. Moodle's normal
  configuration history can retain setting values. Restrict administrator,
  log and backup access; do not put credentials in SCSS or other theme fields.
- Catalog and patch results contain site configuration; do not expose them
  publicly. No live installation or site configuration is changed merely by
  adding this source directory.

## Tests

Install the theme and plugin into a **dedicated Moodle PHPUnit installation**
with its own `phpunit_prefix` and `phpunit_dataroot`, then run from that
installation's root:

```bash
vendor/bin/phpunit --test-suffix _test.php public/local/bosonanceboostunion/tests
```

Tests cover native settings/navigation discovery, pagination and return
schemas, administrator and HTTPS gates, preview/apply, stale/site/user
bindings, invalid inputs, native transaction rollback, dependent datetime
ordering, preserved course overrides, private drafts, theme/draft file
fingerprints and value-free plugin audit events.
Additional cases cover reset defaults/flags, no-write file-clear previews,
native file removal, file-aware export integrity and full-catalog restore
preflight, callback-failure reporting/continuation, native resource lifecycle,
menu/item ordering and reparenting, Flavour images/assignments, snippet files
and confirmed recommendation autofixes.
The CLI repository contains disposable-site REST smoke tests.

Release 0.2.0 was validated on isolated Moodle 5.3.1 / PHP 8.4 / MariaDB
with the local Boost Union v5.3-r3 checkout: 35 Moodle tests (209 assertions),
114 Python CLI/shared-transport tests and 86 real CLI REST checks passed.
A full 586-setting backup and one reviewed restore, including two binary
files, passed native writes and read-back verification. Active-theme slider
HTML and compiled stylesheet delivery were also checked. This is not a
cross-browser visual certification or a stable-release declaration.
