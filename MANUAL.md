# Mapper Package — Reference Manual

How the package actually works today. This file only tracks current behaviour.

## What this is

A MapServer-based GIS viewer, with two independent front ends sharing the same mapset-resolution
and permission layer:

- **Classic frameset** (`display_map.php`) — the original ported viewer. A real `<frameset>` of
  child iframes driving CGI requests to `/cgi-bin/mapserv`, MapServer doing all compositing
  server-side per request.
- **Leaflet viewer** (`display_map2.php`) — a modern single-page map embedded in the normal
  Bitweaver page shell, using standard XYZ/WMS tile layers.

Mapsets come from two sources, resolved through one shared function:
- **Real `Map` content objects** — uploaded `.map` files stored as Liberty attachments, with
  metadata (extent, layers, projection, etc) extracted into `liberty_xref`. The active,
  supported path.
- **The legacy registry** (`includes/mapsets_inc.php` + per-site `mapper_mapsets.php`) — a plain
  PHP array of mapset definitions, predates the `Map` content type. Still works, being phased
  out mapset-by-mapset as each one gets a real `Map` object instead.

## Classic frameset architecture

Top-level page (`display_map.php` → `html/map.html`) plus child frames (`ScriptFrame`,
`NaviFrame`, `FormFrame`, `ToolFrame`, `LinkFrame`, `MapFrame`, `LegendFrame`, `OverviewFrame`).

**Two independent JS contexts**: `scripts/param1.js` loads separately into both the top-level
page and `html/script.php` (ScriptFrame's own document) — two separate copies of its globals,
not one shared scope. Anything that needs to reach the actual map/navi logic must be set from
*inside* `script.php`, not the top-level page. `toolbar.js` and `common.js` both load directly
into `script.php` and share one plain JS scope with each other. Files in other frames
(`map_init.html`, `navi.html`, etc) reach `script.php`'s scope via `t = parent.ScriptFrame`,
then `t.<name>`.

**Frame load-choreography** — every child iframe's initial `src` points at a `_blank.html`
variant (a neutral placeholder before the server-resolved mapset config exists):
1. `map_blank.html`'s `Load1()` sets `ScriptFrame` → `parent.scriptURL` (i.e. `script.php`).
2. `script.php` resolves the mapset, then redirects `FormFrame`→`map_init.html`,
   `ToolFrame`→`tool.html`, `NaviFrame`→`navi.html`, `LinkFrame`→`link.html`.
3. `map_init.html` auto-submits a form to the MapServer CGI. The CGI response body **is**
   `html/form.html` — referenced as `WEB TEMPLATE` in the mapfile, won't turn up in a plain grep.
4. `form.html`'s `Load3()` redirects `MapFrame`→map image and `LegendFrame`→`legend.html`.

None of the 7 `_blank.html` files are dead leftovers — this whole choreography breaks if any are
removed without a replacement.

`scriptURL` and `styleURL` must both come from `html_head_inc.tpl` — `script.php`'s inline JS
reads `parent.styleURL` before its own `param1.js` has loaded; trimming to just `scriptURL`
produces a silent `href="undefined"` that 302-loops into a broken Overview/blank map, with
nothing throwing an error.

**Testing gotcha**: the browser's plain reload/refresh button mangles this choreography (looks
like a broken/stale render even with fresh code deployed) — reload via the address bar instead.
`.php`-served changes show up cleanly on next load, but plain `.html` files (`map.html`,
`navi.html`, etc) need a hard browser cache wipe.

## The `Map` content object

Plain `LibertyMime` content item (`mapper/includes/classes/Map.php`) — title + one uploaded
`.map` file, no own table. `content_id` is the sole identity. "Extra fields" that would
otherwise need an owned table go through generic `liberty_xref` rows instead:

| xref item | group | storage | meaning |
|---|---|---|---|
| `EXTENT` | `general` | `DATA` (JSON blob) | `{minX,minY,maxX,maxY}`, too long for `XKEY` |
| `SHPPATH` | `general` | `DATA` (blob) | `SHAPEPATH` as the mapfile wrote it — absolute for older maps, folder-relative (`.`, `data`) for maps following the folder rule below; too long for `XKEY` |
| `FOLDER` | `general` | `XKEY` (short) | The folder of the maps folder this map was loaded from — template `value`. Lets folder-relative paths be resolved; see *Self-contained map folders* |
| `EXCL` | `general` | `XKEY` (`'0'`/`'1'`) | Exclusive (radio-button) vs independent (checkbox) layer selection — template `value` |
| `OVERVIEWHEIGHT` | `general` | `XKEY` (int) | Per-mapset overview-box height override in `display_map2.php`; unset = 150px default — template `value` |
| `PROJECTION` | `general` | `XKEY` (short) + `XKEY_EXT` (full) | `init=epsg:27700` → `XKEY="epsg:27700"`, full original string in `XKEY_EXT(250)` — template `value` |
| `LAYER` | `layers` | `XKEY`=name, `XKEY_EXT`=name (no real alias yet), `DATA`=JSON `{type,status,group,data,visible,queryable,link}` | One row per mapfile layer, `xorder` preserves mapfile order |

