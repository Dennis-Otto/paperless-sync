# Changelog

All notable changes to this project are documented in this file.

## Unreleased

## [1.15.1](https://github.com/Dennis-Otto/paperless-sync/compare/v1.15.0...v1.15.1) (2026-12-23)

### Changes

- **The first step of *Getting started* goes through at once:** it asks for the target user as well, without whom no connection could be saved. Until now, whoever followed it met the error that a target user is required.

### Bug fixes

- **A scan that doesn't come back is named:** in per-user ownership, the app gives an imported document to its user in Paperless. When the account of the app may not view it from then on, no run could ever bring its copy back, and the report only said that the import succeeded. Now the report says so, and what the account needs.
- **On a phone, the table of the users keeps to the window:** a long tag or a saved view in *Tags that a user may see* pushed its fields out of the page.

## [1.15.0](https://github.com/Dennis-Otto/paperless-sync/compare/v1.14.0...v1.15.0) (2026-12-23)

### Features

- **Everything for you, and a part for the accountant:** in *Tags that a user may see*, the row of a user takes a saved view of Paperless as well, beside tags or alone. That user gets the documents of the view, such as the bills of this year, in an archive of their own, which follows the view, while your archive stays complete. An excluded tag still keeps a document from everyone, an empty view takes nothing away, and a view that is deleted leaves this one archive as it is. The account of the app needs the permission *View* for Saved Views; [the guide](https://dennis-otto.github.io/paperless-sync/guide.html#a-saved-view-for-one-user) has the steps.
- **A dry-run says how much goes in all:** when the settings take more copies out of an archive than one run removes, such as after a new list of tags to mirror, an excluded tag or another choice of who gets the documents, the report says how many. Until now, it ended with the first hundred, and a list that empties an archive of thousands looked harmless.
- **A folder of the inbox sets a custom field:** once Paperless has a custom field *Project*, a scan in `Inbox/Project=House` arrives with *House* in it, with a choice, a number, an amount, a date or yes and no as well, beside the folders for tags, the document type and the correspondent. It works with *Subfolders become tags*, from the inbox and with *Send to Paperless*, on Paperless-ngx 2.19 and newer, and needs the permission *View* for Custom Fields. A folder with the name of a custom field was a tag until now.

### Bug fixes

- **A file that you sent to Paperless always ends:** when Paperless answers every question but the one for the import with an error, *Send to Paperless* tells you after a week that it could not learn how the import ended. Until now, the file stayed on its way for good, without a word.
- **The connection checklist names a share in your language:** a share with a Team, a conversation of Talk or a board of Deck stood there in English words, whatever the language of the administrator.

## [1.14.0](https://github.com/Dennis-Otto/paperless-sync/compare/v1.13.0...v1.14.0) (2026-12-23)

### Features

- **Mirror a saved view of Paperless:** choose one of your saved views in *Which documents come to Nextcloud*, and the archive holds exactly the documents that Paperless shows in it, by type, date, custom field or a search, and follows the view when you change it. Excluded tags, the inbox of Paperless and per-user ownership still win over it. The preview and a dry-run show what would come and go before you save. The account of the app needs the permission *View* for Saved Views, only for this setting, and the view shared with it; [the guide](https://dennis-otto.github.io/paperless-sync/guide.html#mirror-a-saved-view) has the steps for Paperless-ngx 2 and 3.
- **An empty view never empties the archive:** when the view shows nothing for once, such as while Paperless builds its search index anew, the copies stay, and the report says why. A new name of the view changes nothing, and a view that is deleted stops the runs before a file changes.
- **A folder of the inbox sets the document type or the correspondent:** a scan in `Inbox/Type=Invoice/Correspondent=Example GmbH` arrives in Paperless as an invoice of that correspondent, so a scanner with a folder for each button files its scans by itself. It works with *Subfolders become tags*, beside folders for tags, and in every language of the app, such as `Dokumenttyp=Rechnung`. A folder with such a name was a tag until now.
- **An address of Paperless copied from the browser works:** `/dashboard` and other pages of Paperless go from the address as you leave the field, with a word about it.

## [1.13.0](https://github.com/Dennis-Otto/paperless-sync/compare/v1.12.0...v1.13.0) (2026-12-23)

### Features

- **Is a document missing?** The note above the archive in Files now answers it for everyone who sees the archive: when the next run comes, that a document waits until someone files it in Paperless, and since when the updates stand still. With the number of a document, a link leads to its copy when it moved to another folder, and in per-user ownership its owner reads the reason, such as a tag that keeps it out. Of a document that isn't meant for them, people learn nothing, not even that it exists.
- **Where did my file go?** The note above the inbox says that a file leaves once Paperless has it, and links the archive, where its document comes back.
- **A renamed custom field stays in the path template:** when someone renames a custom field in Paperless that the archive path template names, the next run writes the new name into the template and says so, and no file moves. Until now, every run stopped with *Paperless has no custom field named …* until an administrator corrected the template.
- **Settings by what you want to do:** the page shows on one screen what the app does. The status stands at the top, below it only what needs your attention, and then eight groups, such as *Who gets the documents* or *Send files to Paperless*, each folded behind a line that says what it is set to. What few people need is in a fold of its group, each explanation is one or two sentences, and the guide has the rest. On a phone, the page has two screens instead of fifteen. Every setting keeps its name and its value.
- **From an error to its fix:** the errors of the last run say how many runs failed in a row, and a button leads to the setting that the error names. The name of a setting at the end of the address, such as `#included_tags`, opens the page there, also from the notification of a failing mirror.

- **How far a long run is:** while a run works, the status counts the files that it has written, moved or sent so far, such as *250 files so far* in the first evening of a large archive.

### Changes

- The report of a run stands below the status, folded with its first counts, and opens by itself after a dry-run. It tells the documents that wait for the next runs, as the batch was full, from those that the settings leave out: *15 skipped, 3900 wait for the next runs*.
- *Disconnect* is in the group of the connection, and *Write all copies again* in *Monitoring and maintenance*, away from the buttons of every day.
- An address of Paperless without `http://` or `https://`, such as `paperless:8000`, is refused with what is missing.

### Bug fixes

- The report of a run that stopped at once no longer says that no changes were required.

## [1.12.0](https://github.com/Dennis-Otto/paperless-sync/compare/v1.11.1...v1.12.0) (2026-12-23)

### Features

- **Look up a document:** someone misses a document in Nextcloud? Enter its ID on the settings page, and it says where its copies are, what the next run does with it, or which setting keeps it out, one click away. A click on the ID of a document in the report of a run does the same. On the server, `occ paperless_sync:explain 123` says the same.
- **Monitoring from a shell:** `occ paperless_sync:status --health` tells by its exit code whether the mirror works, also when its runs have stopped although the last one ended well. The status and its JSON name the health and since when the runs fail. `occ paperless_sync:forget` has `--output=json`.
- **No document twice:** a file with the content of one that Paperless still imports waits until that import has ended, also when it comes later, from another folder or with *Send to Paperless*.

### Changes

- **Send to Paperless:** when Paperless doesn't say within a day what became of a sent file, the app looks for a document with its content, and the sender hears either way how it ended. A folder with too many files is refused at once, instead of after Nextcloud has listed all of them.
- **Settings page:** the lists of users and groups say when nobody matches what you type, and a refused folder name leads to its field.
- **German:** the app calls the custom fields of Paperless *Zusatzfelder*, as Paperless itself does, in the settings, the messages, the documentation and the App Store.

## [1.11.1](https://github.com/Dennis-Otto/paperless-sync/compare/v1.11.0...v1.11.1) (2026-12-23)

### Changes

- **Tags in Nextcloud:** with *Show Paperless tags as Nextcloud tags*, a tag that you rename in Paperless, also in its case alone, is renamed in Nextcloud and stays the same tag on its files. The rules of Nextcloud that name it, such as those of Flow or of *File access control*, go on working, and the run no longer changes every copy.
- **Setup checks that lead to the fix:** in *Administration → Overview*, the check of a failed run names the error in full, up to 500 characters instead of 200, in your language when the app explains it, and links to the messages and their fixes. The warning about the background jobs of Nextcloud and the one that no run starts link to their part of the troubleshooting page.

### Bug fixes

- **The folders of the inbox stay:** with *Subfolders become tags*, a folder that you prepared, such as `Invoice` or `Letter`, no longer disappears once its last file is imported. The settings page now says which folders *Remove empty folders after moves and deletions* removes.
- **More names follow a rename in Paperless:** *Tags for every import*, the tags of the subfolders of the inbox and those of the rules of Flow go on reaching new documents after someone renames them in Paperless. The setting takes the new name, a folder and a rule keep theirs, and the report says so.
- **Per-user ownership:** a user whom you rename in Paperless keeps their archive in Nextcloud. The next run writes the new name into *Paperless users with another Nextcloud ID*. When Nextcloud has another user with that name, their documents stay where they are, and the report asks you to name the user.
- **Settings page:** the warning on top of the page that the last runs failed goes once a run has succeeded, instead of staying until you load the page again.
- The report counts the copies that a run moved to the deleted folder as *Moved to deleted folder*, on the settings page and in `occ paperless_sync:run`. *Moved to trash* read as if they were in the trash bin of Nextcloud, above all in French, Spanish and Chinese.
- The hint below the API token says that *Send to Paperless*, which is on for the administrators by default, needs the permission to add documents as well, not the inbox alone.
- French, Spanish, Dutch and German name the boxes and buttons of Paperless and of Nextcloud as these show them, such as *Vue* and *Vista* for the permission *View*, *Bearbeiten* for *Change*, the switches of a webhook in a workflow, and *Tâches d’arrière-plan* for the background jobs.
- Chinese no longer says that every import of the inbox gives its files the tags of a rule of Flow, and the Activity stream joins changes and files with Chinese commas.
- Many texts in Spanish, French, Dutch, Chinese and formal German read better: one form of address, one word for one thing, and in French no line that starts with a colon.
- When a run could not add one entry to the Activity stream, such as while the database was locked, those of its other imports appear all the same. No later run told of them.
- The connection checklist gives the reason why Nextcloud can't store the files of a user in the language of its reader, and `occ paperless_sync:create-account` in English, whatever the default language of Nextcloud is.
- `occ paperless_sync:create-account` tells a file that it can't read from an empty one and from one with more than a token, and says how to go on when the account exists in Paperless but its token could not be stored.
- Each change and each error in the output of `occ` stays on a line of its own, also when Paperless or Nextcloud put a line break into it.

## [1.11.0](https://github.com/Dennis-Otto/paperless-sync/compare/v1.10.16...v1.11.0) (2026-12-22)

### Features

- **Imported documents without an owner:** with the new setting *Owner of imported documents*, in *4 · Nextcloud inbox*, set to *No owner*, the documents that the app sends to Paperless no longer belong to the account of the app, so that everyone in Paperless who may view documents sees them. It covers the inbox, *Send to Paperless* and the rules of Flow, and never touches a document that Paperless had already or that someone else owns. The account of the app needs the permission **Change** for Documents, which *Test connection* checks. Until you choose it, everything stays as it was. The guide also shows how a workflow of Paperless does it for some documents only.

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
- **Errors in the overview:** *Administration → Overview* shows the error of the last run as it is written, as the settings page does.
- An inbox that Nextcloud can't read, such as one with the external storage of a scanner that is off in it, no longer stops the whole run: the report names it, and the archive and the inboxes of the other users go on.
- In per-user ownership, a Paperless that no longer answers holds a run up for a minute or two, not for a minute with each upload that waits for its owner. A document that may be another user's upload with the same content waits until Paperless answers for that upload.
- A run that takes longer than three intervals, such as the first one of a large archive, no longer makes the setup check and the health check for monitors say that the mirror has stopped while it works.
- In per-user ownership, the webhook answers a call for a document that waits for its owner with `"result": "waiting"`, and the settings page says so. Until now, it answered `404`, as if Paperless had no such document, after every upload of an inbox, and Paperless tried again three times.
- The list of the shares that show a user with tags more than their tags names a share with a personal Team by its ID, not by a blank.
- While Paperless doesn't list its tags, as for an account without the permission **View** for Tags, the files of the inbox that get no tag, such as those in the inbox folder itself, still go to Paperless. Until now, a file in a subfolder that needed its tag held them back as well.
- A tag that you rename in Paperless goes on doing what it did in *Additional excluded Paperless tags*, *Only mirror documents with these tags* and *Tags that a user may see*: the next run follows it, writes the new name into the setting, and says so in its report. Until now, a renamed excluded tag kept no document out any more, without a word, and the other two settings waited for you to correct the name. The app learns the tags with its first run after the update, so look once whether the settings mark a tag as *not in Paperless*.
- When an excluded tag is deleted in Paperless, the documents without a copy wait, and the report, the setup check and **Test connection** say why, until you remove the tag from the setting. The copies stay up to date meanwhile. The report also names an excluded tag that Paperless never had, such as a typo.
- In per-user ownership, while Paperless lacks a tag that a user may see, the documents of that user wait where they are, as their archive does.

### Performance

- A Paperless that is too slow for a thousand documents in one answer, such as on a small computer with a large archive, gets its lists asked for in smaller pages, so that a run gets past them. The lists of a large archive keep the status of their run alive.
- The index of the metadata next to a large archive takes less memory.
- In per-user ownership, a run compares the documents of the account of the app with the uploads of the last 30 days about a hundred times faster, which took minutes in every run with many of both.

## [1.10.16](https://github.com/Dennis-Otto/paperless-sync/compare/v1.10.15...v1.10.16) (2026-12-22)

### Bug fixes

- A file of the inbox that someone replaces while a run works, such as a scanner that saves every scan as `scan.pdf`, stays in the inbox and goes to Paperless in the next run. Until now, a run that finished the import of the former content deleted the file with its new content, or moved it to the error folder.
- Several files of the inbox with the same content become one document: a run sends the first, and the others wait for the next run, which finds the document. Until now, Paperless-ngx 3.x imported each of them, and 2.x refused the others as duplicates.
- A failed import with a very long name, such as one of more than 70 Chinese characters, reaches the error folder with its `.error.txt`, and its user gets the notification. The name is cut where needed, and the `.error.txt` gives the whole name.
- With *Skip and report conflict*, an edit that someone saves in a copy while the run downloads the new content of its document stays, as one from before the run does.
- A Paperless that no longer answers holds a run up for one timeout of the inbox, not for one with each pending upload, and the status doesn't call such a run interrupted.
- The notification about runs that keep failing gives an error that the app explains in the language of the administrator.
- A switch of the settings that a script sends as the text `false` turns off, also the one that deletes copies for good. A tag named `0` can be an excluded tag.
- **The app knows its copies again after an update from before 1.10:** when the target user had been typed in another case, such as `Dennis` for the user `dennis`, the update to 1.10 corrected the setting but not the states of the copies. The next run then wrote the whole archive again, with *Skip and report conflict* it reported every document as a conflict, and with an archive for each user it could remove copies that it had just written. This update brings the setting and the states together, also on an installation that has run since. Nothing needs to be done.
- ***Synchronize now* during a long run** no longer keeps a process of the background jobs busy, with a line in the log for each try: it tries again once a minute until the other run has ended.
- **`occ paperless_sync:status`** says how the last run ended also when Nextcloud fails to list the shares of the target user, and names that failure, in `tagSharesError` of the JSON output.
- **Tags that a user may see** keeps its rows when you type in one while a save runs. In browsers such as Chrome and Edge, a tag that you were typing as the answer came emptied the whole table without a word, and the next save lifted every limit, so that those users could get other documents again. Look at the table once: a row that you entered and that is missing needs to be entered again.
- A row of **Tags that a user may see** whose user Nextcloud doesn't know is marked as soon as you leave its field, as the target user is, and a save that the table refuses leads to the row that it names instead of always to the first one. The list of its users says who is disabled.
- **Remove these shares** asks first, as everyone whom a share reaches loses it, not only the users with tags.
- The settings page works better with the keyboard: after an action such as **Save**, the focus is on its button again instead of nowhere, and Enter that takes a word of an input method, as for Chinese, no longer adds a half-typed tag.
- The field *Paperless users with another Nextcloud ID* is as wide as the page, so that a line such as `jdoe = john.doe` fits.
- The buttons **Copy** of the webhook and of the health check copy also when Nextcloud runs on plain HTTP, as **Copy report** did already.
- The report, the settings and the messages in Files show names and reasons as they are: a file such as `Costs <2026> & more.pdf`, or a tag with such characters, no longer shows signs such as `&lt;` in its name or loses a part of it.
- The report no longer says that a run deletes a copy for good: the copy goes to the trash bin of its user in Nextcloud.
- The rule *Send to Paperless* in Flow asks for the tags of Paperless again after a failure, once you click into its field, and says in your language that Nextcloud could not be reached.

### Performance

- Runs no longer write to the database for every document that Paperless ever deleted, or that waits in its trash without a copy in Nextcloud.

## [1.10.15](https://github.com/Dennis-Otto/paperless-sync/compare/v1.10.14...v1.10.15) (2026-12-21)

### Bug fixes

- The metadata next to the archive keeps the notes of the documents on Paperless-ngx 3.6.2 and newer, which send them only to an account that may view notes: the setup of the account now grants **View** for Notes with the metadata, and the table of the permissions in the README names it. An account that you set up before, or by hand, needs it too: in Paperless, add **View** for Notes to the permissions of the account of the app under *Users & Groups*, and the next runs write the sidecars with their notes again.

## [1.10.14](https://github.com/Dennis-Otto/paperless-sync/compare/v1.10.13...v1.10.14) (2026-12-20)

### Bug fixes

- The settings page and the actions in Files read what Nextcloud gives them also on the coming Nextcloud 36, which hands the scripts of a page their initial state in a new form: the settings show the status of the last run and the stored settings, and Files knows whether you may send files to Paperless.

## [1.10.13](https://github.com/Dennis-Otto/paperless-sync/compare/v1.10.12...v1.10.13) (2026-12-01)

### Bug fixes

- In per-user ownership, a document of the account of the app that may come from one of your uploads, such as a part of a file that Paperless split by its barcodes, now waits until someone in Paperless gives it its owner, however long that takes. The note of an upload ends only after a scheduled run that held every such document, and a waiting document keeps waiting while it is in the trash of Paperless and once it comes back. So, in per-user ownership, the export now waits for the permission **View** for UI Settings with no end, and the notes stay while the export or scheduled synchronization is off. In 1.10.12, a waiting document could go to the target user once the note of its upload had ended without a run that kept it, or after it came back from the trash: look through the target user's archive for such a copy, and give it its owner in Paperless.

## [1.10.12](https://github.com/Dennis-Otto/paperless-sync/compare/v1.10.11...v1.10.12) (2026-11-30)

### Bug fixes

- In per-user ownership, the parts of a file that Paperless splits by its barcodes no longer get an owner from Paperless Sync. They stay with the account of the app, no archive gets them, and the report names them until someone in Paperless gives them their owner. A document of the account whose original name is that of one of your uploads of the last 30 days waits in the same way. While such a document waits, or an upload of the last 30 days may make one, the account of the app needs the permission **View** for UI Settings, or the export waits, as [the security page](https://dennis-otto.github.io/paperless-sync/security.html) says. Earlier versions could leave such a part to the target user: look through the target user's archive for parts of split uploads since 1.10.6 and give them their owner in Paperless.

## [1.10.11](https://github.com/Dennis-Otto/paperless-sync/compare/v1.10.10...v1.10.11) (2026-11-29)

### Bug fixes

- In per-user ownership, a part of a file that Paperless splits by its barcodes and then splits again, as when the page that starts the part carries a separator sheet and an ASN barcode, gets the owner of the split file once more, as up to 1.10.9: Paperless gives the documents of the parts of a part the original name of the split file, and the app now compares them with that name, however often Paperless splits a part, and no longer with the name of the part. The parts of a file named like the next part with a separator sheet of its own, which Paperless splits in turn, are no parts of the split file either: their documents go where the documents of the account go, to the target user, and the report of the user who uploaded the split file names each with the line "the document of … has another original name". Records of parts that 1.10.9 made before the update to 1.10.10 have no name of the split file, so their documents get their owner by the rules of 1.10.9 until those records end, at most 30 days after their upload; a part of such a record that Paperless splits again gets no owner from the split, goes where the documents of the account go, to the target user, and the report names it with the line "the document of … has another original name".

## [1.10.10](https://github.com/Dennis-Otto/paperless-sync/compare/v1.10.9...v1.10.10) (2026-11-29)

### Bug fixes

- In per-user ownership, a part of a file that Paperless splits by its barcodes now gets the owner of the split file only when Paperless gave its document the name of the split file as its original name, as Paperless does for every part. A single file of the account that is named like the next part and went up while Paperless split the file, such as one of another client of the account or of a user whom Nextcloud has deleted since, is no longer taken for a part: its document goes where the documents of the account go, to the target user, and the report of the user who uploaded the split file names it with the line "the document of … has another original name". The other parts get their owner as before.

## [1.10.9](https://github.com/Dennis-Otto/paperless-sync/compare/v1.10.8...v1.10.9) (2026-11-29)

### Bug fixes

- In per-user ownership, the parts of a file that Paperless splits by its barcodes now stay held, with no owner and named in the report, until the app stops following the upload, 30 days after it, once a run found that they can't be told apart from those of another upload of the same name: a later run no longer gives them an owner after the note of the other upload ended or its user was deleted. A task of the account of the same name that the app has no note of, such as a split or a failure of another client of the account, or of an upload from before the update, now holds the parts when it ran at the same time, and so does an upload that the app made in single ownership right before the switch to per-user ownership: Paperless Sync now keeps a note of every upload in single ownership too. An upload whose answer never came now counts a listed task of the same name as its own only when Paperless created it within a day of the upload. Give each held part its owner in Paperless, and the next run moves the copy into that user's archive; otherwise the parts go to the target user 30 days after the upload.

## [1.10.8](https://github.com/Dennis-Otto/paperless-sync/compare/v1.10.7...v1.10.8) (2026-11-29)

### Bug fixes

- In per-user ownership, the parts of a file that Paperless splits by its barcodes are now held, with no owner and named in the report, in more cases where another upload of the same name may have left parts among them: another user's upload of a file of the same name that got no answer within a day of the split, which Paperless may have split as well; another upload of the same name that ran at the same time and ended without a split and without a document, such as after a failure once Paperless had queued parts; and another upload whose task Paperless no longer lists, as after someone deleted it in Paperless or after an upgrade from Paperless-ngx 2.x to 3.x. Another user's file named like a part now also holds the parts when its name has a letter that an older Python of Paperless doesn't know, and the day around the split is measured by the clock of Nextcloud alone, so a clock of Paperless that is behind or ahead no longer moves it. Give each held part its owner in Paperless, and the next run moves the copy into that user's archive; otherwise the parts go to the target user 30 days after the upload, as before.
- Paperless Sync now sends the name of a file without its quotation marks, so that Paperless names the file after its whole name: a file such as `Angebot "Müller; Co".pdf` now goes up as `Angebot Müller; Co.pdf`, where Paperless took only a piece of the name before. A name without quotation marks reaches Paperless as before.

## [1.10.7](https://github.com/Dennis-Otto/paperless-sync/compare/v1.10.6...v1.10.7) (2026-11-29)

### Bug fixes

- In per-user ownership, the parts of a file that Paperless splits by its barcodes are now told apart from another user's file by the name that Paperless gave that file, also when Paperless cleans the name further than Paperless Sync does: a name with a no-break space, a soft hyphen or another character that Paperless drops, with an HTML entity such as `&amp;`, or with a word that Windows reserves, such as `aux.pdf`. Another user's file whose upload got no answer now holds the parts when Paperless may have named it like one of them, and only when it went up within a day of the split; such parts get no owner and are named in the report until someone gives them their owner in Paperless. Parts of split files that 1.10.5 or earlier left to the target user keep the account of Paperless Sync as their owner: give each of them its owner in Paperless, and the next run moves the copy into that user's archive.

## [1.10.6](https://github.com/Dennis-Otto/paperless-sync/compare/v1.10.5...v1.10.6) (2026-11-29)

### Bug fixes

- In per-user ownership, a file that Paperless splits by its barcodes now gets as its parts only what Paperless made of that file: another file that Paperless Sync uploaded at the same time, such as one of the target user named like a part, `scan_document_2.pdf`, stays with whoever uploaded it, and so do the later parts of another split file of the same name. When the app can't tell the parts apart, as after another user's file named like a part went up without an answer, it gives them no owner and names them in the report. A file that you moved back from the error folder, and whose second upload got no answer, now also gets its second document, which Paperless-ngx 3.x creates, as yours.
- In per-user ownership, a file that goes up again while Paperless still works on its first upload, because you moved it back from the error folder into the inbox or sent it again, no longer makes Paperless Sync lose track of the first upload: each upload now has a record of its own, so every document that Paperless creates from them gets you as its owner and comes into your archive.
- In per-user ownership, a file that Paperless splits by its barcodes into several documents now gives each of them you as its owner, and they come into your archive; the report of the run says that Paperless split the file. Until now, the documents of the parts went where the documents of the account of the app go. When the app can't tell the parts apart from those of another upload of the same name at the same time, it gives them no owner and names them in the report, so that someone in Paperless can give them theirs.

## [1.10.5](https://github.com/Dennis-Otto/paperless-sync/compare/v1.10.4...v1.10.5) (2026-11-24)

### Bug fixes

- In per-user ownership, a document that Paperless creates from your upload after the file has left the inbox, after its answer was lost, after a send that gave up, or more than a day late, now gets you as its owner and comes into your archive, and your report names it. Paperless Sync keeps a record of each upload until its document has its owner, for up to 30 days, and tells a lost upload by the number of its document instead of the time on the clocks of Nextcloud and Paperless. A file that you move back from the error folder after Paperless created its document ends as imported instead of becoming a second document. Meanwhile, the documents that belong to the account of the app stay where they are, and the report of the run says whose upload they wait for.

## [1.10.4](https://github.com/Dennis-Otto/paperless-sync/compare/v1.10.3...v1.10.4) (2026-11-23)

### Bug fixes

- On Paperless-ngx 2.x, which knows a document only by the MD5 of its original, a file of the inbox, a file sent with *Send to Paperless* and a file of a rule of Flow count as imported only when the original of the document that Paperless found has the same SHA-256. Paperless Sync downloads that original to compare. Otherwise the file goes up as a file of its own, and Paperless decides: Paperless-ngx 2.x refuses it as a duplicate, and a file of the inbox then goes to the error folder with the reason of Paperless instead of leaving the inbox.
- In per-user ownership, a file of the inbox, an upload that Paperless hasn't finished a day later, a file sent with *Send to Paperless* and a file of a rule of Flow count as imported, or as already in Paperless, only for a document that is their user's by its owner, or for their own upload whose answer never came, which Paperless added after the first upload of the file and which then gets their user of Paperless as its owner. A file whose content another user's document has now goes up as a file of its own: Paperless-ngx 3.x imports it, and 2.x refuses it as a duplicate, so a file of the inbox lands in the error folder, and the reason names the existing document by its number alone. A file that already waited for its next upload before this update goes up again.

## [1.10.3](https://github.com/Dennis-Otto/paperless-sync/compare/v1.10.2...v1.10.3) (2026-11-18)

### Bug fixes

- Every download and upload of a document works again with a Paperless at `http://`, as most run it in their own network. Since Paperless Sync 1.10.0, they asked for HTTP/2 without encryption, which some servers close without an answer, so the run reported `cURL error 52: Empty reply from server` for each document while every other request passed. The transfer of a document now keeps the settings of Nextcloud's HTTP client: HTTP/2 over `https://` where the server agrees, and HTTP/1.1 over `http://`.

## [1.10.2](https://github.com/Dennis-Otto/paperless-sync/compare/v1.10.1...v1.10.2) (2026-11-18)

### Bug fixes

- When Paperless refuses the host name under which Nextcloud reaches it, as Paperless-ngx 3.5 and newer do with `PAPERLESS_URL` set, *Test connection*, the status, the report and the notifications of a run now say so and what to do, in your language, instead of `No Paperless API answered at this URL (HTTP 400)` or the raw `400 Bad Request` of the HTTP client: add the host name of the Paperless URL to `PAPERLESS_ALLOWED_HOSTS` and restart Paperless, or use the host name of `PAPERLESS_URL`. The message names no host name, so you can share it when you ask for help. A file of the inbox or one sent with *Send to Paperless* waits for the next attempt instead of counting as refused for good.

## [1.10.1](https://github.com/Dennis-Otto/paperless-sync/compare/v1.10.0...v1.10.1) (2026-11-18)

### Bug fixes

- Your own Paperless-ngx 3.5 or newer with `PAPERLESS_URL` set answers only the host name of that URL, so Paperless Sync gets `400 Bad Request` when Nextcloud reaches it under another name, such as `http://paperless:8000`. The troubleshooting page now names this message and the fix: add the host name that Nextcloud uses to `PAPERLESS_ALLOWED_HOSTS`.
- The demo of `demo/compose.yaml` works with Paperless-ngx 3.5 and newer: Paperless also answers at `http://127.0.0.1`, the address of its port, where it turned away every request with `400 Bad Request`.

## [1.10.0](https://github.com/Dennis-Otto/paperless-sync/compare/v1.9.0...v1.10.0) (2026-11-13)

### Features

- **Links to Paperless work when Nextcloud reaches Paperless by a name of Docker or of your network.** The new optional setting *Address of Paperless in the browser* in *1 · Connection and ownership* holds the address that browsers open, such as `https://paperless.example.com`, while Nextcloud keeps sending its requests to the Paperless URL, such as `http://paperless:8000` in the network of Docker Compose. *Open in Paperless* and *Open Paperless* in Files, the notification of a file sent from Files, the entry of an import in the Activity app and the `url` of the metadata next to the archive take it; left empty, they take the Paperless URL as before. The next run writes the metadata once more with the new address.
- **A request that Paperless refuses during a run says what to do.** When Paperless refuses the API token, the account lacks a permission, a document went away during the run, Paperless or its proxy fails, or Nextcloud can't reach Paperless, can't resolve its name, waits too long or doesn't trust its certificate, the status and the report on the settings page explain in your language what happened and how to fix it, and the notification and the status API in English, instead of the bare English message of the HTTP client, which stays as a detail and in the log. The box of the errors links to the table *Messages and their fixes* of the troubleshooting page, which has a row for each of them. A Paperless without version 9 of its API is named in your language too.
- **A monitor reads the health of the mirror with a token that opens nothing else.** The new section *Health check for a monitor* on the settings page creates a token for Uptime Kuma, Home Assistant or any other monitor, shows it once beside the *Health check URL*, `/index.php/apps/paperless_sync/api/v1/health`, and revokes it again. The monitor sends it as `Authorization: Bearer <token>` and gets whether the mirror is healthy, its health, the state of the last run, the last success and the runs that failed in a row, without the error of a run and without an app password of an administrator, which opens every file and the administration of Nextcloud. A wrong token is refused and slowed down as for the webhook. The status API for administrators stays as it is; the guide shows the token in its examples for `curl`, Uptime Kuma and Home Assistant.
- **Write all copies again from the settings page.** A new button beside *Refresh* does what `occ paperless_sync:forget --all` does, for administrators without a shell, such as at a hoster of managed Nextcloud, and for the members of a group to which the page is delegated: after a question that says what it costs, the next runs download every document again, batch by batch, and write it in place of its copy. A copy that someone edited or that was damaged in Nextcloud gets the content of Paperless back, and keeps its path, its shares and its versions.

### Bug fixes

- **A deleted Nextcloud user leaves nothing behind.** When an administrator deletes a user in Nextcloud, Paperless Sync removes their line of **Tags that a user may see**, the lines of **Paperless users with another Nextcloud ID** that name them, and what the app kept of their archive, their inbox and the files that they sent to Paperless. Before, all of it stayed until someone saved the settings again, and a new account with the same ID got the documents of the old line. The documents of a Paperless user whose line named the deleted user now go by the usual rule, to the Nextcloud user with the same ID or else to the target user: give that Paperless user a new line or another owner in Paperless. When the deleted user is the target user, the administrators get a notification that every run fails until the settings name another target user.
- **The inbox no longer uploads a file a second time.** Before each upload, also the next attempt after a failed one, a run asks Paperless for a document with the content of the file, as *Send to Paperless* does, and ends the file as imported when Paperless has it, such as after an upload that Paperless received although its answer never came. A file that is renamed or moved inside the inbox, or whose folder is renamed, keeps its upload: a pending upload goes on at the new path, and a file kept after its import stays imported, so Paperless-ngx 3.x no longer gets a duplicate and 2.x no longer sends an imported file to the error folder. A file that Paperless refused still gets a new chance when it is renamed. In per-user ownership, a file with the same content as another user's document still goes up as a document of its own.
- **A failed inbox file never replaces another one in the error folder.** When the name is taken there, as when a scanner names every scan `scan.pdf` and two of them fail, the second one takes the next free number, `scan (2).pdf`, with its own `.error.txt`, whatever the conflict policy. Before, the default policy *Replace* deleted the earlier failed file, the only original of it, and overwrote its reason, and the policy *Skip* kept the second file in the inbox with a conflict.
- **A user of Nextcloud whose ID is all digits works like any other**, such as `1001` from LDAP. Before, every run with per-user ownership, with the documents that Paperless shares or with "Tags that a user may see" failed with an internal type error that named no setting as soon as such a user, also the target user, got documents or had a line, and the connection checklist warned that Nextcloud could not store their files. Now they get their documents, their inbox and their report as every other user does.
- **Tags that a user may see** now also finds a share of the archive with a Team that a user with tags is in, which shows them every document in it, as a share with a group does. A share with a conversation of Talk or a board of Deck, whose members Nextcloud doesn't name, is listed as one that may reach a user with tags: the connection checklist warns of it instead of passing, and the settings page and `occ paperless_sync:status` list it too. Without Talk, Deck or Teams, the check works as before.
- **A stored token that can no longer be decrypted no longer breaks Files.** After a restore or a move of Nextcloud with another `secret` in `config.php`, or with a damaged row of its credentials store, Files failed to load for every user, and the settings page that could take a new token failed too. Now such a token counts as none: Files, the settings page, the status API and the checks of *Administration → Overview* keep working, the settings say on top that the token has to be entered again, `occ paperless_sync:status` says so as well, also in its JSON output as `tokenUnreadable`, and the log has a warning. A webhook secret that can't be decrypted counts as none too, and a new one can be created. Files no longer reads and decrypts the token with every load, for every user: its menu and its note read the settings alone.
- The **Nextcloud target user ID** is saved as Nextcloud spells the account name, such as `dennis` when you type `Dennis`, as the users of the tables of the ownership and of the tags are. Before, another case reached the right folder, but the activity entries and the notifications of failed imports went to an ID that no user has, and the check of the shares for **Tags that a user may see** found none. The update stores a target user saved in another case as Nextcloud spells it, once. A save now also refuses a new target user that Nextcloud doesn't have, and keeps a saved one that is gone since, so that a schedule can always be paused.
- **A copy in the deleted folder no longer moves into a second one when its document shows up in the trash of Paperless.** A document that the missing scans had moved to `_Deleted/<day>/` and that then appeared in the trash of Paperless went to `_Deleted/<day>/_Deleted/<day>/…`. Now the copy stays where it is, and the run only marks the document as trashed.
- **The switches *Prefer Paperless archive versions* and *Skip Paperless inbox documents* explain themselves.** Each has a hint, which a screen reader reads with it, and a link to the guide: what an archive version is and what the originals bring instead, such as images or office documents and scans without a layer of text, and that the inbox there is that of Paperless, not the Nextcloud inbox, so a document with an inbox tag of Paperless waits until it is filed there.
- **A run of "Synchronize now" that the background jobs never start says so.** Before, the status said *Queued* for good, and the settings page kept asking for it, when the cron job of the system didn't run or Nextcloud lost the job. After 15 minutes, while no other run holds it back, the status says *Not started*, the bar of the buttons says so in the color of errors, with the last run of the background jobs of Nextcloud, so that you can check that they run, and the page stops asking. `occ paperless_sync:status` says the same.
- **A file sent to Paperless no longer stays pending for good when Paperless keeps refusing its new owner.** In per-user ownership, a refusal that repeats, such as 403 for an account that may no longer change the document or 400 for an owner that Paperless doesn't take, ends the import at once, and any other refusal a day after the upload: the document is in Paperless, so the sender hears that it is, with the reason why it keeps the owner that Paperless gave it, and may send the file again. A file of the inbox ends the same way, as imported, and the report of that run names the owner as an error once, instead of every run keeping the file in the inbox with the same error.
- **A sent file is no longer dropped as "deleted" when Nextcloud can't look it up for a moment.** When the lookup of a queued file fails while its user still exists, such as while a user backend like LDAP doesn't answer, the file waits for its next attempt, as after a failed upload, instead of ending with a notification that it was deleted, or, for a file of a rule of Flow, without reaching Paperless and without a word. A file that is gone, or whose sender's account was deleted, ends as before.
- **A file replaced in the inbox after its upload goes to Paperless with its new content.** When the import of a file failed, such as a damaged scan, and someone saved a repaired version under the same name before the next run, the run moved the repaired file to the error folder, next to the reason of the old content, and it never reached Paperless. Now it stays in the inbox, the report names the failure of the former content, and the next run uploads the new one.
- **A tag that Paperless lacks is no longer lost without a word when files go by *Send to Paperless* or a rule of Flow.** With *Create missing tags* off, such a file went to Paperless without the tag, and nobody learned of it. Now the sender, also the owner of the files of a rule, gets one notification, *Sent to Paperless without the tags …*, which names the tags and the files, and the Nextcloud log has a warning, as for the inbox.
- **A copy that a stopped run wrote is no longer a conflict forever.** With *Skip and report conflict*, a run that stopped between writing a new copy, or moving one, and saving its path, such as at a restart of the server, left a copy that every later run reported as `Nextcloud file conflict at …`, so the document was never updated or moved again. Now a file at the path of the document with the content of the app's copy, or with the content of the document by the checksum of Paperless, counts as the app's own when the copy that the app knows of is gone.
- **A copy that someone edited stays when its update failed before it began.** When Nextcloud refused to write the new content of a document into its copy, for a full quota, a locked file or a missing permission, the app still took the copy as its own, and a later run wrote the content of Paperless over an edit of it, also with *Skip and report conflict*. Such a copy now keeps its fingerprint, and the run reports the edit as a conflict and leaves the file.
- **A Paperless URL that redirects is named as such.** A URL that leads to a redirect, such as from `http://` to `https://` or from an old name to a new one, looked like a token that Paperless refused, and an upload through it reached Paperless without its file and failed after six attempts without a cause. Paperless Sync now follows no redirect: *Test connection*, a run and an upload say where the redirect leads and which URL to enter. A URL whose redirect the mirror followed so far has to be changed to that address.
- **The app names the databases that it supports.** The app info declares SQLite, MySQL or MariaDB, and PostgreSQL, so that Nextcloud and the App Store no longer offer it for Oracle, whose tables can't take the rows of the app.
- **A large document over a slow line is no longer cut off after three minutes.** The download of a document from Paperless and the upload of a file of the inbox stopped after 180 seconds, however much was still arriving, so a large scan over a slow uplink or a VPN failed in every run. Now a transfer goes on as long as it moves, and stops only after a minute below 1 KB a second, or after an hour. One that stops says so, with the document and the bytes that arrived, or with the file and its size, and the troubleshooting page explains it.
- **The icon of Paperless Sync matches the other icons of Nextcloud.** In the list of the administration settings, Paperless Sync showed its colored logo while every other section has a black icon, and the activity, its filter and the notifications showed the logo in color as well. They show the icon of the app as one black shape now, which turns white on the active entry and in the dark theme, as the icons of Nextcloud do. The colored logo stays on the page of the settings, in the README and on the website.
- **New documents reach the archive again on Nextcloud 33.0.11, 34.0.6, 35.0.3 and newer.** Since an update to one of these versions, every run ended with *Completed with errors* and `No permission to move …/.<name>.paperless-<hex>.part` for each document that wasn't in the archive yet, while the copies that were there stayed up to date ([#490](https://github.com/Dennis-Otto/paperless-sync/issues/490)). A new copy is still written into a hidden temporary file first and appears at its place only once it is complete, now in a way that these versions of Nextcloud allow, and a write that fails removes its temporary file again. Each failed run had left such a hidden file, which Files doesn't show, in the data folder of the target user: the first run after the update removes them from the archive and the error folder, once, and touches no other file. The [troubleshooting page](https://dennis-otto.github.io/paperless-sync/troubleshooting.html#hidden-part-files-in-the-archive) says how to remove them by hand elsewhere.

## [1.9.0](https://github.com/Dennis-Otto/paperless-sync/compare/v1.8.0...v1.9.0) (2026-11-10)

### Features

- The administrator can set for each user which tags of Paperless they may see, in the table *Tags that a user may see*: such a user gets every document with at least one of their tags in an archive of their own, whoever owns it, and no other document, also with *The target user, all of them*, while the target user and every user without a line keep seeing what they saw before. A document that gains or loses one of the tags reaches or leaves their archive with the next run or the webhook, and Paperless Unified Search reads the same table (#426). The settings page, the connection checklist and `occ paperless_sync:status` name a share of the archive that would still show such a user every document, and the page removes it with one click.

## [1.8.0](https://github.com/Dennis-Otto/paperless-sync/compare/v1.7.0...v1.8.0) (2026-11-09)

### Features

- **Paperless Sync speaks Dutch and formal German:** on a Nextcloud set to Nederlands (`nl`), the settings, their messages, the connection checklist, the notes in Files, *Send to Paperless*, the Activity stream and the notifications are in Dutch, in the words that Nextcloud and Paperless-ngx use there, such as *Bestanden*, *Archief* and *labels*. A new installation on such a Nextcloud proposes Dutch folders, such as `Documenten/Paperless`, `Archief` and `Mislukte imports`; an installation in use keeps the folders that it has. The App Store shows the summary and the description in Dutch. On a Nextcloud set to *Deutsch (Förmlich: Sie)* (`de_DE`), the app now addresses its readers with *Sie*: the settings page spoke with *du* before, and the e-mails of the Activity stream and the push notifications came in English. Its folders keep their German names, so no archive moves. The texts were drafted with the help of an AI and checked against the English and German ones; native speakers are welcome to improve them, as [Translate Paperless Sync](https://github.com/Dennis-Otto/paperless-sync/blob/main/docs/development.md#translate-paperless-sync) shows.

## [1.7.0](https://github.com/Dennis-Otto/paperless-sync/compare/v1.6.1...v1.7.0) (2026-11-08)

### Features

- **Each document can follow its storage path of Paperless:** turn on *Use the storage path of a document in Paperless* in *3 · Structured archive*, and a document with a storage path goes below the archive folder to the path of its template, as Paperless files it, with the marker `[P123]` and its extension; every other document follows the path template as before. A storage path whose template uses logic of Jinja, another filter, a variable that the path template doesn't know or a custom field that Paperless lacks keeps its documents with the path template, and the report of each run and dry-run, and the preview under the template, name it. So do they for a storage path that the account of the app can't see, by its ID, such as `#9`: share it with the account in Paperless. The preview and a dry-run take the switch before you save, and turning it on or off moves the copies as a new template does: each stays the same file, with its shares. The switch is off by default, so no file moves with the update. With it on, the setup of the account of the app grants View for Users and for Custom Fields as well, which the template of a storage path may use.
- **The path template knows the placeholders of Paperless's own file names:** a `PAPERLESS_FILENAME_FORMAT` or a storage path of Paperless works with fewer changes now. `{{ doc_pk }}` gives the ID in seven digits, such as `0000123`, `{{ original_name }}` the name of the uploaded file, as `{{ original_filename }}` does, and `{{ created_month_name_short }}`, `{{ added_year_short }}`, `{{ added_month_name }}` and `{{ added_month_name_short }}` the parts of the dates, with the names of the months in the language of Nextcloud. A custom field may be written as Paperless writes it, `{{ custom_fields|get_cf_value("Invoice number") }}`, and with a default for a document without a value, `{{ custom_fields|get_cf_value("Invoice number", "none") }}`; a button under the template inserts it. Another filter of Jinja, such as `{{ title|upper }}`, isn't saved, and the settings name it. Every template saved before gives the same paths as before, so no file moves.

### Bug fixes

- **A document with a new file version in Paperless-ngx 3.x gets the content and the file type of that version:** Paperless serves the newest version of a document, while the fields of the document still describe its first file. A born-digital PDF added to a scan, which has no archived version, failed its document in every run with *Paperless did not return archive_checksum*, and its copy kept the old content for good; a version of another type, such as a text for a scanned PDF, got the extension of the first file. Now the copy takes the newest version, its archived version or else its original, with the extension of that file, in the same file in Nextcloud, which keeps its ID, its shares and its versions. A document that you merge into another one as a version counts as missing, and its copy goes as the deletion safety says. Paperless-ngx 2.x works as before.

## [1.6.1](https://github.com/Dennis-Otto/paperless-sync/compare/v1.6.0...v1.6.1) (2026-11-08)

### Bug fixes

- **The Traditional Chinese of Paperless Sync uses the words of Taiwan for logs and admins, as Paperless Unified Search does:** the connection checklist asked to check the 日誌 of Paperless, the word of Simplified Chinese, and now says 事件記錄 for the logs of Paperless and 記錄檔 for that of its proxy, as Paperless-ngx and Nextcloud write them for Taiwan. Setting up the account of the app calls an Admin of Paperless 管理者, as Paperless-ngx does, and keeps 管理員 for the administrators of Nextcloud. The dash in *Configured — leave blank to keep it* and *Dry-run — nothing was changed* is the Chinese one, ——, in Traditional and in Simplified Chinese.

## [1.6.0](https://github.com/Dennis-Otto/paperless-sync/compare/v1.5.1...v1.6.0) (2026-11-07)

### Features

- **Paperless Sync speaks Traditional Chinese:** on a Nextcloud set to 正體中文（臺灣） (`zh_TW`), the settings, their messages, the connection checklist, the notes in Files, *Send to Paperless*, the Activity stream and the notifications are in Traditional Chinese, in the words that Nextcloud and Paperless-ngx use in Taiwan, such as 檔案, 封存 and 關聯方. A new installation on such a Nextcloud proposes Traditional Chinese folders, such as `文件/Paperless`, `封存` and `收件匣`; an installation in use keeps the folders that it has. The App Store shows the summary and the description in Traditional Chinese. The texts were drafted with the help of an AI and checked against the English ones; native speakers are welcome to improve them. Hong Kong (`zh_HK`) stays English for now.

### Bug fixes

- An installation in use on a Chinese Nextcloud that updates straight from a version before 1.4.0 keeps its English folders. Before, the update gave it the Chinese names of the new catalog, so that the next run would have started the archive again in other folders.

## [1.5.1](https://github.com/Dennis-Otto/paperless-sync/compare/v1.5.0...v1.5.1) (2026-11-05)

### Bug fixes

- **A worker that keeps running takes the settings saved since it started:** a worker of Nextcloud for *Synchronize now*, such as `occ background-job:worker 'OCA\PaperlessSync\Cron\ManualSyncJob'` in a service of systemd or a container of its own, ran every job with the settings of its start. One started before the app was configured failed every *Synchronize now* with `Paperless Sync is not completely configured.` until it was restarted, and one started earlier ran with an old token, URL or target user. Each job of the app now reads the settings as they are saved when it starts, the scheduled run, the run of a document for the webhook and the sending of files from Files as well. After the update, restart such a worker one time, so that it loads the new version; a worker started with `--once` needs nothing.

## [1.5.0](https://github.com/Dennis-Otto/paperless-sync/compare/v1.4.0...v1.5.0) (2026-11-03)

### Features

- **Paperless Sync speaks Simplified Chinese:** on a Nextcloud set to 简体中文 (`zh_CN`), the settings, their messages, the connection checklist, the notes in Files, *Send to Paperless*, the Activity stream and the notifications are in Chinese, in the words that Nextcloud and Paperless-ngx use in Chinese, such as 文件, 动态 and 往来方. A new installation on such a Nextcloud proposes Chinese folders, such as `文档/Paperless`, `归档` and `收件箱`; an installation in use keeps the folders that it has. The App Store shows the summary and the description in Chinese. The texts were drafted with the help of an AI and checked against the English ones; native speakers are welcome to improve them. Traditional Chinese (`zh_TW`, `zh_HK`) stays English for now.

## [1.4.0](https://github.com/Dennis-Otto/paperless-sync/compare/v1.3.1...v1.4.0) (2026-11-01)

### Features

- **Delegate the settings to a group:** an administrator can now give the settings of Paperless Sync to a group, under *Administration settings → Administration privileges* or with `occ admin-delegation:add`, so that the person who runs Paperless needs no full administrator account of Nextcloud. The members of the group can do all that the page offers, with their own password, and nothing else of the administration. That includes pointing the archive and the inbox at the files of any user and the app at any address of the network of the server, so delegate it only to people whom you trust with those.
- **Files says what the folders of Paperless Sync do:** a note above the list in the archive and below it says that the folder is a mirror of Paperless, when it was last updated, and that changes there don't reach Paperless, with a link to Paperless. In the inbox, it says when the files go to Paperless, with a link to the failed imports, and there it says that the reason of each failure is in the `.error.txt` next to the file. People who reach a folder through a share see it too. Each person can hide each kind of the note, and *What is this folder?* brings it back.
- **Each user can also get the documents that Paperless shares with them:** set *Who gets the documents* to *Each user, those they own or may view in Paperless*, and a bill that one person of your household owns and shares with the other, directly or through a group of Paperless, reaches both of them, each with a copy of their own in their own files. When Paperless no longer lets someone view a document, their copy moves to their trash bin with the next run, and the copies of the others stay. Each copy counts against the quota of its user, and the account of the app needs the permission *View* for Groups. The connection checklist shows who also gets how many documents of whom, and a dry run lists every change with its user.
- **French and Spanish:** the settings, their messages, the connection checklist, the report of a run, the notes in Files, the Activity stream and the notifications now speak French and Spanish to accounts set to these languages, and the listing in the App Store has a summary and a description in each. A new installation on a French or Spanish Nextcloud proposes folders in its language, such as `Archives` and `Boîte de réception`, or `Archivo` and `Bandeja de entrada`. An installation in use keeps the folders that it has. The texts were drafted with the help of an AI: native speakers are welcome to correct them, and [Translate Paperless Sync](https://dennis-otto.github.io/paperless-sync/development.html#translate-paperless-sync) shows how, and how to add a language.
- **Try it in a few minutes:** `docker compose -f demo/compose.yaml up` starts Nextcloud with Paperless Sync and a Paperless-ngx with a made-up household archive on your machine alone, connects them with a dry run first and then the first run, and prints where the archive is. It makes its own password, keeps every port on `127.0.0.1`, and runs on Linux and on Docker Desktop for Windows and macOS. The README and the website show it under *Try it*.
- **The inbox keeps videos, programs and archives out of Paperless:** a video, a program or an archive in the inbox of Paperless Sync, such as after a clean-up of a computer that moved a whole folder there, no longer goes to Paperless. The file stays where it is, and the report of each run names it as *Set aside*, on the settings page, in the status and on the command line, until you move or delete it. Every other file goes to Paperless as before, however many there are, and a file that Paperless already has keeps working as it did.

### Bug fixes

- **A folder name no longer changes after the first run:** an installation that was set up with `occ` and never saved its names got new folders, and a new archive, when an administrator changed the default language of Nextcloud. A run now stores the names that it uses.
- **A failed import no longer keeps a marker such as `[P999]` in its name:** whoever may write into the inbox could upload a broken file named `Scan [P999].pdf`. In the error folder, which others may only read, Paperless Unified Search then took it for the copy of document 999 and showed them its title and excerpt. The file now moves there as `Scan.pdf`, or as `Scan (2).pdf` when that name is taken, and its `.error.txt` says what it was called. A file that an earlier version moved there keeps its name, so look through the error folder once and rename a file with such a marker.
- **The note of the trash in the connection checklist says plainly what it means:** synchronization works, and only deletions in Paperless reach the deleted folder later, after the runs set in *Required consecutive missing scans*, because Paperless shows an account in its trash only its own documents and those without an owner. Making the account of the app the owner of the documents is optional and doesn't go together with per-user ownership. Before, the note read like a fault and told you to change the owners. The notice of a dry run about an empty trash no longer orders that change either.

### Performance

- **End-to-end tests:** the two required checks of a pull request finish sooner, and each new version of Nextcloud adds far less time to them: the health checks of the containers no longer take a good part of the processors from the tests, and the two jobs share their runs by what each run costs. The result of the tests doesn't change: every scenario and every check in the browser still runs.

## [1.3.1](https://github.com/Dennis-Otto/paperless-sync/compare/v1.3.0...v1.3.1) (2026-10-31)

### Bug fixes

- **The checks of the JavaScript are free of a known vulnerability:** ESLint, which only the checks run and no release of the app ships, now matches its globs with a minimatch that has the fix of the advisory GHSA-g3hv-75wg-m249, so OSV-Scanner and Findings pass on `main` again.

## [1.3.0](https://github.com/Dennis-Otto/paperless-sync/compare/v1.2.0...v1.3.0) (2026-10-25)

### Features

- **Getting started in the settings:** until the first run has succeeded, the settings of Paperless Sync open with *Getting started*, the five steps of the quick start in their safe order: connect to Paperless, which is done once no line of the connection checklist fails, choose who gets the documents, try a dry-run, turn on scheduled synchronization, and wait for the first run. Each step says whether it is done, next or still to do, from what Nextcloud stores, and its button leads to its place on the page; a screen reader hears when a step is done. After a dry-run, the last step estimates how long the first synchronization of your archive takes. Once the first run has succeeded, the list hides, and *Show getting started* brings it back. *Administration → Overview* no longer shows a green tick for an installation that was never set up: it says that Paperless Sync is installed but not set up yet, with a link to its settings, and the status API reports the health `unconfigured` for it.
- **The account of the app in one step:** *Create an account for the app in Paperless*, in the connection settings, takes the API token of a Paperless superuser once and creates the account of the app with it: no superuser, with exactly the permissions that your modules need and a random password that nobody learns. The settings are saved with the token of that account, and the connection checklist shows what is left to do. Your token is neither stored nor logged. `occ paperless_sync:create-account` does the same for scripted setups, and the README has the commands for `curl` for those who create the account themselves.

### Bug fixes

- **The keyboard focus in the settings:** a checkbox of the settings of Paperless Sync shows an outline when Tab moves the focus to it, in the light and the dark theme; before, nothing showed where the focus was. A control that Tab moves to no longer ends up hidden behind the bar of the buttons at the bottom of the window, also on a phone, where the bar takes several lines. The end-to-end tests now check the settings by keyboard alone and at the width of a phone, and the actions in Files and the form of the rule in Flow for accessibility, so that such a fault can't come back.

## [1.2.0](https://github.com/Dennis-Otto/paperless-sync/compare/v1.1.1...v1.2.0) (2026-10-23)

### Features

- **Help in German for a German Nextcloud:** the *Help* links of the settings and the links of the warnings of Paperless Sync in *Administration → Overview* open the German guide on the website when Nextcloud speaks German to you, and the English one in every other language. The German README and the German pages of the website show the app in German pictures, and the German README links to the German website, its FAQ and its troubleshooting.
- **Lighter previews in the App Store:** each screenshot of Paperless Sync in the Nextcloud App Store comes with a small thumbnail, which the list of the apps loads in place of the whole picture. Every release points both at its own version.
- **The errors of a run in the language of the administrator:** the status and the report on the settings page now show the errors that Paperless Sync explains in the language of the administrator who reads them, such as *Den Nextcloud-Benutzer paperless gibt es nicht.* or a full quota, also for a scheduled run, which has no reader when it fails. The log, `occ paperless_sync:run`, `occ paperless_sync:status` and the status API keep them in English, and the messages of Paperless and Nextcloud within an error stay as the run got them. The status of a run before the update still shows, in English, until the next run.

### Bug fixes

- **The report of a dry-run stays in view:** an answer of the status that the settings page asked for before a dry-run, such as the one after *Save*, could arrive after the report of the dry-run and show the report from before it again, such as *Dry-run, finished* in place of *Dry-run of unsaved settings, finished*. The page now shows only a status that is newer than what it shows, and keeps following a run that is queued or active.
- **Every deleted copy goes to the trash bin of its user:** a copy that a run deleted, such as one of a document with an excluded tag, one in the deleted folder after Paperless deleted its document for good, an inbox file after its import or an emptied folder, went to the trash bin of the target user only when the run set up the files of that user first. With per-user ownership, the copies that left the archive of any other user, such as for a new owner, were gone for good, and so was a deletion in a process that had set up the files of another user, such as of an administrator. Every run now changes the files of each user in that user's own files, so every deletion lands in *Deleted files* of its user, whoever or whatever starts the run. The switch of permanent deletion in *5 · Trash and deletion safety* is now called *Delete the Nextcloud copy after Paperless deletes the document for good*.

## [1.1.1](https://github.com/Dennis-Otto/paperless-sync/compare/v1.1.0...v1.1.1) (2026-10-19)

### Bug fixes

- **A document that Paperless still has keeps its copy, also when a scan left it out:** when one document was deleted in Paperless and another one added while a run read the pages of its list, the count of Paperless stayed the same, and a third document that still exists could be left out without a sign. That counted as a missing scan, and with *Required consecutive missing scans* at 1 its copy moved to the deleted folder, or was deleted with direct deletion. A run now asks Paperless for each document that a scan would count as missing: only when Paperless answers that it has no such document does the scan count; a document that Paperless still has keeps its copy and starts its count anew, and an error of Paperless counts nothing in that run and shows in the report. A run asks at most twice as many of these questions as *Maximum changes per module and run* allows, and none after the first error, so a run stays short also when many documents vanish at once.

## [1.1.0](https://github.com/Dennis-Otto/paperless-sync/compare/v1.0.0...v1.1.0) (2026-10-19)

### Fixed

- **Screen readers name the custom field button as it reads:** the button *custom_fields.…* under the path template now announces its visible text, with *Insert a custom field, then type its name* as its tooltip and description, so voice control finds it by what it shows.

### Features

- **Every user their own documents:** with *Who gets the documents* in *1 · Connection and ownership* set to *Each user, those they own in Paperless*, each user of Nextcloud gets the documents that their user of Paperless owns, in the same folders below the base folder of their own files: by the same ID, whatever its case, as single sign-on such as OpenID Connect gives them, or by the table *Paperless users with another Nextcloud ID*, and only for the members of a group if you choose one. The files of a user's inbox, and those they send with *Send to Paperless* or a rule of Flow, become theirs in Paperless and come back into their archive. The target user gets the documents without an owner and those of users of Paperless without a user of Nextcloud, so that none is lost; the documents of two users of Paperless for one user of Nextcloud stay where they are until each has a user of their own, and the connection checklist shows who gets which documents, with their numbers. When the owner of a document changes in Paperless, its copy moves to the archive of the new owner. Each user has their own batch, Activity entries and notifications, and the report and the status API count the changes of each user. The account of the app needs to see the documents of every user and to view the users of Paperless; the security design explains how. The default, the target user for all documents, keeps your archive as it is ([#84](https://github.com/Dennis-Otto/paperless-sync/issues/84)).

### Bug fixes

- **The real reason of a failed import on Paperless-ngx 2.x:** Paperless-ngx 2.x marks a failed import first without its reason, as `<traceback object at 0x…>`, and writes the reason a moment later. A run that checked the import in that moment moved the file to the error folder with the placeholder in its `.error.txt`, and a file sent from Files reported it in its notification. The app now waits for the reason, so the `.error.txt` and the notification say why Paperless didn't import the file.

## [1.0.0](https://github.com/Dennis-Otto/paperless-sync/compare/v0.4.0...v1.0.0) (2026-10-18)

### Features

- **Send to Paperless and Open in Paperless in Files:** the menu of a file or a folder in Files, and of a selection, has *Send to Paperless*: the file goes to Paperless with the tags of the inbox, those of its subfolders below a sent folder included, and stays where it is, and a notification tells you when Paperless has it, with a link to the new document, or why Paperless didn't import it. A file whose content Paperless has already isn't uploaded again, so Paperless-ngx 3.x makes no duplicate. The uploads use the API token of the app, so only the members of *Group that may send files* in *4 · Nextcloud inbox* get the action: the administrators, until you choose another group or none; the connection checklist then tests that the account of Paperless may add documents, as a warning while the inbox is off, so a mirror whose token may not upload keeps a clean checklist (empty the group to turn the action off). Files of a share whose owner allows viewing only can't be sent, because a copy in Paperless would be a download. *Open in Paperless* opens the document of every copy of the archive, by the marker such as `[P123]` in its name, for everyone who sees the file.
- **Send to Paperless in Flow:** administrators can make rules in *Administration → Flow* that send files to Paperless on their own, such as every PDF that a member of a group uploads, or every file of a folder that has the tag *To Paperless*: the file goes to Paperless with the tags for every import of the inbox and the tags of the rule, which the form of the rule suggests from Paperless, and stays where it is. The uploads use the API token of the app, so only administrators can make such rules; the files of the folder of the app, which a run writes, and copies of the archive stay out. A rule may send many files, so the owner of a file hears only of an import that Paperless refused or that failed.
- **Metadata next to the archive:** with *Write metadata next to the archive* in *3 · Structured archive*, every run writes what Paperless knows of each document into the hidden folder `.paperless` of the archive: `P123.json` with the title, the correspondent, the document type, the tags, the notes, the custom fields, the dates and the address in Paperless, and `index.csv` with a row for every document and the path of its copy, which LibreOffice Calc opens with a double-click and Excel with *Data* → *From Text/CSV*. So the archive describes itself also without Paperless, such as in a backup of Nextcloud or on the way to another system. A sidecar is written only when its content changes, at most as many in a run as its batch size allows; its row follows its copy into the deleted folder, and the sidecar goes with the copy under the rules of deletion safety. Everyone who can open the archive folder can read the notes and custom fields there, so check its shares first. It is off until you turn it on.
- **Tags in Nextcloud:** with *Show Paperless tags as Nextcloud tags* in *3 · Structured archive*, each copy carries the tags of its document as collaborative tags of Nextcloud, so that Files filters and searches the archive by them. They follow every change in Paperless, also of a document whose copy stays as it is, every user sees them, and only administrators can assign them; a tag that someone made in Nextcloud stays as it is, and the report names a tag of Paperless whose name such a tag has already.
- **Only mirror documents with these tags:** a new field in *3 · Structured archive* turns the archive into a mirror of a part of Paperless, such as only the documents tagged `Nextcloud`. A document needs at least one of the tags, whatever the case of its name; an excluded tag and the inbox of Paperless still leave a document out. A document that loses its last tag to mirror loses its copy in the next run, within the batch size, as one with an excluded tag does, and the preview under the path template and a dry-run show which documents a new list leaves out before you save it. Every tag to mirror must be a tag of Paperless: a typo or a tag renamed in Paperless stops the export before a file changes, and says which name is missing, instead of removing the copies of the documents that should stay. Empty, as it is by default, the archive mirrors every document as before.

### Changed

- **The first stable version, 1.0.0.** The app now does what it was built for: it mirrors Paperless-ngx into Nextcloud Files as an archive by correspondent, type and year that keeps the shares, comments and versions of its files and moves a copy into the deleted folder only when Paperless has confirmed its document gone, sends the files of an inbox folder, of the menu of Files and of Flow rules to Paperless, follows the changes of Paperless within seconds through its workflow webhook, and tells how each run went in the settings, in the Activity stream, in notifications, in the setup checks of Nextcloud, with `occ` and through its status API, documented for administrators from the installation to the troubleshooting. From now on, a release that asks more of your server, such as a newer Nextcloud, PHP or Paperless-ngx, or that changes the path template variables, the occ commands of the app or its status API in a way that breaks your archive, a script or a monitor, is a new major version, so that an update within 1.x never needs more than the update itself.

### Bug fixes

- **One Paperless for the whole run:** settings that you save while a run is busy, such as the connection to another Paperless, apply from the next run. Before, the rest of the run could reach the new Paperless and record its documents as those of the old one, or stop part-way. A run also reads the API token from Nextcloud's credentials store once, instead of twice for every request to Paperless.

## [0.4.0](https://github.com/Dennis-Otto/paperless-sync/compare/v0.3.0...v0.4.0) (2026-10-17)

### Features

- Files of the inbox can bring their tags to Paperless. With *Subfolders become tags*, a file in `Inbox/Taxes/2026` gets the tags *Taxes* and *2026*, as the consume folder of Paperless does with `PAPERLESS_CONSUMER_SUBDIRS_AS_TAGS`, and *Tags for every import* go with every file. A name finds the tag of Paperless whatever its case. A name that Paperless shows the account of the app no tag of is named once in the report of the run and in the Nextcloud log, and the file goes without it; with *Create missing tags*, the run creates the tag instead, without a match, so that Paperless assigns it to no other document, and without an owner, so that every account that may view tags sees it. The report names the tags of each file, a dry-run shows the tags that a run would create, and **Test connection** checks the permissions **View** and **Add** for Tags that the tags need. All of it is off until you turn it on.
- **Synchronize now** queues the run as a background job of Nextcloud and answers at once, so a reverse proxy no longer cuts off a long run and shows its own error page. The status says *Queued* until the background jobs start the run, within five minutes with the system cron or at once with `occ background-job:worker --once 'OCA\PaperlessSync\Cron\ManualSyncJob'`, and the page follows it and then says how it ended. Like a scheduled run, it keeps the previous content of an updated copy as a version. While a dry-run or another run is active, it waits for the next background jobs.
- **Command line:** `occ paperless_sync:run` runs a synchronization or, with `--dry-run`, lists its changes, in the shell and as long as it takes; `--batch-size=N` or `--unlimited` changes the batch size for this run, such as for the first import of a large archive. `occ paperless_sync:status` shows the status of the last run, and `occ paperless_sync:forget <ID>…` or `--all` makes the next runs download documents again and write each in place of its copy. Every command prints text or, with `--output=json`, JSON, and tells by its exit code how it ended: 0 completed, 1 with errors of single documents, 2 failed, 3 another run is active.
- A run that ended without saying how, because PHP stopped it, such as on a restart of the server, shows as *Interrupted* instead of *Running* forever, once its lock is gone and it gave no sign of life for 15 minutes. A run that takes longer than Nextcloud keeps its lock, an hour by default, writes a sign of life every minute, so no scheduled run or *Synchronize now* starts beside it.
- The settings offer the users of Nextcloud for the target user, and the tags of Paperless for the excluded tags and the tags for every import, so that you pick them instead of typing them. A user ID that Nextcloud doesn't know is marked as soon as you leave the field, a disabled account says *disabled*, and a tag that Paperless doesn't have is marked *not in Paperless*, so a typo shows before a run instead of as documents that are exported anyway or imports without their tag. A tag that Paperless doesn't have yet can still be typed, ended with Enter or a comma. The tags come from Paperless with the saved URL and token, which stays on the server.
- The report of a run reads in your language instead of a block of English codes: every change has a colored badge of its kind, such as *Export*, *Trash* or *Refused*, with its document, its file and what happens to it; the errors come first, then the notices, such as an incomplete scan of Paperless; a filter above the list shows the changes of one kind. Only the counts of changes that happened show, and a sentence such as *11 unchanged, 1 skipped* the rest; a dry-run says *Dry-run — nothing was changed* in its heading. When you are the target user, a click on the path of a file opens its folder in Files, and **Copy report** copies the report, with its lines in English, for a bug report.
- **Changes within seconds:** a workflow of Paperless can call the webhook of the app when it adds or changes a document, and the copy of that document is exported, moved or removed within seconds instead of with the next scheduled run, by the same rules as a run. Section 6 of the settings creates its secret, which only Paperless needs, shows the webhook URL and the last call, and lists the steps in Paperless; calls without the secret are refused and slowed down by Nextcloud.

## [0.3.0](https://github.com/Dennis-Otto/paperless-sync/compare/v0.2.0...v0.3.0) (2026-10-17)

### Features

- While you type a path template, the settings show where the five newest documents of Paperless would go, a moment after you stop and before you save, with the fallback names and the switches of the page and a note for a document that a run would skip. Buttons under the field put a variable in at the cursor, the field shows the template in a font for code, and an invalid template says why while you type.
- **Run dry-run** tries the changes of the form before you save them, and its report says *Dry-run of unsaved settings*; nothing is saved. It keeps the saved connection to Paperless and the saved target user, which only a save tests and confirms with your password, and asks you to save first when they changed.
- New path template variables, with the names that Paperless-ngx uses for its own file names: `{{ asn }}`, `{{ page_count }}`, `{{ owner_username }}`, `{{ tag_list }}`, `{{ created_day }}`, `{{ created_month_name }}`, in the language of Nextcloud, `{{ created_year_short }}`, `{{ added_month }}`, `{{ added_day }}`, and `{{ custom_fields.<name> }}` for the value of a custom field, with the label of the choice of a select field. The app reads the users and the custom fields of Paperless only for a template that uses them, and a custom field that Paperless doesn't have stops the run before a file moves.
- **Test connection** in the settings checks every Paperless permission that the enabled modules need, without saving, and lists the result below the connection settings: whether Paperless answers at the URL, in which version, and takes the token, how many documents the account sees, whether it may view the trash, the correspondents, document types, storage paths and tags for the export, whether it owns the documents that it sees, which the trash of Paperless shows it only then, whether it may add documents and view the tasks that import them for the inbox, and whether the target user may create files in the base folder. Every check that fails says what to grant or fix, such as the permission **View** for Tags under *Users & Groups* in Paperless, a certificate that Nextcloud doesn't trust, or a URL that answers with the login page of a proxy. Saving runs the same checks: it refuses settings with which no run can work, and saves a permission that only one module lacks with the checklist, so that you can grant it afterwards. Before, saving tested only the list of documents and said *Connection successful*, so a token without the permission for the tags passed, and every scheduled run failed afterwards with `HTTP 403`.
- The checklist and a dry-run explain that Paperless lists in its trash only the documents that the account of the app owns and those without an owner: a dry-run says `TRASH EMPTY` when documents go missing while the trash lists none, because such documents of other owners reach the deleted folder only after the missing scans. The README lists the exact permissions that the account needs, including **View** for Paperless Tasks for the inbox, without which an uploaded file stayed in the inbox for good, and **View** for UI Settings for the checklist.
- The **Activity** stream of the target user shows what Paperless Sync did, also in a scheduled run: one entry for each run that changed something, such as *Paperless Sync added or updated 6 documents and moved 1 document to _Gelöscht: a.pdf, b.pdf, c.pdf, d.pdf, e.pdf and 2 more*, with links to the first five files, and one entry for each file of the inbox that Paperless imported, with a link to its new document in Paperless, failed to import, with the reason and a link to the file in the error folder, or refused. The filter **Paperless Sync** of the Activity app shows them alone, and the activity settings can send them by mail or as a notification. Before, a run by hand left no entry, and a scheduled run left only entries of a *remote account* that didn't name Paperless. A dry-run and a run without changes add no entry.
- A new installation proposes the names of its folders and the fallback names for missing metadata in the default language of Nextcloud: `Documents/Paperless`, `Archive`, `Inbox`, `Failed imports`, `_Deleted`, `_No correspondent`, `_No document type`, `_No date` and `Untitled` in English and in every language without a translation yet, and the German names as before on a German Nextcloud, also one set to a regional variant such as `de_DE`. Before, every Nextcloud got the German names, such as `Dokumente/Paperless/Archiv`, in the files of its users. An installation that an earlier version set up keeps the German names with the update, also those that it never saved, so no folder moves; the README lists both sets under *Folder names*.
- **Notifications of a failing mirror:** when three runs in a row fail or complete with errors, or the first of them ended a day ago, every administrator gets one notification with the error and a link to the settings, and the next successful run removes it. The group `admin` gets it unless `occ config:app:set paperless_sync notification_group` names another. The target user gets a notification for each file of the inbox that Paperless could not import or refused. A dry-run notifies nobody.
- **Setup checks:** *Administration → Overview* and `occ setupchecks` show whether the mirror works, with an error when the last run failed and a warning when it completed with errors or no run succeeded for three intervals, and warn when scheduled runs are on but Nextcloud's background jobs don't run with cron. The settings page shows the same warnings on top.
- **Status API for monitors:** administrators, and monitors such as Uptime Kuma or Home Assistant with an app password, read the health of the mirror, the last run and its error at `/ocs/v2.php/apps/paperless_sync/api/v1/status`.

### Bug fixes

- The settings say in German what is wrong with a setting when Nextcloud is set to German: a Paperless URL that is no URL, a number outside its limits, an invalid path template, a target user that Nextcloud doesn't know or a base folder in which the user may not create files, another run that is still active, a run before the setup is complete, and a test of the connection that failed. Before, these messages were English on a German page, also half English in the connection checklist. A message about a setting names it by its label on the page and moves the focus to it.
- The setting *Required consecutive missing scans* is called *Erforderliche aufeinanderfolgende Läufe ohne das Dokument* in German. Before, it was called *Fehlläufe*, failed runs, which it doesn't count.
- The times on the settings page, of the last run and the next one, follow the locale that you chose in the personal settings of Nextcloud, not the language of the browser.
- A copy whose document went to the trash of Paperless moves into the folder of the day of the deletion in the time zone of the target user, or of Nextcloud. Before, a document trashed in Germany shortly after midnight landed in the folder of the day before, the day in UTC.
- The example of the excluded tags is German on a German page.

### Performance

- Every run asks Paperless only for the fields of the documents that it needs, without the OCR text, the notes and the permissions of each document. Before, every run, every 5 minutes by default, received the whole text of the whole archive: about 4 MB for 1,000 documents with 4 KB of text each. The live path preview of the settings asks for the same fields, so it shows the paths that a run computes.
- A run asks Paperless for the checksum of a changed document once for each revision. Before, documents that waited for a later run because the batch was full asked again in every run: after a change of 50 titles with a batch of 5, 275 requests, each of which makes Paperless read the files of the document, instead of 50.
- A run over an archive without changes no longer writes to the database: it reads the state of all exported documents at once and writes only what changes. Before, a run with 10,000 unchanged documents ran 30,000 statements, every 5 minutes.
- The settings and the status of the app are lazy app configuration: Nextcloud loads them when the app needs them, not with every request of every user. The update converts the stored values.

## [0.2.0](https://github.com/Dennis-Otto/paperless-sync/compare/v0.1.10...v0.2.0) (2026-10-14)

### Security

- A run that can't reach Paperless, because Paperless is down or its name or certificate fails, no longer writes the Paperless API token into the Nextcloud log. Before, the log received the token in plain text with the trace of the error, with every failed run by hand or by the schedule, and so did everyone who reads the log or receives a copy of it. **Every earlier version is affected: create a new API token in Paperless, enter it in the settings, and delete the old Nextcloud logs and their copies, such as in backups or log collectors.**
- The API token goes only to the Paperless URL that it was saved with, so another URL needs the token again. Before, saving without a token sent the stored token to the new URL to test the connection, so whoever could save the settings, with the session of an administrator for example, could receive it at a server of their own. The settings page asks for the token as soon as the URL changes. A URL changed past the settings page, with `occ` or Nextcloud's provisioning API, doesn't get the token either: synchronization pauses until the token is entered again. The update keeps the stored token for the URL that is configured.
- Saving the settings and disconnecting Paperless ask for the password of the administrator, as Nextcloud does for its own sensitive settings, unless it was confirmed in the last 30 minutes.
- A Paperless at an address of your network, such as `http://paperless:8000` in Docker or `http://192.168.1.20:8000`, works with the new setting **Paperless runs in my local network**, which allows such an address only for the requests of Paperless Sync to the saved Paperless URL. Before, saving failed with `Host "paperless" violates local access rules`, and the only way out was the switch `allow_local_remote_servers`, which turns off Nextcloud's protection against server-side request forgery for every app and every user. Saving and a run by hand now say what to do instead, also for a name that only the hosts file of the server knows, and the settings page moves the focus to the setting. While the setting is off, a download that Paperless redirects to an address of your network is refused, also when Nextcloud's `dns_pinning` is turned off. **If you turned that switch on for this app, turn the setting on and save, then turn the switch off again: `occ config:system:delete allow_local_remote_servers`.**

### Features

- The settings page shows how the last run ended at every visit, also a scheduled run that nobody watched: its state, in red when it failed or had errors, when it finished, the last successful run, the next scheduled run, the errors of the run in a box of their own, and its report. While a run is active, the page follows it until it ends.
- The Nextcloud log has a warning, with the ID and the path of the document, when an error of a document first occurs or changes. An error that comes back in every run is logged once.

### Bug fixes

- On Paperless-ngx 3.x, the `.error.txt` of a failed import of the inbox has the reason of Paperless again, such as a file type that it doesn't take, and the ID of the Paperless task. Before, it said only *Paperless import failed*: Paperless-ngx 3.x answers in version 10 of its API by default, whose shape the app didn't read.
- A file of the inbox whose task Paperless cancelled, or has not finished a day after the upload, no longer waits in the inbox for good. A cancelled task, `REVOKED` in the task list of Paperless, moves the file to the error folder with that reason. A day after the upload, a file whose content Paperless has, found by its checksum, counts as imported. A task that Paperless still lists as pending or started moves the file to the error folder, with a note that the document may still appear, because Paperless-ngx 3.x would import a second upload as a duplicate. A task that Paperless no longer lists, as after a restart of its queue, sends the file up again after 15 minutes, with an error in the report and a warning in the Nextcloud log.
- Every request asks for version 9 of the Paperless API, so that a new default of Paperless can't change the answers that the app reads. The settings page names the Paperless that the last run reached, such as *The last run reached Paperless-ngx 3.3.0 through version 9 of its API.*, and the report names the document that a successful import created, such as `IMPORT SUCCESS: Dokumente/Paperless/Eingang/police.pdf -> P456`. **Paperless Sync now needs Paperless-ngx 2.16 or newer, the first version with version 9 of the API; with an older Paperless, saving and every run say so.**
- A new content of a document, such as a new archive version after Paperless processed it again, updates its file in Nextcloud in place, so the file keeps its shares and public links, comments, tags and favorites, and in a scheduled run its previous content becomes a version of the file. Before, the app deleted the file and wrote a new one with a new file ID: shares and public links of the file broke, its comments, tags and favorites were lost, the old copy filled the trash bin of the target user, and the desktop and mobile clients downloaded it as a new file. A document whose content and path change moves first and is updated at its new path.
- A document that Paperless restores from its trash, or lists again after it was missing, keeps the copy that the trash behavior *Keep archive file in place* left in place, without a download. Before, the run downloaded it and wrote it again.
- With the conflict policy *Skip and report conflict*, the app updates its own copies: a document whose content changed while its path stayed the same, or which came back after it was missing, is no longer reported as a conflict in every run while its copy stays outdated. A file that someone else put at the path, and a copy that someone changed in Nextcloud, also one whose document gets a new path, are still left alone and reported as a conflict.
- You can pause scheduled synchronization while Paperless is down, its token revoked or the target user disabled: uncheck **Enable scheduled synchronization** and save. Saving tests the connection only when the schedule is on or a new token is entered, and says so when it didn't. Before, every save had to pass the test, so the only ways to stop a schedule that failed every few minutes were **Disconnect**, which deleted every setting, and `occ`.
- **Disconnect** deletes the API token and turns off scheduled synchronization and **Paperless runs in my local network**, and keeps the other settings, also your deletion policy, as its question says. Before, it deleted every setting while the page went on showing the old values.
- The settings page always shows what Nextcloud stored, also after a save or a disconnect, such as the URL without a slash at its end, and says when the form has changes that aren't saved, also changes that you make while a save is in progress. **Run dry-run** and **Synchronize now** use the saved settings, so **Synchronize now** waits until you save, and the browser asks before you leave the page with unsaved changes. Before, a run could apply settings that the page didn't show.
- Results and errors appear next to the buttons, which stay at the bottom of the window, and an error takes the focus. Before, they appeared below the long form, out of view. The page no longer shows the HTML of a proxy, such as its *504 Gateway Time-out* during a long run: while the status shows the run, it says that the run continues and follows it there. A lost connection and an expired session are explained in your language, a run with errors says how many, and a failed refresh of the status no longer replaces the result of the run.
- The save button says **Save** when saving doesn't test the connection, with the schedule off and no new token, and **Test connection and save** when it does. An error that names a setting, such as **Enable scheduled synchronization** after a failed test, scrolls that setting into view, where the buttons at the bottom of the window no longer hide it. The hint to turn off the schedule is in German for German administrators. When neither a run nor the status answers, the status no longer shows the run as running for good, and the message asks you to refresh it.
- The questions before a run and before **Disconnect**, and the other messages of the settings page itself, are in German for German administrators.
- A dry-run no longer pushes back the next scheduled run: the interval counts from the last real run, also one started with **Synchronize now**. Before, a dry-run at 10:00 with an interval of an hour moved the next run to 11:00. Only a dry-run that is still running holds the next run back, until it ends.
- The interval is at least 5 minutes, as a hint below it explains: Nextcloud starts background jobs every 5 minutes at most. Before, the settings accepted 1 to 4 minutes, which acted as 5. An interval below 5 minutes that you saved before acts as 5 minutes, as it did, and the settings show it as such.
- **Disconnect** sits at the right end of the bar of buttons, away from **Synchronize now**, and every checkbox sits next to the first line of its label. Before, the styles of Nextcloud put **Disconnect** right after **Synchronize now** and pushed every checkbox below its label. The titles of the sections no longer wrap next to their description, and each section links to its part of the guide.
- The settings of deletion say in plain words what they do: turn on permanent deletion only after a few runs with deletion off looked right, and *Also delete copies of documents that disappeared without passing the Paperless trash*, which replaces *Also allow deletion when the app never observed the Paperless trash state*.
- On Paperless-ngx 2.x, a change of the title, tags, correspondent or type of a document moves its file to the new path, as on Paperless-ngx 3, instead of downloading the document again and replacing the file. Before, the app only recognized the SHA-256 checksums of Paperless-ngx 3, so on 2.x every such change gave the file a new ID in Nextcloud, which lost its shares, comments and favorites, left the old copy in the trash bin and made the desktop and mobile clients download it again. The app now keeps the SHA-256 and the MD5 of every download. For a file that an earlier version exported, the first such change reads the file in Nextcloud once to add its MD5, instead of downloading the document again, also when its move waits for a later run because the batch is full or the quota is reached.
- A large document no longer ends the run with a fatal error of PHP's `memory_limit`. Before, the app read every download into memory to compute its checksum, so a document larger than the free memory stopped the run before it saved its state, the status stayed *running*, and every following run died on the same document. Downloads now go from a temporary file to Nextcloud in chunks.
- The report of a run with more than 100 lines lists its errors, deletions, removals of excluded copies and moves to the deleted folder first and says how many lines it leaves out. Before, it dropped every line after the hundredth without a word, so that a dry-run with many files in the inbox could hide the deletions that the run would make.
- A run that fails no longer counts as the last completed run; the status shows its end as *Last finished*.
- A run no longer counts a document as missing when Paperless answered a page of its list incompletely, such as an empty page from a proxy, or when documents were added or deleted while the run read the pages. The report says `SCAN INCOMPLETE`, the Nextcloud log has a warning, and the next complete scan carries on. Before, a document that still existed in Paperless could move to the deleted folder, or be deleted when direct deletion is on.
- A document that Paperless lists again starts its count of missing scans anew, also when its export fails or waits for the next run, so that only scans in a row count.
- Every export that a run tries counts against the batch size, also one that fails, and a document whose export failed waits behind the others. Before, a run that couldn't write, against a full quota or a read-only storage for example, downloaded every pending document again in every run and failed on each one. Failed exports don't take the places of moves of trashed or missing documents, and a move or deletion that fails takes its place in the batch too.
- Exports respect the quota of the target user. Nextcloud applies no quota to the temporary file of a write, so before, an export could fill the quota beyond its limit. When the quota is full, or the archive is read-only or its storage unavailable, a run stops exporting and moving at the first failure and reports `EXPORT STOPPED`; the other documents follow in the next run. A file name that Nextcloud refuses concerns only its document.
- A run exports the most recently added documents first, also a newly scanned letter with an old date, so that it doesn't wait behind a backlog such as the first export of a large archive.
- A run fails, before it changes anything in the archive, when Paperless answers its list of tags, correspondents, document types or storage paths incompletely. Before, a document with an excluded tag could be exported when the tag was missing from a short page.
- The report keeps the lines `SCAN INCOMPLETE` and `EXPORT STOPPED` also after a hundred other lines.
- With the conflict policy *Skip and report conflict*, a file in the way is reported before the document is downloaded, and a dry-run reports the conflict too. Before, the run downloaded the document in vain.
- A `$` in a title or a name stays in the path of the file: "Refund $100 from Shop" no longer becomes "Refund 0 from Shop", and "Tarif $0 Basis" no longer takes in a piece of the template. A title that contains a variable, such as `{{ correspondent }}`, stays as it is too.
- Documents with a long title or name in Cyrillic, Chinese, emoji or another script of several bytes per character reach Nextcloud again. Names are shortened to the bytes that Nextcloud accepts, with room for the temporary name of a write. Before, such a document failed in every run.
- A long title, correspondent or original file name no longer cuts the marker `[P123]` and the extension off a file name. Before, two such documents could get the same path, and with *Replace synchronized file* the second one replaced the file of the first. Now only the free text is shortened, the longest first, and a template that leaves out the marker or the extension gets them added at the end of the file name.
- The path template accepts variables without spaces, such as `{{id}}` for `{{ id }}`, and the message about an unknown variable names it as `{{ owner }}`.
- Control characters beyond ASCII and invalid bytes become `_` in names too, and names of Windows devices such as `COM0`, `LPT¹` or `CONIN$` get a leading `_` as well.
- The next run moves the files whose names these fixes change once to their corrected path. Two documents that shared one file are downloaded again instead, so that each gets its own content back.

## [0.1.10](https://github.com/Dennis-Otto/paperless-sync/compare/v0.1.9...v0.1.10) (2026-10-08)

### Bug fixes

- Files of the Nextcloud inbox reach Paperless also when Nextcloud can't tell their size beforehand, as for files on object storage such as S3. Before, the upload had no `Content-Length`, Paperless refused it with `No file was submitted.`, and the app uploaded every file of the inbox again in every run.
- A file that Paperless refuses, such as one of an unsupported type, an empty one or one too large for a proxy in front of Paperless, stays in the inbox and is skipped until it changes. The report of the run and the Nextcloud log name the reason of Paperless once. Before, the app uploaded the file again in every run.
- When Paperless can't be reached or fails with a server error, a run uploads no further files of the inbox, and the file is tried again after 15 minutes, then after twice as long each time, at most once a day. Before, every run uploaded every file of the inbox again.

## [0.1.9](https://github.com/Dennis-Otto/paperless-sync/compare/v0.1.8...v0.1.9) (2026-10-08)

### Bug fixes

- The report of a run by hand lists every file that the run wrote, moved or deleted and every import, as the report of a dry-run does. Before, it counted the changes but said "No file changes were required." below the counts.
- The status in the settings names the state of the last run in the language of the user, such as "Completed" or "Abgeschlossen". Before, it showed an internal name such as `completed` or `never-run`, also in German.

## [0.1.8](https://github.com/Dennis-Otto/paperless-sync/compare/v0.1.7...v0.1.8) (2026-10-08)

### Bug fixes

- The list of file changes in the report of a run can be scrolled with the keyboard and shows the focus, so that the long report of a large archive is readable without a mouse; screen readers name it "File changes of the run".

## [0.1.7](https://github.com/Dennis-Otto/paperless-sync/compare/v0.1.6...v0.1.7) (2026-10-07)

### Bug fixes

- The copy of a document that disappeared from Paperless now moves to the deleted folder after the confirmation runs also when a run reaches its batch size first: it waits for the next run. Before, it stayed where it was for good.
- *Moved to trash* and *Deleted* in the summary of a run count only copies that were really moved or deleted, no longer documents whose copy was already gone.
- A copy of a missing document that cannot be moved or deleted is reported as an error of that document, and the run carries on with the others. Before, the whole run failed.
- A document in the Paperless trash whose copy is already gone no longer counts as *Moved to trash* in every run, and the path recorded for its copy no longer grows by one more deleted folder and date in each run.
- A document in the Paperless trash that was never exported no longer causes an error in every run.
- With the trash behavior *Keep archive file in place*, a dry run no longer reports and counts a move to the trash that the real run doesn't make.

## 0.1.6 - 2026-10-07

### Fixed

- Saving, resetting, running and refreshing the administration settings no longer fails with empty request URLs when Nextcloud renders the settings page before it has loaded the app (the same cause as [paperless-unified-search#25](https://github.com/Dennis-Otto/paperless-unified-search/issues/25)). The app now declares its routes as attributes on the controllers, which Nextcloud 29 and later register for every enabled app.

<!-- Release notes generated using configuration in .github/release.yml at f579d34122588298decbbd1ad82ca996e0b00a26 -->

### What's Changed
### Fixes
* fix: register the routes as attributes by @Dennis-Otto in https://github.com/Dennis-Otto/paperless-sync/pull/34
### Other changes
* ci: look after issues with the issue assistant by @Dennis-Otto in https://github.com/Dennis-Otto/paperless-sync/pull/33


**Full Changelog**: https://github.com/Dennis-Otto/paperless-sync/compare/v0.1.5...v0.1.6

## 0.1.5 - 2026-10-05

<!-- Release notes generated using configuration in .github/release.yml at 0215bf94461794ed1f345e856d14bb1946cbd5cf -->

### What's Changed
### Dependencies
* chore(deps): Bump anchore/sbom-action from 0.24.2 to 0.24.3 in the actions-routine group by @dependabot[bot] in https://github.com/Dennis-Otto/paperless-sync/pull/30
* chore(deps): Bump nextcloud from 33.0.9-apache to 33.0.9-apache in /tests/e2e by @dependabot[bot] in https://github.com/Dennis-Otto/paperless-sync/pull/31


**Full Changelog**: https://github.com/Dennis-Otto/paperless-sync/compare/v0.1.4...v0.1.5

## 0.1.4 - 2026-10-05

<!-- Release notes generated using configuration in .github/release.yml at 603966a71d3d95695c17c4b8e589444bab7f9fd8 -->

### What's Changed
### Dependencies
* chore(deps-dev): Bump vimeo/psalm from 6.18.1 to 6.19.1 in the composer-routine group by @dependabot[bot] in https://github.com/Dennis-Otto/paperless-sync/pull/28


**Full Changelog**: https://github.com/Dennis-Otto/paperless-sync/compare/v0.1.3...v0.1.4

## 0.1.3 - 2026-09-28

<!-- Release notes generated using configuration in .github/release.yml at 2f7471bc9b6964221eefe90c1b076351081b9b6b -->

### What's Changed
### Dependencies
* chore(deps-dev): Bump vimeo/psalm from 6.17.2 to 6.18.1 in the composer-routine group by @dependabot[bot] in https://github.com/Dennis-Otto/paperless-sync/pull/23
* chore(deps): Bump the actions-routine group with 3 updates by @dependabot[bot] in https://github.com/Dennis-Otto/paperless-sync/pull/24
* chore(deps): Bump nextcloud from 33.0.9-apache to 33.0.9-apache in /tests/e2e by @dependabot[bot] in https://github.com/Dennis-Otto/paperless-sync/pull/26


**Full Changelog**: https://github.com/Dennis-Otto/paperless-sync/compare/v0.1.2...v0.1.3

## 0.1.2 - 2026-09-21

<!-- Release notes generated using configuration in .github/release.yml at eb19bcabfbee4d333095f5cee134a20c2d3ee84c -->

### What's Changed
### Dependencies
* chore(deps-dev): Bump vimeo/psalm from 6.17.0 to 6.17.2 in the composer-routine group by @dependabot[bot] in https://github.com/Dennis-Otto/paperless-sync/pull/20
* chore(deps): Bump the actions-routine group with 3 updates by @dependabot[bot] in https://github.com/Dennis-Otto/paperless-sync/pull/21
### Other changes
* ci: pin Dependabot auto-merge to the inspected commit by @Dennis-Otto in https://github.com/Dennis-Otto/paperless-sync/pull/19


**Full Changelog**: https://github.com/Dennis-Otto/paperless-sync/compare/v0.1.1...v0.1.2

## 0.1.1 - 2026-09-19

- Publish checked, signed Nextcloud maintenance releases automatically after merged Dependabot updates.
- Generate categorized release notes, with an optional maintainer introduction for manual releases.
- Require successful PR and main checks on the exact release commit, without cancelling other CI runs.
- Resume interrupted GitHub and App Store publication without duplicate versions or replacing public assets.

- Publish the configured app version unchanged for the first GitHub release.
- Move release commits before reproducible packaging while keeping commit and tag publication atomic.
- Pin checkout, PHP setup, and Gitleaks actions to immutable Node 24-compatible revisions.
- Verify DCO sign-offs, translations, dependencies, app metadata, and production-package boundaries automatically.
- Validate unsigned and signed release archives and exclude development-only files from packages.
- Add reproducible Docker end-to-end coverage for Nextcloud 33 and 34 with a deterministic Paperless API mock.
- Exercise dry-run, export, metadata moves, exclusions, trash, guarded deletion, inbox success and failure, pruning, permissions, and background-job registration.
- Expand contribution, security, testing, release, and manual acceptance documentation.
- Protect `main` behind required CI, E2E, secret-scan, linear-history, and pull-request rules, including release version commits.
- Add weekly grouped Dependabot updates with protected automatic squash merges for patch and minor changes while keeping major updates subject to maintainer approval.
- Add CodeQL analysis and continuous SPDX SBOM generation.
- Publish detached signatures, SBOMs, and public Sigstore provenance with releases.
- Document project governance, conduct, and support.

<!-- Release notes generated using configuration in .github/release.yml at 5ce005ddfe9a014e551056f4192fc986de9862ca -->

### What's Changed
### Dependencies
* chore(deps): Bump nextcloud from 33.0.8-apache to 33.0.8-apache in /tests/e2e by @dependabot[bot] in https://github.com/Dennis-Otto/paperless-sync/pull/12
* chore(deps-dev): Bump the composer-routine group with 2 updates by @dependabot[bot] in https://github.com/Dennis-Otto/paperless-sync/pull/14
* chore(deps): Bump the actions-routine group with 3 updates by @dependabot[bot] in https://github.com/Dennis-Otto/paperless-sync/pull/15
* chore(deps): Bump nextcloud from 33.0.8-apache to 33.0.9-apache in /tests/e2e in the containers-routine group by @dependabot[bot] in https://github.com/Dennis-Otto/paperless-sync/pull/16
* chore(deps): Bump python from 3.14-alpine to 3.14-alpine in /tests/e2e by @dependabot[bot] in https://github.com/Dennis-Otto/paperless-sync/pull/13
### Other changes
* ci: automate protected dependency releases and recover publication by @Dennis-Otto in https://github.com/Dennis-Otto/paperless-sync/pull/17


**Full Changelog**: https://github.com/Dennis-Otto/paperless-sync/compare/v0.1.0...v0.1.1

## 0.1.0 - 2026-08-26

- Add configurable one-way Paperless archive synchronization using Nextcloud's native filesystem API.
- Add optional Nextcloud inbox import with Paperless task tracking and error handling.
- Add metadata-aware moves, configurable path templates, Paperless trash mirroring, optional permanent deletion, and empty-folder cleanup.
- Add dry-run support, synchronization status, safe defaults, persistent database state, and native background jobs.
- Add automated testing, secret scanning, semantic versioning, signed packaging, and App Store release workflows.
