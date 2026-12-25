# Posts and calendar

## Flaghoist → Outbound posts

Every variant (one per account a post goes to) in one list: its text as that network will get it (mentions as @handles,
or names where the person has none there; once sent, the log post's title), account, network, project, status, when it
is scheduled or was sent, and, once sent, links to the post on the network and on the timeline. An error from the last try
shows under the text.

Without a status filter the list shows everything not sent yet and what was sent in the last 30 days; choose **Sent** in
the Status filter to see older ones. Filters: status, account, network, project. The search looks in the texts.

| Status | Meaning |
|---|---|
| **Draft** | Not scheduled. |
| **Scheduled** | Waiting for its time. |
| **Sending** | Being sent right now. |
| **Needs review** | Stopped before or during sending; the e-mail and the variant say why. |
| **Ready to post by hand** | A manual account's variant whose time has come. |
| **Failed** | Refused by the network after every retry. |
| **Sent** | On the network and on the timeline. |
| **Sent (private on the timeline)** | Sent, kept private on the timeline. |

Row actions (each only where it applies):

- **Edit**: opens the post in the composer (not for sent variants: they are log posts now).
- **Send now**: a draft or scheduled variant goes with the next run of the queue.
- **Back to draft**: out of the queue.
- **Retry**: a variant that needs review or failed is tried again, with a fresh count of tries.
- **Mark as posted**: after posting by hand (or when a stopped post turned out to be live), paste its address: it goes
  on the timeline.
- **Delete**: only a variant never sent; the post's other variants stay. Sent ones are timeline records: delete them from the
  timeline if you must.
- **View on the timeline**: for sent variants.

Posts imported or logged on the timeline are not listed here: they are in Flaghoist Log.

## Flaghoist → Outbound posts → Calendar

Every variant with a date, on its day: when it is scheduled, or when it was sent. Each is coloured by its project (the
project colour is set in Flaghoist Log) and also says, in words, its project, account and status, so the colour is never
the only sign; the projects and their colours are listed above the calendar. Click one to open it in the composer.

Month, week and list views. Times are the site's time (**Settings → General → Timezone**), the same as the composer's
schedule, whatever time zone your computer is in; the week starts on the site's first day (**Settings → General**), and
month and day names follow your profile's language.
