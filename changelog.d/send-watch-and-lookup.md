### Features

- **Look up a document:** someone misses a document in Nextcloud? Enter its ID on the settings page, and it says where its copies are, what the next run does with it, or which setting keeps it out, one click away. A click on the ID of a document in the report of a run does the same. On the server, `occ paperless_sync:explain 123` says the same.
- **Monitoring from a shell:** `occ paperless_sync:status --health` tells by its exit code whether the mirror works, also when its runs have stopped although the last one ended well. The status and its JSON name the health and since when the runs fail. `occ paperless_sync:forget` has `--output=json`.
- **No document twice:** a file with the content of one that Paperless still imports waits until that import has ended, also when it comes later, from another folder or with *Send to Paperless*.

### Changes

- **Send to Paperless:** when Paperless doesn't say within a day what became of a sent file, the app looks for a document with its content, and the sender hears either way how it ended. A folder with too many files is refused at once, instead of after Nextcloud has listed all of them.
- **Settings page:** the lists of users and groups say when nobody matches what you type, and a refused folder name leads to its field.
