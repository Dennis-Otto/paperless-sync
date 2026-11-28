### Bug fixes

- In per-user ownership, a file that goes up again while Paperless still works on its first upload, because you moved it back from the error folder into the inbox or sent it again, no longer makes Paperless Sync lose track of the first upload: each upload now has a record of its own, so every document that Paperless creates from them gets you as its owner and comes into your archive.
