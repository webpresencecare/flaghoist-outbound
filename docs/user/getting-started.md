# Getting started

## Requirements

- WordPress 7.2 or later, PHP 8.4 or later.
- **Flaghoist Log**, active on the same site: everything Outbound sends goes on its timeline, and its networks, projects and
  accounts are the ones Outbound publishes to. WordPress will not activate Outbound without it.
- The site must be able to make outgoing HTTPS requests to the networks you publish to.
- For LinkedIn and Facebook Pages: a public HTTPS address (their developer apps cannot be registered for an address that is not public).
- On a network of sites, Outbound is activated site by site; each site has its own posts, contacts and settings.

## 1. Connection details and your site's salts

Connection details (access tokens, app passwords) are kept by Flaghoist Log, and other timelines' application passwords
by Outbound, encrypted in the site's database. The key comes from the site's security keys and salts in `wp-config.php`
(`SECURE_AUTH_KEY` and `SECURE_AUTH_SALT`): nothing to set up. Keep `wp-config.php` with your backups: if those salts
change (some security plugins and hosts renew them), saved connection details and passwords can no longer be read and
must be entered again. If `wp-config.php` does not define `SECURE_AUTH_KEY` and `SECURE_AUTH_SALT` (or still has the
default phrase), WordPress keeps generated ones in the database, and a copy of the database is then enough to read the
stored credentials: define them in `wp-config.php`.

## 2. A real cron

Scheduled posts are sent by a task that runs every 5 minutes. WordPress's built-in cron only runs when someone visits the
site, which is not reliable enough for scheduled posts. Ask your host for a real cron job, for example:

```
*/5 * * * * wp --path=/path/to/wordpress cron event run --due-now
```

and add `define( 'DISABLE_WP_CRON', true );` to `wp-config.php`.

## 3. Networks, projects and accounts

They are Flaghoist Log's: add them under **Flaghoist → Log settings → Accounts** (Flaghoist Log's menu). A network's **protocol** (Fediverse, AT
Protocol, LinkedIn, Facebook Pages, WordPress site) tells Outbound how to publish there; a network without one is posted
to by hand.

Then, in **Flaghoist → Outbound settings → Accounts**, say how each account is reached (automated or manual) and give the connection details
its protocol needs. See [Accounts](accounts.md).

## 4. Settings

**Flaghoist → Outbound settings → Settings**:

- **E-mail for reminders**: where the reminders for manual accounts and the "needs review" notices go. Empty: the site's
  administration e-mail address (Settings → General).
- **Delete data on uninstall**: off by default. When on, deleting the plugin also deletes its data on this site (see
  below).

When the plugin is active for a whole network, **Network Admin → Settings → Flaghoist Outbound** has one more switch:
delete the data on every site on uninstall.

## 5. Your first post

1. **Flaghoist → Write**: write the text once, choose the accounts, check each account's preview. See
   [Writing and sending](writing.md).
2. Schedule each variant, or send it now.
3. Follow it in **Flaghoist → Outbound posts** and **Flaghoist → Outbound posts → Calendar** ([Posts and calendar](posts-and-calendar.md)); once sent,
   it is on the timeline.

## Removing the plugin

Deactivating stops the queue; nothing is deleted. Deleting the plugin (Plugins screen) always removes its scheduled
tasks and the saved application passwords of your other timelines. The rest of its data goes only where "Delete data on
uninstall" is on: contacts and their handles, posts and their tags, variants never sent, the publishing settings on
Log's networks and accounts, other timelines, the settings. Where it is off, the data stays for a later installation;
each other timeline then asks for its password again. **What was sent stays on the timeline**: those entries are Flaghoist Log's, still linked to each other ("Also
posted to"). The accounts' connection details stay with Flaghoist Log too.
