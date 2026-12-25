# Other timelines (developer)

Classes `Walls` (`includes/class-walls.php`) and `Rest_Walls` (`includes/class-rest-walls.php`), screen `src/admin/walls`. The receiving side is Flaghoist Log 0.2.0's incoming route (its `docs/developer/incoming.md`).

## Data

| What | Where |
|---|---|
| Timelines | option `flaghoist_outbound_walls`: list of `{ id, label, url, username, project_ids: int[], active }` (`url`: https, no trailing slash, host lowercased) |
| Last id given | option `flaghoist_outbound_walls_last_id` (ids are never reused: records on variants are keyed by them) |
| Application passwords | option `flaghoist_outbound_secret_wall_<id>`, encrypted (`Secrets`, README), not autoloaded (spaces removed before encryption); never in plain text, REST answers or logs |
| Per variant | meta `Variants::META_WALLS` = JSON `{ "<wall id>": { post_id, url, error, at, tries, media: { "<local attachment id>": <remote id> } } }` (`at`: UTC `Y-m-d H:i:s`) |
| Waiting mark | meta `_flaghoist_outbound_walls_failing` = `1` while a record of an existing timeline has no `post_id` (waiting or failed; the failures list, Retry and `reschedule_pending()` query it) |
| Push lock | option `flaghoist_outbound_push_lock_<variant id>_<wall id>` = the time it was taken (inserted with `INSERT IGNORE`, so only one run gets it; stale after 15 minutes; deleted when the push ends) |
| Cron | single event `flaghoist_outbound_push`, args `[ variant id, wall id ]` |

Both options and the secrets go with `Walls::delete_all()` (for the uninstaller, where "Delete data on uninstall" is on). The secrets always go when the plugin is deleted (`Uninstall::delete_secrets()`), also where the data stays.

## Flow

1. `flaghoist_outbound_sent( $variant_id )` → `Walls::queue()`: only `publish` variants; for each active timeline of the variant's project (its account's `workspace_id`), a blank record and a push event at once. Nothing is sent during the send itself.
2. `Walls::push( $variant_id, $wall_id )` (the event) → `push_now()`:
   - nothing to do when the timeline or variant is gone, the variant is not `publish`, another push of the same variant to the same timeline holds the lock, the timeline is paused or no longer has the project, or the record already has a `post_id`;
   - each picture (`media_ids`, then the link card's) not yet in `media`: `POST {url}/wp-json/wp/v2/media`, raw file body, `Content-Type` (the attachment's MIME type), `Content-Disposition: attachment; filename="…"`, and the alt text (when there is one) as the query argument `?alt_text=` (the body is the file; without it the timeline gives a default). Each upload is saved in the record at once;
   - `POST {url}/wp-json/flaghoist-log/v1/incoming` with the item below. 201 or 200 (`duplicate: true`) → `post_id`, `url`, error cleared.
3. Failures (`Walls::fail()`): the error message (host and reason; never the password), `tries` + 1, `at`. Retried by a new event after `Walls::delay( tries )` (5, 10, 20, 40 minutes, never more than an hour) when the failure may pass: no connection, 408, 429, 500, 502, 503, 504; at most `MAX_TRIES` (5). Refusals (3xx, 400, 401, 403, 404, 422) wait for Retry. A remote `flaghoist_log_invalid_media` empties `media`, so the pictures are uploaded again. The variant's own status and meta are never touched.
4. `Walls::retry( $wall_id, $variant_id = 0 )`: records of that timeline (or one variant) without a `post_id` get `tries` 0, no error and a push event now.
5. `Walls::reschedule_pending( $wall_id = 0 )`: a push event now for every waiting record (no `post_id`, no error) of an existing timeline that has none. Called by `Plugin::activate()` (deactivation drops every event) and by `save()` when a timeline becomes active again or gets a project. Failed records keep waiting for Retry.

The item:

| Field | From |
|---|---|
| `network_key`, `handle` | the variant's account (Log), handle without @ |
| `content_html` | the variant's `post_content` (final HTML once sent) |
| `published_gmt` | Log's `sent_at` meta (else `post_date_gmt`), as `Y-m-dTH:i:sZ` |
| `remote_post_id`, `remote_post_url` | Log's remote id and address (the address stands in for a missing id; neither: a refusal) |
| `group` | `outbound-<md5 of this site's home_url( '/' )>-<broadcast id>` (`Walls::group()`): sites of one subdirectory network share a host, not post ids |
| `media_ids`, `link.image_id` | the timeline's attachment ids from the record |
| `link` | Log's link card meta |
| `video` | Log's video meta, title = the variant's title |
| `title` | the variant's title (long-form) |
| `language` | Log's language term (code) |
| `status` | `publish` |

## Requests

`wp_safe_remote_request()` only (the owner typed the address: no local or private addresses), https only (checked when saved and before each request), `redirection` 0 (a redirect is reported with its target: the owner fixes the address), timeouts 20 s (60 s for uploads), `User-Agent: Flaghoist Outbound/<version>`, `Authorization: Basic base64(username:password)`, for a user with the Author role there (Log's incoming route needs publishing log posts and uploading files; never an administrator).

For local tests between two sites of a test network (addresses that resolve to 127.0.0.1), core's `http_request_host_is_external` filter has to allow the host; never on a live site.

## REST (`flaghoist-outbound/v1`, permission `Rest::can_use`)

| Route | Method | Notes |
|---|---|---|
| `walls` | GET, POST | List; create (`label`, `url`, `username` required; `password`, `project_ids`, `active`). Answers `{ id, label, url, username, project_ids, active, password_saved }`. |
| `walls/<id>` | POST/PUT/PATCH, DELETE | Change (fields given only; an empty or missing password keeps the saved one, unless the address moves to another host or port: then the saved one is deleted); delete (and its password). |
| `walls/<id>/test` | POST | `{ version, matched: [ { id, label, name, network_key } ], missing: […] }` (this site's accounts in the timeline's projects, not retired). Remote problems: 502 with the reason. |
| `walls/<id>/retry` | POST | `variant_id` (0: every failed one) → `{ scheduled }`. |
| `walls/setup` | GET | `{ projects: [ { id, name } ] }`. |
| `walls/failures` | GET | `[ { id, variant_id, wall_id, wall, title, account, error, at, tries, next_try } ]` (the 100 newest variants with a failure). |
