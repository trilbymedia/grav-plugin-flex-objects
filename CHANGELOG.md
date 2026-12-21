# v2.1.1
## 12/21/2026

1. [](#improved)
    * Added the missing Spanish translations. Thanks [@pmoreno-rodriguez](https://github.com/pmoreno-rodriguez) [#250](https://github.com/trilbymedia/grav-plugin-flex-objects/pull/250)

# v2.1.0
## 12/17/2026

1. [](#new)
    * Collection labels can be translated in Admin2's Translations section: each collection is listed under Flex Objects with its title, description, field labels, help, placeholders, option labels, list column labels and the titles of its editor sections, tabs and fieldsets. A translation saved there shows in the Admin2 sidebar, list, filters, editor, relation panels, permissions and collection builder for that admin language, and the translated title shows on the frontend. Blueprints don't change, and labels written as language keys work as before. Needs Grav 2.2.47 and API 1.1.42
    * The doctor notes option values that can't get a label key of their own, and two collection types that share one (`a-b` and `a_b`)
    * **Translated content**: fields with `translate: true` hold one value per language on a site with more than one language, stored inside the object's own record, while shared fields such as prices, dates and relations stay single. The frontend shows each language's values with fallback to the source language, and the object view adds `hreflang` alternate links for the languages an object is completely translated into. Needs Grav 2.2.47
    * API: `?lang=xx` reads an object, a list, a search or an export in that language, and writes a PATCH or a batch update into that language's translation (translatable fields only; shared fields sent anyway are left alone and listed in `ignored`). `untranslated=xx` lists the objects whose translation isn't complete, `DELETE /flex-objects/{type}/{key}/translations/{lang}` removes one translation, objects carry their language and the status of each translation in `__meta`, and the metadata names the source language and the translatable fields. Each language has its own ETag, so translators of different languages and editors of the shared fields never conflict. The MCP tools for listing, reading, updating and batch updating objects take an optional `lang` too, and the new `flex_remove_translation` tool removes one translation
    * Database storage keeps the values of translatable fields per language, with fallback applied, so lists, filters, search, sorting and `untranslated` in a translation are answered by the database too. A new migration rebuilds the values table, and each collection fills it in again on its next request, or with `bin/plugin flex-objects db reindex`
    * The collection builder has a Translatable switch for text, text area, markdown, email, URL, phone, select, radio, date and selectize fields, and a Source language setting
    * `bin/plugin flex-objects translations status <type>` counts complete, partial and missing translations per language, and `translations prune <type> [--lang=xx] [--dry-run]` removes translated values of fields that are no longer translatable and of languages the site no longer supports
    * The doctor reports fields that can't be translatable (relations, files, passwords, indexed fields, the key field), a field named `_translations`, a source language the site doesn't support, `translate: true` on a site with one language, and translated values nothing reads any more
2. [](#improved)
    * Needs Grav 2.2.47 (2.0.0 needed 2.2.43): translated content and label keys use core classes that are new in 2.2.47
    * The API never takes the stored translations from a request body and never returns them, and a field hidden by `security@` stays hidden and unwritable in every language
    * API requests load objects in their source language unless they ask for another one with `lang`, whatever the site's active language
    * Adding or removing a site language, or changing a collection's translatable fields, rebuilds only the database values that depend on them
3. [](#bugfix)
    * The **Flex Directories** section of Admin2's permission editor lists every collection that uses a generated `flex.<type>` group, with Create, Read, Update, Delete, Publish and List, so its permissions can be granted there instead of in the account file. This needs Grav 2.2.47. The generic `admin.flex-object.<action>` grant has an API counterpart, `api.flex-object.<action>`, and both reach every collection without permissions of its own or with a generated group (a collection's own explicit deny still wins). The editor offers them as **Flex Objects** and **Flex Objects API**, in place of two groups with those names (`admin.flex-objects`, `api.flex-objects`) that granted nothing [#249](https://github.com/trilbymedia/grav-plugin-flex-objects/issues/249)
    * On a site whose public folder (`GRAV_WEBROOT`) is apart from the install folder, media uploads, database media, the trash, `migrate-storage` and the doctor find a collection's folders under the public folder's `user/` instead of looking for a `user/` folder inside the install folder. A site in one folder is unchanged [#245](https://github.com/trilbymedia/grav-plugin-flex-objects/pull/245)

# v2.0.0
## 12/10/2026

1. [](#new)
    * **Short-form blueprints**: a title and `form.fields` with a few field hints (`list`, `search`, `filter`) make a complete collection. Storage, list columns, search, menu, route and a `flex.<type>` permission group are filled in for you
    * **Relations**: `type: relation` fields link objects across collections, followed in both directions in Twig, the API and Admin2, with `restrict`, `nullify` or `cascade` on delete and a check of everything a delete would change before anything is written
    * **Database storage**: `storage: database` keeps a collection in SQLite, MySQL, MariaDB or PostgreSQL, and the database answers lists, filters, search and counts (on SQLite, a filtered page of 100,000 objects in about 80 ms)
    * **Moving storage**: `bin/plugin flex-objects migrate-storage` moves a collection between files and the database with its media, checks every object, can be resumed, and switches over only after a clean check
    * **Trash**: `trash: true` keeps deleted objects and their media for 30 days (or `days: N`). Restoring brings back everything the delete removed and the references it cleared; purge, retention and a scheduler job keep it tidy
    * **Collection builder** for super admins in Admin2: create collections and edit their fields without YAML, with a review of the changes, checks before saving and the last 20 versions kept
    * **Doctor**: `bin/plugin flex-objects doctor` (and Admin2, for super admins) checks blueprints, storage, relations, database settings and the trash, and says how to fix what it finds
    * `bin/plugin flex-objects new <type>` writes a starter collection
    * API: typed filters (ranges, contains, lists of values), chosen list columns, batch update and delete of up to 500 objects, exports as CSV, JSON or YAML, live counts, related lists, delete checks, the trash, the builder, and each collection's storage in its metadata
    * New MCP tools for batches, relations, delete checks and the trash
    * Files uploaded while creating an object wait in a private draft until it is saved
    * A Collections entry in the Admin2 sidebar
2. [](#improved)
    * The account editor in Admin2 2.2.32 and later picks groups with the relation picker
    * Deleting or restoring an object that many others point at writes each collection once (a genre that 391 books point at restores in 0.25 s instead of 8.6 s)
    * A restored object on file storage gets its original file back, byte for byte
    * Sorting by a field orders text naturally and gives every page the same order
    * The contacts sample is a short-form blueprint, and the README is rewritten for Grav 2 and Admin2, with sections on relations, database storage and the trash
    * Needs Grav 2.2.43, PHP 8.3 and API 1.1.37, and Admin2 2.2.32 where Admin2 is installed (it isn't installed for you). Grav 1.7 and the classic admin stay on the 1.4.x line
    * Bundles grav-db-kit 1.0.8
3. [](#bugfix)
    * Lists, filters, sorting, search, exports and object responses never include password, 2FA or credential fields, or fields `security@` hides from the caller, and a save only writes the fields the caller may see
    * An explicit `flex.<type>` deny wins over older grants, API key scopes apply to sidebar entries and `security@` fields, and an account holding only `admin.super` no longer sees a denied collection
    * Filters on toggles, dates, empty values and lists match what they should, and detail rows under a parent row match their parent again
    * A blueprint with broken YAML no longer breaks every API request; the doctor reports it instead
    * Validation errors answer 422 in plain text, naming each field
    * A `key` sent with a create or update is no longer saved as a stray field
    * The sidebar badge counts unpublished objects too, like the overview
    * Page titles like `{{ directory.title }}` or `Contact: {{ object.first_name }}` render on the site again instead of showing the raw Twig, and the list of collections leaves out the ones a visitor can't open instead of linking to a 404
    * CSV exports guard more cells that could start a formula
    * Removed the unused `FlexRouter` and `SqliteIndexBackend` classes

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
