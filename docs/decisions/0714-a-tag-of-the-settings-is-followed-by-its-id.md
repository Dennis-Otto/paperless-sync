# A tag of the settings is followed by its ID, and a deleted one holds back what depended on it

- Status: accepted
- Date: 2026-12-22
- Amends [0038](0038-each-user-may-see-the-documents-with-their-tags.md): a renamed tag of *Tags that a user may see* goes on choosing the documents of its user, and while a tag of a line is missing, the documents of that user without another of their tags wait
- Amended by [0727](0727-every-name-of-paperless-follows-a-rename.md): *Tags for every import*, the tags of folders and of rules of Flow, the tags of Nextcloud and the users of Paperless follow a rename as well

## Context

Three settings name tags of Paperless that decide which documents an archive gets: *Additional excluded Paperless tags*, *Only mirror documents with these tags* and *Tags that a user may see*. People read and type names, while Paperless knows a tag by its ID and lets people rename it at any time. The app compared names alone, so each setting met a renamed tag in its own way: the export stopped for a tag to mirror, the archive of a user stayed as it was for one of their tags, and an excluded tag excluded nothing any more, without a word. A person who renames a tag expects that it goes on doing what it did.

A deleted tag is another matter. Paperless takes it from its documents, so nothing says any more which of them had it.

## Options

1. **Store IDs in the settings.** Exact, but `occ`, the provisioning API and Paperless Unified Search read and write names, and a name that Paperless doesn't have yet has no ID.
2. **Hold back whenever a name is missing.** Safe, but a rename stops things that could go on, and a typo that has stood in a setting for months would hold back documents after the update.
3. **Keep the ID beside the name.** The settings stay as they are, and the app remembers in a value of its own, `known_tags`, which tags each name stood for.

## Decision

Option 3 (`FollowedTags`), for the three settings alike:

- **A renamed tag is followed.** A run that finds the ID under another name writes that name into the setting, names it in its report and logs it. The names stay the contract with Paperless Unified Search, which so follows as well. When Paperless has another tag of the former name, the setting names both. A name with a comma can't stand in a setting: the tag then counts under its former name, and each report asks for another one.
- **A deleted tag, or one that the account no longer sees, holds back what depended on it,** with an error in every run until an administrator removes the name from the setting. For an excluded tag, the documents that no archive has a copy of wait, new ones too, while every copy stays up to date. When every document has a copy, the tag kept none out, and nothing waits. For a tag to mirror, the export stops, as before. For a tag of a user, their archive stays as it is, and in per-user ownership so do their documents without another of their tags. A new tag of the same name doesn't end this by itself, as no document has it yet.
- **A name that Paperless never had holds nothing back.** Each report names it.
- **The IDs belong to a connection.** With another URL or token, Paperless may have been installed anew and give an ID to another tag, so only the names count until a run or a save finds them again.

A save whose checklist reads the tags keeps their IDs at once, and every run does. So an installation needs no migration and no visit to the settings: its first run after the update learns the IDs. A tag that was renamed before that is a name that Paperless doesn't have, which the report now says.

*Tags for every import* and the tags of a rule of Flow stay names: a missing one is left out of an upload or created, and the report says so already.

## Consequences

A run may change three settings. It changes only the name of a renamed tag, on the value that is saved at that moment.

The run of one document follows and holds back in the same way, and the webhook answers `failed` with the reason for a document that waits.
