# Flaghoist Outbound - Social Media Publisher

Write once, then publish or schedule to your social networks and your other sites. Everything sent becomes an entry of your **Flaghoist Log** timeline (which it requires, on the same site), and can also be sent on to the Flaghoist Log timelines of your other sites.

Requires WordPress 7.2, PHP 8.4 and Flaghoist Log 0.2.3 or later active on the same site. Independent plugin (shares nothing with other plugins; builds on Flaghoist Log through one adapter class, `includes/class-log.php`). Meant for a private site: it holds your contacts and your publishing rights.

## What it does

- All in the **Flaghoist** menu, shared with Flaghoist Log (and Flaghoist Log Import): Write, Outbound posts, Contacts, Outbound settings.
- **Write**: one text, the accounts it goes to (by project), and a **variant per account**, each editable on its own: text, pictures with alt text, link card, video, title for long-form sites, first comment, date. Live previews per network: mentions as they will be sent, characters counted the way the network counts them, picture limits. Translations of a post, more accounts later, optional AI suggestions through WordPress's AI Client.
- **Mentions** from a private contact directory: type `@` and a name; each network gets that person's handle there, or their name in plain text when they have none. Handles you type yourself are added to your contacts.
- **Send**: automated accounts on the Fediverse (Mastodon, Friendica, Akkoma, GoToSocial), Bluesky, LinkedIn, Facebook Pages and other WordPress sites; manual accounts for every other network (a reminder e-mail with the text ready to copy, then "Mark as posted"). Now or at a date; a last check before each send; retries with back-off; never twice when the outcome is unknown.
- **The timeline**: every sent variant is a Flaghoist Log entry in the feed, linked to its siblings ("Also posted to").
- **Other timelines**: per project, other sites running Flaghoist Log 0.2.0 or later receive each sent post (with an application password of that site).
- **Outbound posts** (tabs **List** and **Calendar**): every variant by status and date, by project.
- **Contacts**: search, edit, merge, split, export and import (JSON, CSV).
- **Outbound settings** (tabs **Accounts**, **Other timelines**, **Settings**): publishing settings for Flaghoist Log's networks and accounts with Test connection, the other timelines, the reminder address and data removal.
- **Command line**: `wp flaghoist-outbound queue`, `send <id>`, `status`.

Scheduled posts need a real server cron, for example every minute: `wp cron event run --due-now --url=<site address>` (WordPress's own cron waits for visitors, and a private site has none).

## Data

| Kind | Name | Notes |
|---|---|---|
| Post types (private) | `flaghoist_ob_post` (broadcasts), `flaghoist_ob_contact` (contacts) | No front end, no core REST route. |
| Taxonomy (private) | `flaghoist_ob_tag` | The composer's tags. |
| Variants | Flaghoist Log entries (`flaghoist_log_post`) with `_flaghoist_outbound_*` meta | Statuses before sending: `draft`, `flaghoist_ob_sched`, `_sending`, `_review`, `_manual`, `_failed`. Until sent, reading, changing, publishing or deleting one takes both the timeline's own right on that post (an Author on their own, an Editor on any) and Outbound's capability, in WordPress's own routes and in Outbound's; past `draft`, changing or deleting it also takes the timeline's `publish_posts` (a Contributor cannot rewrite a post that was scheduled), and sending takes the right to edit that post besides the right to publish; lists leave it out for everyone without Outbound's capability (`Variant_Guard`); once sent it follows the timeline's rules alone, also after a restore from the trash or a switch back to draft (the time it was sent stays on it). One limit: the title of a `draft` variant, the first words of its text, can still show in the Media Library's Attach search, as for any draft (core lists them without asking a right per post). |
| Table | `{prefix}flaghoist_outbound_handles` | Contacts' handles. |
| Term meta | `_flaghoist_outbound_*` on Flaghoist Log's networks and accounts | Publishing settings (not secret). |
| Secrets (encrypted options, not autoloaded) | Flaghoist Log's `flaghoist_log_secret_account_<id>`; `flaghoist_outbound_secret_wall_<id>` | Tokens and passwords; never shown again, never logged (Secrets below). |
| Options | `flaghoist_outbound_settings`, `_db_version`, `_walls`, `_walls_last_id`; network `flaghoist_outbound_network` | |
| Cron | `flaghoist_outbound_queue` (every 5 minutes), `_retry`, `_push` | |
| REST | `flaghoist-outbound/v1` | `manage_options` (filter `flaghoist_outbound_capability`) on every route; a route that reads, changes or makes a variant also asks for the timeline's right on that post (`read_post`, `edit_post`, `publish_post` with `edit_post`, `delete_post`, or the right to add posts). |

Details: `docs/developer/architecture.md`; hooks: `docs/developer/hooks.md`; all docs: `docs/README.md`.

## Uninstall

Deleting the plugin always stops its scheduled tasks and deletes the other timelines' saved application passwords, on every site: a credential never stays behind. The rest of the data goes only where "Delete data on uninstall" is on (Outbound settings, Settings; the network's setting covers every site); otherwise it stays for a later installation, where each other timeline asks for its password again. What was sent stays on the timeline: it is Flaghoist Log's, as are the accounts' connection details.

On a network, a site that is deleted takes its `flaghoist_outbound_handles` table with it when the plugin is loaded in the request that deletes the site: activated for the whole network, or active on the network's main site. Otherwise (the plugin active only on other sites) WordPress drops its own tables only and that one table stays in the database: drop it by hand.

