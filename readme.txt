=== Flaghoist Outbound - Social Media Publisher ===
Contributors: patricia70
Tags: social media, scheduler, mastodon, bluesky, linkedin
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.4
Requires Plugins: flaghoist-log
Stable tag: 0.1.11
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Write once, then publish or schedule to your social networks and sites, with private contacts for mentions. Everything sent goes on Flaghoist Log.

== Description ==

Flaghoist Outbound is a social media publisher that lives in your own WordPress site. Write once, adjust a variant for each account, send now or later; what you send becomes an entry of your Flaghoist Log timeline.

* **Write**: one text, the accounts it goes to, and a variant per account with its own text, pictures, link card, first comment and date. Live previews show each network's mentions, characters and picture limits.
* **Mentions** from a private contact directory: each network gets the person's handle there, or their name in plain text.
* **Publish** to the Fediverse (Mastodon, Friendica, Akkoma, GoToSocial), Bluesky, LinkedIn, Facebook Pages and other WordPress sites; **manual accounts** for every other network, with a reminder and the text ready to copy.
* **Safe sending**: a last check before each send, retries with back-off, never twice when the outcome is unknown.
* **Other timelines**: each sent post can also go to the Flaghoist Log timelines of your other sites.
* In the **Flaghoist** menu, shared with Flaghoist Log: **Write**, **Outbound posts** (list and calendar), **Contacts** (search, merge, split, export, import), **Outbound settings** (accounts with Test connection, other timelines, settings).

Scheduled posts need a server cron that runs WordPress's due tasks, for example every minute: `wp cron event run --due-now --url=<site address>`.

Needs Flaghoist Log 0.2.3 or later, active on the same site.

Security: please report vulnerabilities privately through GitHub: https://github.com/webpresencecare/flaghoist-outbound/security/advisories/new . Never in a public support thread.

== Privacy ==

