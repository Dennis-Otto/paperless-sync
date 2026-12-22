### Bug fixes

- On a storage that ignores upper and lower case, such as an SMB share or many a NAS, a correspondent, a document type or a title that changes in its case alone, such as ACME to Acme, renames the copies and their folder. Until now, each such copy went to the trash bin with its shares, or was a conflict for good, and pruning could remove a folder with copies in it.
- A path of the archive that changes in the Unicode form of its letters alone, such as é in the way of macOS, keeps its copy, on every storage. Until now, the copy went to the trash bin, and a new copy with such a name failed with `Could not move`.
- A folder that looks empty in Nextcloud but still holds files that Nextcloud doesn't know, such as ones saved over SMB, is no longer removed as an empty folder.
- Paperless gets a file of the inbox or of *Send to Paperless* only whole: one that a scanner still writes, or whose storage breaks off in the middle, waits for the next attempt. Until now, the part went up, and the file left the inbox as imported.
- In per-user ownership, a file whose upload Paperless answered with a missing permission, too many requests or a redirect goes up again after 15 minutes. Until now, it waited for a day, and the documents of the account of the app waited with it for everyone.
- A file sent again after a lost answer, whose document Paperless has but doesn't give its owner, ends as imported, with the reason. Until now, the sender heard of a failed import, and a file of the inbox stayed there for good.
- The next run into the same folder removes the hidden temporary file of a run that a restart of the server stopped in the middle of a write.
- With *Skip and report conflict*, a file that someone saves at the path of a new copy, while the run writes that copy, stays.
- A Paperless that hangs holds the job of the files sent from Files up once, not once for each upload that waits.
- One broken character in *Paperless users with another Nextcloud ID*, as only `occ` can store it, no longer empties the whole table.
- The report gives a failed upload, and a failed request for one document of the webhook, with the cause, the way out and in the language of its reader, as every other failure.

### Performance

- A Paperless that is too slow for a thousand documents in one answer, such as on a small computer with a large archive, gets its lists asked for in smaller pages, so that a run gets past them. The lists of a large archive keep the status of their run alive.
- The index of the metadata next to a large archive takes less memory.
