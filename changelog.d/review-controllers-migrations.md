### Bug fixes

- **The app knows its copies again after an update from before 1.10:** when the target user had been typed in another case, such as `Dennis` for the user `dennis`, the update to 1.10 corrected the setting but not the states of the copies. The next run then wrote the whole archive again, with *Skip and report conflict* it reported every document as a conflict, and with an archive for each user it could remove copies that it had just written. This update brings the setting and the states together, also on an installation that has run since. Nothing needs to be done.
- ***Synchronize now* during a long run** no longer keeps a process of the background jobs busy, with a line in the log for each try: it tries again once a minute until the other run has ended.
- **`occ paperless_sync:status`** says how the last run ended also when Nextcloud fails to list the shares of the target user, and names that failure, in `tagSharesError` of the JSON output.
