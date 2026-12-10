# v2.0.0
## 12/10/2026

1. [](#new)
    * Short-form blueprints: a title, `form.fields` and a few field hints (`list`, `search`, `filter`) give a full directory, with storage, list columns, search, menu, route and permissions filled in by Grav 2.2.43
    * Short-form blueprints (no `config.admin` and no `config.data.storage`) get a `flex.<type>` permission group, listed under Flex Directories; the generic `admin.flex-object.*` grants keep working for them. A full blueprint without `config.admin` keeps the generic grants it used with 1.4
    * The directories overview reports each directory's object count, last change, what the caller may do (`can`) and its export formats, and can list blueprints that are not enabled yet (`include=available`)
    * Directory metadata lists every data field with its filter control (yes/no, choice, date range, number range or text), whether the caller may export, and whether objects keep their own media
    * Typed list filters: `filters[field][from]`, `[to]`, `[contains]` and lists of accepted values, alongside the exact matches that already worked
    * List columns can be chosen per request with `fields=a,b,c`
    * `POST /flex-objects/{type}/batch` updates or deletes up to 500 objects in one request and reports every key on its own
    * Export as CSV, JSON or YAML of the current list view (search, filters, sort and selected keys applied)
    * Draft media: files added while creating an object wait in a private draft owned by the uploader and move into the object's folder when it is saved. An upload answers with the names the files were stored under in `meta.uploaded`, and a create that could not move some of them answers with `meta.media_failed` and keeps the draft
    * `GET /flex-objects/{type}/count`, used for live sidebar counts in Admin2
    * `bin/plugin flex-objects doctor` checks every directory for broken YAML, missing files and classes, unwritable storage, unknown list or search fields and directories no group may use; super admins see the same findings in Admin2
    * `bin/plugin flex-objects new <type>` writes a starter short-form blueprint with the trash on, with `--storage` and `--enable`
    * New `flex_batch_objects` MCP tool
    * A "Collections" sidebar entry opens the directories overview, for anyone who may list a directory or save the plugin config
    * Relations (`type: relation` fields, Grav 2.2.43): every object carries its label in `__label` and the key and label of each related object in `__related`, and `include=` brings the related objects along. Labels are built only from fields the caller may see
    * `GET /flex-objects/{type}/{key}/related/{name}` lists the objects a relation leads to, in either direction, as the related directory's own list. A relation the caller may not follow answers 404 like an unknown one
    * Deletes follow each relation's `on_delete` and are checked before anything is written: a blocked delete answers 409 `flex_restricted` with what still points at the object, one that is too large 409 `flex_delete_too_large`, and one that would change objects the caller may not change 403 `flex_delete_forbidden` (changing accounts needs a super admin, and a relation field the caller can't see is never cleared for it). Batch delete reports these per key, and the deletes of one batch change at most 500 other objects together
    * `GET /flex-objects/{type}/{key}/references` says what deleting an object would block, clear or also delete
    * Directory metadata lists `relations` (each relation field, and the relations pointing at the directory with their panel), relation fields with the directory they point at, and index fields
    * Filters and sorting on relation fields and `index: true` fields read the directory index, so only the page of objects is loaded, and `filters[field][in]=a,b` matches any of several keys
    * The doctor checks relations: unknown or disabled targets, relations inside lists, reverse names that clash, cascades that would delete accounts, `nullify` on required fields, fields that can't be indexed, delete loops between directories and keys of objects that no longer exist
    * New `flex_list_related` and `flex_get_references` MCP tools, and `include` on `flex_get_object` and `flex_list_objects`
    * A `database:` plugin setting (with its own Database section) for the one database behind database storage: SQLite by default, MySQL, MariaDB or PostgreSQL, a table prefix so two sites can share a database, and an optional named connection of the Database plugin. Nothing connects until a directory uses it
    * The plugin creates its own tables (`flex_objects`, `flex_values`) on SQLite by itself and on server databases with `bin/plugin flex-objects db migrate`; `db status` shows the engine, the target without credentials and pending steps
    * Database storage (`storage: database` in a short-form blueprint, or `data.storage: database` in `user/config/flex/<type>.yaml`): objects live in the plugin's database as JSON with every type kept, their media in `user/data/flex-objects/.media/<type>/<key>/`, and create, update, delete, rename, copy and per-object media work as with folder storage
    * Database storage keeps the values of searched, listed, filterable, relation and `index: true` fields in a values table, worked out in PHP with the same rules the list filters use. Passwords, 2FA secrets and other credential fields are never written there
    * When a blueprint gains or loses such fields, the stored values follow: new fields are filled in batches by the next requests (two seconds at most each) or by `bin/plugin flex-objects db reindex [type] [--full]`, and are used only once they are complete. `db status` lists each database directory with its object count and any fields still being filled
    * Collection builder API for super admins: `GET /flex-objects/builder/palette`, `GET` and `PUT /flex-objects/{type}/builder`, `POST /flex-objects/builder/preview` and `POST /flex-objects/builder`. It edits and creates short-form blueprints in `user/blueprints/flex-objects/` only, keeps fields and settings it can't edit exactly as they were, checks every change with the doctor before writing, refuses a file changed since it was loaded, and keeps the last 20 versions of each blueprint in `user/data/flex-objects/.blueprint-backups/`
    * New collections from the builder keep deleted objects in the trash for 30 days by default, and can be enabled in the same request
    * The directories overview lists `builder` in `meta.features` and each directory's `builder` status (editable, or why not) when the caller may use the builder
    * The doctor can check a blueprint before it is written to disk
    * `bin/plugin flex-objects migrate-storage <type> --to=database|files` moves a directory between file storage and database storage, in both directions. It copies the objects in sorted batches with their created and updated times and their media folders, then checks every object (a hash of each row, the index values, each media file), and `--switch` makes the directory use the new storage only after a clean check by setting `data.storage` in `user/config/flex/<type>.yaml` (the old file is kept as `.bak`)
    * `migrate-storage --dry-run` lists the counts, the media size, keys the database can't take (`/`, `..`, a leading dot, more than 191 bytes) and rows that can't be read, before anything is written. A run that stopped carries on after its last key when run again (`--restart` starts over), the old data is never deleted, and a target that already holds other rows is refused unless `--prune`, also when they came from an earlier move that finished
    * While `migrate-storage` runs, the directory can't be changed: saves, deletes and media uploads and deletes are refused and the API answers 503 `flex_storage_migrating` with `Retry-After: 60`. A crashed run leaves the directory read-only until the command is run again or `migrate-storage <type> --unlock` removes its lock
    * Lists of a database storage directory are answered by the database: one query finds the page of keys and the total, and only the objects on the page are loaded. Filters, search, sort, pages, `keys=`, exports, `/related` lists and the delete check all use it, with the same field and permission checks first. A request it can't answer exactly (a case-sensitive search, a sort by a multiple relation or by `updated_timestamp`) is answered in memory as before, after the conditions the database can answer have narrowed the objects down. On SQLite, 100,000 objects give a filtered, searched and sorted page in about 80 ms and a count in 7 ms
    * Trash: a directory with `trash: true` (30 days) or `trash: { days: N }` (0 keeps entries until purged) in its blueprint or `user/config/flex/<type>.yaml` keeps deleted objects with their media in `user/data/flex-objects/.trash/`, the same for every storage type. A delete and everything it cascades to are one batch, which also records the references the delete cleared and the cascaded objects of directories without trash. Off unless a blueprint asks for it, and never for accounts, groups or pages
    * Trash API: `GET /flex-objects/{type}/trash` (needs `delete`; `search` matches label or key), `GET /flex-objects/{type}/trash/{id}` (also needs `read`; the object as `show` gives it to the caller), `POST .../trash/{id}/restore` with `scope: batch` (the default) or `entry`, `DELETE .../trash/{id}` to purge a batch and `DELETE /flex-objects/{type}/trash` to empty the type
    * Restoring brings a batch back parents first through the normal save, puts the media back and re-links the cleared references that are still empty. It needs `create` on every type it restores (403 `flex_trash_forbidden`), refuses to write over a live object (409 `flex_trash_conflict`) or to bring back an entry alone while the object it cascades from is gone (409 `flex_trash_dangling`), and reports re-links it skipped (`changed`, `missing`, `forbidden`) and relations that point at objects that are gone. An entry leaves the trash only once its object, media and re-links are all written; what couldn't be is listed in `failed` and a second restore finishes it
    * Deletes to the trash answer with the entry that restores them (`X-Flex-Trash-Entry`, and `trash` per key in a batch delete); `?permanent=1` (or `permanent: true` in a batch delete) skips the trash. Directory metadata has `trash: { enabled, days, count }` and the directories overview lists `trash` in `meta.features`
    * Trash retention: batches are purged once their newest entry is older than its directory's days, on trash lists and writes (at most once an hour per type) and daily by the `flex-objects-trash` scheduler job. `bin/plugin flex-objects trash <list|restore|purge> <type> [id] [--scope=entry] [--all]` does the same as the API from the command line
    * `meta.features` of the directories overview lists what the server supports: `relations`, `trash`, `builder` (for callers who may use it) and `database`. Each directory says where it keeps its objects (`storage`: `files` or `database`; directory metadata adds the `engine` for super admins). The trash list's `meta.trash` carries the entry `count`
    * New `flex_list_trash` and `flex_restore_trash` MCP tools; `flex_delete_object` and `flex_get_directory` say how the trash works. Purging the trash and the builder stay out of the tools
    * The doctor checks database storage: a storage type that isn't registered, a missing PDO driver, a connection that fails (never printing credentials), an invalid table prefix, schema steps the `auto_migrate` policy won't apply, a flex type over 64 characters, and accounts, groups, pages or an own index class on database storage. It warns while query values are being rebuilt and about `data.ordering` on a field that isn't an index field, and notes a custom object class
    * The doctor reports `trash` on accounts, groups and pages, a migration lock that is still in place (with the `--unlock` hint after an hour), the data a finished move left behind, what the trash holds, and file directories above 5,000 objects
    * The doctor warns about a directory whose type is a name the API and Admin2 use in their own routes (`blueprints`, `builder`, `config`, `drafts`, `new`, `trash`)
    * The doctor warns when the default order or a detail panel's sort names a relation that holds several keys, which has no order of its own
