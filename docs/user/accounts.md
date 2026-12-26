# Accounts

Networks, projects and accounts are added in Flaghoist Log (**Flaghoist → Log settings → Accounts**; the **Add networks and
accounts in Flaghoist Log** button goes there). **Flaghoist → Outbound settings → Accounts** adds what only publishing needs. Two tabs:

## Accounts

The list starts with the accounts in use; the **In use** filter shows the retired ones too. For each account:

| Field | What it is for |
|---|---|
| **Connection type** | *Automated*: Outbound sends through the network's API. *Manual*: when a post is due you get an e-mail with the text, post it yourself, then mark it as posted. A network without a protocol is always manual. |
| **Character limit** | Wins over the network's limit (useful for a Fediverse server with its own). 0: the network's. |
| **Token expires** | For tokens that expire (LinkedIn, about 60 days): the State column then says when to reconnect. |
| **Connection details** | Depend on the network's protocol (below). Typed values replace the saved ones; saved values are never shown again, here or anywhere else; "Forget the saved …" removes one. A server address on another host removes the saved token or app password (it is never sent to a server it was not made for): type it again with the new address. |

The **State** column says how the account is reached and how its last test went: *Posted by hand*, *Missing: …* (details
still to give), *Not tested yet*, *Connected on …* (with *reconnect by …* when a token expires), *Refused by the service*,
*Service not reached at the last test*.

Connection details are Flaghoist Log's: Log also uses them to read posts that need a login, and they are stored encrypted
in the site's database. If the site's security keys and salts (in `wp-config.php`) change, they can no longer be read:
enter them again. Changing them clears the last test.

### Test connection

From an automated account's actions. It makes one harmless request (one login, for Bluesky), never posts anything, and says
in plain words whether the details work; the result is the account's State. A second test waits a few seconds (some
services limit logins).

### Fediverse (Mastodon, Friendica, Akkoma, GoToSocial…)

- **Server address**: your server, for example `https://server.example` (not your profile page).
- **Access token**: on Mastodon, *Preferences → Development → New application*, with the scopes `read:accounts`,
  `write:statuses` and `write:media`; copy "Your access token". Never your password.

Misskey and Lemmy use their own APIs: post to them by hand.

### Bluesky and other AT Protocol providers

- **Handle**: for example `name.bsky.social`, or your own domain.
- **App password**: Bluesky's *Settings → Privacy and security → App passwords*. Never your real password.
- **Provider address (PDS)**: empty for an ordinary Bluesky account. For an account at another provider: its API address,
  from its documentation. Never `https://bsky.app`, which is Bluesky's website.

### LinkedIn

- **Access token**: an OAuth2 token from your own LinkedIn developer app, with the `w_member_social` scope. LinkedIn only
  registers apps for a public HTTPS address: get it on the site itself, at its public address. Fill in **Token expires**.
- **Author**: who posts, `urn:li:person:…` for a profile or `urn:li:organization:…` for a company page.

### Facebook Pages

Meta does not let apps post to personal profiles: only Pages can be automated.

- **Page access token**: a long-lived token of the Page itself (with a Meta developer app: a user token with
  `pages_manage_posts` and `pages_read_engagement`, made long-lived, then `me/accounts` gives the Page's token).
- **Page id**: the Page's numeric id.

### Another WordPress site

- **Site address**, **User name**, and an **Application password** made on that site under *Users → Profile →
  Application passwords*. Never the user's real password.

### Manual accounts

Any network without a protocol (X, Instagram, Threads…), or an account you prefer to post to yourself:

1. An hour before the scheduled time you get a reminder e-mail.
2. At the scheduled time the variant is *Ready to post by hand* and you get the text, ready to copy.
3. Post it, then in **Flaghoist → Outbound posts** choose **Mark as posted** and paste the address of your post. It goes on the timeline
   like any other sent post.

The e-mails go to the address in Outbound's settings (empty: the site's administration address).

### Retired accounts

An account retired in Flaghoist Log is never offered in the composer. It cannot be retired while it still has variants on
their way (scheduled, sending, waiting for review or to be posted by hand): send, delete or take them back to draft first.

## Networks

For each network: its **character limit** (an account can have its own), a **suggested picture size** shown in the
composer, and whether it **takes @mentions** (an @handle typed for it is recognised and filed in your contacts when it is
new). Protocol and name are set in Flaghoist Log.
