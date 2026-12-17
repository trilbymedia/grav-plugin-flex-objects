# Flex Objects Plugin

## About

The **Flex Objects** plugin for [Grav CMS](https://github.com/getgrav/grav) lets you build custom directories of objects, such as contacts, books, products or events, and manage them in Admin2. Each directory is defined by one blueprint file: list the fields, add a few hints, and you get a searchable, filterable list, an edit form, permissions, CSV/JSON/YAML export and a REST API without writing any PHP. Objects and collections render themselves on the site through Twig, and both can be extended with PHP classes when you need custom behavior or relations between objects.

![](assets/flex-objects-list.png)

![](assets/flex-objects-edit.png)

## System Requirements

Flex Objects 2.x needs **Grav 2.2.47** or later (2.0.0 needed 2.2.43), **API** 1.1.37 and the **Form** plugin, and **Admin2** 2.2.32 where Admin2 is installed. Collections are managed in Admin2. The classic admin plugin is not supported.

For Grav 1.7 and the classic admin, use the **1.4.x** line of this plugin.

## Installation

Install with [GPM](https://learn.getgrav.org/advanced/grav-gpm):

```shell
$ bin/gpm install flex-objects
```

or from **Plugins** in Admin2.

## Sample Data

The plugin ships a `contacts` directory as an example. To fill it with sample data, copy the data file:

```shell
$ mkdir -p user/data/flex-objects
$ cp user/plugins/flex-objects/data/flex-objects/contacts.json user/data/flex-objects/contacts.json
```

## Your First Directory

A directory is a blueprint file in `user/blueprints/flex-objects/`. The quickest way to start one is the `new` command:

```shell
$ bin/plugin flex-objects new books --title=Books --enable
```

It writes `user/blueprints/flex-objects/books.yaml` with a few starter fields and, with `--enable`, adds it to the plugin's `directories` list. Use `--storage=folder` to keep each object in its own folder (needed for images and other per-object media) or `--storage=yaml` for a single YAML file. The command never overwrites an existing blueprint.

A complete blueprint can be this short:

```yaml
title: Books
description: My reading list.
type: flex-objects

icon: book
export: true

form:
  validation: loose
  fields:
    published:
      type: toggle
      label: Published
      default: 1
      options:
        1: PLUGIN_ADMIN.YES
        0: PLUGIN_ADMIN.NO
      list: { width: 8 }
    title:
      type: text
      label: Title
      validate:
        required: true
      list: link
      search: true
    author:
      type: text
      label: Author
      list: true
      search: true
    genre:
      type: select
      label: Genre
      options:
        fiction: Fiction
        history: History
        science: Science
      list: true
    year:
      type: number
      label: Year
    notes:
      type: textarea
      label: Notes
      filter: false
```

Everything else is filled in by Grav when the blueprint is loaded:

- **Storage**: one JSON file at `user/data/flex-objects/<type>.json`.
- **List columns**: the fields marked with `list`. Without any `list` hint, the first four fields that make sense as columns. The first text column links to the edit screen when nothing else does.
- **Search**: the fields marked with `search: true`, otherwise the linked list columns, otherwise the text list columns.
- **Edit screen heading**: `label` when set (a Twig template such as `"{{ object.title }}"`), otherwise the first text field.
- **Menu and route**: an Admin2 sidebar entry at `/<type>` with the blueprint `title` and `icon`.
- **Permissions**: a `flex.<type>` group with list, read, create, update, delete and publish actions, listed under **Flex Directories** in the permissions editor.
- **Export**: only when `export: true` is set.

Anything you write yourself is kept. A blueprint can mix both styles: spell out the parts you care about under `config:` and let Grav derive the rest. Existing full blueprints keep working exactly as before.

### Top-level keys

| Key | Meaning |
|---|---|
| `icon` | Font Awesome icon for the sidebar and directory list, with or without the `fa-` prefix. |
| `label` | Twig template for the edit screen heading. |
| `export` | `true` turns on CSV, JSON and YAML export. |

### Field hints

| Hint | Values | Meaning |
|---|---|---|
| `list` | `true`, `link` or `{ width, link, label }` | Show the field as a list column. `link` makes the column open the edit screen; `width` is a percentage; `label` replaces the column heading. |
| `search` | `true` | Include the field in the list search. |
| `filter` | `false` | Leave the field out of the list filters. Filters are offered for every other field that can be filtered: toggles as yes/no, selects as a choice of options, dates and numbers as ranges, and text as a "contains" match. |

### Permissions

A short-form blueprint (no `config.admin` and no `config.data.storage`) gets a `flex.<type>` permission group, for example `flex.books.list` and `flex.books.update`. Grant these to a group in Admin2 under **Accounts > Groups**. The generic `admin.flex-object.<action>` grant these directories needed before 2.0 still works. A full blueprint without `config.admin` keeps using those generic grants, as it did with 1.4.

A blueprint that declares its own permissions keeps them. The contacts sample does this, so `admin.contacts.*` and `api.contacts.*` grants keep working:

```yaml
config:
  admin:
    permissions:
      admin.contacts:
        type: crudpl
        label: Contacts
      api.contacts:
        type: crudpl
        label: Contacts API
```

Super admins can do everything, and every API caller also needs `api.access`.

### Checking a blueprint

```shell
$ bin/plugin flex-objects doctor
$ bin/plugin flex-objects doctor books
```

The doctor loads each configured directory and reports YAML errors, missing blueprint files, storage classes that don't exist, storage folders that aren't writable, list and search fields that aren't in the form, and directories no group has been given access to. For relations it also checks that `to` names an enabled directory, that no two relations claim the same reverse name, that no relation sits inside a list, that accounts are never deleted by a cascade, that a required field isn't cleared by `nullify`, that index fields can be indexed, delete loops between directories, and keys that point at objects that no longer exist. For database storage it checks the settings, the PDO driver, the connection (without printing credentials), the table prefix, pending schema steps, the length of the type, and whether the directory may use database storage at all; it warns while query values are being rebuilt and about `data.ordering` on a field that isn't an index field. It also reports `trash` on accounts, groups and pages, a migration lock that is still in place, the data a finished move left behind, what the trash holds, and file directories above 5,000 objects. It exits with status 1 when it finds an error. Super admins see the same findings in Admin2, except relation keys missing from or held by a database directory: that check reads every key, so only the command runs it.

## Relations

A `relation` field points at objects of another directory. Take a small library: authors, genres, books that point at both, and reviews that point at a book.

```yaml
# user/blueprints/flex-objects/books.yaml
title: Books
icon: book
label: '{{ object.title }}'

form:
  fields:
    title: { type: text, list: link, search: true }
    author:
      type: relation
      to: authors
      validate:
        required: true
      list: true
    genres: { type: relation, to: genres, multiple: true, on_delete: nullify, list: true }
    year: { type: number, index: true, list: true }
```

```yaml
# user/blueprints/flex-objects/reviews.yaml
title: Reviews
form:
  fields:
    title: { type: text, list: link }
    book: { type: relation, to: books, on_delete: cascade, list: true }
```

A relation field stores the key of the object it points at (`author: tolkien`), or a list of keys with `multiple: true` (`genres: [fantasy, crime]`), in the order they were picked. Admin2 shows a picker that searches the target directory, and lists show the label of each related object rather than its key. The label comes from the target blueprint's top-level `label`.

| Key | Values | Meaning |
|---|---|---|
| `to` | a directory type | The directory the field points at (required). Any enabled directory but `pages`; a directory may point at itself, for a category tree. |
| `multiple` | `true` | A list of keys instead of one. |
| `on_delete` | `restrict` (default), `nullify`, `cascade` | What deleting the target does to the objects pointing at it: block the delete while any point at it, remove the key from them, or delete them too. |
| `inverse` | a name, or `false` | The name of the reverse relation on the target (`books` on an author by default, the source directory's type). `false` hides it. |
| `index` | `true` | On any short single-value field (`year` above): keep its value in the directory index, so filters and sorting on it don't load the objects. Relation fields are always indexed. |

Every relation also works in reverse: an author's `books` are the books whose `author` is that author. In Admin2 the author's edit screen shows a panel listing them, with a button to add a book that already points at the author.

Deletes follow `on_delete` and are checked before anything is written. Deleting an author with books fails with the books that still point at it; deleting a genre removes it from its books; deleting a book deletes its reviews. Admin2 says what a delete will change before you confirm it. A delete that would change more than 500 other objects is refused.

The built-in account `groups` field is a relation to `user-groups` with `on_delete: nullify` and the reverse name `members`, so a group's page lists its members and deleting a group removes it from them.

In Twig, an object's relations are a method call away:

```twig
{{ book.related('author').name }}
{% for genre in book.related('genres') %}{{ genre.title }}{% endfor %}
{% for b in author.referencedBy('books') %}{{ b.title }}{% endfor %}
{% for b in grav.get('flex').collection('books').preloadRelated('author') %}{{ b.related('author').name }}{% endfor %}
```

`preloadRelated()` loads the authors of the whole list at once instead of one per book. Relations inside `list` fields and relations to pages are not supported yet.

Lists can be sorted by a single relation (by the key it holds), but not by a `multiple` one: a list of keys has no order of its own, so `sort=genres` keeps the list's usual order, and Admin2 doesn't offer that column for sorting. The doctor warns when a directory's default order (`admin.list.options.order.by`) or a detail panel's `relation.sort` names a multiple relation.

## Configuration

Settings live in `user/config/plugins/flex-objects.yaml`, or under **Plugins > Flex Objects** in Admin2:

```yaml
enabled: true

built_in_css: true
#extra_site_twig_path: 'user://templates'
admin_list:
  per_page: 15
  order:
    by: updated_timestamp
    dir: desc

directories:
  - 'blueprints://flex-objects/contacts.yaml'
  - 'blueprints://flex-objects/pages.yaml'
  - 'blueprints://flex-objects/user-accounts.yaml'
  - 'blueprints://flex-objects/user-groups.yaml'
```

`directories` lists the blueprint files of the enabled directories. Admin2 also offers the blueprints found in `user/blueprints/flex-objects/` that aren't enabled yet.

## Working in Admin2

Each directory gets a list with search, sorting, filters on its fields, bulk update and delete of selected rows, and export of the current view (filters, search and sort applied) as CSV, JSON or YAML when the blueprint has `export: true`. Images and files added while creating a new object are held in a private draft area until the object is saved, then moved into the object's folder. This needs folder storage.

## REST API

All routes are under `/api/v1` and follow the directory's permissions.

| Route | Purpose |
|---|---|
| `GET /flex-objects` | Directories the caller can list, with object count, last update, `storage` (`files` or `database`), permissions (`can`) and export formats. `meta.features` lists what the server supports: `relations`, `trash`, `builder` (for callers who may use it) and `database`. |
| `GET /flex-objects/{type}/metadata` | List columns, field types and filter types, search fields, permissions and export settings, `trash`, and `storage: { type, engine }` (`engine`, `sqlite`, `mysql` or `pgsql`, for super admins only). |
| `GET /flex-objects/{type}` | Objects, with `page`, `per_page`, `search`, `sort`, `order`, `filters`, `keys` and `include`. |
| `GET /flex-objects/{type}/{key}` | One object. Add `include=author,genres` to get the related objects along. |
| `GET /flex-objects/{type}/{key}/related/{name}` | The objects a relation leads to, as the related directory's list: a relation field (`books/hobbit/related/genres`) or a reverse name (`authors/tolkien/related/books`). |
| `GET /flex-objects/{type}/{key}/references` | What deleting the object would change: whether it is blocked, and per relation what would be cleared or deleted, with counts. |
| `POST /flex-objects/{type}/batch` | `{"action": "update" or "delete", "keys": [...], "data": {...}}` for up to 500 objects. Every key is reported on its own. |
| `GET /flex-objects/{type}/export` | The current view as `format=csv`, `json` or `yaml`, with the same `search`, `sort`, `filters` and optional `keys` as the list. |
| `GET`, `POST`, `DELETE /flex-objects/{type}/trash...` | The trash of a directory: list, show, restore, purge and empty (see Trash). |
| `/flex-objects/builder...` and `/flex-objects/{type}/builder` | The collection builder, for super admins (see Building a Collection in Admin2). |
| `GET/POST /flex-objects/{type}/drafts/{draft}/media` | Media for an object that is still being created. Send the draft id as `_draft` when creating the object. |

Every object carries its label in `__label` and, in `__related`, the key and label of each object its relation fields point at; a related object the caller can't list shows its key only. A delete that relations block answers 409 with `code: flex_restricted` and what points at the object; one that would also change objects in a directory the caller may not change answers 403 with `code: flex_delete_forbidden` and the directories.

Filters are sent as `filters[field]=value` for an exact match, `filters[field][]=a&filters[field][]=b` for any of several values, and `filters[field][from]`, `filters[field][to]` or `filters[field][contains]` for ranges and text matches. Dates in `from` and `to` take any date format PHP understands, and a date-only `to` includes the whole day. Fields that aren't in the blueprint are ignored. A relation field filters by key, and `filters[author][in]=tolkien,herbert` matches any of several.

## Database Storage

By default a directory keeps its objects in files. When a directory grows into the tens of thousands of objects, it can keep them in a database instead: SQLite with no setup, or MySQL, MariaDB or PostgreSQL. Lists, filters, search and counts are then answered by the database, and only the objects on the page are loaded. Everything else works as before: the same blueprint, edit forms, permissions, REST API, Twig templates and PHP classes, and per-object media stays on disk.

Switch a directory over with one line in its blueprint:

```yaml
# user/blueprints/flex-objects/books.yaml
title: Books
storage: database
form:
  fields:
    title:  { type: text, list: link, search: true }
    author: { type: relation, to: authors, list: true }
    year:   { type: number, index: true, list: true }
```

For a directory whose blueprint you don't own, say so in the site's settings for it instead:

```yaml
# user/config/flex/contacts.yaml
data:
  storage: database
```

The site settings win over the blueprint. The full form, `data.storage: { type: database, options: { media_folder: 'user-data://somewhere' } }`, sets where the media folders go. Objects already in files are moved with `bin/plugin flex-objects migrate-storage` (see Moving Data), not by changing this line on a directory that has data.

All database directories share one connection, set in the plugin settings. It is opened only when a database directory is first used, so a site without one never touches a database:

```yaml
# user/config/plugins/flex-objects.yaml
database:
  type: mysql             # sqlite (the default), mysql or pgsql
  prefix: shop_           # lower case letters, digits and underscores, ending in an underscore
  auto_migrate: sqlite    # sqlite, auto or manual
  mysql:
    host: localhost
    dbname: shop
    username: shop
    password: 'secret'
```

SQLite keeps its file at `user/data/flex-objects/flex.sqlite` unless `sqlite.path` says otherwise. `connection: name` uses a named connection of the Database plugin instead of the `mysql` or `pgsql` block, and `persistent: true` keeps a MySQL or PostgreSQL connection open between requests. Two Grav sites can share one database when their prefixes differ.

The plugin needs the PDO driver of the engine it uses (`pdo_sqlite`, `pdo_mysql` or `pdo_pgsql`) and PHP 8.3 or later. It creates its tables, `<prefix>objects` and `<prefix>values` plus three small bookkeeping tables, itself on SQLite. On MySQL and PostgreSQL it waits for you:

```shell
$ bin/plugin flex-objects db status
$ bin/plugin flex-objects db migrate
```

`db status` shows the engine, the target without the user name or password, and the steps still pending. `auto_migrate: auto` lets any engine set itself up on the first request, and `manual` never does, so only `db migrate` changes the schema.

Each object is stored as JSON, with every value keeping its type. Next to it the database keeps one row for each value a list can use: the fields that are searched, shown as list columns, filtered, related or marked `index: true`. These rows are worked out in PHP with the same rules the file-based lists use, so a filter or sort gives the same objects in the same order on either storage. Passwords, 2FA secrets and other credential fields are never written there.

When you add or remove such a field, the stored values follow. New fields are filled in by the next requests, two seconds at most each, or all at once with `bin/plugin flex-objects db reindex [type]`. Until a field is complete it isn't used, and a filter or sort on it is answered the slower way, so it still gives the right result. `db status` lists each database directory with its object count and the fields still being filled in, and the doctor warns while it is happening.

A few limits: accounts, groups and pages keep their own storage, and so does a directory whose index class loads its own entries. A flex type can have at most 64 characters and a key at most 191 bytes. Media lives in `user/data/flex-objects/.media/<type>/<key>/`, so move that folder along with the database when you move a site to another server. Twig and PHP read the objects as always, for example `grav.get('flex').collection('books')`.

## Lists on Database Storage

On a directory with database storage, the list, its count, the export, `/related` lists and the delete check are answered by the database: one query finds the page of keys and the total, and only the objects of that page are loaded. Filters, search, sort and pages give the same objects in the same order as with file storage, with the same field and permission checks before anything reaches the database. A request the database can't answer exactly (a case-sensitive search, a sort by a multiple relation, `updated_timestamp` or `created_timestamp`, or a field whose stored values are still being filled in) is answered the way file storage answers it, with the conditions the database can answer narrowing the objects first. A directory of 100,000 objects on SQLite serves a filtered, searched and sorted page in about 80 ms.

Known differences from file storage, all in rare values:

- Text matching (`contains` and search) compares lower-case text, where file storage folds case: `ſ` (long s) doesn't match `s`, and `İ` matches `i` followed by a combining dot.
- Text that agrees for its first 191 bytes sorts by key after that.
- Integers beyond 2^53 sort as floating-point numbers, so two that differ only past that precision sort by key.
- Relative dates (`yesterday noon`) and dates without a time zone are read when the object is saved, in the site's time zone at that moment. After changing the site time zone, run `bin/plugin flex-objects db reindex <type> --full`.
- Values are read from the stored data, not from a custom object class's `getFormValue()`.

## Moving Data

`migrate-storage` moves a directory between file storage and database storage, in either direction, and checks the copy before anything changes. Start with a dry run, which writes nothing:

```shell
$ bin/plugin flex-objects migrate-storage contacts --to=database --dry-run
$ bin/plugin flex-objects migrate-storage contacts --to=database --switch
$ bin/plugin flex-objects migrate-storage contacts --to=files --switch
```

The dry run lists the object count, the media size, keys the target can't take (`/`, `..`, a leading dot, more than 191 bytes for a database) and objects that can't be read.

A run does this, in order:

1. **Freeze.** The directory can't be changed while it is copied. Saves and deletes are refused, and the API answers 503 `flex_storage_migrating` with `Retry-After: 60`.
2. **Copy.** Objects are copied in sorted batches under the same keys, with their created and updated times and their media folders. A run that stopped (a crash, Ctrl-C) carries on after its last key when you run the command again, and `--restart` starts over.
3. **Check.** Every object on both sides is compared by a hash of its row, its index values and its media files (`--quick` compares media by size only). Any difference stops the run with a table of the first 20, leaves the directory frozen and switches nothing.
4. **Switch**, only with `--switch` and only after a clean check. For `--to=database` it sets `data.storage: database` in `user/config/flex/<type>.yaml`, keeping the other keys and the old file as `<type>.yaml.bak`, then clears the cache. For `--to=files` it removes that key, or sets the target storage, the same way. When the blueprint itself names a storage as a map, the command prints the line to change by hand instead.

Without `--switch` the copy is made and checked and the directory goes on using its old storage; run the command again with `--switch` to finish. The old data is never deleted. The command tells you where it is, so you can remove it once the site looks right.

Moving to files writes to the storage the blueprint names, or else to a folder per object in `user/data/flex-objects/<type>/` when any object has media, or one JSON file, `user/data/flex-objects/<type>.json`. `--path` picks another stream or folder, where a name ending in `.json` or `.yaml` makes one file for all objects. A target that already holds other objects is refused unless you pass `--prune`, which removes them. `--batch=200` sets how many objects are copied per step.

If a crashed run leaves the directory read-only and you don't want to run it again, remove its lock:

```shell
$ bin/plugin flex-objects migrate-storage contacts --unlock
```

The command exits with 0 when done, 1 when the check found differences or the move failed, and 2 when it refused before writing anything (bad arguments, another run holds the lock, a target that isn't empty). The doctor warns about a lock that is still in place, and says where the data of a finished move is left over. The trash needs no move: it keeps its own copy of each deleted object, whatever storage the directory uses.

## Trash

Turn the trash on per directory, in the blueprint or in `user/config/flex/<type>.yaml`:

```yaml
trash: true          # keep deleted objects for 30 days
trash: { days: 90 }  # 0 keeps them until the trash is emptied by hand
```

Existing blueprints stay as they are: without `trash`, a delete removes the object for good, as before. Collections made in the Admin2 builder or with `bin/plugin flex-objects new` start with the trash on. Accounts, groups and pages never have one.

With the trash on, a delete first copies the object's stored data and its media to `user/data/flex-objects/.trash/<type>/`, the same for every storage type, and then deletes it. A delete that cascades is one batch: the object, everything deleted with it, and the references the delete cleared in other objects (`on_delete: nullify`) are kept together. Objects of a cascade that sit in a directory without a trash are deleted for good, and the batch lists them as lost. If the trash copy can't be written, the delete doesn't happen.

Admin2 shows a **Trash** item in the list toolbar of a directory with a trash, for anyone who may delete there. Its delete dialogs say "Move to trash", offer Undo, and keep "Delete permanently" as a separate choice. From the trash page you restore an item with everything deleted with it, restore only that item, delete a batch for good, or empty the trash.

The same works over the API, with the `delete` permission on the directory:

| Route | Purpose |
|---|---|
| `GET /flex-objects/{type}/trash` | The entries, newest first, with `search` over label and key. `meta.trash` has the retention in `days` and the number of entries in `count`. |
| `GET /flex-objects/{type}/trash/{id}` | One entry and the stored object as `show` would give it to the caller (also needs `read`). |
| `POST /flex-objects/{type}/trash/{id}/restore` | Restore. `{"scope": "batch"}` (the default) brings back the whole batch, parents first; `"entry"` only this entry. |
| `DELETE /flex-objects/{type}/trash/{id}` | Delete the entry's whole batch for good. |
| `DELETE /flex-objects/{type}/trash` | Empty the trash of the type. Entries of other types in the same batches stay. |

A delete that put the object in the trash answers with the entry that restores it in the `X-Flex-Trash-Entry` header (and `trash` per key in a batch delete). A delete in a collection without trash gives none, even when its cascade put objects of other collections in their trash. Add `?permanent=1`, or `"permanent": true` in a batch delete, to skip the trash for that request.

Restoring needs `create` on every directory it brings objects back to. Objects come back exactly as they were stored, through a normal save so hooks and search indexes see them, without running validation. On folder and file storage each object gets back the same data file, byte for byte, unless a re-link changes it. The restore refuses with 409 `flex_trash_conflict` when an object with the same key exists again, and with 409 `flex_trash_dangling` when you restore a cascaded entry on its own while the object it hangs from is gone. Cleared references are put back when the field is still empty, and a multiple relation gets the keys it lost appended. A field that holds another value now, or an object that is gone, is left alone and reported. The answer lists what was `restored`, `relinked` and `skipped`, which relation fields now `dangling` point at objects that no longer exist, and the objects `lost` because their directory had no trash. A restore that stops partway reports what it brought back and leaves the rest in the trash, so restoring again finishes it. An entry only leaves the trash once its object, its media and the references it puts back are all written: when the media can't be copied or a reference can't be saved, the answer lists it under `failed`, the entry stays, and restoring it again finishes the job.

Entries older than the directory's `days` are purged, a whole batch at a time once its newest entry is old enough, when the trash is listed or written to (at most once an hour per directory) and daily by the `flex-objects-trash` scheduler job. For sites without Admin2:

```shell
$ bin/plugin flex-objects trash list books
$ bin/plugin flex-objects trash restore books <id>
$ bin/plugin flex-objects trash restore books <id> --scope=entry
$ bin/plugin flex-objects trash purge books <id>
$ bin/plugin flex-objects trash purge books --all
```

## Building a Collection in Admin2

Super admins who may change the plugin settings can create a collection and edit its fields without touching a file. Open **Collections** and choose **New collection**, or choose **Edit fields** from the list toolbar of an existing collection. The page has the collection settings (title, icon, description, item label, export, trash with its days, and the storage for a new collection), the list of fields, and a side sheet for the field you are adding or editing.

Each field has a kind (text, long text, Markdown, email, web address, phone, number, yes or no, dropdown, choice buttons, date, date and time, color, tags, relation, and file where the storage keeps per-object media), a label, a name, whether it is required, a default, help text and placeholder, its options for dropdowns and choice buttons, and how it shows in lists: as a column, as the link that opens the item, searched, filterable, indexed. A relation field also has the collection it points at, whether it holds several items, what a delete does (restrict, clear the reference, or delete these too) and the reverse list name. Drag a field by its handle, or press Alt with the arrow keys, to reorder. A field's name can't change once saved, because stored values stay under it: remove the field and add a new one.

**Review changes** shows the YAML as it will be written, as a line diff against the file on disk, with the doctor's errors, which block saving, and warnings such as a field removed while objects still hold values for it. Saving writes `user/blueprints/flex-objects/<type>.yaml`, keeps the file as it was in `user/data/flex-objects/.blueprint-backups/<type>/` (the newest 20), and clears the cache. A new collection can be enabled in the same step. If the file changed on disk since you opened the page, nothing is overwritten: you can reload, or copy your YAML first.

The builder edits only short-form blueprints in `user/blueprints/flex-objects/` whose form is a flat list of fields. Anything else opens read-only with the reason, and you edit the YAML file as before: a blueprint that belongs to a plugin or a theme, accounts, groups and pages, a blueprint with a `config` block or `@` directives, a form with tabs, sections or dotted field names, and a file that can't be read. Fields of a kind the builder doesn't offer are kept as locked rows that you can move or remove but not edit, and settings it doesn't know are written back as they were. Comments in the file are not kept. Changing the storage of an existing collection is done with `migrate-storage`, and the builder shows the command.

The same steps are available to scripts as `GET /flex-objects/builder/palette`, `GET` and `PUT /flex-objects/{type}/builder`, `POST /flex-objects/builder/preview` and `POST /flex-objects/builder`, which need `api.super` and the permission to write the plugin config. The page is offered only when `GET /flex-objects` lists `builder` in `meta.features`.

## Admin2 Nested Detail Rows

Admin2 can render an expandable child Flex table for a parent list row when the parent type exposes `config.admin.list.detail` metadata. This is useful for Flex-to-Flex relations such as users to payments.

Add `config.admin.list.detail` to the parent type blueprint:

```yaml
config:
  admin:
    list:
      detail:
        enabled: true
        label: Payments
        title: Payments
        icon: fa-credit-card
        limit: 12
        actions: true
        relation:
          type: payments
          local_key: username
          foreign_key: subject_key
          sort:
            paid_at: desc
```

Options:

- `enabled`: turn detail rows on for the list.
- `label`: toggle button title and accessibility label.
- `title`: heading shown above the nested table.
- `icon`: Font Awesome icon used by the toggle button.
- `limit`: nested table page size.
- `actions`: include allowed child edit/delete actions in the nested table.
- `relation.type`: child Flex type.
- `relation.local_key`: parent object property used as the relation value.
- `relation.foreign_key`: child object property filtered by the parent value.
- `relation.sort`: default child sort order, either `{ by: field, dir: asc|desc }` or `{ field: asc|desc }`.

If `detail.fields` is omitted, the nested table uses the child type list fields. You can also override the nested view in the parent blueprint:

```yaml
config:
  admin:
    list:
      detail:
        fields:
          amount:
            width: 8
          status: true
          paid_at:
            width: 12
          internal_notes: false
```

Field values behave as follows:

- `true`: include the child list field as-is.
- `false`: hide the field.
- object: merge local overrides on top of the child list field definition.

The metadata is available through `GET /api/v1/flex-objects/{type}/metadata`, and child rows are loaded through `GET /api/v1/flex-objects/{childType}` with exact `filters[field]=value` query parameters.

Action buttons are permission-aware. When `actions: true`, the API exposes only the actions the current user can perform on the child type (`can_edit`, `can_delete`). Edit also requires the child type to have a generic Admin Next Flex edit route; built-in types with dedicated Admin Next pages do not expose that action through nested detail rows. Exact child filters currently scan the materialized Flex collection in PHP, matching the existing list/search/sort path; very large child directories may eventually need an indexed lookup.

## Admin2 Image Columns

A list column that points at a media field (`file`, `avatar`, `pagemedia`, `filepicker` or `pagemediaselect`) shows a thumbnail of the field's first image in Admin2. When the field holds more than one file, a `+N` count follows the thumbnail, and a field with no images shows the name of its first file instead. No extra setting is needed; add the field to `list.fields` like any other column:

```yaml
config:
  admin:
    list:
      fields:
        photo:
          width: 8
        title:
          link: edit
```

The thumbnail is a small 40px square by default. For larger previews, give the column a `thumb_size` as a percentage of its width; the image then keeps its own proportions. The same option on a `file` field in the edit form sets its preview size there (default 32px):

```yaml
config:
  admin:
    list:
      fields:
        photo:
          width: 20
          thumb_size: 100%

form:
  fields:
    photo:
      type: file
      thumb_size: 50%
```

The list API returns these previews under the reserved `__media` key of each row, as `{ name, url, thumbnail_url, image, count }` per column. SVG files are not served from `user/data` (they can carry scripts), so an SVG stored there shows its file name.

## MCP Tools

The plugin ships an `mcp.yaml` manifest, which the API plugin serves at `GET /api/v1/mcp/tools`. An MCP server such as [grav-mcp](https://github.com/getgrav/grav-mcp) or [grav-plugin-mcp-server](https://github.com/sandymac/grav-plugin-mcp-server) turns it into fifteen `flex_*` tools: list directories, read a directory's metadata and blueprint, list, read, create, update and delete objects, list the objects a relation leads to, say what a delete would change, update or delete several objects at once, list a directory's trash and restore from it, and list and delete objects' media. Purging the trash and the collection builder are left to people: no tool does either, and `flex_delete_object` can't skip the trash. The three catalog tools (directories, metadata, blueprint) need `api.access`, the same as their routes. The object and media tools are checked at call time against the directory's own permissions (for example `api.contacts.update`), exactly like the REST routes they map to.

Because an object's fields come from the directory blueprint, `flex_create_object` and `flex_update_object` take them as a single `object` argument that is sent as the request body. A model should call `flex_get_blueprint` first to learn the field names. This needs API plugin 1.0.28 or later; an older API plugin skips the manifest with a warning in the `GET /api/v1/mcp/tools` response.

An API key restricted with a `scopes` list needs `api.access` among its scopes to reach the three catalog tools. A key scoped to `api.contacts` alone can read and write contacts, but `flex_get_blueprint` refuses it, so scope such a key as `[api.access, api.contacts]`. There is no media upload tool, because that route takes a multipart form rather than JSON, so a file removed with `flex_delete_media` cannot be put back through MCP.

## Displaying on the Site

![](assets/flex-objects-site.png)

Create a page called `flex-objects.md`, or set the template of an existing page to `flex-objects`. It uses the `flex-objects.html.twig` template that ships with the plugin.

```yaml
---
title: Directory
flex:
  directory: contacts
---
```

Without `flex.directory` in the page header, the page lists all directories instead of the entries of one.

![](assets/flex-objects-directory.png)

The `[flex-objects]` shortcode renders a directory inside page content. An ordinary directory may be rendered this way by default; set `config.site.shortcode: false` in its blueprint to show it only to visitors who may list it.

### Page parameters

```
---
title: 'Flex Directories'
flex:
    directories:
        layout: default
        list:
            - accounts
            - contacts
---
```

- `directories.layout`: uses the template `templates/flex-objects/directories/[LAYOUT].html.twig`
- `directories.list`: the directories shown on the page

## Changing the Contacts Sample

The contacts directory has the fields `published`, `last_name`, `first_name`, `email`, `website` and `tags`. To add a phone number and drop the tags:

1. Copy `user/plugins/flex-objects/blueprints/flex-objects/contacts.yaml` to `user/blueprints/flex-objects/contacts.yaml`. The `blueprints://` stream looks in `user/blueprints/` first, so the copy replaces the plugin's version without any setting change. Never edit files inside the plugin folder; an update replaces it.

2. In the copy, remove the `tags` field and add a phone field. The `list: true` hint adds it as a list column:

    ```yaml
        phone:
          type: text
          label: Phone Number
          list: true
          search: true
    ```

3. Copy `templates/flex/contacts/object/default.html.twig` from the plugin to `user/themes/YOUR_THEME/templates/flex/contacts/object/default.html.twig` and show the new field:

    ```twig
    {% if object.phone %}
        <p class="phone">{{ object.phone }}</p>
    {% endif %}
    ```

4. Copy `templates/flex/contacts/collection/default.html.twig` the same way and add `'phone'` to the `valueNames` list in its script, so the site search includes it.

Run `bin/plugin flex-objects doctor contacts` to check the result.

## Media and File Uploads

Use the `file` form field for uploads. [The standard features apply](https://learn.getgrav.org/forms/blueprints/how-to-add-file-upload):

```yaml
    item_image:
      type: file
      label: Item Image
      random_name: true
      multiple: true
      accept:
        - image/*
```

Per-object media needs folder storage, so each object and its files live in their own folder. Start the directory with `bin/plugin flex-objects new <type> --storage=folder`, or set it in the blueprint:

```yaml
config:
  data:
    storage:
      class: 'Grav\Framework\Flex\Storage\FolderStorage'
      options:
        folder: user-data://flex-objects/<type>
```

## Where to Keep Your Templates

**Never keep your own files inside `user/plugins/flex-objects/`.** Updating a plugin deletes the plugin directory and replaces it with the new release, so anything you copied in there (templates, blueprints, notes) is gone after the next update. That applies to every Grav plugin, not just this one.

There are two update-safe places for Flex site templates.

#### 1. Your theme (no configuration needed)

Mirror the plugin's structure under your theme's `templates/` folder:

```text
user/themes/YOUR_THEME/templates/flex/YOUR_TYPE/collection/default.html.twig
user/themes/YOUR_THEME/templates/flex/YOUR_TYPE/object/default.html.twig
```

Grav puts the theme's templates ahead of every plugin's, so these win automatically. Use this only in a theme you control (a custom theme, or an inherited one); a stock theme has the same update problem the plugin does.

#### 2. `user/templates/` (via `extra_site_twig_path`)

If you would rather not tie the templates to a theme, create the folder `user/templates` and use the same structure:

```text
user/templates/flex/YOUR_TYPE/collection/default.html.twig
user/templates/flex/YOUR_TYPE/object/default.html.twig
```

Then switch the option on in `user/config/plugins/flex-objects.yaml`:

```yaml
extra_site_twig_path: 'user://templates'
```

It ships commented out rather than enabled, because the root is added to Twig's search path ahead of Grav's own `system://templates`, and a site that already has a `user/templates` folder for something else would suddenly have those files shadowing core templates. Nothing Grav installs ever writes to `user/templates`, so once you opt in, a plugin or theme update cannot remove what you put there.

Any folder works, not just that one:

```yaml
extra_site_twig_path: 'config://flex-objects/templates'
```

A list works too, and the first match wins:

```yaml
extra_site_twig_path:
  - 'user://templates'
  - 'config://flex-objects/templates'
```

The lookup order for a Flex site template is: your theme (and any theme it inherits from), then each `extra_site_twig_path` root, then this plugin's own `templates/` folder, then Grav's core templates.

#### `config.site.templates.*.paths` is not a folder setting

A common mistake is to try to relocate templates by putting a stream URI in the blueprint:

```yaml
# WRONG - this will fail with: Template "config://..." is not defined
config:
  site:
    templates:
      collection:
        paths:
          - 'config://flex-objects/templates/flex/changelog/collection/default.html.twig'
```

Those `paths` entries are **template names handed to Twig**, resolved against the directories Twig already knows about. They are not search roots, and they do not understand `config://`, `user://` or any other Grav stream. Leave them as the relative patterns the stock blueprints use and let `extra_site_twig_path` (or your theme) decide *where* those names are found:

```yaml
config:
  site:
    templates:
      collection:
        paths:
          - 'flex/{TYPE}/collection/{LAYOUT}{EXT}'
      object:
        paths:
          - 'flex/{TYPE}/object/{LAYOUT}{EXT}'
      defaults:
        type: changelog
        layout: default
```

`{TYPE}`, `{LAYOUT}` and `{EXT}` are placeholders Flex Objects fills in while rendering, so write them exactly as shown.

Blueprints themselves are already safe: `user/blueprints/flex-objects/YOUR_TYPE.yaml` is outside the plugin and survives updates.

## Features

- Directories, list columns, search, filters, permissions and export from one short blueprint
- Bulk update and delete, and export of the current list view
- Objects stored as a single file, a file per object or a folder per object, in JSON, YAML or Markdown
- Custom PHP object and collection classes for your own behavior
- Objects and collections render themselves: `{% render object layout: 'default' %}`
- Media support, relations between directories, indexes and caching
- Database storage on SQLite, MySQL, MariaDB or PostgreSQL for large directories, and a command to move between files and database
- A trash with batch restore, and a collection builder in Admin2

## Tricks and Tips

- New directories can also be added from a plugin through the `onFlexInit` event (see `AccountsServiceProvider` in Grav).
- A custom directory needs at least its blueprint plus the collection and object templates if it is shown on the site.