Contacts are private notes about real people (names and public handles), visible only to the site's administrators and never sent anywhere except the handles written into your own posts. Tokens and passwords are stored encrypted in the site's database (with a key derived from the site's security keys and salts in wp-config.php: if those change, enter them again) and never shown again. If wp-config.php does not define SECURE_AUTH_KEY and SECURE_AUTH_SALT (or still has the default phrase), WordPress keeps generated ones in the database, and a copy of the database is then enough to read the stored credentials: define them in wp-config.php. The plugin sets no cookies and keeps no visitor data.

== External services ==

* Publishing, only for what you send or test: the services of your accounts (your Fediverse server, Bluesky and your data server, LinkedIn's API, Facebook's Graph API, the WordPress sites you publish to), with that account's token or password. Sent: the post, its pictures and their alt text.
* Other timelines you add: your own sites running Flaghoist Log, with an application password of that site. Sent: each sent post and its pictures.
* AI suggestions, only if your site has an AI provider set up in WordPress and you ask for one: the text, to that provider.
* Updates: about twice a day the GitHub API (api.github.com), and GitHub's download host when you update. Sent: the repository's name and the plugin's name as User-Agent. GitHub terms: https://docs.github.com/en/site-policy/github-terms/github-terms-of-service, privacy: https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement

== Uninstall ==

Deleting the plugin stops its scheduled tasks and always deletes the saved application passwords of your other timelines, on every site. If you chose so in its settings, it also deletes its data on the site (on every site, when the network chose so): contacts and their handles, posts not sent yet, broadcasts and tags, publishing settings, other timelines. If you did not, that data stays for a later installation, where each other timeline asks for its password again. What was sent stays on the timeline: it is Flaghoist Log's.

== Changelog ==

= 0.1.11 =
* Ready for PHP 8.6: an internal constant has a new name, because PHP 8.6 reports the old one as deprecated. No change in behavior.

= 0.1.10 =
* Translations: texts that were one entry with two meanings are now separate entries for translators, and every hint for translators describes its own text. No change in behavior.

= 0.1.9 =
* French translation (fr_FR): every text of the plugin, in the release zip. No change in behavior.

= 0.1.8 =
* No change in behavior.
* Outbound settings, Accounts: the help under LinkedIn's access token says to get the token on the site itself, at its public address.
* The release zip now holds a translations template (languages/flaghoist-outbound.pot) and build/third-party-notices.txt: the npm packages inside the built scripts, each with its version and license.
* Docs: Writing and sending says where its example names come from; the developer docs explain the names in the code that differ from the screens' (wall for the timeline and for an other timeline, workspace for a project); the readme says what the browser tests need.

= 0.1.7 =
* Comments, docs and test data tidied. No change in behavior.

= 0.1.6 =
* Plugins screen: the automatic updates switch stays in sight while a release the site cannot run is on offer. With 0.1.5 the screen said that automatic updates were disabled; no such release is installed either way.
* Code: the browser tests read WordPress's folder from their settings.

= 0.1.5 =
* Security: a post that is not sent yet now needs both rights: the right to use Flaghoist Outbound, and the timeline's own right on that post, as for any log post (an Author on their own posts, an Editor or an administrator on all). Before, the right to use Flaghoist Outbound was enough, also for someone whose role may not edit log posts. Scheduling, sending, retrying and marking as posted take the right to publish log posts and the right to edit that post: an Author sends their own posts only, a Contributor writes drafts and sends nothing. Once a post is past draft (scheduled, being sent, needing review, failed or ready to post by hand), only someone who may publish log posts can still change or delete it, also in WordPress's own editor and REST API. Flaghoist Outbound's own screens follow the same rules: they list and count only the posts the person may read, and writing a new post needs the right to add log posts. Nothing changes for administrators, nor on a site where only administrators may use Flaghoist Outbound (the default). The queue still sends on its own.
* A release that needs a newer WordPress or PHP than the site has is not installed: WordPress refuses it where it checks, and the plugin's updater refuses the download in every other case.
* Built with the newest WordPress packages. The lists follow their newer look (neutral colors for selected rows, clearer focus rings).

= 0.1.4 =
* Security: a post that is not sent yet (draft, scheduled, being sent, needing review, failed or ready to post by hand) can now be read, changed, published or deleted only by people who may use Flaghoist Outbound (administrators, unless the site changed that). Before, a user with the Editor role could also do so. For everyone else these posts are also left out of the All log posts list and its counts. One limit: the title of a draft (the first words of its text) can still show in the Media Library's Attach search, as for any draft of the site. Sent posts are log posts like any other, as before.
* A sent post that is restored from the trash or switched back to draft stays a sent post: it cannot be changed or sent a second time from Flaghoist Outbound, and it stays with the timeline when the plugin's data is deleted.
* Security: deleting the plugin now always deletes the saved application passwords of your other timelines, on every site, also when "Delete data on uninstall" is off. The rest of the data still follows that setting; if you install the plugin again, each other timeline asks for its password again.
* Needs Flaghoist Log 0.2.3 or later (was 0.2.0): earlier versions do not keep the pictures of private log posts away from visitors. Update Flaghoist Log first if it is older.
* On a network, a site that is deleted takes its contacts' handles table with it (when the plugin is active for the whole network or on the network's main site).
* The Settings screen says that the other timelines' passwords are always deleted with the plugin.
* Docs: how to report a security problem and how to contribute.

= 0.1.3 =
* Code: translations load through WordPress's own loading (the plugin's Domain Path, WordPress 6.8 and later); the plugin no longer calls load_plugin_textdomain(). Nothing changes on sites.

= 0.1.2 =
* Pictures from the Media Library are read through WordPress's Filesystem API.
* The site name and the administration email address come from `get_bloginfo()`.
* Code: the generated script files (`*.asset.php`) stop when opened directly.

= 0.1.1 =
* Timeline application passwords are now stored encrypted by the plugin itself (WordPress 7.2 RC removed its Secrets API). If a timeline shows its password as not saved, enter it again.

= 0.1.0 =
* First version: the composer with a variant per account and live previews; contacts and mentions; publishers for the Fediverse, Bluesky, LinkedIn, Facebook Pages and WordPress sites; manual accounts; the queue with retries; Posts, Calendar, Contacts and Accounts screens on DataViews and DataForm; every sent variant on Flaghoist Log's timeline, also sent to other timelines.
