# Other timelines

Everything you send goes on this site's timeline (Flaghoist Log). **Other timelines** are other sites running Flaghoist Log 0.2.0 or later, for example your public site: after each send, the post goes there too, with its pictures, link card and "Also posted to" links between the networks it went to.

Each timeline gets the posts of the **projects** you choose. A post goes to a timeline only if it was published (posts kept private stay here).

## Before you start, on the other site

1. Flaghoist Log 0.2.0 or later is active, and the site uses https.
2. In **Flaghoist, Log settings, Accounts**, each network has the **same key** as here, and each account the **same handle**. The other timeline files a post under its account with that network key and handle.
3. An administrator of that site creates a dedicated user with the **Author** role (not an administrator: an application password works everywhere its user may go, and an Author may only add posts and pictures), then, in that user's profile (**Users, All users**, the user), an **application password**: under **Application passwords**, a name such as `Flaghoist Outbound`, then **Add application password**. Copy it: it is shown only once.

Flaghoist Log's documentation has the same steps in more detail (`docs/user/receiving-posts.md`).

## Add a timeline

1. Go to **Flaghoist, Outbound settings, Other timelines**.
2. Select **Add timeline**.
3. Fill in:
   - **Name**: how you call it here, for example `example.org`.
   - **Address**: the other site's address, as in its **Settings, General**, for example `https://example.com`, or `https://example.com/social` for a site in a folder of a network. Pretty permalinks must be on there.
   - **User name**: the user (with the Author role) the application password belongs to.
   - **Application password**: the password you copied. It is stored encrypted in this site's database and never shown again; to change it, type a new one. Changing the address to another host removes the saved password (it is never sent to a site it was not made for): type it again with the new address.
   - **Projects**: whose posts go there. None: nothing goes there.
   - **Active**: off pauses the timeline; nothing new goes there until it is on again.
4. Select **Add timeline**.

If this site's security keys and salts (in `wp-config.php`) change, saved application passwords can no longer be read: the timelines then have no saved password; type them again.

## Test

In the timeline's row, open **Actions, Test**. It says whether the user name and password work, which version of Flaghoist Log the other site runs, and lists:

- **Accounts with a match**: their posts will land there.
- **Accounts missing there**: add them on the other site (same network key and handle), or their posts will fail on that timeline.

## When something fails

The variant itself is never affected: it stays sent, on this timeline, whatever happens on the other ones.

- A timeline that cannot be reached, or answers that it is busy, is tried again by itself: 5 tries in all, waiting 5, 10, 20, then 40 minutes.
- A refusal (wrong password, an account missing there, a user below the Author role there) is not tried again by itself: fix the cause, then retry.

**Recent failures**, under the timelines, lists the posts that did not reach a timeline, why, and when the next try is. Select **Retry** on a row, or **Retry failed posts** in a timeline's actions for all of that timeline's (posts still waiting for that timeline too).

Posts waiting for a timeline are sent when it is active again after a pause, and when Outbound is activated again after a deactivation.

A post is never doubled: pictures already uploaded are reused, and a timeline that already has the post simply answers with its entry.

## Good to know

- Changing a timeline's address to a different site does not send old posts again, and removes its saved password; add the new site as a new timeline instead.
- Deleting a timeline deletes its application password here; what was already sent stays on the other site. Revoke the password there too (**Users, Profile, Application passwords, Revoke**).
- Posts sent before a timeline was added are not sent to it.
