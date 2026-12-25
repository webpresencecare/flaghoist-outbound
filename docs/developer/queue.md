# The queue (developer)

Classes: `Scheduler` (queue and cron), `Validator` (last check), `Sender` (send and finalize), `Manual` (manual accounts),
`Cli`.

## A variant's life

```
draft ──schedule_variant()──▶ flaghoist_ob_sched ──due, claimed──▶ flaghoist_ob_sending ──sent──▶ publish
                                   │    ▲                              │
                                   │    └── refused: retry later ──────┤ (5th refusal) ──▶ flaghoist_ob_failed
                                   │                                   └ check failed / outcome unknown / stuck ──▶ flaghoist_ob_review
                                   └ manual account, due, claimed ──▶ flaghoist_ob_manual ──Manual::mark_posted()──▶ publish
```

`retry()` takes review and failed back to scheduled (now, tries reset); `to_draft()` takes any unsent status except sending
back to draft. `Manual::mark_posted()` works from ready to post by hand, review (a post whose outcome was unknown and turned
out live) and failed, never from draft or scheduled.

## Cron

| Event | When | Callback |
|---|---|---|
| `flaghoist_outbound_queue` | recurring, schedule `flaghoist_outbound_five_minutes` (added on activation, and on `init` when missing: a network-wide activation only runs the activation hook on one site) | `Scheduler::run_queue()` → `process_queue()` |
| `flaghoist_outbound_retry` (arg: variant id) | single, at the variant's time (scheduling, "now", or a retry) | `Scheduler::run_one()` → `process_one()` |

Deactivation removes both (`Uninstall::clear_events()`; on every site when the plugin is deactivated for the whole network,
which also deletes the network's "delete data" setting, so a later uninstall follows each site's own choice); scheduled
variants keep their time and go after reactivation.

A run (`process_queue()`): variants claimed 15 minutes ago and still sending go to review; reminders for manual variants due within the hour;
then at most 50 due variants, oldest first, 2 seconds apart (filter `flaghoist_outbound_queue_pause`), stopping when the time
budget is spent (filter `flaghoist_outbound_queue_time_budget`; default half of `max_execution_time`, at least 10 s, 120 s
without a limit). It returns the outcomes counted (`sent`, `manual`, `review`, `retry`, `failed`, `skipped`).

## The claim

`Scheduler::claim( $id, $to )` is one statement:

```sql
UPDATE wp_posts SET post_status = <to>, post_modified(_gmt) = <now>
WHERE ID = <id> AND post_status = 'flaghoist_ob_sched' AND post_date_gmt <= <now>
```

Only the run that changed the row goes on. `post_modified_gmt` is the claim's time: `recover_stuck()` moves a variant still
sending 15 minutes after it to review, with an UPDATE conditional on both (a send that finishes meanwhile is never touched).

Every other status change is conditional too, so it never undoes what another process did meanwhile:
`Scheduler::set_status( $id, $status, $time, $from, $modified_before )` updates status and date only where the status is still
the one it read (and one of `$from`), then calls `wp_transition_post_status()`; 409 otherwise. The queue moves only what it
holds (sending, or ready to post by hand): a `to_review()` landing after `finalize()` leaves the sent entry alone. A save or a
delete first takes the variant out of the queue (`Scheduler::take_out()`: to draft, refused while sending): a whole-post
save can never write "scheduled" back over a claim, and the composer hides a variant's fields while it is sent.

## Retries

`Sender::send()` returns `true` or a `WP_Error` with data `rate_limited`, `retry_after`, `outcome_unknown`, `review`.

- `outcome_unknown` or `review`: review, an e-mail, never retried (see `docs/developer/publishers.md` for which failures).
  The WordPress publisher keeps the pictures it already uploaded, so a retry posts without uploading them again.
- Otherwise the try count (`_flaghoist_outbound_retry_count`) goes up, the error is kept on the variant
  (`_flaghoist_outbound_last_error`), the date moves to the next try and a single event is planned there:
  `Scheduler::retry_delay()`: `Retry-After` (or `RateLimit-Reset`) on a rate limit, else `60 × tries`; other refusals
  `30 × 2^tries` seconds, capped at an hour. The fifth refusal fails it, with an e-mail.

## Sending and finalizing

`Sender::send()`: resolves the text (`Mentions::for_network()` with the variant's handle choices), builds the post
(`Sender::payload()`), calls the publisher, then `Sender::finalize()`, the first comment, and
`do_action( 'flaghoist_outbound_sent', $variant_id )`.

`Sender::finalize( $id, $result )` (also `Manual::mark_posted()`, with no remote id): `post_content` becomes the final HTML
(`Sender::final_html()`: Log's paragraph blocks; each sent @handle linked to its profile, swapped for a marker in the plain
text before Log builds the HTML so its link maker never reads `@user@server` as an e-mail address; no expression reads the
HTML), `post_title` from `Log::make_title()`, status `publish` dated now, meta remote URL, id, local id, `sent_at` (UTC),
origin `outbound`; `Log::register_remote_id()`, `Log::assign_terms()` (hashtags of the final text, the broadcast's language
as it is now), `Log::changed()`. After the first comment, `Sender::forget_mentions()` drops the mention records (handled
contacts, handle choices): merges and handle edits read them only for unsent variants. When
`flaghoist_outbound_sent` fires, all of that is saved.

The first comment is resolved the same way; a mention that lost its handle skips it (never the post). Sent, it is stored as
resolved text with its address, id and time (`Variants::META_FIRST_COMMENT_*`). A failure is logged and e-mailed.

## E-mails

`Scheduler::notify()` sends to `Settings::notify_email()`: review, failed, first comment failed, and Manual's reminder and
ready-to-copy e-mail (with the pictures attached).

## WP-CLI

`wp flaghoist-outbound queue`, `send <variant-id>` (schedules it for now, then `process_one()`: the same claim), `status`.
