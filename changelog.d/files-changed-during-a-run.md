### Bug fixes

- A file of the inbox that someone replaces while a run works, such as a scanner that saves every scan as `scan.pdf`, stays in the inbox and goes to Paperless in the next run. Until now, a run that finished the import of the former content deleted the file with its new content, or moved it to the error folder.
- Several files of the inbox with the same content become one document: a run sends the first, and the others wait for the next run, which finds the document. Until now, Paperless-ngx 3.x imported each of them, and 2.x refused the others as duplicates.
- A failed import with a very long name, such as one of more than 70 Chinese characters, reaches the error folder with its `.error.txt`, and its user gets the notification. The name is cut where needed, and the `.error.txt` gives the whole name.
- With *Skip and report conflict*, an edit that someone saves in a copy while the run downloads the new content of its document stays, as one from before the run does.
- A Paperless that no longer answers holds a run up for one timeout of the inbox, not for one with each pending upload, and the status doesn't call such a run interrupted.
- The notification about runs that keep failing gives an error that the app explains in the language of the administrator.
- A switch of the settings that a script sends as the text `false` turns off, also the one that deletes copies for good. A tag named `0` can be an excluded tag.

### Performance

- Runs no longer write to the database for every document that Paperless ever deleted, or that waits in its trash without a copy in Nextcloud.
