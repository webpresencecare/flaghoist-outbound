# Contacts

**Flaghoist → Contacts** is a private list of the people and organizations you mention in your posts. It is never public: only
people who may use Outbound see it, and it is in no public part of the site or of WordPress's REST API.

A contact has:

- a **name** and **alternative names** (other spellings, nicknames, display names on other networks; separated by commas). The
  @ list of the composer finds a contact by any of them;
- any number of **handles**, each on a network (the networks are Flaghoist Log's). Type the handle without the leading `@`:
  `name.bsky.social` (Bluesky, or a custom domain), `name@server.example` (Fediverse: the server part matters, it is how the
  mention reaches people on other servers), `name` (most other networks). Add the **profile address** only when the network
  cannot build it from the handle.

When a post mentions a contact, each network gets that contact's handle **on that network**; a contact without a handle there is
written by name. When a contact has two handles on one network, the first is used unless you choose another in the composer.

## Finding contacts

Search by name, alternative name or handle. **Filter** by network, or show only the contacts **added from a text**: a handle
typed in the composer that was not a contact yet becomes one, marked so you can check it. Saving such a contact on this screen
marks it as checked. Each handle links to the profile. The columns, the sort and the number of contacts per page (in the view
options) are remembered in your browser.

## Adding and editing

**Add contact**, or **Edit** on a row: name, alternative names, and the handles (**Add handle** for another one, the cross to
remove one). Changing a handle keeps it the same handle for the texts that chose it.

## Merging and splitting

- **Merge**: tick two or more contacts and choose **Merge** among the bulk actions, or choose **Merge** on one contact and find
  the other one by name or handle. Choose the contact to keep: it receives the others' handles (an identical handle is kept
  once), their names as alternative names, and every mention already written for them in texts not sent yet. The others are
  deleted. The notice says how many handles, names and texts moved.
- **Split** (on a contact with two handles or more): tick the handles that belong to someone else and give the new contact's
  name. They move to the new contact. Mentions already written keep pointing at the original contact.

## Deleting

**Delete** on a row, or on several ticked contacts. Their handles go with them. Texts not sent yet that mention them get the name
as plain text instead, so no text loses a word; sent posts never change.

## Export and import

Under the list, **Export and import**:

- **Export all contacts (JSON)**: the complete list, as a backup or to move it to another site.
- **Export all contacts (CSV)**: one row per handle, with the columns `contact, name, alternative_names, network, handle,
  profile_url`, for a spreadsheet. Rows with the same `contact` number are one person.

Networks are written by their **key**, so the site you import into needs networks with the same keys (Flaghoist Log's
networks).

**Choose a file to check (JSON or CSV)** (comma- or semicolon-separated CSV, 20 MB at most). Nothing is written yet: the screen
says what importing the file would do (new contacts, existing contacts completed, handles and names added, what is skipped and
why). **Import** writes it; **Cancel** leaves everything as it is. An import **only adds**:

- a contact that already has one of the file's handles (same network, same handle, any case) gets the handles and names it
  lacks (other names become alternative names); nothing is renamed or removed;
- a contact without any handle in the file is matched by its exact name (accents, case and extra spaces ignored), only if exactly
  one contact has that name;
- everything else becomes a new contact. People who only share a name stay separate; similar names are never merged (merge them
  by hand afterwards);
- a handle that already belongs to another contact stays there (the report counts these);
- handles on networks unknown to this site are skipped and listed by key.

The files hold other people's names and handles: keep them private and delete them when you no longer need them.

## Privacy

Contacts are personal data about people who are not users of your site. Keep only what mentions need: no e-mail addresses, no
phone numbers, no notes. If someone asks to be removed, delete their contact here (and from any export file you kept).

WordPress's **Tools → Export Personal Data** and **Erase Personal Data** find a contact when the address of the request is one of
its handles (a Fediverse handle looks like an address: `name@server.example`). Erasing deletes the contact as **Delete** does.
For anyone else, find them here by name. Check that a request comes from the person before you act on it.

**Settings → Privacy** offers a suggested text for your privacy policy: the private list of contacts, what publishing sends to the
networks, and what an AI suggestion sends to your AI provider.