`EXCL`/`OVERVIEWHEIGHT`/`PROJECTION`/`FOLDER` use the **generic `value` xref template**
(`liberty/templates/xref/view_value_item.tpl` / `edit_value_fields.tpl`) — value lives
directly in `XKEY` (VARCHAR(32) — short scalars only), `XKEY_EXT` (VARCHAR(250)) is a free-text
"Notes" field, no blob involved. `EXTENT`/`SHPPATH`/`LAYER` use the `text` template
(`liberty/templates/xref/view_text_item.tpl` / `edit_text_fields.tpl`), value in the `DATA` blob, since they routinely exceed 32 chars.
Writing one of the `XKEY`-based items goes through `Map::upsertSingleXref(..., $pUseXkey: true)`;
the blob-based ones use the default `$pUseXkey: false`.

All three of `EXCL`/`OVERVIEWHEIGHT`/`PROJECTION` are editable two ways: through the standard
generic xref group tabs on `edit.php` (`{jstabs}` / `loadXrefInfo()`/`$gXrefInfo`, same mechanism
every other Liberty content type uses), or — for `EXCL` and `PROJECTION` — automatically at
upload/parse time from the mapfile's own content (see below). There's no dedicated form field
for any of these on `edit.php` any more; that was tried and removed once the generic xref UI
covered it.

### Upload-time parsing (`Map::parseMapFile()`)

A private, depth-tracking block parser (no external MapServer-file library) that walks a `.map`
file's own block structure — every block-opening keyword (`LAYER`, `METADATA`, `CLASS`, `STYLE`,
`LABEL`, `PROJECTION`, `WEB`, `LEGEND`, `SCALEBAR`, `REFERENCE`, ...) appears bare, alone on its
own line, in MapServer's grammar; directives always carry an inline value (`NAME foo`,
`STATUS ON`). That distinction is enough to track nesting depth without knowing MapServer's full
keyword set. Extracts: `name` (mapfile's own `NAME`), `extent`, `shapePath`, `excl` (from a
`# MAPPER: EXCL=true|false` comment, see below), `projection` (the `PROJECTION` block's own
quoted PROJ.4 string), and one entry per `LAYER` block (`name`/`type`/`status`/`group`/`data`).

**Title fallback**: if the mapfile's own `NAME` is empty or literally `"Demo"` (a real, recurring
copy-paste artifact in several source mapfiles), the uploaded filename (minus extension) is used
as the title instead.

**The `# MAPPER: EXCL=true|false` comment convention** — a namespaced, non-standard comment this
parser specifically recognises, letting `EXCL` travel with the mapfile itself rather than
depending on a per-upload form checkbox (which can't sensibly apply one value across a whole
batch-archive import of many unrelated files). Precedence when storing: the mapfile's own comment
wins if present; otherwise, on a brand new object with no existing `EXCL` row, it defaults to
`'0'` (non-exclusive/independent-checkboxes) — exclusive is opt-in, never assumed. Genuinely
exclusive (pick-one-of-several-editions) mapsets need the comment explicitly.

**The `# MAPPER: DESCRIPTION=...` comment convention** — same idea for the description, so it lives
with the mapfile and survives a rebuild of the library. One comment line per paragraph, plain text
(escaped and wrapped in `<p>` when stored, so no HTML is needed):

    # MAPPER: DESCRIPTION=Base map from OpenStreetMap, openstreetmap-carto style.
    # MAPPER: DESCRIPTION=Pre-rendered tiles, zoom 6-18.

It fills the description only when none was supplied: a description typed on the upload or edit
form wins, and "Reload from disk" fills a blank description but never overwrites an edited one.

