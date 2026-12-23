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

[**Get it from the App Store**](https://apps.nextcloud.com/apps/paperless_sync) · [Try it](#try-it) · [Quick start](#quick-start) · [Documentation](https://dennis-otto.github.io/paperless-sync/) · [FAQ](https://dennis-otto.github.io/paperless-sync/faq.html) · [Troubleshooting](https://dennis-otto.github.io/paperless-sync/troubleshooting.html) · [Help](#help-and-feedback) · [Changelog](CHANGELOG.md) · [Deutsch](README.de.md)

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/archive-dark.gif">
  <img alt="The archive in Nextcloud Files: from the folders of the correspondents through a correspondent, a document type and a year to a document of Paperless, which opens in the viewer of Nextcloud" src="docs/images/archive.gif">
</picture>

</div>

Paperless Sync is a Nextcloud app. It copies the finished documents of Paperless-ngx into folders in Nextcloud Files and keeps these copies current. New files can go to Paperless as well: each file that you put into an inbox folder in Nextcloud becomes a new document there. It is no two-way sync: Paperless stays the source, and no change of a copy goes back.

<a id="features"></a><a id="archive"></a><a id="inbox"></a><a id="files"></a><a id="safety"></a><a id="operations"></a>**What you get:**

- **An archive in Files:** every document is a file, in folders by correspondent, document type and year, or by a template of your own.
- **Always current:** a new title in Paperless renames the file, and a new correspondent moves it. Its shares, comments and versions stay with it.
- **An inbox:** a file that you put into the folder `Inbox`, also a scan from your phone, becomes a document in Paperless. From Files, *Send to Paperless* does the same.
- **For one, for everyone, or for someone:** one archive that you share, one for each user with their own documents, or a part of yours, such as for your accountant.
- **No surprise:** a dry run lists every change before it happens, and a report says what each run did.

[Every feature](https://dennis-otto.github.io/paperless-sync/guide.html#features) is in the guide.

**What it never does:**

<!-- --8<-- [start:never] -->

- **It never touches your documents in Paperless.** It reads them, and it adds new ones from the inbox. It never edits, moves or deletes one.
- **It never sends a change back.** An edit, a new name or a deletion in Nextcloud stays in Nextcloud.
- **It never deletes a copy on its own because its document is gone.** The copy moves to the folder `_Deleted` and stays there, unless you turn permanent deletion on.
- **It never asks for a Nextcloud password,** an extra container or the disk of Paperless. It runs inside Nextcloud and reads Paperless over the network.

<!-- --8<-- [end:never] -->

<a id="requirements"></a>**Does it fit?** You need a Nextcloud <span data-app="nextcloud">33–35</span> on PHP <span data-app="php">8.2+</span> that you administer, with its system cron, and Paperless-ngx 2.16 or newer at an address that the Nextcloud server reaches. The copies take their space in Nextcloud a second time. [The requirements](https://dennis-otto.github.io/paperless-sync/guide.html#requirements) have the details, and [the comparison](https://dennis-otto.github.io/paperless-sync/alternatives.html) shows when a mount, a WebDAV container or a script suits you better.

## Quick start

<!-- --8<-- [start:quick-start] -->

1. Install **Paperless Sync** from the [Nextcloud App Store](https://apps.nextcloud.com/apps/paperless_sync) under *Apps*, or with `occ app:install paperless_sync`. Nextcloud's system cron must run.
2. In Nextcloud, open **Administration settings → Paperless Sync**.
    - Enter the Paperless URL. For one in your network, such as `http://paperless:8000`, turn on **Paperless runs in my local network**.
    - Pick the Nextcloud user who gets the archive, and turn on the modules that you want, such as the inbox.
    - Leave the synchronization off for now.
3. Open **Create an account for the app in Paperless**, enter the API token of a Paperless superuser, from *My Profile* in its menu, and click **Create the account and save**.
    - The app creates the user `nextcloud-sync` with only the permissions that it needs, keeps the token of that user, never yours, and shows the connection checklist.
    - To keep your token out of Nextcloud, create the account by hand, as [the guide](https://dennis-otto.github.io/paperless-sync/guide.html#the-account-of-the-app) describes. Enter its token in **Paperless API token** and click **Test connection**.
    - If you like, make the account the owner of the documents: then a deletion in Paperless reaches the archive with the next run instead of a few runs later.
4. Click **Run dry-run** and read its report. It lists what a run would change, and changes nothing.
5. Turn on **Enable scheduled synchronization** and save. With the next runs, the documents appear in `Documents/Paperless/Archive` of that user.

<!-- --8<-- [end:quick-start] -->

<a id="getting-started-in-the-settings"></a><a id="screenshots"></a>This is how the dry-run and the first run look. The settings lead you through them with [Getting started](https://dennis-otto.github.io/paperless-sync/guide.html#getting-started-in-the-settings):

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/dry-run-dark.gif">
  <img alt="The settings of Paperless Sync: Run dry-run lists the documents that a run would export, then Synchronize now exports them and the status turns to completed" src="docs/images/dry-run.gif">
</picture>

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

[The README of the demo](demo/README.md) says what to try in it.

## Read on

- <a id="how-it-works"></a><a id="configuration"></a>[Guide](https://dennis-otto.github.io/paperless-sync/guide.html): [how the app works](https://dennis-otto.github.io/paperless-sync/guide.html#how-it-works) and every setting, with pictures
- <a id="using-the-archive"></a>[Using the archive](https://dennis-otto.github.io/paperless-sync/use.html): for the people who read, scan, send and share documents, on the web, on the computer and on the phone
- <a id="faq-and-troubleshooting"></a>[FAQ](https://dennis-otto.github.io/paperless-sync/faq.html), such as what happens to an edit of a copy, and [troubleshooting](https://dennis-otto.github.io/paperless-sync/troubleshooting.html), from an error message to its fix
- [How it compares](https://dennis-otto.github.io/paperless-sync/alternatives.html), with guides to move over from a mount or from the WebDAV container
- How it is built: [architecture](docs/architecture.md), [security design](docs/security.md), [automation](docs/automation.md), [decisions](docs/decisions/README.md) and [roadmap](docs/roadmap.md)

<!-- Links to parts that once stood here lead to this list. -->
<a id="usage"></a><a id="paperless-connection"></a><a id="the-account-of-the-app"></a><a id="connection-checklist"></a><a id="paperless-in-your-local-network"></a><a id="the-address-of-paperless-in-the-browser"></a><a id="saving-pausing-and-disconnecting"></a><a id="delegating-the-settings"></a><a id="target-user-and-tags"></a><a id="folder-ownership"></a><a id="per-user-ownership"></a><a id="uploads-until-they-have-their-owner"></a><a id="documents-that-wait-for-their-owner"></a><a id="documents-that-paperless-shares"></a><a id="tags-that-a-user-may-see"></a><a id="folder-names"></a><a id="path-template-variables"></a><a id="storage-paths-of-paperless"></a><a id="conflict-policy"></a><a id="which-documents-the-archive-mirrors"></a><a id="mirror-a-saved-view"></a><a id="a-tag-that-is-renamed-or-deleted-in-paperless"></a><a id="metadata-next-to-the-archive"></a><a id="tags-in-nextcloud"></a><a id="nextcloud-inbox"></a><a id="tags-of-the-inbox"></a><a id="owner-of-imported-documents"></a><a id="send-from-files"></a><a id="send-by-a-rule-of-flow"></a><a id="deletion-safety"></a><a id="background-jobs"></a><a id="batch-size"></a><a id="changes-within-seconds"></a><a id="status-report-and-log"></a><a id="look-up-a-document"></a><a id="activity"></a><a id="being-notified"></a><a id="command-line"></a>

<details>
<summary><b>Every part of the settings, and where the guide explains it</b></summary>

The settings are one page, **Administration settings → Paperless Sync**. The quick start needs the connection and the target user alone; everything else has a default that changes and deletes nothing by surprise. The *Help* link of each section leads to its part of the guide, and so does this list. You want to:

- **know how the archive looks and what a change in Paperless does to a copy:** [Usage](https://dennis-otto.github.io/paperless-sync/guide.html#usage)
- **connect Paperless, also in your local network:** [Paperless connection](https://dennis-otto.github.io/paperless-sync/guide.html#paperless-connection) · [The account of the app](https://dennis-otto.github.io/paperless-sync/guide.html#the-account-of-the-app) · [Connection checklist](https://dennis-otto.github.io/paperless-sync/guide.html#connection-checklist) · [Paperless in your local network](https://dennis-otto.github.io/paperless-sync/guide.html#paperless-in-your-local-network) · [The address of Paperless in the browser](https://dennis-otto.github.io/paperless-sync/guide.html#the-address-of-paperless-in-the-browser)
- **save, pause or disconnect, or let a group look after the page:** [Saving, pausing and disconnecting](https://dennis-otto.github.io/paperless-sync/guide.html#saving-pausing-and-disconnecting) · [Delegating the settings](https://dennis-otto.github.io/paperless-sync/guide.html#delegating-the-settings)
- **choose who gets the documents: one user, each owner, or everyone with a tag:** [Target user and tags](https://dennis-otto.github.io/paperless-sync/guide.html#target-user-and-tags) · [Folder ownership](https://dennis-otto.github.io/paperless-sync/guide.html#folder-ownership) · [Per-user ownership](https://dennis-otto.github.io/paperless-sync/guide.html#per-user-ownership) · [Uploads until they have their owner](https://dennis-otto.github.io/paperless-sync/guide.html#uploads-until-they-have-their-owner) · [Documents that wait for their owner](https://dennis-otto.github.io/paperless-sync/guide.html#documents-that-wait-for-their-owner) · [Documents that Paperless shares](https://dennis-otto.github.io/paperless-sync/guide.html#documents-that-paperless-shares) · [Tags that a user may see](https://dennis-otto.github.io/paperless-sync/guide.html#tags-that-a-user-may-see) · [A saved view for one user](https://dennis-otto.github.io/paperless-sync/guide.html#a-saved-view-for-one-user)
- **shape the folders and the file names:** [Folder names](https://dennis-otto.github.io/paperless-sync/guide.html#folder-names) · [Path template variables](https://dennis-otto.github.io/paperless-sync/guide.html#path-template-variables) · [Storage paths of Paperless](https://dennis-otto.github.io/paperless-sync/guide.html#storage-paths-of-paperless) · [Conflict policy](https://dennis-otto.github.io/paperless-sync/guide.html#conflict-policy)
- **keep documents out of the archive, or mirror a part of them:** [Which documents the archive mirrors](https://dennis-otto.github.io/paperless-sync/guide.html#which-documents-the-archive-mirrors) · [Mirror a saved view](https://dennis-otto.github.io/paperless-sync/guide.html#mirror-a-saved-view) · [A tag that is renamed or deleted in Paperless](https://dennis-otto.github.io/paperless-sync/guide.html#a-tag-that-is-renamed-or-deleted-in-paperless)
- **have the metadata and the tags of Paperless in Nextcloud too:** [Metadata next to the archive](https://dennis-otto.github.io/paperless-sync/guide.html#metadata-next-to-the-archive) · [Tags in Nextcloud](https://dennis-otto.github.io/paperless-sync/guide.html#tags-in-nextcloud)
- **send files to Paperless: from a folder, from Files or by a rule:** [Nextcloud inbox](https://dennis-otto.github.io/paperless-sync/guide.html#nextcloud-inbox) · [Tags of the inbox](https://dennis-otto.github.io/paperless-sync/guide.html#tags-of-the-inbox) · [Owner of imported documents](https://dennis-otto.github.io/paperless-sync/guide.html#owner-of-imported-documents) · [Send from Files](https://dennis-otto.github.io/paperless-sync/guide.html#send-from-files) · [Send by a rule of Flow](https://dennis-otto.github.io/paperless-sync/guide.html#send-by-a-rule-of-flow)
- **decide what a deletion in Paperless does in Nextcloud:** [Deletion safety](https://dennis-otto.github.io/paperless-sync/guide.html#deletion-safety)
- **decide when runs start and how much each does:** [Background jobs](https://dennis-otto.github.io/paperless-sync/guide.html#background-jobs) · [Batch size](https://dennis-otto.github.io/paperless-sync/guide.html#batch-size) · [Changes within seconds](https://dennis-otto.github.io/paperless-sync/guide.html#changes-within-seconds)
- **see what a run did, find a document, or hear of a failure:** [Status, report and log](https://dennis-otto.github.io/paperless-sync/guide.html#status-report-and-log) · [Look up a document](https://dennis-otto.github.io/paperless-sync/guide.html#look-up-a-document) · [Activity](https://dennis-otto.github.io/paperless-sync/guide.html#activity) · [Being notified](https://dennis-otto.github.io/paperless-sync/guide.html#being-notified)
- **work in a shell or a script:** [Command line](https://dennis-otto.github.io/paperless-sync/guide.html#command-line)

</details>

<!-- --8<-- [start:help] -->

## Help and feedback

- **A question** about the set-up, or whether the app can do something: ask in the [Q&A discussions](https://github.com/Dennis-Otto/paperless-sync/discussions/categories/q-a), where the answer stays for the next person who asks.
- **A bug**: open a [bug report](https://github.com/Dennis-Otto/paperless-sync/issues/new?template=bug_report.yml) with the versions of the app and of Nextcloud. Report a vulnerability [privately](https://github.com/Dennis-Otto/paperless-sync/security/advisories/new) instead.
- **An idea**: suggest it in a [feature request](https://github.com/Dennis-Otto/paperless-sync/issues/new?template=feature_request.yml).
- **If it works for you**: [rate it in the Nextcloud App Store](https://apps.nextcloud.com/apps/paperless_sync), so that others find it, star the [repository](https://github.com/Dennis-Otto/paperless-sync), or [support its development](https://github.com/sponsors/Dennis-Otto).

<!-- --8<-- [end:help] -->

## Development

Contributions and translations are welcome. [CONTRIBUTING.md](CONTRIBUTING.md) says how a change gets in, [Development](docs/development.md) how to build, check and test the app, and [Translate Paperless Sync](docs/development.md#translate-paperless-sync) how to correct a text or add a language: the French, Spanish, Dutch and Chinese texts were drafted with the help of an AI and wait for native speakers. The project follows [GOVERNANCE.md](GOVERNANCE.md), [SUPPORT.md](SUPPORT.md) and the [code of conduct](CODE_OF_CONDUCT.md).

## Quality and security

[![CI](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/ci.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/ci.yml)
[![Docker E2E](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/e2e.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/e2e.yml)
[![Secret scan and dependency review](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/quick-checks.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/quick-checks.yml)
[![CodeQL](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/codeql.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/codeql.yml)
[![SBOM](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/sbom.yml/badge.svg)](https://github.com/Dennis-Otto/paperless-sync/actions/workflows/sbom.yml)
[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/Dennis-Otto/paperless-sync/badge)](https://scorecard.dev/viewer/?uri=github.com/Dennis-Otto/paperless-sync)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/15277/badge)](https://www.bestpractices.dev/projects/15277)
[![REUSE](https://api.reuse.software/badge/github.com/Dennis-Otto/paperless-sync)](https://api.reuse.software/info/github.com/Dennis-Otto/paperless-sync)

Every change passes the unit tests, which run every line of the app, the end-to-end tests against every supported Nextcloud version and the security checks, and every release is signed, with an SBOM and build provenance: [Automation](docs/automation.md) shows each workflow behind it. The [security design](docs/security.md) says what the app protects and how; report a vulnerability [privately](https://github.com/Dennis-Otto/paperless-sync/security/advisories/new).

## License

[AGPL-3.0-or-later](LICENSE)
