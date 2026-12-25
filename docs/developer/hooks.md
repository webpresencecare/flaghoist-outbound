# Hooks reference

Every filter and action Flaghoist Outbound offers, and the Flaghoist Log hooks it answers. Collected from the code
(`grep -rn "apply_filters\|do_action\|add_filter( 'flaghoist_log" includes`); keep this page in step with it.

## Filters

| Filter | Value | Where | What it changes |
|---|---|---|---|
| `flaghoist_outbound_capability` | `string`, default `manage_options` | `Access::capability()` | The one capability for every screen and route (writing, contacts, accounts, settings). Reading, changing, publishing or deleting a variant not sent yet, anywhere in WordPress and in Outbound's own routes, takes this capability and the timeline's own right on that post, both (`Variant_Guard`): someone given this capability whose role may not edit the timeline's posts can open the screens but no post. Never lower it below what the site owner wants: contacts are personal data and accounts hold publishing rights. |
| `flaghoist_outbound_publishers` | `array<string, class-string>` protocol => class | `Publishers::classes()` | The publishers. A class must extend `Flaghoist\Outbound\Publisher`; a protocol without one is posted to by hand. |
| `flaghoist_outbound_queue_pause` | `int` seconds, default 2 | `Scheduler` | Pause between two sends of one queue run, so posts due together do not go out as one burst. |
| `flaghoist_outbound_queue_time_budget` | `int` seconds, default half of `max_execution_time` (at least 10), 120 without a limit | `Scheduler` | How long one queue run keeps picking up new sends; the rest waits for the next run. |
| `flaghoist_outbound_linkedin_api_version` | `string` `YYYYMM`, default `202609` | `Publisher_Linkedin` | The LinkedIn API version sent with every request. |
| `flaghoist_outbound_facebook_api_version` | `string`, default `v26.0` | `Publisher_Facebook` | The Graph API version in its addresses. |
| `flaghoist_outbound_ai_available` | `bool` | `Ai::available()` | Whether the composer offers AI suggestions and translations (default: core's AI Client has a provider that writes text). |
| `flaghoist_outbound_ai_pre_result` | `string\|WP_Error\|null`, args `$prompt`, `$temperature` | `Ai` | Answers a prompt without the AI Client (return a string or a `WP_Error`; `null` asks the AI Client). Used by the tests. |
| `flaghoist_outbound_update_checks` | `bool`, default false in a git working copy | `Updater::checks_enabled()` | Whether the plugin looks for its releases on GitHub. |

## Actions

| Action | Arguments | When |
|---|---|---|
| `flaghoist_outbound_sent` | `int $variant_id` | A variant was sent and became a log post (`Sender`), or was marked as posted by hand (`Manual::mark_posted()`). `Walls` uses it to queue the push to other timelines. |

## Scheduled events (WP-Cron)

| Hook | Arguments | What |
|---|---|---|
| `flaghoist_outbound_queue` (`Scheduler::HOOK`) | none | Every 5 minutes (schedule `flaghoist_outbound_five_minutes`): reminders for manual posts, then the variants due. |
| `flaghoist_outbound_retry` (`Scheduler::RETRY_HOOK`) | `int $variant_id` | One variant's next try after a temporary failure. |
| `flaghoist_outbound_push` (`Walls::PUSH_HOOK`) | `int $variant_id`, `int $wall_id` | Posting a sent variant to another timeline. |

Deactivation stops the queue (on every site when deactivated for the whole network); deleting the plugin removes all three,
whatever "Delete data on uninstall" says.

## Flaghoist Log hooks Outbound answers

| Log hook | Answered by | Answer |
|---|---|---|
| `flaghoist_log_entry_editor_applies` | `Statuses::entry_editor_applies()` | `false` for a variant not sent yet: it is edited in Outbound's composer, not with Log's sidebar panels. |
| `flaghoist_log_can_retire_account` | `Statuses::can_retire_account()` | Refuses while the account has variants on their way (scheduled, sending, in review, ready to post by hand). |
| `flaghoist_log_workspace_other_uses` | `Broadcasts::count_project_uses()` | Adds the posts in a project: Log refuses to delete a project still in use. |
| `flaghoist_log_network_other_uses` | `Contacts::count_network_uses()` | Adds the contact handles on a network: Log refuses to delete a network still in use. |

Outbound also filters core's `get_edit_post_link`: a variant not sent yet links to the composer (`Statuses::edit_link()`).
