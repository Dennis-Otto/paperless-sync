### Bug fixes

- **Tags that a user may see** keeps its rows when you type in one while a save runs. In browsers such as Chrome and Edge, a tag that you were typing as the answer came emptied the whole table without a word, and the next save lifted every limit, so that those users could get other documents again. Look at the table once: a row that you entered and that is missing needs to be entered again.
- A row of **Tags that a user may see** whose user Nextcloud doesn't know is marked as soon as you leave its field, as the target user is, and a save that the table refuses leads to the row that it names instead of always to the first one. The list of its users says who is disabled.
- **Remove these shares** asks first, as everyone whom a share reaches loses it, not only the users with tags.
- The settings page works better with the keyboard: after an action such as **Save**, the focus is on its button again instead of nowhere, and Enter that takes a word of an input method, as for Chinese, no longer adds a half-typed tag.
- The field *Paperless users with another Nextcloud ID* is as wide as the page, so that a line such as `jdoe = john.doe` fits.
- The buttons **Copy** of the webhook and of the health check copy also when Nextcloud runs on plain HTTP, as **Copy report** did already.
- The report, the settings and the messages in Files show names and reasons as they are: a file such as `Costs <2026> & more.pdf`, or a tag with such characters, no longer shows signs such as `&lt;` in its name or loses a part of it.
- The report no longer says that a run deletes a copy for good: the copy goes to the trash bin of its user in Nextcloud.
- The rule *Send to Paperless* in Flow asks for the tags of Paperless again after a failure, once you click into its field, and says in your language that Nextcloud could not be reached.
