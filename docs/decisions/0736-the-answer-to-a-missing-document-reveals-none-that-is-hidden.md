# The answer to a missing document reveals none that is hidden

- Status: accepted
- Date: 2026-12-23

## Context

A member of a household who only sees folders wonders why a letter isn't there, or where the file went that they put into the inbox. The administrator can look a document up ([Look up a document](../guide.md#look-up-a-document)), and is the one whom everybody asks. An answer in Files would save both the question.

The answer has a trap. The settings keep documents from people on purpose: by an excluded tag such as *Private*, by *Tags that a user may see*, or because each user gets only their own documents. The numbers of Paperless run on without gaps, so whoever may ask for a number could learn that a hidden document exists, which tag it has, or that it is new since yesterday.

## Options

1. The whole lookup of the administrator for every user: helpful, and it tells everyone of every document.
2. General advice alone, without a field for a document: it reveals nothing, and it doesn't find a copy that moved, which is the most common reason that somebody misses one.
3. A field for a document whose answer depends on what the user may know already, and is the same for everything else.

## Decision

Option 3. `lib/Service/MissingDocument.php` says more than *You have no copy of this document here* in two cases:

- **The user sees a copy,** their own or the one of the target user through a share: the answer is its place.
- **In per-user ownership, the user of Paperless whom the settings give the user owns the document,** or may view it when the settings share such documents: they see the document and its tags in Paperless anyway, so the answer names the reason. It doesn't name the tags to mirror, which only the settings know, or the error of a run, which may name other files.

Everything else has the same words: a document that Paperless doesn't have, one in its trash, one that waits and one that the settings hide. That holds for the target user too, who gets every document but the excluded ones, and for a user with *Tags that a user may see*, also for a document of their own. The lists of tags, users and groups are read before the document, whether it exists or not, and a failure for the document alone has the answer of one that doesn't exist, so neither an error nor the time tells more.

Only whoever sees the archive may ask, 10 times a minute, as each question may read Paperless with the token of the app.

## Consequences

Most households use one archive for all, where the answer finds copies and otherwise stays general. The advice above the field carries more weight there: when the next run comes, that a document waits in the inbox of Paperless, that a new title moves a copy, and that the settings decide what comes.

A tester who changes `MissingDocument` compares the answer for a hidden document with that for one that doesn't exist: `testAHiddenDocumentHasTheAnswerOfOneThatDoesNotExist` does it for each way to hide one. A new way to hide documents needs its line there.
