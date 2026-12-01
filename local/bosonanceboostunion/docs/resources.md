# Boost Union resource management

The local plugin exposes read-only inventories and preview/apply management for the Boost Union resource families:
`menus`, `menuitems`, `flavours`, `snippets`, and `recommendations`. All calls require a site administrator with the
plugin's existing management capabilities.

## Inventory

`local_bosonanceboostunion_get_resources(resource, offset = 0, limit = 100)` returns a `json` string containing:

```json
{
  "resource": "menus",
  "total": 1,
  "items": [],
  "schema": {"operations": [], "fields": {}}
}
```

`resource` must be one of the five family names. Pagination is zero-based; `limit` is 1–200. Records and recommendation
statuses are obtained from Boost Union's native classes. Uploaded files are represented by names and SHA-256 hashes,
not file contents.

## Preview and apply

`local_bosonanceboostunion_manage_resource(payload, dryrun = true, expectedhash = "", backupconfirmed = false)`
accepts a JSON object with `resource`, `action`, `id`, and optional `fields`. IDs are numeric for ordinary resources:
`id: 0` is used only for create, and existing records require a positive ID. A successful preview returns
`dryrun`, a 64-character SHA-256 `planhash`, and `changesjson`, a JSON object containing `resource`, `action`, `before`,
and `after`. A preview does not write.

To apply, repeat the exact payload with `dryrun: false`, the preview's `expectedhash`, and `backupconfirmed: true`.
Writes must also be enabled in plugin settings and pass the existing local/HTTPS safety check. Plans are bound to the
actor, site, payload, current resource records, resource file hashes, and owned draft contents; a stale plan is rejected.
Each apply handles one resource and uses the global `local_bosonanceboostunion/settings` lock and a database transaction.
The reviewed projection and theme/manager versions are included in the hash. Recommendation autofix also binds
current core/plugin configuration, including forced configuration, rather than only the displayed recommendation status.
The apply result keeps `after` as the validated projection and adds `saved` with the actual committed record read back
from Boost Union, plus `id` where applicable (`saved` is `null` after deletion). A callback/cache failure after commit
reports that the resource was saved.

Example:

```json
{
  "resource": "menus",
  "action": "create",
  "id": 0,
  "fields": {
    "title": "Help",
    "description": {"text": "", "format": 1},
    "location": [1]
  }
}
```

## Supported actions

* **Menus:** `create`, `update`, `delete`, `move_up`, `move_down`, `set_visible`. Update fields include the native
  description editor object, locations, menu mode/type, role/cohort/language/date restrictions, and presentation options.
  `set_visible` requires `fields.visible` (`true`/`false` or `0`/`1`).
* **Menu items:** `create`, `update`, `delete`, `move_up`, `move_down`, `set_visible`. Item fields include parent menu,
  type-specific URL/mail data, dynamic-course categories and display choices, role/cohort/language/date restrictions,
  responsive visibility, and active course custom-field values. Menu, role, cohort, category, language, and native
  choice references are validated. Static links reject script schemes; mail-to addresses use Boost Union validation.
  Moving an item to another parent menu preserves sibling order in both menus; `sortorder` is its insertion position
  in the target menu, not a global order.
* **Flavours:** `create`, `update`, `delete`, `move_up`, `move_down`. Native flavour fields and application assignments
  are preserved when omitted. `applytocohorts_ids` and `applytocategories_ids` are lists of existing IDs; enabled
  assignment rules require at least one ID. The four `flavours_look_*` file fields accept an owned user draft-item ID
  containing exactly one image. To remove an existing image, an update may include top-level
  `clearfiles: ["flavours_look_logo"]` (or another of the four native file field names); do not also submit that field
  in `fields`. `look_rawscss` and `look_rawscsspre` use the native SCSS compiler validation. Theme flavour cache events
  and theme cache resets run after commit.
* **Snippets:** `create`, `update`, `delete`, `move_up`, `move_down`, `set_visible` (maps to native `enabled`). Only
  uploaded snippets can be created, have content changed, or be deleted; built-ins remain read-only except for enabled
  state and ordering. `fields.file` is an owned draft-item ID containing exactly one `.scss` file with valid Boost Union
  snippet metadata and optionally one matching preview image whose extension is one of Boost Union's native preview
  extensions. `fields.enabled` and `fields.visible` accept boolean or `0`/`1`; `sortorder` is positive.
  On PHP builds without `GLOB_BRACE` (such as Alpine/musl), built-in snippet metadata uses a local portable preview
  search matching Boost Union v5.3-r3; other snippet handling remains native. This fallback is pinned to theme version
  `2026100504` and explicitly requires review before it is used with a newer version.
* **Recommendations:** inventory inspection plus `mute` and `unmute`. These use Boost Union's recommendation manager.
  A single `autofix` can be applied only for a recommendation whose native class supports it. Its payload must include
  `fields: {"id": "<native recommendation id>"}`, `id: 0`, and the additional explicit `confirm: true` flag. Autofix is
  one item per call; no action URLs are followed and no network request is made by this manager. Its preview hash also
  binds current core and plugin configuration and core logo, compact logo, and favicon files, without exposing values.

Fields not listed for the selected action are rejected. Omitted update fields retain their current values. File inputs
must be draft item IDs owned by the current administrator; arbitrary paths, upload URLs, and foreign draft IDs are not
accepted. Built-in snippet source files and recommendation details are not editable through this API.
