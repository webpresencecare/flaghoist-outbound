# Contacts: data, routes, export format

## Data

| What | Where |
|---|---|
| Contact | private post type `flaghoist_ob_contact` (title = name with `&`, `<` and `>` as entities so KSES keeps it whole, read with `Contacts::name()`; status `publish`); not public, not in core's REST API, not exported by WordPress's exporter (`can_export` false) |
| Alternative names | post meta `_flaghoist_outbound_aliases`, comma separated (`Contacts::set_aliases()` cleans and deduplicates, the name itself left out) |
| Added from a text | post meta `_flaghoist_outbound_added_from_text`: GMT time (`Y-m-d H:i:s`) the composer created the contact from a typed @handle; removed when the contact is saved on the Contacts screen |
| Handles | table `{prefix}flaghoist_outbound_handles` (`Schema`): `id`, `contact_id`, `network_id` (Flaghoist Log network term id), `handle` (no `@`), `profile_url` (given by hand, else built from the network by `Contacts::profile_url()`) |

A contact deleted any way takes its handles along (`Contacts::on_delete()`). Deleting through the screen, the REST routes or the
personal data eraser goes through `Privacy::forget_contact()`: in texts not sent yet (broadcasts, variants) each `{{contact:ID}}`
becomes the name and each `{{contact:ID|first}}` the first word of it, then the contact is deleted.

Merging moves the absorbed contacts' handles, names and mentions to the kept one (`Contacts::merge()`, `Mentions::repoint()`):
tokens in broadcasts and unsent variants (never the sent log posts), the handled records and the handle choices of unsent
variants; a choice of a handle dropped as a duplicate becomes the kept contact's same handle.

Editing keeps handle ids: `Rest_Contacts` changes a handle row in place when the screen sends its id, adds rows without one,
deletes the rows left out and drops the variants' choices of those (`Mentions::drop_choices()`).

## Routes (`flaghoist-outbound/v1`, all `Rest::can_use`)

| Route | Method | Arguments | Answer |
|---|---|---|---|
| `/contacts` | GET | `search`, `network` (id), `from_text` (bool), `page`, `per_page` (1 to 100), `orderby` (`name`, `date`), `order` | `{ items, total, pages }` |
| `/contacts` | POST | `name` (required), `aliases` (strings), `handles` (`{ id, network_id, handle, profile_url }`) | item, 201 |
| `/contacts` | DELETE | `ids` (1 to 100) | `{ deleted, texts }` |
| `/contacts/<id>` | GET, POST, DELETE | as above | item; `{ deleted, texts }` |
| `/contacts/merge` | POST | `keep`, `ids` | `{ merged, handles, duplicates, aliases, mentions, contact }` |
| `/contacts/<id>/split` | POST | `handles` (ids), `name` | `{ contact, original }`, 201 |
| `/contacts/networks` | GET | | `[ { id, key, label, handle_style, example } ]` |
| `/contacts/export` | GET | `format` (`json`, `csv`) | `{ filename, type, content, count }`, `Cache-Control: no-store, private`; the screen saves `content` as a file |
| `/contacts/import` | POST | `content` (the file's text), `dry_run` (default true) | the report below |

An item: `{ id, name, aliases, handles: [ { id, network_id, network (label), handle, profile_url, url } ], from_text, date }`.

## Export format

JSON:

```json
{
  "format": "flaghoist-outbound-contacts",
  "version": 1,
  "exported_gmt": "2026-11-12T09:00:00+00:00",
  "source": "https://example.com/",
  "networks": { "bluesky": "Bluesky" },
  "contacts": [
    {
      "id": 12,
      "name": "Jane Doe",
      "aliases": [ "J. Doe" ],
      "handles": [ { "network": "bluesky", "handle": "profile-name.bsky.social", "profile_url": "" } ],
      "added_from_text": ""
    }
  ]
}
```

Networks travel by key, never by id. `id` is informative (the import never reads it). A file of another format or of a newer
version is refused.

CSV: UTF-8 with a byte order mark, columns `contact, name, alternative_names, network, handle, profile_url`, one row per handle
(one row with empty network and handle for a contact without any). A cell starting with `=`, `+`, `-`, `@`, a tab or a return gets a
leading `'` so spreadsheets do not run it as a formula; the import removes it. The import accepts `,` or `;`, and needs the
`name`, `network` and `handle` columns; without a `contact` column, rows with the same name are one contact.

## Import

`Contacts_Transfer::parse()` reads a file (20 MB at most, UTF-8 text; JSON when it starts with `{` or `[`, CSV otherwise) into
records; `Contacts_Transfer::import( $records, $dry_run )` applies the rules in the user guide and returns:

| Key | Meaning |
|---|---|
| `contacts` | records read |
| `created`, `updated`, `unchanged` | new contacts; existing contacts that get handles or names; existing contacts already complete |
| `handles`, `names` | handles added (only those actually saved); names added as alternative names |
| `held` | handles already on another contact, left there |
| `unknown` | network key => handles skipped (`?` for an empty key) |
| `invalid`, `invalid_handles` | records without a name or a usable handle; handles longer than 255 characters or with a profile address longer than 2,048 |
| `examples` | `created`, `updated`: up to 20 names each |

A dry run numbers the contacts it would create (-1, -2...) so later records of the same file find them: its report is the report
of the real run.

## Privacy

`Privacy` adds the policy text (`Privacy::text()`), and a personal data exporter and eraser that match the request's address
against the handles (exact, any case, any network; only an address shape, `name@host`). The exporter lists name, alternative
names and handles; the eraser calls `Privacy::forget_contact()`.
