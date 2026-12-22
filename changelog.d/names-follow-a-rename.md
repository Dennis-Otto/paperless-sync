### Changes

- **Tags in Nextcloud:** with *Show Paperless tags as Nextcloud tags*, a tag that you rename in Paperless, also in its case alone, is renamed in Nextcloud and stays the same tag on its files. The rules of Nextcloud that name it, such as those of Flow or of *File access control*, go on working, and the run no longer changes every copy.

### Bug fixes

- **More names follow a rename in Paperless:** *Tags for every import*, the tags of the subfolders of the inbox and those of the rules of Flow go on reaching new documents after someone renames them in Paperless. The setting takes the new name, a folder and a rule keep theirs, and the report says so.
- **Per-user ownership:** a user whom you rename in Paperless keeps their archive in Nextcloud. The next run writes the new name into *Paperless users with another Nextcloud ID*. When Nextcloud has another user with that name, their documents stay where they are, and the report asks you to name the user.
