# Flaghoist Outbound: documentation

Flaghoist Outbound writes a post once and publishes or schedules it to your accounts on several social networks and
WordPress sites, with a private contact directory so an @mention becomes the right handle on each network, and a content
calendar. Everything it sends goes on the timeline of **Flaghoist Log**, which it requires, and, if you wish, on other sites'
timelines.

## For site owners

1. [Getting started](user/getting-started.md): requirements, connection details and your site's salts, a real cron,
   settings, your first post, removing the plugin.
2. [Accounts](user/accounts.md): automated or manual accounts, connection details for the Fediverse, Bluesky, LinkedIn,
   Facebook Pages and WordPress sites, Test connection, network settings.
3. [Writing and sending](user/writing.md): posts and their variants, previews, mentions, link cards, pictures, first
   comment, translations, AI suggestions.
4. [Publishing](user/publishing.md): how a post goes out, scheduling, the queue, retries, posting by hand.
5. [Posts and calendar](user/posts-and-calendar.md): following what is scheduled, sent, failed or waiting; row actions.
6. [Contacts](user/contacts.md): handles, @mentions, merging and splitting, export and import, privacy.
7. [Other timelines](user/other-timelines.md): sending what you post to other sites' Flaghoist Log.

## For developers

1. [Architecture](developer/architecture.md): data, classes, who owns what, rules.
2. [The composer](developer/composer.md): its routes and screen.
3. [Publishers](developer/publishers.md): the publisher contract and each platform.
4. [The queue](developer/queue.md): scheduling, the last check, sending, retries, manual accounts.
5. [Contacts](developer/contacts.md): data, routes, export format.
6. [Other timelines](developer/walls.md): data and the push to remote timelines.
7. [Hooks reference](developer/hooks.md): filters, actions, scheduled events, and the Flaghoist Log hooks Outbound
   answers.
