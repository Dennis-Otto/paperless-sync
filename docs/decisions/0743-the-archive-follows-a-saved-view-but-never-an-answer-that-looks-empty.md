# The archive follows a saved view, but never an answer that looks empty

- Status: accepted
- Date: 2026-12-23
- Amends [0727](0727-every-name-of-paperless-follows-a-rename.md): a saved view is followed by its ID as well, and [0736](0736-the-answer-to-a-missing-document-reveals-none-that-is-hidden.md): the view is one more way to hide a document

## Context

Excluded tags and tags to mirror choose the documents of the archive. They can't say *contracts that still run*, *the bills of this year* or *what my accountant needs*, as those are types, dates and custom fields. In Paperless, people have such selections already, as saved views, and keep them current there.

Paperless has no request for the documents of a view. Its page turns the numbered rules of the view into filters of the list of documents, and so must the app. Three answers of Paperless are dangerous for an archive that removes what a view doesn't show, all with HTTP 200:

- Paperless ignores a filter that it doesn't know, and an ID that is no number, and lists every document. The contract tests show it on Paperless-ngx 2.x and 3.x, and that it ignores `is_in_inbox=1`, which its own page sends.
- A search asks the index, not the database. While Paperless builds the index anew, or after it replaced a damaged one with an empty one, a search lists nothing or only the documents since then, and says so nowhere.
- A view whose tag was deleted shows nothing, or everything but that tag.

## Options

What the view decides:

1. **The archive itself:** a view beside the tags to mirror, and one copy of each document. Every rule that exists stays one rule: ownership, excluded tags, deletion safety, the lookup and *Is a document missing?*
2. **A second folder beside the archive,** for each view. A document has several copies then, with several states, moves and deletions, and each such folder is a second place that shares what an excluded tag, an owner or a tag of a user hides in the first.
3. **A view for each user,** as *Tags that a user may see* does with tags.

What to do with a document that the view doesn't show:

1. Remove its copy, as for a tag. An index that is built anew empties the archive.
2. Count it over several runs, as a document that vanished ([0004](0004-delete-only-what-is-confirmed.md)). An index of a large archive takes longer than any count that people would accept for a document that they took out of a view.
3. Remove its copy once it is sure that the answer is that of the view, and keep it otherwise.

## Decision

**The view decides the archive** (option 1), one view for each archive. It serves most of those who ask: their archive holds what they chose, once, in folders that they share as before. A second folder doubles the storage and the ways in which a document can reach the wrong people, for something that a share of a folder or *Tags that a user may see* mostly gives already. It stays possible later: the view is a filter of an archive, not a property of its files.

**A user may have a view as well** (option 3), as one more name in their line of *Tags that a user may see*, `robin = Robin, view:3`. Such a user has an archive, a state and a report of their own already ([0038](0038-each-user-may-see-the-documents-with-their-tags.md)), so the complete archive of the target user and a part of it for an accountant cost no second archive of one user. `UserViews` reads the views of the lines, and the rules of this record hold for each: the archive decides first, and a copy goes only when the answer is sure. One thing differs: a view that the run can't follow holds the archives of the users who have it, as a tag that Paperless lacks does, and not the whole run, so that a view that someone deletes never stops the archive of everyone else.

The ID stands between the tags, not in a setting of its own, as [Paperless Unified Search](https://github.com/Dennis-Otto/paperless-unified-search) reads the same lines: a user without a line there meets every document. The search shows a user with a view exactly the documents that a run has noted as copies of theirs in `paperless_sync_export` ([its decision 0646](https://github.com/Dennis-Otto/paperless-unified-search/blob/main/docs/decisions/0646-show-a-user-with-a-saved-view-the-copies-that-paperless-sync-gave-them.md)), so it needs no rule of Paperless. A version of it from before takes `view:3` for a tag that no document has, and shows less than the user may see, never more.

**The view only takes away.** It is the last question of `ExportFilter`, after the inbox, the excluded tags and the tags to mirror, so nobody gets a document through a view that another setting hides, and per-user ownership gives everyone only theirs.

**`SavedViewQuery` knows every rule of Paperless-ngx 2.16 to 3.6 or refuses the view.** An unknown rule, a value that isn't one of its kind and *More like this*, a ranking that changes with each new document, stop the run before a copy changes, and so do a view that is gone and an object of its rules that Paperless doesn't list. The contract tests ask both lines of Paperless for the filter of every rule.

**A copy goes only when the answer is sure** (option 3), which `MirroredView::staying()` decides:

- A view that shows no document at all removes none. An empty view is seldom what somebody wants an archive to be, and for the one copy that stays too long, an excluded tag takes it away at once.
- An incomplete list removes none.
- For a view that searches, the run asks the index for the documents that would leave, by the time at which they were added, which every document has. One that the index doesn't hold stays.

**The setting is the ID.** The app keeps the name beside it, for the messages. After a change of the token or the URL, the ID counts only with the same name, until an administrator saves the settings again: another Paperless has another view with that ID, and its documents would replace the archive.

## Consequences

The account of the app needs the permission View for Saved Views, only while a view is chosen, and has to see the view: Paperless-ngx 2.x shows a view to its owner alone, 3.x also to whomever it is shared with.

Whoever may change the view in Paperless changes the archive, also for those with whom it is shared, and what a user with that view sees. The guide says so.

A new rule in a newer Paperless stops the runs of a view that uses it until the app knows it. The contract tests compare the rules that they ask for with those of the app, and Renovate brings each new Paperless to them.
