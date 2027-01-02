# Reviewing chapters before they are published

On a site with more than one person, an editor can check each chapter before
readers see it. This is off until an administrator turns it on under
**Settings → Publishing → Review before publish**. It needs KomaEngine 1.5 or
later.

## Who it affects

| Role | With review on |
|---|---|
| Uploader | Submits chapters. They stay hidden until an editor approves them. |
| Editor, Administrator | Publish and schedule their own chapters directly, and approve everyone else's. |

The rule follows the permission, not the role's name: anyone who can edit
series publishes directly, and anyone who can only upload is reviewed.

## Submitting a chapter

The upload page shows **Submit for review** in place of **Publish chapter** and
**Schedule chapter**. The uploader may ask for a publication time, and the
editor makes the final choice. **Save as draft** still keeps a chapter without
submitting it.

Chapters sent through the [upload API](bulk-upload-api.md#sites-that-review-chapters)
follow the same rule.

**Series & Chapters → My Uploads** shows the uploader that a chapter is
**Waiting for review**. It is a draft until then: it is not in the library or
search, its reader page answers "not found", and the scheduler does not publish
it, even when the requested time passes.

## Working on your own drafts

This part does not depend on the setting. On every site, whoever uploaded a
chapter can work on it from **My Uploads** until it is scheduled or published,
in public and private series alike:

| Action | What it does |
|---|---|
| **Open** | Shows its pages, to reorder, replace, or delete them. In a mature series the images stay blank until you have confirmed your age: open **Preview** first. |
| **Preview** | Shows the chapter in the site's reader, with a bar saying it is a preview. It does not count as a view and has no discussion or ads. |
| **Publish** | Publishes a saved draft now. Shown to people whose chapters nobody has to approve. |
| **Submit for review** | Sends a draft to an editor. Shown to people who need one to publish it. |
| **Withdraw** | Takes a submitted chapter back as a plain draft. |
| **Resubmit** | Sends a returned chapter to the editor again. |
| **Delete** | Deletes the chapter, its page images, and any comments for good. |

A chapter that was returned or withdrawn keeps the publication time first asked
for. Sending it again asks for that time, unless it has passed. Only the editor can
choose another.

While a chapter waits for review, its uploader can look at it but not change or
delete it, so the editor approves what was sent. When an editor returns it, their
note appears in **My Uploads** and above the pages. A chapter that was returned once
needs an editor to publish it, even after review is turned off.

### When an editor unpublishes a chapter

The chapter is a draft again, and its uploader can correct its pages. Only an editor
can publish or delete it from then on, with review on or off, because readers may
have bought it or commented on it. Its uploader uses **Submit for review** when it is
ready. The same goes for a chapter that an editor takes off the schedule.

### Who cannot open their drafts

Someone who can no longer upload chapters loses access to their drafts. Chapters
uploaded before KomaEngine 1.5 have no recorded uploader, so only editors can open
those before they are published.

## The review queue

**Series & Chapters → Review Queue** lists every chapter that waits, longest
first. Editors and administrators have it while review is on or a chapter still
waits. The number in the toolbar at the top of the admin is how many wait, and
the dashboard has a **Waiting for review** panel.

| Action | What it does |
|---|---|
| **Preview** | Shows the chapter in the site's reader, in a new tab. |
| **Approve** | Publishes it now, at the time its uploader asked for, or at another time you choose. |
| **Return** | Sends it back with a note saying what to fix. The note is required. |

If the time an uploader asked for has passed, approving publishes the chapter at
once and says so.

To approve several, select them and choose **Approve selected**. If one cannot be
approved, the others still are, and the page names the one that was not and why.

If an uploader withdraws a chapter, changes it, and sends it again while you have
the queue open, KomaEngine does not accept your decision on the earlier version.
It says so once. Look at the chapter again, then decide.

**Returned** lists the chapters that are back with their uploaders, with the note
each one got. A chapter leaves that list when its uploader sends it again, or when
an editor publishes, schedules, or deletes it in the series editor.

Publishing or scheduling a waiting chapter in the series editor approves it too. If
the chapter has changed since that page was loaded, for example because another
editor approved it, nothing happens and the page says so.
**History** on the chapter there shows who submitted it, who decided, and when. It
keeps a person's name after their account is deleted, until the chapter is deleted.

## Email

Two switches under **Settings → Mail**, both off until you turn them on:

- **Chapters waiting for review** writes to the site's administration email, once
  for each chapter submitted.
- **Approved and returned chapters** writes to the person who uploaded the
  chapter, with the note if it was returned. It needs
  [mail that reaches inboxes](install/README.md#mail).

A message that cannot be sent never changes a decision. The admin always shows
where each chapter stands, with or without email.

## Turning it off

Chapters already waiting stay waiting, so nothing is published by accident. The
setting shows how many there are, and the review queue stays until an editor has
decided on each one. New uploads are published or scheduled directly again.

Exports contain a waiting chapter as an ordinary draft.
