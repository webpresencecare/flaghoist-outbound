# Architecture

Flaghoist Outbound writes once and sends to many accounts. It runs on the same site as **Flaghoist Log**
(`Requires Plugins: flaghoist-log`): Log owns the timeline, its networks, projects and accounts, and every account's
connection details (secrets); Outbound owns broadcasts, contacts, the publishing settings, the queue and the publishers.

**Names in the code.** Two things have one name on the screens and another in the code, in Flaghoist Log and so here. The
**timeline** is `wall` in the code, and an **other timeline** (Outbound settings, Other timelines) is one of the `walls`:
the classes `Walls` and `Rest_Walls`, the REST routes `walls`, the options `flaghoist_outbound_walls` and
`flaghoist_outbound_secret_wall_<id>`, the meta `_flaghoist_outbound_walls`, the screen's folder `src/admin/walls`. A
**project** is a `workspace`: an account's `workspace_id` and the filter `flaghoist_log_workspace_other_uses`, both
Flaghoist Log's. Those names are stored on sites, so they stay.

## Data

| What | Where | Owner |
|---|---|---|
| Broadcast: the text written once (mention tokens kept), language, project, tags, the broadcast it translates | private post type `flaghoist_ob_post` (`Broadcasts`); tags: private taxonomy `flaghoist_ob_tag` | Outbound |
| Variant: one per account a broadcast goes to | **an entry of Log's post type** (`flaghoist_log_post`) on the account, with meta `_flaghoist_outbound_broadcast` (`Variants`) | Outbound writes it; once sent it is an ordinary log post |
| Variant statuses before sending | `draft`, `flaghoist_ob_sched`, `_sending`, `_review`, `_manual`, `_failed` (`Variants` constants, registered by `Statuses`) | Outbound |
| Contacts | private post type `flaghoist_ob_contact`, meta `_flaghoist_outbound_aliases` (`Contacts`) | Outbound |
| Handles | table `{prefix}flaghoist_outbound_handles` (`Schema`, `Contacts`): `id`, `contact_id`, `network_id` (Log network term), `handle` (no @), `profile_url` (given by hand) | Outbound |
| Networks, projects, accounts | Log's taxonomies (term ids) | Log |
| Network and account publishing settings | term meta `_flaghoist_outbound_*` on Log's terms (`Publishing`) | Outbound |
| Secrets: server, access_token, identifier, app_password | Log's connection details (encrypted options `flaghoist_log_secret_account_<id>`), read and written through `Log::connection()` / `Log::set_connection()` | Log |
| Remote timelines (other sites' Flaghoist Log) | option `flaghoist_outbound_walls`, application passwords encrypted in options `flaghoist_outbound_secret_wall_<id>` (`Walls`, `Secrets`) | Outbound |
| Settings | option `flaghoist_outbound_settings` (`delete_data`, `notify`); network option `flaghoist_outbound_network` (`delete_data`) | Outbound |

Mentions are `{{contact:ID}}` or `{{contact:ID|first}}` tokens in plain text (`Mentions`). A broadcast's and a variant's
`post_content`, and a contact's title, keep the plain text with `&`, `<` and `>` as entities (`Broadcasts::escape()`), so KSES
(which runs for every site administrator of a network) never drops a word that looks like a tag; `Broadcasts::get()`,
`Variants::text()` and `Contacts::name()` decode it (`Sender::plain()`). A variant's `post_content` is its text with tokens
until it is sent; **when sent it becomes the final HTML** (paragraph blocks with links,
hashtags and the @handles linked to profiles), so the timeline and remote timelines show it with no help from Outbound.

Every sent variant is in the timeline's feed. The variants of one broadcast share Log's cross-post group
(`_flaghoist_log_group` = `outbound-<broadcast id>`), so each shows "Also posted to" the others.

## Classes (namespace `Flaghoist\Outbound`, `includes/class-<name>.php`)

Foundation:

- `Plugin` boot, activation (table, queue event, waiting timeline pushes), deactivation (every site when network-wide).
- `Log` **the only class that uses `Flaghoist\Log\*`**. Any other class needing Log calls `Log::`.
- `Access` the one capability (`manage_options`, filter `flaghoist_outbound_capability`).
- `Variant_Guard` makes a variant not sent yet need that capability on top of the timeline's own right on the post: it
  is a Log entry, which an Editor could otherwise read, change, publish or delete (core's rights on one post, lists and
  the list screen's counts). Both are needed, neither is enough alone; Outbound's own routes ask for both too
  (`Variant_Guard::allows()`, `Rest::can_add_variants()`). Past `draft`, editing or deleting also needs the timeline's
  `publish_posts` (WordPress does not know Outbound's statuses, and would let a Contributor rewrite a scheduled
  variant); sending needs `edit_post` besides `publish_post`. The queue and the WP-CLI commands run without a user.
- `Schema` the handles table. `Contacts`, `Mentions`, `Broadcasts`, `Variants`, `Statuses`, `Publishing`, `Graphemes`.
- `Settings`, `Rest` (namespace, settings routes, `Rest::can_use()`, `Rest::error()`, `Rest::changes()`; registers each
  class in `Rest::ROUTE_CLASSES`), `Admin` (menu, one React screen per page, `Admin::url()`, `Admin::composer_url()`,
  boot data `window.flaghoistOutbound`), `Updater`.

Sending:

- `Publisher` (abstract), `Publisher_Fediverse`, `Publisher_Bluesky`, `Publisher_LinkedIn`, `Publisher_Facebook`,
  `Publisher_WordPress`, `Publish_Exception`, `Publishers` (registry by protocol, `Publishers::max_images( string $protocol ): int` (0 = no limit), `Publishers::verify( int $account_id ): array`).
- `Validator` the last check before a send. `Sender` sends one variant and turns it into a log post. `Scheduler` the queue.
  `Manual` manual accounts. `Cli`.
- Contract used by the screens: `Scheduler::schedule_variant( int $id, ?string $gmt ): true|WP_Error` (null = as soon as
  possible), `Scheduler::to_draft( int $id ): true|WP_Error`, `Scheduler::retry( int $id ): true|WP_Error`,
  `Manual::mark_posted( int $id, string $url ): true|WP_Error` (only from `Manual::MARKABLE`, an http(s) address required),
  `Scheduler::take_out( int $id ): true|WP_Error` (to draft in one conditional UPDATE, before a save or a delete). After a variant is sent:
  `do_action( 'flaghoist_outbound_sent', int $variant_id )`.

Writing: `Rest_Composer`, `Typed_Mentions`, `Ai` (core's AI Client, optional), screen `src/admin/composer`.

Lists: `Rest_Variants` (variants list, calendar events, row actions), screens `src/admin/variants`, `src/admin/calendar`.

Contacts: `Rest_Contacts`, `Contacts_Transfer` (export, import: JSON and CSV), `Privacy`, screen `src/admin/contacts`.

Accounts: `Rest_Accounts` (publishing settings of Log's networks and accounts, secrets in, never out; Test connection),
screen `src/admin/accounts`. Settings screen `src/admin/settings`. `Uninstall`.

Other timelines: `Walls`, `Rest_Walls`, screen `src/admin/walls`.

## Rules

- Built on what WordPress is moving to, never on what it is replacing: React screens with `@wordpress/components`, DataViews and DataForm
  (`@wordpress/dataviews/wp`), REST (no admin-ajax), `@wordpress/icons` (no Dashicons), `wp_admin_notice()`, the HTML API
  for reading or changing HTML (no regular expressions on HTML), no jQuery.
- Every route: `permission_callback` `Rest::can_use` (`Rest::can_add_variants` where variants are made; a variant read
  or changed also needs the timeline's right on that post, 403 `flaghoist_outbound_forbidden` without it), arguments with a schema, input sanitized, output escaped by the
  screen. Secrets are accepted and stored, never returned (only "saved" / "not saved").
- Every outside request through `wp_safe_remote_*` (an address an owner typed) or `wp_remote_*` with fixed platform
  hosts; https only when a token goes along; timeouts set; never a secret in a log line or an error message.
- US English in code and strings, every string translatable with the `flaghoist-outbound` text domain, `sprintf` with
  numbered placeholders and `/* translators: */` comments, no concatenated fragments.