2. [](#improved)
    * Restoring from the trash re-links the references of each directory in one write with one index rebuild, and rebuilds each index once after the objects are back: a genre 391 of 2,000 books pointed at restores in 0.25 s instead of 8.6 s
    * A restored object on folder or file storage gets back the exact bytes of its data file (pretty-printed JSON, YAML quoting and comments), instead of the file as the formatter writes it
    * The contacts sample is now a short-form blueprint, with the same permissions, storage, columns and search
    * README rewritten for the short form, Grav 2 and Admin2
    * Blueprint fields of a `data-options@` select now get their options and filter control in the directory metadata
    * Sidebar entries of directories with a generated `flex.<type>` group respect the API key scope cap
    * A large batch names only the list and the action in `X-Invalidates`, so proxies do not reject the response header
    * Create responses also send a `flex-objects:<type>:create:<key>` invalidation tag
    * Directory metadata says per field whether the caller can show it as a list column (`selectable`), so the column chooser also offers fields with `filter: false`
    * Needs Grav 2.2.43 or later. Grav 1.7 and the classic admin stay on the 1.4.x line
    * Changing a relation field needs `list` on the directory it points at, and a key that doesn't exist there is a validation error naming the field
    * The user groups metadata offers the `members` relation from accounts, so a group's page can list its members
    * README: a "Relations" section built around books and authors
    * README: sections for database storage, moving data, the trash and building a collection in Admin2
    * Needs Grav 2.2.43 or later and PHP 8.3 or later. Grav 1.7 and the classic admin stay on the 1.4.x line
    * Object counts of database storage directories (overview, sidebar badge, `/count`) come from one query instead of the directory index
    * A directory's default list order on a data field sorts by value (empty values first, then numbers, then text in natural order, ties by key), like `sort=` on that field
3. [](#bugfix)
    * `migrate-storage` applies the `auto_migrate` policy before it starts, so a move to a fresh SQLite database sets the schema up instead of asking for `db migrate`
    * Filters, `sort=` and `fields=` only accept fields the caller may use: never password or 2FA fields, account credentials and tokens, fields `security@` hides (also through a section or list around them), or anything inside those, and filters, `sort=` and `fields=` outside the list columns need `read`. An invalid sort value uses the default order
    * Filters and `sort=` only take a field the blueprint declares that holds no other fields: not a `list`, `array` or `key-value` field, a dotted group, or one entry of a list such as `connections.0`. A stored value that is an array never decides the sort order, and only matches a filter when it holds plain values only, such as tags or checkboxes, on its values whatever its keys
    * Exports, and lists of a directory without `admin.list.fields`, leave out password and 2FA fields, account credentials and fields `security@` hides
    * The sidebar badge counts from the index, like the overview and `/count`, so it no longer hides unpublished objects
    * An explicit deny on `flex.<type>.<action>` is no longer overridden by the old `admin.flex-object.<action>` grant
    * CSV exports also guard cells that start with a newline or spaces before a formula character
    * Value filters on non-toggle fields no longer match empty values (a country `no` or `0` matched every empty field), and stored `true`/`false` strings work for toggles
    * A blueprint with broken YAML no longer stops every API request with an error; it is left out of the sidebar and permissions and reported by the doctor
    * A filtered or searched list sorted by `storage_timestamp` came back in key order
    * Password, 2FA and `security@` fields that sit inside a `list` field stay out of exports and list columns, also when named with an entry number (`connections.0.api_key`), and a `security@` or password field named in `admin.list.fields` is no longer returned, filtered or sorted
    * The account and group directories keep these rules on their own list columns, and a blueprint that can not be initialised no longer opens every field: filters and sort take the list columns, lists return only plain list column values and the export answers with an error that points at the doctor
    * An API key scoped to `admin.flex-object.*` only reaches directories without permissions of their own or with a generated `flex.<type>` group
    * Credential names such as `Password` or `Twofa_Secret` are matched whatever their letter case
    * `search=` only reads the search fields the caller may read: never password, 2FA or `security@` fields, and only the list columns for a caller without `read`
    * Password and `security@` fields inside a section, fieldset or element of a list, or inside an `array: true` field, stay out of exports and list columns, and so do list entries stored under a key with a dot in it (a host name or an email)
    * A `security@` field is checked against the account behind an API key, and stays hidden from a key whose scopes do not carry the permission its rule asks for
    * A blueprint that can not be initialised still keeps password and `security@` list columns, filters and sorting out, and one whose fields can not be read at all returns only the key
    * The directory's default order is skipped when it names a field the caller may not read
    * `sort=` on a field orders text naturally and ignores letter case, puts empty values first (last when descending) and gives every page the same order
    * Fields that `flex-ignore@` leaves out of saving, list columns the blueprint does not declare and detail relation keys can be filtered and sorted again
    * A filter on a field that holds a date object no longer fails
    * Detail rows under a parent row (`admin.list.detail`) match their foreign key again for anyone who may list, whatever the field's filter setting, instead of showing every row. Only relations of enabled directories the caller may list count
    * An account that only holds the old `admin.super` no longer sees a directory in the sidebar that is explicitly denied to it
    * `order[]=desc` in a list request no longer raises a PHP warning
    * Removed the unused `FlexRouter` and `SqliteIndexBackend` classes
    * An account holding only `api.super` now gets the fields guarded by `security@: admin.super` in directory metadata, as it does on every other route
    * A create or update that fails validation (such as a relation key that does not exist) answers 422 in plain text instead of HTML, with the key of each field that failed in `errors`
    * A `key` sent with a create or update is no longer saved as a stray field, where it was read back as the object's key, so a create answered with a key no object had. The storage still gives the key, from the directory's key field when it has one
    * Object responses (`show`, `create`, `update`) leave out password and 2FA fields, account credentials and fields `security@` hides from the caller, as the list endpoints do; a save keeps those fields as stored, and the ETag changes with every stored change without giving away a hidden value
    * A save writes the fields the caller is shown (also for an account holding only `api.super`, or an API key) and never one it may not read. Values inside a list's entries that the caller is not sent stay with their entries when it renames, moves or removes entries; a save that both edits entries in place and adds or removes others answers 422

# v1.4.23
## 12/10/2026

1. [](#bugfix)
    * The list API sorts and filters only on fields the blueprint declares as single values, never on password fields, account credentials or fields the blueprint hides from the caller, and a caller who may list but not read is held to the list columns
    * Export, list columns and search leave out password fields, account credentials and fields the blueprint hides from the caller, including those inside list fields, sections and keyed list entries
    * An API key scoped to `admin.flex-object.*` only reaches directories without permissions of their own, and a key only sees a hidden field when its scopes include the permission the field asks for
    * Detail rows under a parent row (`admin.list.detail`) keep filtering by their foreign key
    * Sorting orders text naturally, ignores letter case and keeps the same order across pages, and tags and checkbox values can be filtered
    * A blueprint whose fields can't be read returns only the object keys and refuses the export
    * Filtering on a field that stores several values or a date no longer raises a PHP warning or fails

# v1.4.22
## 12/08/2026

1. [](#bugfix)
    * List thumbnails now also work when the image field sits inside tabs or a section of the blueprint, and nested date and select columns are formatted like top-level ones [getgrav/grav-plugin-admin2#235](https://github.com/getgrav/grav-plugin-admin2/issues/235)

# v1.4.21
## 12/07/2026

1. [](#new)
    * List columns for image fields show a thumbnail of the first image in Admin2, with a count when the field holds more than one file [getgrav/grav-plugin-admin2#235](https://github.com/getgrav/grav-plugin-admin2/issues/235)

# v1.4.20
## 11/24/2026

1. [](#bugfix)
    * [security] The create task now refuses an object that already exists, so a user who may only create can no longer change an existing object with it
    * [security] Updating an object through the Flex API no longer accepts storage details such as its storage key from the request
    * [security] A Flex form is now checked for access where it is created, so it is no longer shown by a page other than the one it belongs to when the visitor may not use it
    * [security] The save check for a Flex object now refuses to pass when there is no signed-in user to check, such as when it runs from the command line
    * Removed the `restrict_page_frontmatter` setting, which has had no effect since 1.4.2

# v1.4.19
## 11/20/2026

1. [](#improved)
    * Added PHP 8.6 compatibility (while keeping PHP 8.3+ support): an `id:` route param carrying a NUL byte is no longer taken as a Flex form's object key, and a missing `id:` param no longer passes null to `rawurldecode()` (`onBeforeFlexFormInitialize`); the media proxy returns a clean 404 for a filename containing a NUL byte (`MediaProxyController`); and removed deprecated `ReflectionProperty::setAccessible()` calls from the test suite

# v1.4.18
## 10/31/2026

1. [](#bugfix)
    * [security] The security fixes below were found by Anthropic's OSS Scanner
    * [security] A page whose Flex form names a directory that doesn't exist is now refused, and every Flex form on a page is checked, not only the last one
    * [security] Objects sent to the Flex API to be created are now checked against the directory's blueprint, and can no longer choose where they are stored
    * [security] The object and directory views of a page now show only directories that exist and are allowed on the site, so account and group data stays out of page content
    * [security] The media proxy ignores an `If-Modified-Since` header that is too long to be a date

# v1.4.17
## 10/06/2026

1. [](#bugfix)
    * The Media list of a flex object no longer shows the object's own data file (such as `item.json`), and that file can no longer be deleted or overwritten from there [admin2#192](https://github.com/getgrav/grav-plugin-admin2/issues/192)
    * Pages are no longer available through the generic Flex Objects API routes (`/flex-objects/pages`); use the Pages API (`/pages`) instead

# v1.4.16
## 09/22/2026

1. [](#new)
    * The plugin is now available in French. Thanks @Keyskeeper [#244](https://github.com/trilbymedia/grav-plugin-flex-objects/pull/244)

1. [](#bugfix)
    * Flex directory pages keep their search, sorting and built-in styling on themes that write their scripts and stylesheets into the page head. Both were registered too late to reach those pages, so they now go out with the listing itself. Thanks @onetrev [grav-plugin-form#656](https://github.com/getgrav/grav-plugin-form/issues/656)
    * The page media field loads jQuery with the rest of the form's scripts on those same themes, and leaves a theme's own copy of jQuery where the theme put it

# v1.4.15
## 09/13/2026

1. [](#bugfix)
    * A Flex directory whose blueprint is shipped by a theme no longer goes missing from the frontend and from Admin Next on requests that carry a session cookie. Thanks to @phmg701 [#240](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/240)
    * Site templates can be kept outside the plugin folder, where a plugin update cannot delete them. The option that does this is now documented and shipped in the plugin's config, and it accepts a list of folders. Thanks to @ttytrekker [#242](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/242)

# v1.4.14
## 09/10/2026

1. [](#bugfix)
    * An API key limited to certain Flex directories no longer lists the others or shows records from related directories it wasn't given, even when the account that created it is a super admin

# v1.4.13
## 09/09/2026

1. [](#new)
    * Flex directories can now be driven from an MCP client such as grav-mcp or grav-plugin-mcp-server [getgrav/grav-plugin-api#32](https://github.com/getgrav/grav-plugin-api/issues/32)
    * The plugin ships an `mcp.yaml` manifest, which the API plugin serves at `GET /api/v1/mcp/tools`
    * Ten `flex_*` tools list directories and their blueprints, list, read, create, update and delete objects, and list and delete object media
    * Creating or updating an object takes its fields as one `object` argument, because the field names come from each site's blueprints
    * Requires API plugin 1.0.28 or later

# v1.4.12
## 09/09/2026

1. [](#improved)
    * The Security section heading and the "Restrict Page Frontmatter Editing" option now use translation keys instead of hardcoded English, with Spanish included [#239](https://github.com/trilbymedia/grav-plugin-flex-objects/pull/239)

# v1.4.11
## 09/02/2026

1. [](#bugfix)
    * A Flex directory whose list columns point at nested values, such as `header.title`, now shows those values instead of an empty cell in every row. Thanks to @Rbau30 [#237](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/237)

# v1.4.10
## 08/21/2026

1. [](#bugfix)
    * [security] The Flex export endpoint now requires the directory's `read` permission instead of `list`, and only exports directories whose blueprint enables export, so a list-only credential can no longer dump every field of every record and directories that never offered export (accounts, groups, pages) are no longer exportable.
    * The After Save control now offers all three choices whatever the configured default is, so a directory blueprint can set "Edit Item" as its default without the "Create New" option disappearing ([#160](https://github.com/getgrav/grav-plugin-admin2/issues/160)).
    * The After Save control's heading and choices are now translated instead of always showing English.

# v1.4.9
## 08/11/2026

1. [](#bugfix)
    * [security] The Flex Object media proxy now denies a request whenever it cannot positively confirm the requester may read the object, rather than only on an explicit denial ([GHSA-ww63-g7x4-jwpg](https://github.com/getgrav/grav/security/advisories/GHSA-ww63-g7x4-jwpg)).
    * Fixed the `[flex-objects]` shortcode rendering nothing for logged-out visitors, so public collections show up in page content again ([#235](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/235)).

# v1.4.8
## 08/07/2026

1. [](#bugfix)
    * [security] The `[flex-objects]` shortcode now checks permission before rendering, so someone who can only edit page content can no longer publish a Flex directory that the admin panel keeps behind a permission ([GHSA-x929-528m-vx2m](https://github.com/getgrav/grav/security/advisories/GHSA-x929-528m-vx2m)).
    * A Flex directory with a missing or broken blueprint no longer takes down the whole page when the shortcode is used, and logs why nothing was rendered instead.

# v1.4.7
## 07/25/2026

1. [](#bugfix)
    * [security] A user with delegated user-management permission can no longer reset another account's password or grant it super-admin access by editing the account through the generic Flex Objects write endpoint, which skipped the checks the dedicated user and group endpoints apply; user and group records must now be changed through those dedicated endpoints ([GHSA-pc8m-jxvh-vmrc](https://github.com/getgrav/grav/security/advisories/GHSA-pc8m-jxvh-vmrc)).

# v1.4.6
## 07/09/2026

1. [](#bugfix)
    * Flex directory sidebar labels now display in the signed-in user's admin language instead of the site's content language, so the new admin's sidebar no longer mixes languages ([#232](https://github.com/trilbymedia/grav-plugin-flex-objects/pull/232)).
    * Removing an image from a Flex object's file field now deletes the file from disk when you save, instead of leaving it orphaned in the object's folder.

# v1.4.5
## 07/07/2026

1. [](#bugfix)
    * [security] Scoped API keys are now capped on every Flex object, media, and export endpoint, so a narrowly-scoped key can no longer reach Flex directories outside its scope (GHSA-x7hm).
    * [security] Restored the page-level access check for embedded Flex edit forms, so an unauthorized visitor can no longer open a pre-filled edit form through a page's own route.

# v1.4.4
## 07/03/2026

1. [](#bugfix)
    * A non-super-admin user who is granted a Flex directory's own admin permission can now see and edit that directory's objects through the Admin Next API and sidebar without needing any other admin access. The check used `FlexDirectory::isAuthorized()`, which applies a `test` scope prefix when a user is passed explicitly and so always denied non-super-admins in API context; the API controller and the sidebar registration now resolve the directory's `admin.permissions` prefixes through the API PermissionResolver (with parent-key inheritance) ([#229](https://github.com/trilbymedia/grav-plugin-flex-objects/pull/229), [#230](https://github.com/trilbymedia/grav-plugin-flex-objects/pull/230)).
1. [](#improved)
    * The Flex API and admin-next sidebar permission checks are unified in a shared `DirectoryPermission::isAuthorized()` helper so they can't drift apart, and the sidebar sweep now builds a single `PermissionResolver` instead of one per directory.

# v1.4.3
## 06/29/2026

1. [](#new)
    * The Flex API now exposes the metadata and filtering Admin Next needs to show nested detail rows under a list item, such as a user's related records ([#227](https://github.com/trilbymedia/grav-plugin-flex-objects/pull/227)).
1. [](#bugfix)
    * [security] Flex directories whose blueprint defines no permissions block are no longer open to every user with API access; they now default to denied, matching the authorization the directory listing already enforces (GHSA-23vq-365v-qcmh).
    * The Flex blueprint metadata endpoints now return directory titles and descriptions in the signed-in user's admin language instead of raw translation keys ([#228](https://github.com/trilbymedia/grav-plugin-flex-objects/pull/228)).

# v1.4.2
## 06/23/2026

1. [](#improved)
    * Removed the legacy classic-admin interface and its Vue build, so Flex Objects now runs entirely on the Admin Next interface.

# v1.4.1
## 06/21/2026

1. [](#bugfix)
    * Release with version fix

# v1.4.0
## 06/20/2026

1. [](#new)
    * Version 1.4 stable release for Grav 2.x
1. [](#bugfix)
    * The flex directories API now reports the real field type for list-only columns and includes select option labels, so the admin can show formatted dates and choice labels instead of raw timestamps and keys ([#220](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/220)).
    * The flex object list API now falls back to a directory's configured default page size and sort order when the request doesn't ask for its own ([#221](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/221)).

# v1.4.0-rc.8
## 06/19/2026

1. [](#bugfix)
    * A dynamic collection or object title set in page frontmatter is now evaluated through Grav's sandboxed Twig instead of as a full template, so an editor can no longer use a title to run arbitrary code on the server.
    * The flex directories list API now localizes admin config labels, such as directory titles and list column headers, to the signed-in user's admin language instead of returning raw translation keys ([#219](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/219)).

# v1.4.0-rc.7
## 06/15/2026

1. [](#new)
    * Added an experimental, opt-in media proxy that serves a flex object's media through Grav, so object media can stay in a locked-down `user/data` instead of being linked directly; when enabled, existing `medium.url` links route through it automatically while resized images still serve from the cache ([getgrav/grav#4129](https://github.com/getgrav/grav/issues/4129)).
    * A flex object's API response now includes its id, directory, and storage location, which admin-next shows in a copyable info panel on the editor ([getgrav/grav#4130](https://github.com/getgrav/grav/issues/4130)).
    * Added a `[flex-objects]` shortcode (alias `[flex]`) to render a collection inline in page content, a safe alternative to putting Twig in content now that the Grav 2.0 sandbox blocks it ([#217](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/217)).
    * Object media uploads now honor a file field's `random_name`, `accept`, and other blueprint upload settings, matching the classic admin.

# v1.4.0-rc.6
## 06/10/2026

1. [](#bugfix)
    * A custom collection registered under more than one type no longer appears twice in the admin-next sidebar ([#4122](https://github.com/getgrav/grav/issues/4122)).

# v1.4.0-rc.5
## 06/09/2026

1. [](#new)
    * Added API endpoints to list, upload, and delete a flex object's media files, stored alongside the object in its own folder ([#215](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/215)).

# v1.4.0-rc.4
## 05/29/2026

1. [](#bugfix)
    * Custom flex directories no longer disappear from the admin-next sidebar for super-admins whose account only carries `access.api.super` (the admin-next gate) rather than the legacy `access.admin.super` ([#209](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/209)).
2. [](#improved)
    * Cleared the 3 high-severity `npm audit` advisories (axios SSRF / prototype-pollution chain, `follow-redirects` header leak) by replacing the yarn-only `resolutions` block with an npm-native `overrides` that pins vuetable-2's nested `axios` to the top-level v1.x. Note: the previous `resolutions` field was silently ignored under npm, so vuetable-2 had been shipping its bundled axios 0.x all along.
    * Bumped `axios` to `^1.15.2` and refreshed `@babel/core`, `@babel/eslint-parser`, and `@babel/preset-env` to their current 7.28-7.29 releases, dropping a long list of deprecated `@babel/plugin-proposal-*` transitives.
    * Renamed the deprecated `@babel/plugin-proposal-object-rest-spread` to `@babel/plugin-transform-object-rest-spread` (also updated in `webpack.conf.js`).
    * Removed the unused `gulp-sourcemaps` devDependency, which existed only to pull in an ancient `postcss`.
    * Switched the project's package manager to npm: deleted the stale `yarn.lock` and committed `package-lock.json`. Supersedes dependabot PRs [#205](https://github.com/trilbymedia/grav-plugin-flex-objects/pull/205), [#206](https://github.com/trilbymedia/grav-plugin-flex-objects/pull/206), [#208](https://github.com/trilbymedia/grav-plugin-flex-objects/pull/208), [#210](https://github.com/trilbymedia/grav-plugin-flex-objects/pull/210), [#211](https://github.com/trilbymedia/grav-plugin-flex-objects/pull/211), [#212](https://github.com/trilbymedia/grav-plugin-flex-objects/pull/212).

# v1.4.0-rc.3
## 05/05/2026

1. [](#bugfix)
    * Custom flex directories whose blueprint doesn't declare an `admin.menu` block now appear as their own entries in the admin-next sidebar, falling back to the directory's title and icon. Previously they were collapsed into a single placeholder by `getAdminMenuItems()` and silently skipped, so a working `admin/<type>` directory in admin-classic had no row at all in admin-next ([#209](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/209)).

# v1.4.0-rc.2
## 05/05/2026

1. [](#bugfix)
    * Auto-registered admin-next sidebar entries from flex types now translate their labels and normalize legacy FontAwesome 4 icon names (e.g. `fa-clock-o`), so plugin-supplied flex menus no longer render raw `PLUGIN_*.KEY` strings or land with an empty icon slot.
2. [](#new)
    * Added a `hidden_in_admin_next` flag on flex `admin.menu.base` entries so plugins that already register their own admin-next sidebar item can suppress the duplicate auto-registered row.

# v1.4.0-rc.1
## 05/04/2026

1. [](#new)
    * Tag as RC.1

# v1.4.0-beta.6
## 05/04/2026

1. [](#new)
    * Support blueprints resolved for API clients
    * Adding a new sibling page under a parent whose existing children use a wider order prefix (e.g. `005.foo`) now matches that width instead of falling back to two digits ([grav-plugin-admin#2492](https://github.com/getgrav/grav-plugin-admin/issues/2492))

# v1.4.0-beta.5
## 04/29/2026

1. [](#bugfix)
    * **Fix: plugin settings page now renders the Directories field properly in Admin 2.0.** It was previously falling back to a raw JSON editor because the `flex-objects` field type didn't have an admin-next implementation. A new web component shows one Enabled/Disabled toggle per available flex directory blueprint, matching the admin-classic UI.

# v1.4.0-beta.4
## 04/17/2026

1. [](improved)
    * Fixed compatiblity

# v1.4.0-beta.3
## 04/16/2026

1. [](#new)
    * Admin-next API integration: registers `onApiRegisterRoutes` and `onApiSidebarItems` so flex directories show up in the Admin 2.0 SPA. `FlexApiController` exposes paginated/sortable/filterable list, show, create, update, delete, and export endpoints; `FlexBlueprintController` serves directory blueprints for form rendering
    * `save-redirect` custom field web component for configurable post-save navigation
    * `/flex-objects/config` endpoint + server-side gating on admin-next event handlers so Admin 2.0 honors the plugin's `enabled_admin` / directory `enabled` toggles without the client having to guess
    * `api.*` permission family alongside the existing `admin.*` set — `api.flex-objects` (crudl) registered globally, `api.contacts` (crudpl) on the contacts blueprint, with `requireFlexPermission()` accepting either prefix so operators can grant API authority without Admin-Classic implications. Sidebar items include the directory's `api.*` authorize field
2. [](#improved)
    * Page creation now auto-deduplicates folder names (appending a numeric suffix) instead of throwing an error, matching existing copy behavior
    * Resolved all open Dependabot security advisories by bumping axios, lodash, webpack, terser-webpack-plugin, js-yaml, picomatch, minimatch, flatted, braces and related transitive deps; removed the dead `whatwg-fetch` ProvidePlugin from `webpack.conf.js`
    * Contacts blueprint icon updated to Font Awesome 6 format

# v1.4.0-beta.2
## 11/30/2025

1. [](#improved)
    * Merged 1.3.8 fixes into 1.4.0 branch

# v1.4.0-beta.1
## 11/30/2025

1. [](#improved)
   * Fix broken access control allowing non-superusers to edit form settings (GHSA-v8x2-fjv7-8hjh).
   * New option to disable enhanced security for access control (default to enabled)

# v1.3.8
## 02/25/2026

1. [](#improved)
   * New sqlitelindex backend class
   * Fixed frontmatter permission patch
   * Fixed non-superuser from editing frontmatter

# v1.3.7
## 10/28/2023

1. [](#improved)
   * PHP 8.4 fixes - Implicitly nullable parameter declarations deprecate

# v1.3.6
## 10/11/2023

1. [](#new)
   * Added a new `onAdminObjectGet()` event to allow for manipulation of flex objects

# v1.3.5
## 05/09/2023

1. [](#improved)
   * Various deprecation fixes for PHP 8.2+

# v1.3.4
## 02/19/2023

1. [](#improved)
   * Support saving via admin in current language if not translated

# v1.3.3
## 01/04/2023

1. [](#improved)
   * Save `post-save` action to session
   * Set default `post-save` action to `edit` for create and edit

# v1.3.2
## 12/02/2022

1. [](#improved)
   * Various translation enhancements
1. [](#bugfix)
   * Fixed frontend editing objects with urlencoded ids

# v1.3.1
## 09/08/2022

1. [](#bugfix)
   * Fixed `covnertUrls` action

# v1.3.0
## 06/14/2022

1. [](#new)
    * Added user object to `onFlexTask.*` and `onFlexAction.*` events
    * Added tasks `MediaUploadMeta` and `MediaReorder` to support remote media fields
    * Added support to remove media defined in a field
2. [](#improved)
    * Refactored admin controller tasks and actions
    * Added image preview support for 3rd party editors
1. [](#bugfix)
    * Fixed broken error responses in object media tasks

# v1.2.0
## 03/28/2022

1. [](#new)
    * Require **Grav 1.7.32** and **Form 6.0.0**
2. [](#improved)
    * Improved flex router event to include directory
3. [](#bugfix)
    * Fixed caching issues in dynamic flex forms
    * Fixed flex content in unauthorized module causing the whole page to become unauthorized

# v1.1.9
## 03/14/2022

1. [](#new)
    * Added support for flex router to return a response instead of a page

# v1.1.8
## 01/28/2022

1. [](#new)
    * Require **Grav 1.7.29**
3. [](#improved)
    * Made path handling unicode-safe, use new `Utils::basename()` and `Utils::pathinfo()` everywhere

# v1.1.7
## 01/03/2022

1. [](#new)
    * Allow intercepting object `create`, `update` and `delete` tasks by using `FlexTaskEvent` event
2. [](#improved)
    * Added optional `$scope` parameter to `ObjectController::checkAuthorization()`
3. [](#bugfix)
    * Fixed continue task with `PageInterface` types

# v1.1.6
## 11/29/2021

1. [](#bugfix)
    * Fixed regression `Call to a member function getRoute() on null` when using CLI [#151](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/151)

# v1.1.5
## 11/24/2021

1. [](#new)
    * Added method `ObjectController::checkAuthorizations()` to check if one of the actions is true
2. [](#bugfix)
    * Fixed regression when calling flex router with a path

# v1.1.4
## 11/16/2021

1. [](#new)
    * Require **Grav 1.7.25**
1. [](#improved)
    * Changed flex router not to trigger `onPageNotFound` event
    * Changed flex router to be called also with empty path
    * If ACL check for the object fails, display unauthorized page instead of 404
1. [](#bugfix)
    * Fixed unescaped messages in JSON responses
    * Fixed `Call to a member function getName() on null` when using file field [#149](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/149)

# v1.1.3
## 10/26/2021

1. [](#improved)
    * Updated JS dependencies to latest
    * Optimized import of certain JS dependencies
    * Dev: Moved away from deprecated UglifyJsPlugin in favor of TerserPlugin
    * Use active form from the Form plugin to get page metadata
    * Added page header `flex.access.override: true`, which allows flex to replace page `access` when user is allowed to perform action in flex
1. [](#bugfix)
    * Fixed flex object page access for super users when permission was denied

# v1.1.2
## 09/14/2021

1. [](#new)
    * Require **Grav 1.7.21**, optionally **Error 1.8.0**, **Login 3.5.2** and **Form 5.1.1**
    * Added file upload/delete support to frontend forms
    * Support proper error, login and unauthorized pages if all requirements are met
    * Added page header `flex.router: [ROUTER]` which triggers `flex.router.[ROUTER]` event for child routes of the page
    * Added `flex.[type].task.create.after`, `flex.[type].task.update.after` and `flex.[type].task.delete.after` events for frontend

# v1.1.1
## 09/01/2021

1. [](#bugfix)
    * Fixed XSS in page admin
    * Fixed check for bad folder name, prevent bad characters

# v1.1.0
## 08/31/2021

1. [](#new)
   * Require **Grav 1.7.19** and **Form 5.1.0**
   * Added basic frontend editing support
   * Added `onBeforeFlexFormInitialize` event to help to initialize the frontend form
1. [](#bugfix)
   * Fixed error in admin when field validation fails

# v1.0.16
## 07/19/2021

1. [](#new)
   * Added basic new modal support for all flex types
1. [](#bugfix)
   * Fixed authorization check for user configuration

# v1.0.15
## 06/16/2021

1. [](#improved)
   * Better checks against missing Flex Type inside tasks
   * Better authorization checks, falls back to directory level authorization checks if objects do not support authorization
1. [](#bugfix)
   * Fixed missing handling of child_type in Flex Pages [getgrav/grav-plugin-admin#2087](https://github.com/getgrav/grav-plugin-admin/issues/2087)
   * Added support for multiple `Exports` in a dropdown
   * Admin is no longer a dependency of Flex Objects [#130](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/130)
   * Fixed authorization checks during page creation for users who have limited access to some pages [getgrav/grav#3382](https://github.com/getgrav/grav/issues/3382)
   * Fixed permission check when moving a page [getgrav/grav#3382](https://github.com/getgrav/grav/issues/3382)

# v1.0.14
## 06/07/2021

1. [](#improved)
   * Added enhanced copy modal from Pages list [getgrav/grav-plugin-admin#2139](https://github.com/getgrav/grav-plugin-admin/issues/2139)

# v1.0.13
## 06/03/2021

1. [](#bugfix)
   * Fixed expert mode for Flex Pages

# v1.0.12
## 06/02/2021

1. [](#bugfix)
   * Fixed logic to get form blueprints and object, prevents events from being fired twice
   * Fixed breadcrumb item in Pages list not translating HTML entities [#127](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/127)

# v1.0.11
## 05/24/2021

1. [](#improved)
   * Allow file uploads to send data such as `data[media_order]`

# v1.0.10
## 05/19/2021

1. [](#bugfix)
   * Fixed `Add Folder` not updating the page list until cache is cleared
   * Fixed broken error message translations

# v1.0.9
## 04/29/2021

1. [](#bugfix)
   * Fixed fatal error when copying a page in admin if no modal is being shown [getgrav/grav#3335](https://github.com/getgrav/grav/issues/3335)

# v1.0.8
## 04/23/2021

1. [](#new)
   * Require **Admin 1.10.13**
   * Require **Form Plugin 5.0.2**
1. [](#improved)
   * Added a few missing translations
   * Utilize new Admin detector to prevent Save actions that triggers unsaved notice on unload [getgrav/grav-plugin-admin#2125](https://github.com/getgrav/grav-plugin-admin/issues/2125)
   * Improved copying page by adding a modal for new page title and folder name

# v1.0.7
## 04/06/2021

1. [](#new)
   * Require **Grav 1.7.10**
   * Added deny option support to `filepicker` field [#119](https://github.com/trilbymedia/grav-plugin-flex-objects/pull/119)
1. [](#bugfix)
   * Prevent expert editing mode from anyone else than super users [grav-plugin-admin#2094](https://github.com/getgrav/grav-plugin-admin/issues/2094)
   * Fixed not being able to add new folder [grav#3293](https://github.com/getgrav/grav/issues/3293)
   * Fixed Flex directories defined only in theme not showing up [grav#3292](https://github.com/getgrav/grav/issues/3292)

# v1.0.6
## 03/30/2021

1. [](#bugfix)
   * Fixed automatic git-sync in admin save and delete [#120](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/120)
   * Prevent Add Page / Add Module modals from closing if clicking on the outside overlay [grav-plugin-admin#2089](https://github.com/getgrav/grav-plugin-admin/issues/2089)

# v1.0.5
## 03/19/2021

1. [](#new)
   * Require **Grav 1.7.9**
   * Require **Form Plugin 5.0.1**
1. [](#improved)
   * Catch JSON decoding issues in controllers
1. [](#bugfix)
   * Fixed broken media upload/picker fields with `@self/path` notations [grav#3275](https://github.com/getgrav/grav/issues/3275)
   * Fixed `filepicker` field not including newly uploaded and excluding newly deleted files before saving the object
   * Fixed `Flex Page` CRUD ACL when creating a new page [#115](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/115)
   * Bumped dependencies versions [#116](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/116)
   * Fixed clicking `move` button on some pages resulting in endless loading spinner [grav-plugin-admin#2095](https://github.com/getgrav/grav-plugin-admin/issues/2095)

# v1.0.4
## 03/17/2021

1. [](#improved)
   * Added id attributes for buttons to help on acceptance testing
1. [](#bugfix)
   * Fixed fatal error in `/admin/flex-objects` [#114](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/114)
   * Fixed `onAdminSave` original page having empty header [grav#3259](https://github.com/getgrav/grav/issues/3259)
   * Fixed flash issues on uploading files into a new page

# v1.0.3
## 02/17/2021

1. [](#improved)
   * List field: added new `placement` property to decide whether to add new items at the top, bottom or based on the *position* of the clicked button [#105](https://github.com/trilbymedia/grav-plugin-flex-objects/pull/105)
  * Added default styling for Flex-Objects Admin list view
1. [](#bugfix)
   * Fixed fatal error if configuration is missing directories [#107](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/107)
   * Fixed case-sensitive `accept` in `filepicker` field
   * Fixed pages admin being accessible without read/write permissions [grav-plugin-admin#2053](https://github.com/getgrav/grav-plugin-admin/issues/2053)
   * Fixed missing event `onAdminCreatePageFrontmatter` when creating a new page [grav-plugin-auto-date#8](https://github.com/getgrav/grav-plugin-auto-date/issues/8)
   * Fixed missing event `onAdminAfterDelMedia` when deleting a file from a page
   * Fixed filepicker support for old `theme@:/` and `page@:/` notations [#109](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/109)
   * Fixed adding the same new page twice remembering content from the last try
   * Fixed saving a new page with invalid data makes blueprint fields disappear [grav-plugin-admin#2068](https://github.com/getgrav/grav-plugin-admin/issues/2068)

# v1.0.2
## 02/01/2021

1. [](#new)
   * Require **Grav 1.7.4**
1. [](#bugfix)
   * Fixed saving page in expert mode [grav#3174](https://github.com/getgrav/grav/issues/3174)

# v1.0.1
## 01/20/2021

1. [](#bugfix)
   * Fixed 404 when trying to edit a page with accented characters [grav-plugin-admin#2026](https://github.com/getgrav/grav-plugin-admin/issues/2026)

# v1.0.0
## 01/19/2021

1. [](#new)
   * Added `$grav['flex_objects']->getAdminController()` method
1. [](#improved)
   * Added support for relative paths in `getLevelListing` action
1. [](#bugfix)
   * Fixed admin not working with types that do not implement `FlexAuthorizeInterface`
   * Fixed bad redirect when creating new flex object and choosing to create another return to the list
   * Fixed bad redirect when changing parent of new page and saving [grav-plugin-admin#2014](https://github.com/getgrav/grav-plugin-admin/issues/2014)
   * Fixed page forms being empty if multi-language is enabled, but there's just one language [grav#3147](https://github.com/getgrav/grav/issues/3147)
   * Fixed copying a page within a parent with no create permission [grav-plugin-admin#2002](https://github.com/getgrav/grav-plugin-admin/issues/2002)

# v1.0.0-rc.20
## 12/15/2020

1. [](#improved)
    * Default cookies usage to SameSite Lax [grav-plugin-admin#1998](https://github.com/getgrav/grav-plugin-admin/issues/1998)
    * Fixed typo [#89](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/89)

# v1.0.0-rc.19
## 12/02/2020

1. [](#improved)
    * Just keeping sync with Grav rc.19

# v1.0.0-rc.18
## 12/02/2020

1. [](#new)
    * Require **PHP 7.3.6**
1. [](#improved)
    * Improved frontend templates
    * Improve blueprint structure
    * Hooked up Duplicate and Move from within Pages list [#81](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/81)
    * Respect CRUD ACL actions for items shortcuts in pages list [#82](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/82)
    * Refresh object on controllers to make sure it is up to date
1. [](#bugfix)
    * Fixed fatal error in admin if list view hasn't been defined
    * Fixed fatal error in admin if directory throws exception
    * Fixed attempts to add an existing page
    * Fixed form loosing its form state if saving fails when using `ObjectController`
    * Fixed missing context when rendering collection in frontend
    * Fixed Flex Admin activating on too old Admin plugin versions

# v1.0.0-rc.17
## 10/07/2020

1. [](#bugfix)
    * Fixed media uploads for objects which do not implement `FlexAuthorizeInterface`
    * Fixed file picker field not recognizing `folder: @self` variants

# v1.0.0-rc.16
## 09/01/2020

1. [](#improved)
    * Simplified `Flex Pages` admin not to differentiate between default language file extensions [#47](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/47)
1. [](#bugfix)
    * Fixed extra space in Flex admin pages
    * Fixed folder creation with parent other than root [#66](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/66)
    * Fixed task redirects in sub-folder multi-site environments
    * Fixed typo in default permissions (should have been `admin.flex-objects`) [grav#2915](https://github.com/getgrav/grav/issues/2915)

# v1.0.0-rc.15
## 07/22/2020

1. [](#new)
    * Released with no changes to keep sync with Grav + Admin

# v1.0.0-rc.14
## 07/09/2020

1. [](#new)
    * Released with no changes to keep sync with Grav + Admin

# v1.0.0-rc.13
## 07/01/2020

1. [](#bugfix)
    * Fixed bad link in directory listing template
    * Fixed admin save task displaying error message about non-existing data type
    * Fixed `pagemedia` field not uploading/deleting files right away
    * Fixed `Flex Pages` add, copy and move buttons appearing in edit view when no permissions
    * Fixed `Flex Pages` permission issues
    * Fixed some admin redirect issues

# v1.0.0-rc.12
## 06/08/2020

1. [](#new)
    * Code updates to match Grav 1.7.0-rc.12
1. [](#improved)
    * Changed class `admin-pages` to `admin-{{ target }}` [#59](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/59)

# v1.0.0-rc.11
## 05/14/2020

1. [](#new)
    * Added integration with Admin's new preset events to style the CSS
1. [](#improved)
    * JS Maitenance
1. [](#bugfix)
    * Fixed `Accounts` Configuration tab

# v1.0.0-rc.10
## 04/27/2020

1. [](#bugfix)
    * Fixed custom actions not working
    * Fixed custom folder in `mediapicker` field not working
    * Fixed export title when not using CVS [#51](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/51)
    * Fixed preview in Page list view [admin#1845](https://github.com/getgrav/grav-plugin-admin/issues/1845)
    * Fixed `404 Not Found` error after saving a new object

# v1.0.0-rc.9
## 03/20/2020

1. [](#bugfix)
    * Fixed issue with touch devices and scrollbars hidden, preventing native scrolling to work [admin#1857](https://github.com/getgrav/grav-plugin-admin/issues/1857) [#1858](https://github.com/getgrav/grav-plugin-admin/issues/1858)


# v1.0.0-rc.8
## 03/19/2020

1. [](#new)
    * Added a basic **Convert Data** CLI Command.  Works with `Yaml` <-> `Json`
1. [](#bugfix)
    * Fixed jump of the page when applying filters [grav-admin#1830](https://github.com/getgrav/grav-plugin-admin/issues/1830)
    * Fixed form resetting when validation fails [grav#2764](https://github.com/getgrav/grav/issues/2764)

# v1.0.0-rc.7
## 03/05/2020

1. [](#new)
    * Added option to change perPage amount of items in Flex List. 'All' also available by only at runtime.
1. [](#improved)
    * Page filters now obey admin hide type settings
1. [](#bugfix)
    * Fixed fatal error if there is missing blueprint [grav#2834](https://github.com/getgrav/grav/issues/2834)
    * Fixed redirect when moving a page [grav#2829](https://github.com/getgrav/grav/issues/2829)
    * Fixed no default access set when creating new user from admin [#31](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/31)
    * Flex Pages: Fixed page visibility issues when creating a new page [grav#2823](https://github.com/getgrav/grav/issues/2823)
    * Flex Pages: Fixed translated page having non-translated status with `system.languages.include_default_lang_file_extension: false`
    * Flex Pages: Fixed preview on home page

# v1.0.0-rc.6
## 02/11/2020

1. [](#new)
    * Pass phpstan level 1 tests
    * Removed legacy classes for pages, cleanup deprecated Flex types
1. [](#bugfix)
    * Fixed call to `grav.flex_objects.getObject()` causing fatal error
    * Minor bug fixes

# v1.0.0-rc.5
## 02/03/2020

1. [](#new)
    * No changes, just keeping things in sync with Grav RC version

# v1.0.0-rc.4
## 02/03/2020

1. [](#new)
    * Added support for arbitrary admin menu route for editing a flex type
    * Added support for new improved ACL
    * Added support for custom layouts by adding `/:layout_name` in url
    * Added support for Flex Directory specific Configuration
    * Added support for action aliases (`/accounts/configure` instead of `/accounts/users/:configre`)
    * Added Flex type `Configuration`
    * Enabled `Pages`, `Accounts` and `User Groups` by default
    * Stop using deprecated `onAdminRegisterPermissions` event
    * Renamed directory `grav-pages` to `pages`
    * Renamed directory `grav-accounts` to `user-accounts`
    * Renamed directory `grav-user-groups` to `user-groups`
1. [](#improved)
    * Flex caching settings were moved into Grav core
    * Flex Objects plugin now better integrates to Grav core
1. [](#bugfix)
    * Fixed empty directory entries in plugin configuration
    * Fixed plugin configuration displaying directories outside of the plugin
    * Fixed broken blueprints if there's folder with the name of the blueprint file
    * Fixed visible save button when in 404 page
    * Fixed missing save location when file does not exist
    * Fixed multiple ACL related issues (no access, bad links, information leaks)
    * Fixed Admin Panel Page list buttons not appearing in Flex Pages

# v1.0.0-rc.3
## 01/02/2020

1. [](#new)
    * Added root page support for `Flex Pages`
1. [](#bugfix)
    * Fixed after save: Edit
    * Fixed JS failing on initial filters setup due to no fallback implemented [#2724](https://github.com/getgrav/grav/issues/2724)

# v1.0.0-rc.2
## 12/04/2019

1. [](#new)
    * Admin: Added support for editing `User Groups`
    * Admin: `Flex Pages` now support **searching** and **filtering**
1. [](#bugfix)
    * Hide hidden/system types (pages, accounts, user groups) from Flex Objects page type [#38](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/38)

# v1.0.0-rc.1
## 11/06/2019

1. [](#new)
    * Added directory configuration option for custom admin templates
    * Added `Flex Accounts (Admin)` type to administer user accounts in Flex independently from Grav system setting
    * Added `Flex Pages (Admin)` type to administer pages in Flex independently from Grav system setting
    * Added blueprint option to hide directory from Flex Objects types page in frontend
    * Deprecated all `Flex Page` classes and traits in favor of the new classes in Grav core
    * Moved flex object/collection templates to `templates/flex/{TYPE}` which is easier to remember
    * Admin: Added support customizable preview and export
1. [](#improved)
    * Admin: Allow custom title template when editing object
    * Translations: rename MODULAR to MODULE everywhere
1. [](#bugfix)
    * Flex Pages: Fixed default language not being translated in both `translatedLanguages()` and `untranslatedLanguages()` results
    * Flex Pages: Language interface compatibility fixes
    * Flex Pages: Fixed frontend issues with plugin events [#5](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/5)
    * Flex Pages: Fixed `filePathClean()` and `filePathClean()` not returning file for folder
    * Flex Pages: Fixed multiple multi-language related issues in admin [#10](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/10)
    * Flex Pages: Fixed raw edit mode
    * File upload is broken for nested fields [#34](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/34)

# v1.0.0-beta.10
## 10/03/2019

1. [](#bugfix)
    * Flex Pages: Fixed moving visible page in admin causing ordering issues [#6](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/6)
    * Flex Pages List: Fixed issue where auto-hiding scrollbars in macOS would throw off the dropdown position [#20](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/20)
    * Flex Pages: Fixed prev/next page missing pages if pagination was turned on in page header

# v1.0.0-beta.9
## 09/26/2019

1. [](#improved)
    * Show/hide dropdown menu as needed when scrolling the page columns container left and right
1. [](#bugfix)
    * PHP 7.1: Fixed error when activating `Flex Pages` in Plugin parameters [#13](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/13)
    * Flex Pages: Fixed page template cannot be changed [#4](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/4)
    * Flex Pages: Fixed new pages being created with wrong template [#22](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/22)
    * Flex Pages: Fixed `Preview` not working [#17](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/17)
    * Fixed error caused by automatic path selection from cookie when destination not available [#23](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/23)
    * Fixed breadcrumb issue in Flex Pages List [#19](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/19)
    * Flex Pages: Fixed unable to change page template [#4](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/4)
    * Fixed `Error 404` when adding new contact [#14](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/14)
    * Flex Pages: Non-visible items appear in Nav menu [#24](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/24)
    * Disabling plugin breaks saving plugin configuration [#11](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/11)

# v1.0.0-beta.8
## 09/19/2019

1. [](#new)
    * Initial public release (all previous versions were in a private repo)
