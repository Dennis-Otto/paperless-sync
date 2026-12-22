### Bug fixes

- The report counts the copies that a run moved to the deleted folder as *Moved to deleted folder*, on the settings page and in `occ paperless_sync:run`. *Moved to trash* read as if they were in the trash bin of Nextcloud, above all in French, Spanish and Chinese.
- The hint below the API token says that *Send to Paperless*, which is on for the administrators by default, needs the permission to add documents as well, not the inbox alone.
- French, Spanish, Dutch and German name the boxes and buttons of Paperless and of Nextcloud as these show them, such as *Vue* and *Vista* for the permission *View*, *Bearbeiten* for *Change*, the switches of a webhook in a workflow, and *Tâches d’arrière-plan* for the background jobs.
- Chinese no longer says that every import of the inbox gives its files the tags of a rule of Flow, and the Activity stream joins changes and files with Chinese commas.
- Many texts in Spanish, French, Dutch, Chinese and formal German read better: one form of address, one word for one thing, and in French no line that starts with a colon.
- When a run could not add one entry to the Activity stream, such as while the database was locked, those of its other imports appear all the same. No later run told of them.
- The connection checklist gives the reason why Nextcloud can't store the files of a user in the language of its reader, and `occ paperless_sync:create-account` in English, whatever the default language of Nextcloud is.
- `occ paperless_sync:create-account` tells a file that it can't read from an empty one and from one with more than a token, and says how to go on when the account exists in Paperless but its token could not be stored.
- Each change and each error in the output of `occ` stays on a line of its own, also when Paperless or Nextcloud put a line break into it.
