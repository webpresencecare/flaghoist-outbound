# The composer (Write screen)

Classes: `Rest_Composer` (routes), `Typed_Mentions` (typed @handles filed as contacts), `Ai` (core's AI Client, optional).
Screen: `src/admin/composer/` (React, mounted into `#flaghoist-outbound-composer`, boot data `window.flaghoistOutbound`).

## Routes (`flaghoist-outbound/v1`, all `Rest::can_use`)

On top of Outbound's capability, a variant needs the timeline's own right on that post (`Variant_Guard::allows()`):
`POST /broadcasts`, `/broadcasts/<id>/variants` and `/broadcasts/<id>/translations` need the right to add posts to the
timeline (`Rest::can_add_variants`); `GET /composer/variants/<id>` needs `read_post`; `POST /composer/variants/<id>`
needs `edit_post`, and `publish_post` for the actions `schedule`, `now` and `posted` (403
`flaghoist_outbound_forbidden`, nothing saved). Past `draft`, `edit_post` on a variant includes the timeline's
`publish_posts`. A broadcast lists the variants the person may read. A `variant_id` or `from_variant` the person may
not read counts as none in `/preview`, `/mentions/search`, `/ai` and `/broadcasts/<id>/variants`. A translation starts
from the variants the person may read; with none (unreadable, or every account retired) it is refused with 400
`flaghoist_outbound_no_variants` before the AI is asked.

| Route | What |
|---|---|
| `GET /composer` | Active accounts (`Rest_Composer::account_data()`: style flags, `char_limit`, `max_images`, `first_comment`, `automated`), projects, existing tags, the site's language code. |
| `POST /broadcasts` | `text`, `account_ids`, `language`, `project_id` (default: the first account's), `tags`, `media_ids`, `link_url`. A draft variant per usable account (retired skipped); typed handles filed. 201: `broadcast`, `variant_id`, `added_contacts`. |
| `GET /broadcasts/<id>` | `broadcast` (`Rest_Composer::broadcast_data()`): text, display text, language, project, tags, `translated_from`, `translations`, `variants`, `addable` (account ids). |
| `POST /broadcasts/<id>` | Changes `text`, `language`, `project_id`, `tags` of the broadcast (not its variants). |
| `POST /broadcasts/<id>/variants` | Adds accounts: `account_ids`, `source` (`broadcast` or `variant`), `from_variant` (its pictures and link card are copied). |
| `POST /broadcasts/<id>/translations` | `language`, `use_ai`. A new broadcast (`post_parent` = this one) with a draft per non-retired account; `ai`, `ai_error`. |
| `GET /composer/variants/<id>` | `variant` (`Rest_Composer::variant_data()`). |
| `POST /composer/variants/<id>` | Saves `text`, `title`, `media_ids`, `link_url`, `video_url`, `first_comment`, `choices` ({contact id: handle id}), `ai_generated`, then `action`: `draft` (`Scheduler::to_draft`), `schedule` (`date` = `Y-m-d\TH:i` in the site's time zone, empty = as soon as possible), `now` (`Scheduler::schedule_variant( $id, null )`), `posted` (`Manual::mark_posted( $id, remote_url )`: the same rules as the Posts list, only from ready to post by hand, review or failed, with an http(s) address). The variant is first taken out of the queue (`Scheduler::take_out()`, one conditional UPDATE): sending, sent or in the trash: 409, nothing saved. Retired account: saved as draft with a `notice`. A scheduler error comes back as 400 with `data.saved` and `data.variant`. |
| `POST /preview` | `text` plus `account_ids`, or `variant_id` (its account and saved `choices`, unless `choices` is given). `first_url` and per account: `parts` (`Mentions::preview_parts()`), `count` (`Graphemes::count()` of the resolved text), `limit` (`Publishing::char_limit()` when the content style counts), `over`, `missing` (names), `new` (typed handles), `several` (contacts with more than one handle there). Saves nothing. |
| `GET /mentions/search` | `search`, plus `account_ids` or `variant_id`. `Contacts::search()` rows with `first`: offer `|first` (a name of 2+ words without a handle on one of those networks). |
| `POST /link-card` | `url`: `Log::link_card()` (Log fetches through `wp_safe_remote_get()` and caches). |
| `GET /ai`, `POST /ai` | Whether AI is offered; `mode` `rewrite` (`variant_id` or `account_id`) or `translate` (`language`): `text`, `lost` (names whose token the suggestion dropped). Unavailable: 404 `flaghoist_outbound_ai_unavailable`. |

`/composer/variants/<id>` is under `/composer` because `Rest_Variants` owns `GET`/`DELETE /variants/<id>`.

## Rules

- **Link card**: on save, the card of the text's first address is written from Log's cache only (a save never waits on
  another site); `link_url` empty or not the first address removes it; a card no longer cached stays. Video networks have
  none. The screen looks a card up only when asked (no request while typing).
- **Video**: when the address changes (or has no thumbnail), core's oEmbed for known providers only (`discover` off) gives
  the thumbnail and, with no title given, the title.
- **Typed handles** (`Typed_Mentions`): only on networks with the `mentions` publishing setting; shape decides the network
  (`@name@server` Fediverse handle style, `@name.with.dots` Bluesky protocol, `@name` others); own account handles and known
  handles skipped; joins the one contact named after it (name, alias, any handle), else a new contact named after the handle
  with `Contacts::META_FROM_TEXT`.
- **Times**: `datetime-local` without seconds, the site's time zone (`Rest_Composer::gmt_from_local()`); the field shows a
  future `post_date_gmt` only.

## AI

`Ai::available()`: `wp_supports_ai()` and `wp_ai_client_prompt()->is_supported_for_text_generation()`, filtered by
`flaghoist_outbound_ai_available`. The screen asks `GET /ai` apart, so it never waits on it. Prompts keep the mention tokens
unchanged (`Ai::rewrite_prompt()`, `Ai::translate_prompt()`). `flaghoist_outbound_ai_pre_result` (null, prompt,
temperature) answers a prompt without the AI Client (tests use it).

## Pictures

No `wp.media` (Backbone): the screen lists images with `GET /wp/v2/media?media_type=image&search=`, uploads with
`POST /wp/v2/media` (FormData) and saves alt text with `POST /wp/v2/media/<id>` (`alt_text`).

## Tests

`tests/phpunit/ComposerTest.php`, `TypedMentionsTest.php`, `AiTest.php`; `tests/e2e/composer.spec.mjs` (makes its own
network, project, account and contact with WP-CLI, deletes them after; never sends).
