### Features

- **Settings by what you want to do:** the page shows on one screen what the app does. The status stands at the top, below it only what needs your attention, and then eight groups, such as *Who gets the documents* or *Send files to Paperless*, each folded behind a line that says what it is set to. What few people need is in a fold of its group, each explanation is one or two sentences, and the guide has the rest. On a phone, the page has two screens instead of fifteen. Every setting keeps its name and its value.
- **From an error to its fix:** the errors of the last run say how many runs failed in a row, and a button leads to the setting that the error names. The name of a setting at the end of the address, such as `#included_tags`, opens the page there, also from the notification of a failing mirror.

- **How far a long run is:** while a run works, the status counts the files that it has written, moved or sent so far, such as *250 files so far* in the first evening of a large archive.

### Changes

- The report of a run stands below the status, folded with its first counts, and opens by itself after a dry-run. It tells the documents that wait for the next runs, as the batch was full, from those that the settings leave out: *15 skipped, 3900 wait for the next runs*.
- *Disconnect* is in the group of the connection, and *Write all copies again* in *Monitoring and maintenance*, away from the buttons of every day.
- An address of Paperless without `http://` or `https://`, such as `paperless:8000`, is refused with what is missing.

### Bug fixes

- The report of a run that stopped at once no longer says that no changes were required.
