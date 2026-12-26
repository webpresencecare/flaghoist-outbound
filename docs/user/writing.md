# Writing and sending

## Broadcasts and variants

A **broadcast** is one thing you want to say. Each account it goes to gets its own **variant**: a copy of the text you can
adjust for that network (shorter for Bluesky, a link in the first comment for LinkedIn...), with its own pictures, link card
and time. Every variant is an entry of Flaghoist Log: once sent it is on the timeline, with "Also posted to" links to the
broadcast's other variants.

## A new broadcast: Flaghoist, Write

1. **Text**: write once. Type `@` and a few letters to search your contacts (by name, alternative name or handle). Choosing one
   puts a token such as `{{contact:12}}` in the text: on each network it becomes the contact's handle there, or their name in
   plain text where they have none. Up and down arrows move in the list, Escape closes it.
   For a name of two words or more, when the contact has no handle on one of the networks the text goes to, the list also
   offers **Only the first of the names** (`{{contact:12|first}}`): only the first name is written there ("Murtagh" for
   "Murtagh Fitzgibbons Fraser"). Where the contact has a handle, the handle is written either way.
   The example names are characters from the Outlander television series and the novels by Diana Gabaldon. They are
   examples only: Flaghoist Outbound is not affiliated with or endorsed by the author, Starz or Sony Pictures Television.
2. **Send to**: tick the accounts, grouped by project. Retired accounts are not offered. A video account (YouTube, PeerTube)
   gets its video address on its own variant.
3. **Preview**: one box per ticked account shows the text as that network gets it, with its character count against the
   account's limit (the count says how far over it is):
   - a name followed by `*` has no handle on that network: it is published as plain text there;
   - an `@handle` marked **new** is not in your contacts yet: it is added when you save.
4. **Link card**: when the text has a web address, **Look up a preview of the link** fetches its card (title, description,
   picture). Tick **Do not attach a link card** to leave it off. On Bluesky the card shows only when the post has no pictures.
5. **Pictures**: **Choose from the Media Library** or **Upload pictures**; give each its alt text (saved on the picture
   itself), reorder them with the arrows, take one off with the cross (it stays in the Media Library).
6. **Tags** (your own words to find broadcasts again) and **Language** (a code such as `en` or `fr`).
7. **Create variants**: a draft per account; the first one opens.

### @handles you type yourself

An @handle typed directly (instead of picked from the search) is added to your contacts when you save, if nobody has it yet on
that network. It is filed only under a network whose settings say it takes mentions, and where its shape makes sense:
`@name@server.example` under the Fediverse, `@name.bsky.social` under Bluesky, a plain `@name` under the other networks. Your
own accounts' handles, e-mail addresses and profile links are ignored. It joins the one contact already called by that name
(name, alternative name or the same handle on another network); otherwise it becomes a new contact named after the handle:
rename it on the Contacts screen. The notice after saving lists them, with links.

## A broadcast and its variants

Opening a broadcast shows its text and details (**Edit the broadcast** changes them; the variants keep their own texts), a
button per variant with its status, and the open variant's editor.

Each variant has its own text (with the same @ search and live preview), a **Title** (long-form and video networks; for a
video, empty means the video's own title), a **Video address** (video networks), pictures, link card and, where the network
takes replies, a **First comment**: sent as a reply right after the post, the place for a link a network's algorithm would
hold against the post itself. When a contact has several handles on the network, choose which one under the preview.

Networks with a picture limit send only the first pictures: the others are marked "Not sent".

**Also send it to** adds accounts later: tick them, choose whether they start from the broadcast's text or the open variant's
saved text, and click **Add variants**. The new drafts get the open variant's pictures and link card.

## Sending

| Button | What happens |
|---|---|
| **Save draft** | Keeps the variant as a draft. Nothing is sent. |
| **Schedule** | With a date (site time): sent then. **With the field empty: sent as soon as possible.** "Tomorrow, same time" fills the field. |
| **Send now** | Sent as soon as possible. |

Schedule and Send now stay off while the text is over the account's limit. A retired account's variant can only be a draft.
Just before sending, every variant is checked again; one that fails moves to **Needs review** and you get an e-mail saying
why. The problem is shown on the variant.

A manual account's variant, when its time comes, is **Ready to post by hand**: copy the text (mentions already turned into
handles), post it on the network, paste the post's address and click **Mark as posted**.

A sent variant can no longer change: the composer shows where it went (**See it on the network**).

## Translations

**Translation** (at the bottom of a broadcast) starts a new broadcast in another language (a code such as `fr` or `pt-br`),
with a draft on each account the broadcast goes to (retired ones left out), keeping its mentions, pictures and video
addresses. The two broadcasts link to each other. With an AI provider set up you can tick **Translate the text with AI**;
otherwise the new broadcast starts with the original text for you to translate.

## AI suggestions

With an AI provider set up in WordPress (**Settings, Connectors**), each variant has **Suggest a rewrite for this network**
(within the account's limit) and **Translate** (into a language code). The suggestion replaces the text in the field for you
to check, edit or discard; the variant is marked "AI suggestion" once saved. If a suggestion dropped a mention, a notice names
it. Nothing is ever sent without you. Without a provider these buttons do not show.
