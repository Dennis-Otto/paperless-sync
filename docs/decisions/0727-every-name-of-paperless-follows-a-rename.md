# Every name of Paperless that the app goes by follows a rename

- Status: accepted
- Date: 2026-12-22
- Amends [0714](0714-a-tag-of-the-settings-is-followed-by-its-id.md), which left *Tags for every import* and the tags of a rule of Flow as names, [0024](0024-the-tags-of-paperless-as-tags-of-nextcloud-that-the-app-alone-changes.md): a renamed tag of Paperless keeps its tag of Nextcloud, and [0025](0025-each-user-gets-the-documents-they-own-through-one-account-of-the-app.md): a renamed user of Paperless keeps their archive

## Context

Since decision 0714, a tag of three settings that someone renames in Paperless goes on doing what it did. Other names were left:

- *Tags for every import*, a folder of the inbox with *Subfolders become tags* and a rule of Flow each name tags for new documents. After a rename, the next upload went without its tag, or *Create missing tags* made a second one of the former name.
- With *Show Paperless tags as Nextcloud tags*, the app made a new tag of Nextcloud for the new name and deleted the former one. Every copy changed, and a rule of Nextcloud that named the former tag named nothing any more.
- In per-user ownership, a user of Paperless finds their user of Nextcloud by the same ID or by a line of the table. After a rename, neither matched, and their documents went to the target user.

A correspondent, a document type and a storage path stand in the paths of the copies by their names, which is what the paths are for: a rename moves the copies. A custom field in the path template is named as well, but a run stops before a file moves when Paperless has no field of that name.

## Decision

The app keeps the ID of Paperless beside each of these names, in the config of the app, as decision 0714 does.

- **Tags for every import** are a fourth setting of `FollowedTags`: the run writes the new name into it. A deleted one holds nothing back, as it says nothing about the documents that Paperless has, and a new tag of its name takes its place.
- **A folder and a rule of Flow keep their names** (`UploadTags`). Both belong to people, and a scanner may write to the path of the folder; Flow keeps its rules itself. So the app keeps the tag that a name found, and the name goes on finding it. A tag that has the name now always goes first. A name that no upload used yet finds a renamed tag that a setting names.
- **The tag of Nextcloud is renamed** and stays the same tag. When someone else has a tag of the new name, or an administrator renamed the tag of the app in Nextcloud, theirs stays. A call of the webhook may rename no tag of Nextcloud, so the next run of cron does.
- **A user of Paperless with a new name keeps their user of Nextcloud** (`FollowedUsers`): the run writes the new name into the table, or adds a line where the same ID had been enough. When Nextcloud has another user with the new name, the rename may mean either, so nothing is guessed: the documents, the inbox and the files that the user sends wait, with an error in every run, until a line of the table names the user. A line that is there already always wins, and one that an administrator took out doesn't come back.
- **Another token or URL** may reach another Paperless, whose IDs mean something else, so the app forgets the IDs then.

## Consequences

An installation needs no migration: its first run after the update learns the IDs, and a rename from before it is a name that Paperless doesn't have, as before.

A run may change two more settings, *Tags for every import* and the table of the users. Paperless Unified Search reads the table as well, and so follows a renamed user too.
