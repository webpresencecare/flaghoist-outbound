# Publishers (developer)

A publisher sends one variant to one **protocol**: the `publisher` of the account's Flaghoist Log network, never its key or
label (a network called "My Mastodon" with protocol `fediverse` uses the Fediverse publisher). Registry: `Publishers`
(`includes/class-publishers.php`).

## The contract

Every publisher extends `Flaghoist\Outbound\Publisher` (`includes/class-publisher.php`):

```php
abstract public function publish( array $credentials, array $post ): array; // throws Publish_Exception
public function supports_reply(): bool;                                     // first comment possible? Default false.
public function reply( array $credentials, array $parent_post, string $text ): array; // $parent_post: what publish() returned
public function verify( array $credentials ): array;                        // "Test connection"; default 'unsupported'
public const MAX_IMAGES = 0;                                                // 0: no limit
```

- `$credentials`: `Publishing::credentials( $account_id )`: Log's connection details (`server`, `access_token`,
  `identifier`, `app_password`) plus `author_urn`, `page_id` (term meta).
- `$post`: `text` (mentions resolved: plain text), `title`, `media` (`[ { id, alt } ]`), `link`
  (`{ url, title, description, image_id }` or null), `video_url`, `language` (the broadcast's code or ''), `key` (a stable id
  of the variant on this site, for idempotent requests), `variant_id` (the WordPress publisher keeps the pictures it already
  uploaded in `Variants::META_REMOTE_MEDIA`, so a retry never uploads them again).
- `remote_id` must be unique across every account of the network: the WordPress publisher answers the post's GUID (else its
  address), never its number (two sites both have a post 1234).
- `publish()` returns `remote_url`, `remote_id`, and any key its own `reply()` needs (`remote_local_id`, `remote_cid`).
- Failures throw `Publish_Exception`: `rate_limited` and `retry_after` (seconds) on a rate limit; `outcome_unknown` when the
  post may be live (on the request that creates it: any transport error except cURL 6, 7 and 35, which prove nothing was
  sent; a 502, 504 or 524; Graph's 5xx; a 2xx answer that does not say where the post is); `review` when a person must act and
  no retry can help (a 400, 401, 403, 404 or 422 on the request that creates it; a picture missing from the media library:
  `file()` throws it). Build them with `Publish_Exception::from_error( $wp_error, $creates )` and
  `from_response( $response, $service, $creates )`.
  Messages are plain text, shown and e-mailed: never a secret.
- `verify()` returns `{ state, message, handle?, profile_url? }`, `state` one of `connected`, `auth_failed`, `unreachable`,
  `incomplete`, `unsupported`. It only reads (or logs in). `Publishers::verify( $account_id )` runs it and saves the state
  with `Publishing::set_account()` (`connected_at` on success; `unsupported` changes nothing).

Base helpers: `request()` / `send()` (never follow redirects: a token would follow to another host; a 3xx becomes an error
naming the new address), `base_url()` (https only, for addresses the owner typed), `multipart()`, `file()`, `json()`,
`check_failure()`, `missing()`.

Requests: addresses the owner typed (Fediverse server, Bluesky PDS, WordPress site) and addresses taken from an answer
(LinkedIn's upload URL) go through `wp_safe_remote_request()`; LinkedIn's and Facebook's fixed API hosts through
`wp_remote_request()`. Timeouts: 30 s (posts), 60 s (uploads), 15 s (checks).

## Built-in publishers

| Protocol | Class | Credentials | Notes |
|---|---|---|---|
| `fediverse` | `Publisher_Fediverse` | `server`, `access_token` | Mastodon client API: `/api/v1/media` (multipart, `description` = alt text), `/api/v1/statuses` with `Idempotency-Key` and `language`, replies with `in_reply_to_id` (the numeric id). Remote id: the ActivityPub `uri`; local id: the numeric id. |
| `bluesky` | `Publisher_Bluesky` | `identifier`, `app_password`, `server` (PDS, default https://bsky.social) | `createSession` (once per request), `uploadBlob`, `createRecord` with `langs`. Facets for mentions (handle resolved to a DID; one that does not resolve stays text), links and hashtags, in UTF-8 byte offsets. One embed: pictures (max 4, each under 950,000 bytes, saved again as smaller JPEGs when needed), else the link card (`app.bsky.embed.external`, its picture as thumbnail). Remote id: the `at://` URI; `remote_cid` for replies. |
| `linkedin` | `Publisher_LinkedIn` | `access_token`, `author_urn` | Posts API, `LinkedIn-Version` (filter `flaghoist_outbound_linkedin_api_version`, default `202609`), commentary escaped for LinkedIn's "little" format, pictures through the Images API (max 9), comment through Social Actions. Remote id: the post URN (`x-restli-id`). Not yet tried on a real account. |
| `facebook` | `Publisher_Facebook` | `access_token` (the Page's), `page_id` | Graph API (filter `flaghoist_outbound_facebook_api_version`, default `v26.0`); pictures uploaded as unpublished Page photos (multipart `source`, `alt_text_custom`), then `attached_media`. Errors are read from the body even on HTTP 200; codes 4, 17, 32, 613 are rate limits. `verify()` checks the token answers as the Page id given (the token in a header, never in the address). Not yet tried on a real Page. |
| `wordpress` | `Publisher_WordPress` | `server`, `identifier`, `app_password` | `POST /wp-json/wp/v2/posts` with Basic authentication (application password); text as paragraph blocks (`Log::text_to_blocks()`), first picture featured, others image blocks; alt text passed as `alt_text` on the media upload. Remote id: the post id there. |

Networks with no protocol have no publisher: their accounts are manual (`Manual`).

## Adding a publisher

```php
add_filter( 'flaghoist_outbound_publishers', function ( array $classes ): array {
	$classes['myprotocol'] = My_Publisher::class; // extends Flaghoist\Outbound\Publisher
	return $classes;
} );
```

Entries that are not subclasses of `Publisher` are dropped. Today Flaghoist Log only offers its own protocol list on a
network, and `Publishing::is_automated()` only knows the built-in ones, so a new protocol also needs those two changed.

## Remote ids

The same formats importers store, so an import of an export never copies a sent post again: AT Protocol `at://` URI,
ActivityPub object URI, LinkedIn URN, Facebook Graph id, the other site's post id. `Sender::finalize()` registers it with
`Log::register_remote_id()`.
