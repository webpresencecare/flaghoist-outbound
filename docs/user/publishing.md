# Publishing

## How a post goes out

When you schedule a variant (or choose to send it now), it waits in the queue as **Scheduled**. At its time:

1. The queue takes it (**Sending**). Two runs at the same moment never send it twice.
2. A last check runs: the account still exists and is not retired; every @mention still has a handle on that network (a
   contact who never had one there is simply written as their name); the text fits the account's character limit (an emoji
   with a skin tone counts as one character); a video account has a valid video address; an automated account has everything
   it needs and its credentials were not refused at the last test.
3. It is sent, with its pictures (and their alt text), its link card where the network takes one, then its first comment.
4. It becomes an entry of Flaghoist Log's timeline: the text as it went out, links and @handles linked to their profiles, the
   address of the post on the network.

If the check fails, the variant stops as **Needs review** and an e-mail says why. Fix it, then schedule it again or choose
**Try again**.

## When a network refuses

- A refusal (a server error, a rate limit) is tried again later: after 1 minute, then 2, 4, 8... up to an hour; on a rate
  limit, after the wait the network asked for. After five refusals the variant is **Failed** and an e-mail says so.
- A refusal no retry can change (the network says the post is wrong, the token was revoked, a picture is missing from the
  media library) goes to **Needs review** at once, with an e-mail.
- When nobody can tell whether the post went out (the connection broke or timed out on the very request that creates it, a
  gateway error there, or a send interrupted for 15 minutes), the variant goes to **Needs review** and is **never tried again
  by itself**, so nothing is ever posted twice. Look on the network: if the post is there, choose **Mark as posted** and
  paste its address; if not, schedule it again.
- A first comment that fails does not undo the post: an e-mail tells you to post the comment by hand.

E-mails go to the address in Outbound's Settings, else to the site's administration address.

## Manual accounts

An account set to **manual** (or on a network with no publisher, such as Instagram) is never sent by Outbound:

- an hour before its time you get a reminder;
- at its time you get an e-mail with the text ready to copy (handles resolved for that network), the first comment, the link,
  the alt text of each picture and the pictures attached, and the variant shows **Ready to post by hand**;
- post it on the network, then choose **Mark as posted** and give the post's address. It goes on the timeline like a sent post.

## Test connection

On the Accounts screen, **Test connection** checks an account's credentials with one read-only request (or a login, for
Bluesky): nothing is posted. The account then shows **Connected**, **Credentials refused**, **Unreachable** or **Incomplete**.

| Network protocol | What it needs |
|---|---|
| Fediverse (Mastodon, Friendica, GoToSocial...) | the server's address (https) and an access token with the write scope |
| Bluesky | the handle (or e-mail) and an app password; the PDS address only for another server than https://bsky.social |
| LinkedIn | an access token and the author URN (`urn:li:person:…` or `urn:li:organization:…`) |
| Facebook | the Page's own access token and the Page ID |
| WordPress site | the site's address (https), a user name and an application password made on that site |

Bluesky and the Fediverse take at most 4 pictures in a post (Mastodon refuses a fifth), LinkedIn 9.

## Sending on time: a server cron

WordPress runs its scheduled tasks when someone visits the site. For posts to go out on time on a quiet site, have the server
run them every minute, for example:

```
* * * * * wp cron event run --due-now --url=https://example.com/ --path=/path/to/wordpress
```

and add `define( 'DISABLE_WP_CRON', true );` to `wp-config.php`. Each scheduled variant has its own event at its time, and the
queue also runs every five minutes.

## From the command line

- `wp flaghoist-outbound queue`: run the queue now.
- `wp flaghoist-outbound send <variant-id>`: send one variant now (a draft, or one waiting for a later time, is scheduled for
  now first).
- `wp flaghoist-outbound status`: how many variants are in each state, and when the queue runs next.

On a network, add `--url=<site address>`.