## Secrets

The other timelines' application passwords are encrypted with libsodium (`sodium_crypto_secretbox`, bundled with WordPress through sodium_compat, so available on every server), with a random nonce for every write, and stored base64-encoded in one option per timeline, never autoloaded (`Secrets`). The key is derived with `sodium_crypto_generichash` from the site's `SECURE_AUTH_KEY` and `SECURE_AUTH_SALT` (`wp_salt( 'secure_auth' )`) and the option's name. Accounts' connection details are Flaghoist Log's, kept by Log the same way. **Changing the site's salts makes the saved passwords and connection details unreadable**: they then read as absent (never an error), and must be entered again.

If `wp-config.php` does not define `SECURE_AUTH_KEY` and `SECURE_AUTH_SALT` (or still has the default phrase), WordPress keeps generated ones in the database, and a copy of the database is then enough to read the stored credentials: define them in `wp-config.php`.

## Privacy

Contacts are private notes about real people (names, alternative names, public handles): never public, never sent anywhere except the handles written into your own posts. Settings, Privacy has a suggested text. No cookies, no visitor data.

## Outside services

Only what you send or test, with your own accounts: the networks you publish to (your Fediverse server, Bluesky and your data server, LinkedIn's and Facebook's APIs, your WordPress sites), your other timelines, link card pages through Flaghoist Log, your AI provider if you set one up in WordPress; and **GitHub** (`api.github.com` and its download host) for update checks about twice a day and the download when you update. No site or visitor data is sent to GitHub. A release that needs a newer WordPress or PHP than the site has is not installed: WordPress refuses it where it checks, and the plugin's updater refuses the download in every other case.

## Development

The screens are built with `@wordpress/scripts` (`src/admin/<screen>/` into `build/admin/`, committed: the release zip ships it as built and tested). DataViews and DataForm (`@wordpress/dataviews/wp`) and FullCalendar are bundled. After every build, `bin/guard-build.mjs` adds the direct access guard to the generated PHP files (`bin/build-zip.sh` refuses a build without it), and `bin/third-party-notices.js` writes `build/third-party-notices.txt`: the npm packages whose code webpack put into the built files (`webpack.config.js` adds that list to wp-scripts' own configuration), each with its version, license and license text.

```
npm install
npm run format
npm run build
npm run lint:js
npm run lint:style
```

Flaghoist Log must be cloned next to this repository (`../flaghoist-log`): PHPStan reads its classes and the tests load it first (`FLAGHOIST_LOG_DIR` points the tests elsewhere).

PHP checks (`composer install` brings the tools):

```
vendor/bin/phpcs --standard=phpcs.xml.dist
vendor/bin/phpstan analyse -c phpstan.neon.dist
bash bin/install-wp-tests.sh /tmp/wp-tests      # the newest WordPress release and its test library (WP_BUILD=nightly: the nightly); DB_NAME, DB_USER, DB_PASSWORD, DB_HOST
export WP_TESTS_DIR=/tmp/wp-tests/develop/tests/phpunit WP_TESTS_CONFIG_FILE_PATH=/tmp/wp-tests/wp-tests-config.php
vendor/bin/phpunit                              # multisite
vendor/bin/phpunit -c phpunit-single.xml.dist   # single site
```

PHPUnit runs on its own test database, never on a site's data.

**Browser tests.** The Playwright tests in `tests/e2e/` are not run on GitHub, and nothing in this repository installs or configures Playwright. To run them you need `@playwright/test` and `@axe-core/playwright` installed yourself; a Playwright configuration of your own (`testDir` this folder, `baseURL` the site's address, and the stored login of an administrator of that site); and WP-CLI (`wp`) on the same machine, working on that site. The tests read one environment variable, `E2E_WP_PATH` (the WordPress folder; without it WP-CLI finds WordPress from the folder the tests run in). They expect a WordPress site used for tests, never a live one: in English, with pretty permalinks, and Flaghoist Log and this plugin active. They create and delete networks, a project, accounts, contacts, posts and one other timeline, send nothing to any network, and put back the settings they change.

**Translations.** `languages/flaghoist-outbound.pot` is the template translators start from, made with WP-CLI from the PHP files and the built scripts. Refresh it after `npm run build` when texts have changed, from the plugin's folder:

```
wp i18n make-pot . languages/flaghoist-outbound.pot --exclude=node_modules,vendor,tests,src,bin,stubs,dist --headers='{"Report-Msgid-Bugs-To":"https://github.com/webpresencecare/flaghoist-outbound/issues"}'
```

**On GitHub** (`.github/workflows/ci.yml`): php -l on PHP 8.4, 8.5 and 8.6, PHPCS, PHPStan, lint and a fresh build equal to the committed `build/`, PHPUnit on PHP 8.4, 8.5 and 8.6 against the newest WordPress release and the nightly, with Flaghoist Log checked out next to this plugin. Playwright stays local (it needs a running WordPress site). Wait for the green tick before tagging: a tag `vX.Y.Z` builds `flaghoist-outbound.zip` and publishes the release.

## Security

Please report vulnerabilities privately, never in a public issue: see [SECURITY.md](SECURITY.md).

## Contributing

Reviews, tests and issues are welcome: see [CONTRIBUTING.md](CONTRIBUTING.md).

## License

GPL-2.0-or-later. The built scripts contain code of npm packages under their own licenses (most of them MIT, FullCalendar among them): `build/third-party-notices.txt`, also in the release zip, names each one with its version and its license text.
