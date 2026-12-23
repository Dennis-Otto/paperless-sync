<!-- MkDocs nests a list within a list only from four spaces on. -->
<!-- markdownlint-configure-file { "MD007": { "indent": 4 } } -->
<!-- The first screen. The badges of the version in the App Store and of the versions of
Nextcloud read appinfo/info.xml on main, so that they follow every release and every
raise of max-version by the upstream bot; scripts/check-project.sh checks that they do. -->
<div align="center">

<img src="img/app.svg" alt="" width="72" height="72">

# Paperless Sync

**Your Paperless-ngx archive as an always-current folder tree in Nextcloud Files — plus an inbox from Nextcloud into Paperless.**

[![The version of Paperless Sync in the Nextcloud App Store](https://img.shields.io/badge/dynamic/xml?url=https%3A%2F%2Fraw.githubusercontent.com%2FDennis-Otto%2Fpaperless-sync%2Fmain%2Fappinfo%2Finfo.xml&query=%2Finfo%2Fversion&prefix=v&label=App%20Store&logo=nextcloud&logoColor=white&color=0082c9)](https://apps.nextcloud.com/apps/paperless_sync)
[![The versions of Nextcloud that Paperless Sync supports](https://img.shields.io/badge/dynamic/xml?url=https%3A%2F%2Fraw.githubusercontent.com%2FDennis-Otto%2Fpaperless-sync%2Fmain%2Fappinfo%2Finfo.xml&query=concat%28%2F%2Fdependencies%2Fnextcloud%2F%40min-version%2C%27%E2%80%93%27%2C%2F%2Fdependencies%2Fnextcloud%2F%40max-version%29&label=Nextcloud&logo=nextcloud&logoColor=white&color=0082c9)](#requirements)
[![License: AGPL-3.0-or-later](https://img.shields.io/badge/license-AGPL--3.0--or--later-blue)](LICENSE)
[![Documentation](https://img.shields.io/badge/docs-website-526cfe?logo=materialformkdocs&logoColor=white)](https://dennis-otto.github.io/paperless-sync/)
[![issues: triaged by issue assistant](https://img.shields.io/badge/issues-triaged%20by%20issue%20assistant-blue)](https://dennis-otto.github.io/issue-assistant/)

[**Get it from the App Store**](https://apps.nextcloud.com/apps/paperless_sync) · [Try it](#try-it) · [Requirements](#requirements) · [Quick start](#quick-start) · [Documentation](https://dennis-otto.github.io/paperless-sync/) · [FAQ](https://dennis-otto.github.io/paperless-sync/faq.html) · [Troubleshooting](https://dennis-otto.github.io/paperless-sync/troubleshooting.html) · [Help](#help-and-feedback) · [Changelog](CHANGELOG.md) · [Deutsch](README.de.md)

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/archive-dark.gif">
  <img alt="The archive in Nextcloud Files: from the folders of the correspondents through a correspondent, a document type and a year to a document of Paperless, which opens in the viewer of Nextcloud" src="docs/images/archive.gif">
</picture>

</div>

Paperless Sync is a Nextcloud app. It copies the finished documents of Paperless-ngx into folders in Nextcloud Files and keeps these copies current. New files can go to Paperless as well: each file that you put into an inbox folder in Nextcloud becomes a new document there. It is no two-way sync: Paperless stays the source, and no change of a copy goes back.

**What you get:**

- **An archive in Files:** every document is a file, in folders by correspondent, document type and year, or by a template of your own.
- **Always current:** a new title in Paperless renames the file, and a new correspondent moves it. Its shares, comments and versions stay with it.
- **An inbox:** a file that you put into the folder `Inbox`, also a scan from your phone, becomes a document in Paperless.
- **For one or for everyone:** one archive that you share, or an archive for each user with their own documents.

**What it never does:**

<!-- --8<-- [start:never] -->

- **It never touches your documents in Paperless.** It reads them, and it adds new ones from the inbox. It never edits, moves or deletes one.
- **It never sends a change back.** An edit, a new name or a deletion in Nextcloud stays in Nextcloud.
- **It never deletes a copy on its own because its document is gone.** The copy moves to the folder `_Deleted` and stays there, unless you turn permanent deletion on.
- **It never asks for a Nextcloud password,** an extra container or the disk of Paperless. It runs inside Nextcloud and reads Paperless over the network.

<!-- --8<-- [end:never] -->

**Does it fit?** You need a Nextcloud <span data-app="nextcloud">33–35</span> that you administer, with its system cron, and Paperless-ngx 2.16 or newer at an address that the Nextcloud server reaches. The copies take their space in Nextcloud a second time. [The requirements](#requirements) have the details, and [the comparison](https://dennis-otto.github.io/paperless-sync/alternatives.html) shows when a mount, a WebDAV container or a script suits you better.

**How do I start?** [Try the demo](#try-it) with one command of Docker, or follow the [quick start](#quick-start) in five steps. A dry run shows every change before anything is written.

**Read on:**

- [Guide](https://dennis-otto.github.io/paperless-sync/guide.html): every setting, with pictures
- [Using the archive](https://dennis-otto.github.io/paperless-sync/use.html): for the people who read, scan and send documents
- [FAQ](https://dennis-otto.github.io/paperless-sync/faq.html) and [troubleshooting](https://dennis-otto.github.io/paperless-sync/troubleshooting.html), from an error message to its fix
- [How it compares](https://dennis-otto.github.io/paperless-sync/alternatives.html), with guides to move over from a mount or from the WebDAV container
- How it is built: [architecture](docs/architecture.md), [security design](docs/security.md), [automation](docs/automation.md), [decisions](docs/decisions/README.md) and [roadmap](docs/roadmap.md)

<sub>💛 If Paperless Sync works for you, [rate it in the App Store](https://apps.nextcloud.com/apps/paperless_sync) so that others find it, or [support its development](https://github.com/sponsors/Dennis-Otto).</sub>

<!-- --8<-- [start:how-it-works] -->

## How it works

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/diagrams/how-paperless-sync-moves-documents.dark.svg">
  <img src="docs/images/diagrams/how-paperless-sync-moves-documents.svg" alt="How Paperless Sync moves documents: Paperless Sync reads the finished documents and the trash of Paperless-ngx through its REST API. It writes, renames and moves their files in the folder Archive of Nextcloud, by correspondent, type and year, and mirrors the trash into Archive/_Deleted. The other way, it picks up the files of the folder Inbox and uploads them to Paperless-ngx as new documents; a failed import goes to the folder Failed imports. Paperless-ngx is green, the folders of Nextcloud are blue.">
</picture>

Every few minutes, at the interval that you set, Nextcloud starts a run of the app:

- **From Paperless to Nextcloud:** the run reads the finished documents and writes each one into the archive, in the files of one Nextcloud user, the *target user*. The path comes from a template and the metadata of the document. Others see the archive once the target user shares it with them.
- **When something changes:** new metadata moves the file, and a document in the Paperless trash moves its copy to `_Deleted`.
- **From Nextcloud to Paperless:** a file in `Inbox` goes to Paperless as a new document.

<!-- --8<-- [end:how-it-works] -->
<!-- --8<-- [start:requirements] -->

## Requirements

<!-- On the website, the hook in .github/mkdocs_project.py writes the versions of appinfo/info.xml into the fields. -->

- **Nextcloud <span data-app="nextcloud">33–35</span>**, with the system cron for its background jobs, as Nextcloud recommends: *Administration settings → Basic settings → Background jobs → Cron*. Every run of the app is one of these jobs. Nextcloud keeps the tables of the app in SQLite, MySQL or MariaDB, or PostgreSQL; Oracle can't hold them, as it stores an empty text as no value.
- **PHP <span data-app="php">8.2+</span>** on the Nextcloud server.
- **Paperless-ngx 2.16 or newer, 3.x included**, at an address that the Nextcloud server reaches over HTTP or HTTPS.
    - For an address of your local network, such as `http://paperless:8000` in Docker or `http://192.168.1.20:8000`, turn on the setting [Paperless runs in my local network](https://dennis-otto.github.io/paperless-sync/guide.html#paperless-in-your-local-network).
    - Paperless-ngx 3.5 and newer answer only under the host names of `PAPERLESS_ALLOWED_HOSTS` once `PAPERLESS_URL` is set. Add the host name of the address that the app uses, such as `paperless`, as [Messages and their fixes](https://dennis-otto.github.io/paperless-sync/troubleshooting.html#messages-and-their-fixes) says.
    - The app asks for version 9 of the Paperless API, which all these versions serve, so that an update of Paperless can't change the answers that it reads.
- **A Paperless account for the app**, with an API token, that isn't a superuser. The settings [create it for you](https://dennis-otto.github.io/paperless-sync/guide.html#the-account-of-the-app), with only the permissions that it needs. [Paperless connection](https://dennis-otto.github.io/paperless-sync/guide.html#paperless-connection) lists them, and **Test connection** checks them.
- **Room in the files of the target user**, the Nextcloud user who owns the archive: the archive counts against the quota of that user.

| Tested with | Versions | How |
| --- | --- | --- |
| Nextcloud | <span data-app="nextcloud">33–35</span>, the current release of each | the end-to-end tests in Docker, every night and in every change of the app, on SQLite, PostgreSQL, MariaDB and S3 object storage, and the update from the last release on PostgreSQL and MariaDB |
| Paperless-ngx | 2.20, the last release of 2.x, and the current release of 3.x | the [contract tests](https://github.com/Dennis-Otto/paperless-sync/blob/main/tests/e2e/README.md#contract-tests-against-a-real-paperless-ngx) against a real Paperless in Docker, every week and in every change of how the app talks to Paperless |

<!-- --8<-- [end:requirements] -->
## Try it

<!-- --8<-- [start:try-it] -->

See the app at work in a few minutes, without a Nextcloud or a Paperless-ngx of your own. With Docker on Linux, or Docker Desktop on Windows or macOS:

```sh
git clone https://github.com/Dennis-Otto/paperless-sync.git
cd paperless-sync
docker compose -f demo/compose.yaml up
```

It starts Nextcloud and Paperless-ngx on your machine alone, fills Paperless with a made-up household archive, installs the app from the App Store and connects it, with a dry run first and then the first run. Then the command prints the address of the archive and the password that it made, which stays in `demo/.env`. `docker compose -f demo/compose.yaml down --volumes` removes it all again.

<!-- --8<-- [end:try-it] -->

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/try-it-dark.gif">
  <img alt="A terminal runs docker compose -f demo/compose.yaml up: Paperless-ngx and Nextcloud start, the setup fills Paperless with synthetic documents, connects the app, starts a dry run and the first run, and prints the addresses of the demo. Then Nextcloud Files shows the archive, from the folders of the correspondents through a correspondent and a document type to a year" src="docs/images/try-it.gif">
</picture>

[The README of the demo](demo/README.md) says what to try in it.

<!-- --8<-- [start:quick-start-section] -->

## Quick start

<!-- --8<-- [start:quick-start] -->

1. Install **Paperless Sync** from the [Nextcloud App Store](https://apps.nextcloud.com/apps/paperless_sync) under *Apps*, or with `occ app:install paperless_sync`. Nextcloud's system cron must run.
2. In Nextcloud, open **Administration settings → Paperless Sync**.
    - Enter the Paperless URL. For one in your network, such as `http://paperless:8000`, turn on **Paperless runs in my local network**.
    - Pick the Nextcloud user who gets the archive, and turn on the modules that you want, such as the inbox.
    - Leave the synchronization off for now.
3. Open **Create an account for the app in Paperless**, enter the API token of a Paperless superuser, from *My Profile* in its menu, and click **Create the account and save**.
    - The app creates the user `nextcloud-sync` with only the permissions that it needs, keeps the token of that user, never yours, and shows the connection checklist.
    - To keep your token out of Nextcloud, create the account by hand, as *The account of the app* under *Configuration* describes. Enter its token in **Paperless API token** and click **Test connection**.
    - If you like, make the account the owner of the documents: then a deletion in Paperless reaches the archive with the next run instead of a few runs later.
4. Click **Run dry-run** and read its report. It lists what a run would change, and changes nothing.
5. Turn on **Enable scheduled synchronization** and save. With the next runs, the documents appear in `Documents/Paperless/Archive` of that user.

<!-- --8<-- [end:quick-start] -->

### Getting started in the settings

Until the first run has succeeded, the settings open with **Getting started**, the steps of the quick start in their safe order:

1. Connect to Paperless, until no line of the connection checklist fails.
2. Choose who gets the documents.
3. Try a dry-run.
4. Turn on scheduled synchronization.
5. Wait for the first run. After a dry-run, this step estimates how long the first synchronization takes, as the [FAQ](https://dennis-otto.github.io/paperless-sync/faq.html#how-long-does-the-first-synchronization-take) explains.

Each step says whether it is *Done*, *Next* or *To do*, from what Nextcloud stores, and its button leads to its place on the page. A screen reader hears when a step is done and which one comes next. Once the first run has succeeded, the list hides, and **Show getting started** at the top of the settings brings it back.

While the settings lack the URL of Paperless, its token or the target user, *Administration → Overview* says that Paperless Sync is installed but not set up yet, with a link to its settings.

<!-- The picture comes from tests/e2e/screenshots.mjs, on a new installation whose connection is saved. -->
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/settings-getting-started-dark.png">
  <img alt="Getting started at the top of the settings of Paperless Sync: Connect to Paperless and Choose who gets the documents are done, with a check mark, Try a dry-run is next and highlighted, Turn on scheduled synchronization and Wait for the first run are still to do, and each step has a button that leads to its place on the page" src="docs/images/settings-getting-started-light.png">
</picture>
<!-- --8<-- [end:quick-start-section] -->
<!-- --8<-- [start:features] -->

## Features

### Archive

- A folder tree in the files of the configured Nextcloud user, or [of each user, with the documents that they own in Paperless](https://dennis-otto.github.io/paperless-sync/guide.html#per-user-ownership) and, if you choose, [those that it shares with them](https://dennis-otto.github.io/paperless-sync/guide.html#documents-that-paperless-shares), by correspondent, document type and year, from a [path template](https://dennis-otto.github.io/paperless-sync/guide.html#path-template-variables) that you can change, with base, archive, inbox, error and deleted folders of your choice
- [Tags that a user may see](https://dennis-otto.github.io/paperless-sync/guide.html#tags-that-a-user-may-see): the administrator gives some users only the documents with their tags of Paperless, in an archive of their own, also when the target user gets every document, and Paperless Unified Search shows them the same
- Variables with the names that Paperless-ngx uses for its own file names, such as the archive serial number, the owner, the tags, the name of the month and custom fields, and a preview under the template that shows where the newest documents go while you type, before you save
- Optionally, each document [goes where its storage path files it in Paperless](https://dennis-otto.github.io/paperless-sync/guide.html#storage-paths-of-paperless), so the folders of your storage paths are those of the archive too
- The archive PDF of each document, or its original file
- Renames and moves when the metadata changes in Paperless, and no empty folders left behind
- Each copy stays the same file in Nextcloud: a new content of its document, such as a new archive version, updates it in place, so its shares, public links, comments, tags, favorites and versions stay with it
- Documents in the Paperless inbox wait until they are finished, and a document that gets a tag you exclude, or the inbox tag again, stays out, its copy removed; or the archive [mirrors only the documents with the tags that you choose](https://dennis-otto.github.io/paperless-sync/guide.html#which-documents-the-archive-mirrors), such as `Nextcloud`, or [those of a saved view of Paperless](https://dennis-otto.github.io/paperless-sync/guide.html#mirror-a-saved-view)
- A stable marker such as `[P123]` in every file name, which [Paperless Unified Search](https://github.com/Dennis-Otto/paperless-unified-search) understands
- Optional [metadata next to the archive](https://dennis-otto.github.io/paperless-sync/guide.html#metadata-next-to-the-archive): a JSON file for each document with its tags, notes, custom fields and dates, and an index of the whole archive as CSV, so that the archive describes itself also without Paperless
- Optional [tags of Paperless as tags of Nextcloud](https://dennis-otto.github.io/paperless-sync/guide.html#tags-in-nextcloud) on the copies, which follow every change in Paperless, so that Files filters and searches the archive by them; the tags that people make in Nextcloud stay theirs

### Inbox

- Files in an inbox folder of Nextcloud, and in its subfolders if you like, go to Paperless as new documents
- Each file can bring its tags: one for each of its subfolders, as the consume folder of Paperless does with `PAPERLESS_CONSUMER_SUBDIRS_AS_TAGS`, and tags for every import; the app creates the tags that Paperless lacks if you let it. A subfolder such as `Type=Invoice` sets the document type or the correspondent instead
- The documents belong to the account of the app in Paperless, or [to nobody](https://dennis-otto.github.io/paperless-sync/guide.html#owner-of-imported-documents), so that everyone there who may view documents sees them
- The app follows the Paperless task of each file: after a success, it removes the file or keeps it, as you choose; after a failure, it moves the file to the error folder, next to the reason
- When Paperless can't take a file now, the upload waits and tries again, from 15 minutes up to a day

### Files

- [Send to Paperless](https://dennis-otto.github.io/paperless-sync/guide.html#send-from-files) in the menu of a file or a folder in Files: the members of a group that you choose, the administrators by default, send it with the tags of the inbox, it stays where it is, and a notification tells them when Paperless has it, with a link to the new document
- [Rules of Flow](https://dennis-otto.github.io/paperless-sync/guide.html#send-by-a-rule-of-flow) that send files on their own, such as every PDF that a member of a group uploads, with tags of their own; only the administrators make them
- *Open in Paperless* in the menu of every copy of the archive opens its document in Paperless
- [A note above the list](https://dennis-otto.github.io/paperless-sync/use.html#what-edits-renames-and-deletions-do) says what a folder of the app does: that the archive is a mirror, when the inbox sends its files, and where the reasons of failed imports are; also for people who reach the folder through a share
- A file whose content Paperless has already isn't uploaded again, so Paperless-ngx 3.x makes no duplicate; the sender learns the document that has it, and a document found by its MD5 alone, as on Paperless-ngx 2.x, counts only when its original has the SHA-256 of the file

### Safety

- Synchronization stays off until you turn it on, and a dry run lists every change that a run would make, without making it: it takes the plan of a run, change by change, in the same batch
- The Paperless trash is mirrored into a folder of its own; permanent deletion is off by default and, when on, waits for the set number of complete scans of Paperless in a row
- A conflict policy for a file in the way: replace it, or skip it and report the conflict; the app's own copies are never in the way
- No WebDAV credentials and no password of a Nextcloud user: the app writes through Nextcloud's filesystem API
- The Paperless API token stays in Nextcloud's credentials manager, never reaches the browser and goes only to the address saved with it
- A Paperless in your local network, such as `http://paperless:8000`, without turning off Nextcloud's protection against server-side request forgery for the whole server, with [its address in the browser](https://dennis-otto.github.io/paperless-sync/guide.html#the-address-of-paperless-in-the-browser) for the links to Paperless

### Operations

- Nextcloud's cron runs it at the interval that you set, and the batch size limits the changes of one run
- [Changes within seconds](https://dennis-otto.github.io/paperless-sync/guide.html#changes-within-seconds): a workflow of Paperless calls the webhook of the app when it adds or changes a document, and its copy changes at once, without a container next to Paperless, its media folder or a password of Nextcloud
- Runs on demand and dry runs from the settings, each with a report of its changes and errors in the language of the administrator, errors first, with a filter for each kind of change, links to the files and a button that copies it for a bug report, and the status of the last run; a dry-run tries changes of the settings before you save them, and a run on demand runs as a background job, so no proxy cuts it off
- [Delegate the settings](https://dennis-otto.github.io/paperless-sync/guide.html#delegating-the-settings) to a group, for the person who runs Paperless but isn't an administrator of Nextcloud
- [Pickers in the settings](https://dennis-otto.github.io/paperless-sync/guide.html#target-user-and-tags) offer the users of Nextcloud for the target user and the tags of Paperless for the excluded tags, the tags to mirror and the tags of every import, and mark a user or a tag that doesn't exist, so that a typo shows before the first run
- The [Activity stream](https://dennis-otto.github.io/paperless-sync/guide.html#activity) of the target user tells what each run changed, with links to its files, and every import, with a link to the new document in Paperless
- In English, German, formal German, French, Spanish, Dutch, Simplified Chinese and Traditional Chinese: the settings, their messages, the Activity stream, the notifications and the folders that a new installation proposes follow the language of Nextcloud, the *Help* links open the guide in English or German, and the times follow the locale of your personal settings
- [Notifications, setup checks, a health check and a status API](https://dennis-otto.github.io/paperless-sync/guide.html#being-notified) tell the administrators when the mirror keeps failing or has stopped, also in Uptime Kuma or Home Assistant, with a token for the monitor that opens nothing else
- [`occ` commands](https://dennis-otto.github.io/paperless-sync/guide.html#command-line) for scripts, cron jobs and monitoring: a run or a dry-run with a batch size of its own or none, the status, and copies written again, with JSON output and exit codes
- Accessible: the settings, the actions in Files and the form of the rule in Flow are checked with axe-core against WCAG 2.1 AA, with no serious or critical finding, in the light and the dark theme, on a computer and on a phone 320 pixels wide, where the settings and the form fit without scrolling sideways, and the settings work by keyboard alone, with a focus that shows and that the bar of the buttons never covers; the end-to-end tests check it in every change of the app
- Signed releases: the same package in the Nextcloud App Store and on GitHub, with an SBOM and signed build provenance

<!-- --8<-- [end:features] -->

## Screenshots

Following the quick start: a dry-run lists every file that a run would write, move or delete, without changing anything, and *Synchronize now* makes the changes.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/dry-run-dark.gif">
  <img alt="The settings of Paperless Sync: Run dry-run lists the documents that a run would export, then Synchronize now exports them and the status turns to completed" src="docs/images/dry-run.gif">
</picture>

A few days later, a dry-run shows every kind of change at once: new documents, a new title, a document in the Paperless trash, one with an excluded tag and a finished import from the inbox.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/report-dark.png">
  <img alt="The report of a dry-run under the heading Dry-run — nothing was changed, with the button Copy report: the counts of the changes that are not 0, the documents that stay unchanged in a sentence, a filter for each kind of change, and a list with a colored badge, the document and the file of every change" src="docs/images/report-light.png">
</picture>

The archive in Files, one folder per correspondent, document type and year, with the ID of each document in its name:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/archive-dark.png">
  <img alt="Nextcloud Files with the folder tree of the archive open down to City Utilities, Invoice, 2026, which holds two electricity bills named by date, title and Paperless ID, with their tags of Paperless, Electricity and Paid, as tags of Nextcloud" src="docs/images/archive-light.png">
</picture>

The settings of the app in the administration settings of Nextcloud:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/settings-dark.png">
  <img alt="The settings of Paperless Sync after the first synchronization: the status Completed with a check mark and the times of the runs, the report of the last run and Look up a document, and below them the groups of the settings, each folded, with its title and what it is set to" src="docs/images/settings-light.png">
</picture>

Three more animations show the app at work in Files: [the inbox](https://dennis-otto.github.io/paperless-sync/guide.html#nextcloud-inbox), [a document that moves to another folder](https://dennis-otto.github.io/paperless-sync/guide.html#usage) and [the trash](https://dennis-otto.github.io/paperless-sync/guide.html#deletion-safety).

The [guide](https://dennis-otto.github.io/paperless-sync/guide.html#the-settings-section-by-section) shows every section of the settings.

## Using the archive

Whoever reads or sends documents needs Nextcloud alone, on the web, on the computer and on the phone, and no account of Paperless. [Using the archive](https://dennis-otto.github.io/paperless-sync/use.html) is the page for them. It shows how to

- find a document by its folder, its name, its text or its tags,
- scan with the phone, or from a scanner on the network, straight into the inbox,
- keep the archive offline on the computer and on the phone,
- share it read-only with the family, or as a link with an expiration date with a tax adviser.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/phone-menu-dark.png">
  <img alt="Nextcloud Files in the browser of a phone with the menu of the copy 2026-06-30 - Electricity bill June open, which offers Open in Paperless among the actions of Files" src="docs/images/phone-menu-light.png">
</picture>

Files itself says what each folder of the app does, also to people who reach it through a share:

- **In the archive,** a note above the list says that the folder is a mirror of Paperless, when it was last updated, and that changes there don't reach Paperless.
- **In the inbox,** it says when its files go to Paperless.
- **In the folder of the failed imports,** it says that the reason of each failure is in the `.error.txt` next to the file.

Each person can hide the note, and *What is this folder?* brings it back. A share of a single folder below the archive shows no note, so share the folder `Archive` itself ([decision 0034](docs/decisions/0034-a-note-in-files-says-what-a-folder-of-the-app-does.md)).

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/folder-note-dark.png">
  <img alt="Nextcloud Files in the folder Archive with a note above the list: Mirror of Paperless, updated 5 minutes ago. Changes here don't reach Paperless, and the next runs may undo them. Edit the document in Paperless. A link opens Paperless, Is a document missing? says why one isn't there, and a button hides the note. Below it, the folders of the correspondents" src="docs/images/folder-note-light.png">
</picture>

## Configuration

The settings are one page, **Administration settings → Paperless Sync**. The [quick start](#quick-start) needs the connection and the target user alone; everything else has a default that changes and deletes nothing by surprise, and a dry-run shows what a setting would do before you save it. The *Help* link of each section of the page leads to its part of the [guide](https://dennis-otto.github.io/paperless-sync/guide.html), and so does this list. You want to:

- **know how the archive looks and what a change in Paperless does to a copy:** <a id="usage"></a>[Usage](https://dennis-otto.github.io/paperless-sync/guide.html#usage)
- **connect Paperless, also in your local network:** <a id="paperless-connection"></a>[Paperless connection](https://dennis-otto.github.io/paperless-sync/guide.html#paperless-connection) · <a id="the-account-of-the-app"></a>[The account of the app](https://dennis-otto.github.io/paperless-sync/guide.html#the-account-of-the-app) · <a id="connection-checklist"></a>[Connection checklist](https://dennis-otto.github.io/paperless-sync/guide.html#connection-checklist) · <a id="paperless-in-your-local-network"></a>[Paperless in your local network](https://dennis-otto.github.io/paperless-sync/guide.html#paperless-in-your-local-network) · <a id="the-address-of-paperless-in-the-browser"></a>[The address of Paperless in the browser](https://dennis-otto.github.io/paperless-sync/guide.html#the-address-of-paperless-in-the-browser)
- **save, pause or disconnect, or let a group look after the page:** <a id="saving-pausing-and-disconnecting"></a>[Saving, pausing and disconnecting](https://dennis-otto.github.io/paperless-sync/guide.html#saving-pausing-and-disconnecting) · <a id="delegating-the-settings"></a>[Delegating the settings](https://dennis-otto.github.io/paperless-sync/guide.html#delegating-the-settings)
- **choose who gets the documents: one user, each owner, or everyone with a tag:** <a id="target-user-and-tags"></a>[Target user and tags](https://dennis-otto.github.io/paperless-sync/guide.html#target-user-and-tags) · <a id="folder-ownership"></a>[Folder ownership](https://dennis-otto.github.io/paperless-sync/guide.html#folder-ownership) · <a id="per-user-ownership"></a>[Per-user ownership](https://dennis-otto.github.io/paperless-sync/guide.html#per-user-ownership) · <a id="uploads-until-they-have-their-owner"></a>[Uploads until they have their owner](https://dennis-otto.github.io/paperless-sync/guide.html#uploads-until-they-have-their-owner) · <a id="documents-that-wait-for-their-owner"></a>[Documents that wait for their owner](https://dennis-otto.github.io/paperless-sync/guide.html#documents-that-wait-for-their-owner) · <a id="documents-that-paperless-shares"></a>[Documents that Paperless shares](https://dennis-otto.github.io/paperless-sync/guide.html#documents-that-paperless-shares) · <a id="tags-that-a-user-may-see"></a>[Tags that a user may see](https://dennis-otto.github.io/paperless-sync/guide.html#tags-that-a-user-may-see)
- **shape the folders and the file names:** <a id="folder-names"></a>[Folder names](https://dennis-otto.github.io/paperless-sync/guide.html#folder-names) · <a id="path-template-variables"></a>[Path template variables](https://dennis-otto.github.io/paperless-sync/guide.html#path-template-variables) · <a id="storage-paths-of-paperless"></a>[Storage paths of Paperless](https://dennis-otto.github.io/paperless-sync/guide.html#storage-paths-of-paperless) · <a id="conflict-policy"></a>[Conflict policy](https://dennis-otto.github.io/paperless-sync/guide.html#conflict-policy)
- **keep documents out of the archive, or mirror a part of them:** <a id="which-documents-the-archive-mirrors"></a>[Which documents the archive mirrors](https://dennis-otto.github.io/paperless-sync/guide.html#which-documents-the-archive-mirrors) · <a id="mirror-a-saved-view"></a>[Mirror a saved view](https://dennis-otto.github.io/paperless-sync/guide.html#mirror-a-saved-view) · <a id="a-tag-that-is-renamed-or-deleted-in-paperless"></a>[A tag that is renamed or deleted in Paperless](https://dennis-otto.github.io/paperless-sync/guide.html#a-tag-that-is-renamed-or-deleted-in-paperless)
- **have the metadata and the tags of Paperless in Nextcloud too:** <a id="metadata-next-to-the-archive"></a>[Metadata next to the archive](https://dennis-otto.github.io/paperless-sync/guide.html#metadata-next-to-the-archive) · <a id="tags-in-nextcloud"></a>[Tags in Nextcloud](https://dennis-otto.github.io/paperless-sync/guide.html#tags-in-nextcloud)
- **send files to Paperless: from a folder, from Files or by a rule:** <a id="nextcloud-inbox"></a>[Nextcloud inbox](https://dennis-otto.github.io/paperless-sync/guide.html#nextcloud-inbox) · <a id="tags-of-the-inbox"></a>[Tags of the inbox](https://dennis-otto.github.io/paperless-sync/guide.html#tags-of-the-inbox) · <a id="owner-of-imported-documents"></a>[Owner of imported documents](https://dennis-otto.github.io/paperless-sync/guide.html#owner-of-imported-documents) · <a id="send-from-files"></a>[Send from Files](https://dennis-otto.github.io/paperless-sync/guide.html#send-from-files) · <a id="send-by-a-rule-of-flow"></a>[Send by a rule of Flow](https://dennis-otto.github.io/paperless-sync/guide.html#send-by-a-rule-of-flow)
- **decide what a deletion in Paperless does in Nextcloud:** <a id="deletion-safety"></a>[Deletion safety](https://dennis-otto.github.io/paperless-sync/guide.html#deletion-safety)
- **decide when runs start and how much each does:** <a id="background-jobs"></a>[Background jobs](https://dennis-otto.github.io/paperless-sync/guide.html#background-jobs) · <a id="batch-size"></a>[Batch size](https://dennis-otto.github.io/paperless-sync/guide.html#batch-size) · <a id="changes-within-seconds"></a>[Changes within seconds](https://dennis-otto.github.io/paperless-sync/guide.html#changes-within-seconds)
- **see what a run did, find a document, or hear of a failure:** <a id="status-report-and-log"></a>[Status, report and log](https://dennis-otto.github.io/paperless-sync/guide.html#status-report-and-log) · <a id="look-up-a-document"></a>[Look up a document](https://dennis-otto.github.io/paperless-sync/guide.html#look-up-a-document) · <a id="activity"></a>[Activity](https://dennis-otto.github.io/paperless-sync/guide.html#activity) · <a id="being-notified"></a>[Being notified](https://dennis-otto.github.io/paperless-sync/guide.html#being-notified)
- **work in a shell or a script:** <a id="command-line"></a>[Command line](https://dennis-otto.github.io/paperless-sync/guide.html#command-line)

## FAQ and troubleshooting

The [FAQ](https://dennis-otto.github.io/paperless-sync/faq.html) answers the common questions, such as what happens to an edit of a mirrored file, where deleted files go and how long the first synchronization takes. [Troubleshooting](https://dennis-otto.github.io/paperless-sync/troubleshooting.html) leads from an error message, a run that fails or a file that is missing to its cause and its fix.

<!-- --8<-- [start:help] -->

## Help and feedback

- **A question** about the set-up, or whether the app can do something: ask in the [Q&A discussions](https://github.com/Dennis-Otto/paperless-sync/discussions/categories/q-a), where the answer stays for the next person who asks.
- **A bug**: open a [bug report](https://github.com/Dennis-Otto/paperless-sync/issues/new?template=bug_report.yml) with the versions of the app and of Nextcloud. Report a vulnerability [privately](https://github.com/Dennis-Otto/paperless-sync/security/advisories/new) instead.
- **An idea**: suggest it in a [feature request](https://github.com/Dennis-Otto/paperless-sync/issues/new?template=feature_request.yml).
- **If it works for you**: [rate it in the Nextcloud App Store](https://apps.nextcloud.com/apps/paperless_sync), so that others find it, star the [repository](https://github.com/Dennis-Otto/paperless-sync), or [support its development](https://github.com/sponsors/Dennis-Otto).

<!-- --8<-- [end:help] -->

## Development

Contributions are welcome:

- [CONTRIBUTING.md](CONTRIBUTING.md) says how a change gets in. A check that fails says on the pull request what it found and how to fix it, and fixes itself where a command can.
- [Development](docs/development.md) shows how to build, check and test the app, and [Automation](docs/automation.md) the bots that check, release and look after it.
- The project follows [GOVERNANCE.md](GOVERNANCE.md), [SUPPORT.md](SUPPORT.md) and the [code of conduct](CODE_OF_CONDUCT.md).
- A change of `README.md`, or of a page of the website with a German version, changes the German one too, such as [README.de.md](README.de.md).

**Translations are welcome too.** The French, Spanish, Dutch, Simplified Chinese and Traditional Chinese texts were drafted with the help of an AI and wait for native speakers to read them: say what reads wrong in the [discussions](https://github.com/Dennis-Otto/paperless-sync/discussions/categories/general), or correct it in a pull request. [Translate Paperless Sync](docs/development.md#translate-paperless-sync) shows how, also for a language that the app doesn't speak yet. The website stays in English and German.

## Quality and security

[![CI](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/ci.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/ci.yml)
[![Docker E2E](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/e2e.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/e2e.yml)
[![Secret scan and dependency review](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/quick-checks.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/quick-checks.yml)
[![CodeQL](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/codeql.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/codeql.yml)
[![SBOM](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/sbom.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/sbom.yml)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/Dennis-Otto/paperless-sync/badge)](https://scorecard.dev/viewer/?uri=github.com/Dennis-Otto/paperless-sync)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/15277/badge)](https://www.bestpractices.dev/projects/15277)
[![REUSE](https://api.reuse.software/badge/github.com/Dennis-Otto/paperless-sync)](https://api.reuse.software/info/github.com/Dennis-Otto/paperless-sync)

A change reaches `main` only when the unit tests, which run every line of the app, pass, together with Psalm, CodeQL, the secret scan, the dependency review, the license check of every file and, when the change can affect the app, the end-to-end tests in Docker against every supported Nextcloud version. Every week, and before a change of how the app talks to Paperless reaches `main`, contract tests run the app against a real Paperless-ngx 2.x and 3.x, whose recorded answers the unit tests read. Every release is signed, with an SBOM and signed build provenance, and checked in the App Store afterwards; [Automation](docs/automation.md) shows every workflow behind it. The [security design](docs/security.md) says what the app protects and how; report a vulnerability [privately](https://github.com/Dennis-Otto/paperless-sync/security/advisories/new).

## License

[AGPL-3.0-or-later](LICENSE)
