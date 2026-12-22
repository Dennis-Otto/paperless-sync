### Bug fixes

- An inbox that Nextcloud can't read, such as one with the external storage of a scanner that is off in it, no longer stops the whole run: the report names it, and the archive and the inboxes of the other users go on.
- In per-user ownership, a Paperless that no longer answers holds a run up for a minute or two, not for a minute with each upload that waits for its owner. A document that may be another user's upload with the same content waits until Paperless answers for that upload.
- A run that takes longer than three intervals, such as the first one of a large archive, no longer makes the setup check and the health check for monitors say that the mirror has stopped while it works.
- In per-user ownership, the webhook answers a call for a document that waits for its owner with `"result": "waiting"`, and the settings page says so. Until now, it answered `404`, as if Paperless had no such document, after every upload of an inbox, and Paperless tried again three times.
- The list of the shares that show a user with tags more than their tags names a share with a personal Team by its ID, not by a blank.

### Performance

- In per-user ownership, a run compares the documents of the account of the app with the uploads of the last 30 days about a hundred times faster, which took minutes in every run with many of both.