**Batch archive upload** (`upload_map.php`'s zip/tar.gz path, via `mapper_process_archive()`) —
one `Map` object per `.map` file found at the archive's top level, flat loop, no nesting.

**Load maps from folder** (`load_map.php`, linked from the upload page) — scans the *Maps folder*
admin setting (a filesystem path to the maps archive, or a folder inside the site's storage; no default - blank switches the page off, so set it per site to only the maps that
site should see; one `<name>/<name>.map` per subfolder), lists every map not
yet imported (a Map with the same slug counts as imported) with its `DESCRIPTION`, and imports the
ticked ones through the normal `Map::store()` path, at most 10 per submit. The list is re-scanned
on every request, so it always shows what is still outstanding. Several folders can hold the same
mapfile (the editions of a multi-edition map), so the list offers **one entry per title** (first folder wins) —
without that, a single ticked batch loads the same map several times over. Each import records the
map's folder (the `FOLDER` record); the map is then read in place from the maps folder —
see *Self-contained map folders*.

### Cross-server path self-heal (`Map::fixRelativePaths()`)

A real `Map`'s mapfile references its own package assets with relative paths in the *original*
source (`SYMBOLSET`, `FONTSET`, `TEMPLATE`, `HEADER`, `FOOTER`, `EMPTY`, `IMAGE` — e.g.
`"../html/form.html"`). MapServer resolves relative paths against wherever the mapfile *physically
sits*, which for an uploaded attachment varies by `content_id` (no stable relative offset back to
the package root) — so these get rewritten to **absolute** paths anchored at `MAPPER_PKG_PATH`
instead, at store time.

That absolute path is anchored to *whichever server did the uploading* — fine until that DB and
storage state gets copied to a different server or site with a different docroot layout.
`fixRelativePaths()` is therefore public and safe to call repeatedly — it matches either a relative `../` prefix *or* an
already-absolute `/srv/website/<any-domain>/mapper/...` prefix (any domain, including the
current one) and rewrites both to the *current* server's `MAPPER_PKG_PATH`. `resolve_mapset_inc.php`
calls it on every content_id resolve (idempotent, cheap no-op once already correct) — self-heals
across environment syncs automatically, no manual per-server fixup needed.

**What is covered now**: the same call also rewrites an absolute `SHAPEPATH` or `CONNECTION` under
another site's `storage/` onto the current site's own (`Map::siteStoragePath()`, which also
corrects a letter-case mismatch in the last folder name), normalises `IMAGEPATH` to the site's
`storage/maps/`, and resolves folder-relative paths (next section). **Still not covered**: the
`wms_onlineresource` WMS metadata string is genuinely site-specific and nothing auto-heals it —
cloning a site's `Map` attachments to stand up a new site needs it fixed by hand in every `.map`
file, or every real `Map` object silently reports the *source* site's address."

### Self-contained map folders (the folder rule)

A map's folder in the maps folder (`Maps/<name>/`) holds everything the map needs, so it can be
copied to another machine or site and still work: the mapfile, its data, `tiles/reference.png`, and
paths in the mapfile relative to the folder. How to author one, including the legend requirements,
is in `MAP-DESIGN.md`.

**How it is resolved.** Loading a map from the folder — the load page, or *Refresh* — records the
folder in the `FOLDER` record and rewrites the stored copy's relative `SHAPEPATH` and reference image onto
the folder's real place (`Map::folderStoragePath()`): the maps folder itself, `<maps folder>/<folder>`, which
every machine reaches through the one Maps folder setting. A map needs no link of
its own: the archive is read in place, like the media library's folders, and nothing is linked or copied into
`storage/`. The stored copy is checked on every resolve, so a copy made under the older scheme (paths through
`storage/mapper/<folder>` or `storage/mapper/_archive`) is repointed at the maps folder the next time it is used.
A map that reads its editions from sibling folders writes `SHAPEPATH ".."`, the maps folder itself. `SHPPATH` keeps the relative form, and the
viewer's "does the data exist here" check anchors it at the same place (`Map::recordedShapePath()`). A
relative path with no folder recorded is *unknown*, never tested against the process's working directory
(which differs between `display_map.php` and `html/script.php`).

Maps loaded before the rule have absolute paths. They keep working: another site's `storage/` path
is rewritten onto the current site's, with the case correction noted above.

**One deliberate exception**, shown in the archive tab as `OK (multi-edition)` rather than "to fix" (`Map::folderException()`): multi-edition maps
read their editions from sibling folders. A tile map is not an exception: its GDAL tile connector (`<name>_gdalwms.xml`,
named in the layer's `DATA`) sits in the map's own folder beside the mapfile, with `SHAPEPATH "."`, and the archive tab
reports `tile connector ... is missing from the folder` when it is not there.

**The Mapper Archive tab** (Mapper admin page) lists every map — the maps folder's files merged with
the loaded records — one line each: status (loaded / not loaded / not in folder), whether the record
has a description, whether the folder mapfile carries a `DESCRIPTION` comment, whether the reference
image exists *on the copy the viewer uses*, and a **Folder rule** column listing what in the folder
mapfile breaks the rule. **Refresh** replaces a loaded map's stored mapfile from its folder, keeping
the record, its description and its permissions (layers are re-read, so per-layer queryable flags
reset). **Refresh all from folder** (confirm-guarded) does that for every loaded map that has a mapfile
in the folder in one go — which also gives each map its `FOLDER` record, the key its tile cache lives under. A `.map` left in another folder under the same title (an old copy) is matched first if its
folder name sorts earlier — keep stale copies out of the maps folder (rename them to `.stale`).

**Operational notes**
- `FOLDER` must be registered as a record type on each site's database. A new install gets it from
  `admin/schema_inc.php`; an existing database needs one row, or the app never loads the record:

      INSERT INTO liberty_xref_item (item, content_type_guid, x_group, cross_ref_title, multiple,
        role_id, cross_ref_href, template, data)
      VALUES ('FOLDER', 'mapper', 'general', 'Maps Folder', 0, 3, '', 'value', NULL);

- Records are only loaded for users whose role may see the item's group, so `$this->mXrefInfo` can be
  empty for an account outside that role (the `root` login, a command-line script). Saving through
  it used to add a second copy of every record. `upsertSingleXref()` and `removeXrefItem()` therefore
  look rows up directly in the database (`xrefIdsForItem()`).
- Do not exercise a write path (a Refresh, an import) from a command-line script or as a user outside
  that role: use the web page as a normal admin account.

### `Map::expunge()`

`LibertyMime::expunge()` (the inherited default) only cleans up attachments — it deliberately
never calls `parent::expunge()`, so the actual content-deletion logic
(`LibertyContent::expunge()` — history, xrefs, permissions, favorites, the `liberty_content` row
itself) never runs on its own. `Map` overrides `expunge()` to call both halves explicitly. Reached
via `edit.php?content_id=X&delete=1`, standard `confirmDialog()`-then-`expunge()` two-step flow,
gated by the same `hasUpdatePermission()` check that already covers the whole page.

## Mapset resolution (`includes/resolve_mapset_inc.php`)

One shared function, `mapper_resolve_mapset( ?int $pContentId, string $pResolvedMapsetKey )`,
used by `display_map.php`, `display_map2.php`, `html/script.php`, and `render_tile.php` — so the
registry-merge logic and the content_id/xref lookup only exist in one place. Resolution order:

1. If `$pContentId` is given directly, skip straight to the content_id branch.
2. Otherwise, if a mapset key string was given, try it as a real `Map`'s **slug** first
   (`Map::lookupBySlug()` — see below). A match promotes it to the content_id branch.
3. If no real `Map` matched, fall back to the legacy registry array
   (`mapsets_inc.php` merged with the site's own `mapper_mapsets.php`), by key.
4. No match anywhere → `null`. Every caller can treat a `null` return as "not found" uniformly
   (`HTTP_NOT_FOUND` for a page, 404 for a tile) — no separate "explicit key given but missing"
   pre-check needed.

The content_id branch additionally gates on **"does the source actually exist on this server"**
— `SHPPATH`'s value must resolve to a real, readable directory, otherwise resolution fails (404)
even though the DB record itself is fine. This is the real-`Map` equivalent of the legacy
registry's `dataDir` field, driven by data extracted at upload time instead of a
manually-maintained registry entry.

Returns `['mapset' => [...], 'mapCgiPath' => ..., 'gdalWmsPath' => ..., 'resolvedKey' => ...,
'map' => ?Map]` — callers branch permission logic on whether `map` came back non-null
(protector-aware `$map->hasViewPermission()`/`verifyViewPermission()` for a real object, vs. the
registry's blanket `p_mapper_view` permission check otherwise).

### Slugs

`Map::slugify( $title )` — lowercase, non-alnum runs collapsed to `_`, trimmed. Computed on the
fly from the title, not stored — simplest option while still under active development; would need
revisiting only if link stability across later title edits becomes a real concern.
`Map::lookupBySlug( $slug )` does a linear scan over every `Map`'s title (fine at this project's
real scale — dozens of mapsets, not thousands). A real `Map`'s slug is tried *before* the
registry, so it naturally supersedes a stale registry entry sharing the same name — the intended
migration path, not something to guard against.

### Naming convention

A `Map`'s title and its `.map` file's own `NAME` directive are kept identical. Both feed into
things that need a clean, stable identifier: the title drives `Map::slugify()` (→ URL slug → tile
cache directory, see above and Tile serving & caching below), and MapServer's own `NAME` is used
as an XML/HTML-safe token internally (WMS capabilities, form names) — it does **not** accept
spaces, quotes, or a leading digit, so the convention has to hold at that layer regardless of what
the DB could otherwise tolerate.

Standard: **Title Case, underscore-separated, year trailing.** Acronyms such as `GB`, `OSM` and `RAS` are
kept fully uppercase as whole tokens rather than title-cased. Examples: `Meridian_GB_2014`,
`OSM_Carto_GB`, `VectorMap_District_GB_2020`, `RAS_250_2026`.

Renaming either the title or the `.map` `NAME` has two real costs, not just a cosmetic change:
existing links using the old slug break (`Map::lookupBySlug()` won't find the new one), and the
existing on-demand tile cache under the old slug is orphaned (not corrupted, just wasted disk
until a fresh cache builds under the new name). Worth deciding a mapset's final name before it
sees real traffic, rather than renaming casually afterward.

## Pretty URLs

All implemented as web server rewrites (nginx), supplied by the site's configuration:

- `/mapper/map/<name>` → `display_map.php?mapset=<name>` (classic frameset)
- `/mapper/map2/<name>` → `display_map2.php?mapset=<name>` (Leaflet)
- `/mapper/view/<name>` → `view.php?mapset=<name>` (metadata page)

`<name>` is tried as a real `Map`'s slug first, then a legacy registry key — see resolution order
above. `list_maps.php`'s own links go straight to `view.php?content_id=X` (via
`Map::getDisplayUrlFromHash()`, preferring the slug form when the title produces a non-empty
one) rather than the generic `/index.php?content_id=` dispatcher.

## Tile serving & caching

Two independent tile mechanisms, both ultimately reached via `/tiles/...` nginx locations, and
both storing their cache in a `tiles/` folder inside the map's own folder, so sites whose links reach
the same folder share one cache.

**The Maps folder setting** is a filesystem path to the maps archive, written the way the media
library's disk paths are: one value that reads the same on every machine, each machine deciding which disk
it is (a mount, or a link to the local copy). It can instead be a folder inside the site's `storage/`, which
also travels with the database, each machine linking that folder to its own disk. Nothing else needs linking:
a tile map's connector file travels in its own map folder, and a map reaches its folder through the setting.
A map
with no folder to cache in uses `storage/mapper/_tiles/`.

### `/tiles/mapsrv/<mapset>/<layer>/{z}/{x}/{y}.png` — on-demand cache for classic mapsets

For any mapset resolved through the classic MapServer CGI path (real `Map` objects and legacy
registry entries alike, except gdalWms-backed ones — see below). `display_map2.php` emits one
Leaflet `xyz`-type tile layer per registry `layerList` entry, pointed at this URL — the *same*
client-side code path already used for renderd-backed mapsets, no separate WMS branch in the JS.

Always routes through `render_tile.php` (mapper package, needs a full kernel bootstrap — this is
the "per-site" half of the mechanism, since resolving a mapset/layer needs that site's own DB) via
fastcgi, on both a hit and a miss — **no nginx-level `try_files` fast-path**, unlike the renderd
cache below. An earlier attempt at one (checking the shared absolute path before falling back to
PHP) hit a real nginx footgun (a `root /` override needed to resolve the absolute path leaked into
`$document_root` for the PHP fallback too) and was reverted as a precaution; never actually
confirmed broken, might be worth revisiting later. For now every on-demand tile request pays the
kernel-bootstrap cost even on a cache hit, unlike `tile.php`'s genuinely stateless reads below.

On a miss, `render_tile.php` computes the tile's bbox using standard Web Mercator (EPSG:3857)
tile-grid math, invokes `/usr/bin/mapserv` directly via `proc_open()` (as a plain CGI program,
`REQUEST_METHOD=GET`/`QUERY_STRING` env vars — same technique as the documented `mode=browse`
manual-testing recipe below) with an explicit WMS 1.1.1 `GetMap` request, and — only if the
response's `Content-Type` genuinely starts `image/` (never cache an error page/XML exception as if
it were a tile) — writes the raw PNG bytes to `Maps/<folder>/tiles/<layer>/<z>/<x>/<y>.png`, where `<folder>` is the map's
recorded folder (its `FOLDER` record — see *Self-contained map folders*), so the cache sits inside the map's
own folder and is the same path on every machine. A map with no recorded folder (loaded before folders were
recorded) falls back to the title slug until it is refreshed. If
that still doesn't produce a real file (genuine render failure, or a legitimate no-data
coordinate — can't cleanly tell those apart from mapserv's output alone), returns **404, not
502** — a 502 means "upstream is down", which this isn't; 404 matches `tile.php`'s own convention
for "no tile here" and avoids reading as a real outage to any log/monitoring tooling.

**Ownership gotcha**: this cache directory needs to be writable by the user PHP-FPM runs as. `Maps/`
also holds archive source data that may be owned differently, and a recursive `chown` across the
*whole* `Maps/` tree can silently block every on-demand tile write, surfacing as a confusing wall of
502s with nothing useful in any log (PHP never throws here — it's a deliberate, silent
`mkdir()`/`file_put_contents()` failure, not a crash). Check ownership first if on-demand tiles ever
stop caching.

**Known WMS gotcha**: MapServer 8.x rejects a `GetMap` request without an explicit `STYLES` param,
even an empty one (`"Missing required parameter STYLES"`) — Leaflet's own WMS layer always sends
this automatically as part of its default options, but a direct `proc_open()` call doesn't get it
for free.

**`http_build_query()` gotcha**: pass an explicit `'&'` as the third (separator) argument. Left to
the default, it uses whatever `arg_separator.output` says in `php.ini` — which can be `&amp;`,
silently truncating every param after the first as far as `mapserv`'s own CGI query parser is
concerned (it just sees one long garbled key after the first genuine `&`).

The cache directory itself is unbounded — no size cap or cleanup cron exists yet (a newer
mechanism than `storage/maps`', which does have one — see below). Worth building if it grows
enough to matter; not pre-built speculatively.

### `/tiles/<style>/{z}/{x}/{y}.png` — shared renderd/OSM tile cache

For mapsets backed by a pre-generated `renderd`/`mod_tile`-style tile cache — detected in
`display_map2.php` by the presence of a `*_gdalwms.xml`
sidecar file in the map's own folder (the same GDAL WMS/TMS connector the classic mapfile's own `DATA` directive
already points at). Served by a shared, domain-independent `tile.php` belonging to the web server setup rather than this package (no kernel
bootstrap — genuinely stateless, reads straight from renderd's own metatile files under
`Maps/<style>/tiles/` on disk). `display_map2.php` strips the sidecar's `<ServerUrl>` down to its
path component (`parse_url(..., PHP_URL_PATH)`) so the browser fetches same-origin rather than a
hardcoded absolute hostname that would always resolve to whichever server public DNS points at,
regardless of which server actually served the page — the XML's own `<ServerUrl>` stays absolute,
since GDAL's server-side WMS fetch (the classic `display_map.php` path) genuinely needs a real,
curl-able URL.

**Who can fetch these tiles.** This route does no permission check and has no zoom limit: it is stateless, and a
tile that exists on disk is served to anyone who asks for its URL. (The classic on-demand route above is different — it
checks the map's view permission on every request.) The viewers themselves are not the exposure; direct reads of the URL
are. Two things limit what is reachable, and either is enough on its own: *what is in the cache* (a machine that holds
only the coarser zoom levels returns 404 for the rest) and *who can reach the host* (an allowlist or login in front of
it). If finer zoom levels ever need restricting to registered users while the full cache is present, the check belongs
on the site-vhost `/tiles/` route (an `auth_request` for the finer levels, as the attachments route already does), not
in the viewer, and MapServer's own server-side fetch through the connector's `<ServerUrl>` carries no browser session,
so that fetch needs a path the check lets through. Not built.

nginx include order matters for this one: the `/tiles/...` regex location must be defined
*before* the generic `\.(js|css|png|...)$` static-asset catch-all in the same vhost, or the
catch-all wins nginx's first-matching-regex race and 404s every tile request before `tile.php`
ever runs.

## Storage layout

- **The maps folder** (the *Maps folder* setting, outside `storage/`) — each map's source raster/vector
  data (`SHAPEPATH`), tile connector and tile cache, in `<name>/`. Server-side only (mapserv reads it
  directly off disk, never over HTTP), shared by every site on the machine, so the data is not duplicated
  per site. A `<name>/source/` folder can hold the original download the map was built from. A mapfile that
  layers several editions as exclusive layers carries a copy in each edition's own folder, since each
  edition is a map in its own right.
- **`storage/mapper/_tiles/`** — the on-demand tile cache of an uploaded map that has no folder in the maps
  folder.
- **`storage/maps/`** — MapServer's own generated CGI output (`IMAGEPATH`/`IMAGEURL`) for the
  classic frameset path. *Is* served by nginx. Each render is a uniquely-named, never-revisited
  file, so run a daily job that deletes anything more than a couple of days old.
- **`Maps/<mapname>/tiles/`** — the on-demand cache described above, shared by every site. No
  cleanup mechanism yet.
- **`storage/attachments/`** — standard Liberty attachment storage; a real `Map`'s uploaded
  `.map` file lives here (`<bucket>/<content_id>/<filename>.map`), gated by the generic
  `storage/attachments/` `auth_request` nginx location.

Leave `storage/maps` and `storage/mapper` out of any job that copies a site's `storage/` elsewhere
for backup: it is source or generated map data, and a sync from a machine holding less of it would
trim the destination.

## MapServer CGI semantics (verified empirically)

- `imgbox`/`imgxy` (drag-zoom/pan) are **pixel-space** — `mapserv` converts using `mapsize`,
  also submitted with the form. Don't pre-convert to geographic coordinates.
- `mapext` is the *target* extent; `imgext` is the *previous frame's* extent (used for
  click-to-geo math) — genuinely different fields.
- The `<!-- MapServer Template -->` magic line is required only for `WEB TEMPLATE`, `LAYER
  HEADER`/`FOOTER`/`TEMPLATE`, and `WEB EMPTY` files — not plain browser-loaded files, not
  `LEGEND TEMPLATE` (a different fragment-substitution path).
- Given a mismatched extent/`mapsize` aspect ratio, MapServer's default extent-adjustment is
  `contain`-style (expands the *looser* axis, never crops) — the classic frameset's own
  `computeCoverExtent()` in `scripts/toolbar.js` implements a `cover`-style fit on top of this
  where needed (Full Extent, initial load).
- `mode=map` CGI testing never exercises `IMAGEPATH`/`WEB TEMPLATE`/`REFERENCE` at all — only
  `mode=browse` does. A mapfile that renders fine under `mode=map` can still break
  `mode=browse`. Always test the real deploy target's actual `mode=browse` path, as the `nginx`
  user, with env vars passed explicitly through `sudo` (`-E` alone isn't enough):
  ```
  sudo -u nginx REQUEST_METHOD=GET QUERY_STRING="map=...&mode=browse&layers=..." \
    MS_MAP_PATTERN="..." mapserv
  ```
- MapServer 8.6.5 dropped MAP-level `TRANSPARENT` and WEB-level `MINSCALE`/`MAXSCALE` (replaced
  by per-`LAYER` `MAXSCALEDENOM`/`MINSCALEDENOM`) — a mapfile without per-layer scale tiers on a
  dense point/label layer can produce a solid-colour smear at whole-country zoom.
- MapServer's CGI `layers=` parameter matches against both layer *and* `GROUP` names — giving a
  layer the same name as its own group means any request naming the group re-activates every
  member layer regardless of their own individual toggle state.

## Permissions

Four permissions, checked through the standard `LibertyContent` mechanism (`mViewContentPerm`/
`mUpdateContentPerm`/`mAdminContentPerm` on `Map`):

| Permission | Default role | Lets the user |
|---|---|---|
| `p_mapper_view` | Anonymous | view and list map archives (the list page, the viewers, the map tiles) |
| `p_mapper_create` | Editors | upload a new map |
| `p_mapper_edit` | Editors | edit a map and its layers |
| `p_mapper_admin` | Administrators | administer map archives |

(Earlier versions had a second, registered-only permission for viewing archives, `p_mapper_list_maps`, next to
`p_mapper_view` for a public demo map. The demo map is now an ordinary map, and one permission is enough: the
default is that maps are visible to everyone, and a map that should not be is restricted as described below. An
existing installation keeps the old permission row, unused; give `p_mapper_view` to the roles that held it, then
delete the old one on the Permissions admin page.)

### Securing maps

Mapper uses Liberty's general security model - nothing here is mapper-specific - at three levels, from broad to fine:

1. **The whole package.** Take `p_mapper_view` away from Anonymous (and give it to Registered, or to the roles you
   choose) and every map needs a login. The top-bar *Mapper* menu follows the same permission, so someone without it
   does not see the menu either.
2. **One map.** A map is a Liberty content object, so the **protector** package can restrict it to chosen roles.
   `Map::load()` calls the content-load hook that protector uses, so the restriction holds in every place a map is
   read: the list, the details page, both viewers and the tile requests. A user outside the roles gets the normal
   permission response, not an empty map. Use this for licensed or private data.
3. **The rows of a map.** A map's settings (extent, data folder, projection and its layers) are `liberty_xref` rows
   in the `general` and `layers` groups. Every xref group and item has a role, and a row is shown only to someone
   who has that role - and the viewer reads these rows through the same filter. The mapper creates them for
   **Anonymous**, since the viewer cannot draw a map without its layers and the rows hold only technical settings;
   if a group or item is raised to a higher role, everyone below it sees a map with no layers and the message
   *The requested map could not be found*. To keep a map private, restrict the map (2), not its rows.

Tiles follow the same rule for a map object: the on-demand tile route (`/tiles/mapsrv/...`) always goes through
`render_tile.php`, on a cache hit as well as a miss, and that script applies the same view check, so a restricted
map's tiles are refused to someone outside its roles. Two kinds of tile are **not** checked, because the web server
hands them out without starting PHP: the shared OpenStreetMap-style tile cache (`/tiles/<style>/...`, served by
`tile.php`, which has no knowledge of maps or users) and any pre-tiled historic imagery set served straight from disk.
Both are meant to be public data; do not put anything confidential in a mapset served that way (see *Tile serving
& caching*).

The legacy registry path (a mapset defined in a site's registry file rather than as a map object) has no per-object
granularity: it needs `p_mapper_view`, and nothing finer.

## Deployment

Site mapfiles and `/etc/mapserver.conf` are not part of this package. `mapserver.conf`'s
`MS_MAP_PATTERN` must allow both the package tree and Liberty attachment storage, for example
`^/srv/website/[^/]+/(mapper/|storage/attachments/)`, so that a `Map` object's uploaded file can be
handed straight to MapServer.

## Track view (`display_track.php`)

`display_track.php?xref_id=N` draws one GPS track stored by the `health` package as a `TRACK` xref row (health's MANUAL, "GPS tracks"), on a
Leaflet map with the same tile layers as `display_map2.php`. Access is the row's own, not a mapper permission: the owning item's view
permission, then the row's visibility for the viewer; a missing row and a hidden one both answer 404. Tiles come from the `mapper_track_tiles`
setting (a host-relative XYZ URL, default `/tiles/osmcarto-gb/{z}/{x}/{y}.png`). `&raw=1` draws the full-resolution line from the raw location
file instead, through health's `healthTrackRawFeature()`; without the health package the page shows only the stored line and offers no raw link.

## Known limitations (as of writing)

- Legacy registry mapsets have no per-object permission granularity (see Permissions above).
- The on-demand tile cache has no size cap or cleanup job.
- `EXTENT`'s JSON and `LAYER`'s per-layer metadata still use the `text` template, so they render as
  raw escaped JSON text. Liberty now has `json-text` and `json-list` xref templates (decode and show as a
  name/value list); switching these two items to one of them is not done.
- No "create a mapset from scratch" flow (`create.php`) — every mapset still needs an
  actually-authored `.map` file uploaded. Building one would need the DB to additionally capture
  `PROJECTION` (done), per-layer `CLASS`/`STYLE` (colour/symbol — not captured), and per-layer
  `MAXSCALEDENOM`/`MINSCALEDENOM` (not captured) at minimum; `REFERENCE`/`LEGEND` settings,
  `CONNECTIONTYPE`/`TILEINDEX` for GeoPackage/raster-tile sources would matter for a fuller
  version.
- No Print action yet (planned to match `stock`'s BOM print) — wants the JSON xref display tidied
  up first.
- `overviewHeight` currently only has a numeric-pixel form; no per-mapset aspect-ratio or
  auto-fit alternative.
- A legacy registry mapset's `mapper_mapsets.php` key and its `Maps/<name>/` archive folder name
  are independent naming spaces with nothing keeping them in sync, so a mismatch silently creates a
  second, orphaned cache folder. A real `Map` used to have the same problem — its cache was keyed on the
  title slug, which differs from the data folder's (dataset-derived) name on almost every map, so each
  machine grew a second cache-only folder next to the real one and tiles cached on one machine were never
  found on another. A `Map` with a recorded folder now caches inside that folder; one without (not yet
  refreshed) still uses the title slug.
