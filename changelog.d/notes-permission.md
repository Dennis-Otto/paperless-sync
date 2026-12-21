### Bug fixes

- The metadata next to the archive keeps the notes of the documents on Paperless-ngx 3.6.2 and newer, which send them only to an account that may view notes: the setup of the account now grants **View** for Notes with the metadata, and the table of the permissions in the README names it. An account that you set up before, or by hand, needs it too: in Paperless, add **View** for Notes to the permissions of the account of the app under *Users & Groups*, and the next runs write the sidecars with their notes again.
