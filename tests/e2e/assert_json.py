#!/usr/bin/env python3

# SPDX-FileCopyrightText: 2026 Dennis Otto
# SPDX-License-Identifier: AGPL-3.0-or-later

import json
import re
import sys
from urllib.parse import quote

mode = sys.argv[1]
# A value that the mode compares with, such as the time of an earlier run.
argument = sys.argv[2] if len(sys.argv) > 2 else ""
payload = json.load(sys.stdin)
serialized = json.dumps(payload, sort_keys=True)

# The tokens of the accounts of the mock, the token of its superuser, which the setup of the
# account takes once, and the start of the tokens of the accounts that the setup creates.
TOKENS = ("e2e-only-token", "e2e-view-only-token", "e2e-no-ui-settings-token", "e2e-superuser-only-token", "e2e-token-of-")
if any(token in serialized for token in TOKENS):
    raise AssertionError("A response exposed a synthetic Paperless token")


def expect(key, value):
    actual = payload.get(key)
    if actual != value:
        raise AssertionError(f"{mode}: expected {key}={value!r}, got {actual!r}; payload={payload!r}")


# Every line of the connection checklist with the export and the inbox on, in its order.
CHECKLIST = ["paperless", "documents", "trash", "correspondents", "document_types", "storage_paths", "tags", "upload", "folder"]


def checks():
    """The lines of the connection checklist of the answer, by their ID, in their order."""
    lines = payload.get("checks")
    if not isinstance(lines, list):
        raise AssertionError(f"{mode}: the answer has no checklist: {payload!r}")
    return {line["id"]: line for line in lines}


def expect_line(line_id, status, message=None, hint=None):
    line = checks().get(line_id)
    if line is None or line["status"] != status:
        raise AssertionError(f"{mode}: expected the line {line_id} {status}, got {line!r}")
    if message is not None and line["message"] != message:
        raise AssertionError(f"{mode}: the line {line_id} says {line['message']!r} instead of {message!r}")
    if hint is not None and line["hint"] != hint:
        raise AssertionError(f"{mode}: the line {line_id} advises {line['hint']!r} instead of {hint!r}")


# What the checklist says of the account of the view-only token of the mock.
def expect_view_only_checklist():
    if list(checks()) != CHECKLIST:
        raise AssertionError(f"{mode}: the checklist has the lines {list(checks())!r}")
    expect_line("paperless", "passed", "Paperless-ngx 3.3.0 answers at this URL.")
    expect_line("documents", "passed", "Visible to the account: 1")
    expect_line(
        "tags",
        "failed",
        "The account may not view them (HTTP 403).",
        "In Paperless, under Users & Groups, give the account the permission View for Tags.",
    )
    expect_line(
        "upload",
        "failed",
        "The account may neither add documents nor view the tasks that import them.",
        "In Paperless, under Users & Groups, give the account the permissions Add for Documents and View for Paperless Tasks.",
    )
    # It sees the document of the account of the app, which the trash of Paperless leaves out.
    expect_line(
        "trash",
        "warning",
        "Visible to the account: 0",
        "Synchronization works despite this note; only deletions in Paperless arrive later. "
        "Paperless shows an account in its trash only its own documents and those without an owner, "
        "and the account sees documents of other owners: 1. "
        "When one of them is deleted, its copy moves to the deleted folder only after the runs set in \"Required consecutive missing scans\". "
        "Keep \"Also delete copies of documents that disappeared without passing the Paperless trash\" off, so that such a copy is not deleted. "
        "Optional: make the account of the app their owner, and deletions arrive with the next run. "
        "This does not go together with per-user ownership.",
    )
    for line_id in ("correspondents", "document_types", "storage_paths", "folder"):
        expect_line(line_id, "passed")


def expect_action(action):
    if action not in payload.get("actions", []):
        raise AssertionError(f"{mode}: the run lists no action {action!r}: {payload!r}")


ARCHIVE = "Documents/Paperless/Archive/Example GmbH/Invoice/2026"


if mode == "config":
    expect("paperlessUrl", "http://paperless-mock:8080")
    expect("targetUser", "sync-target")
    expect("tokenConfigured", True)
    expect("permanentDelete", True)
    expect("paperlessLocalNetwork", True)
    # A save with a token entered tests the connection first, with every line of the checklist.
    expect("connectionTested", True)
    if list(checks()) != CHECKLIST:
        raise AssertionError(f"{mode}: the checklist has the lines {list(checks())!r}")
    for line_id in CHECKLIST:
        expect_line(line_id, "passed")
    expect_line("folder", "passed", "sync-target may create files in Documents/Paperless.")
elif mode == "checklist-view-only":
    # Test connection lists every check of the settings in the form, without saving them.
    if set(payload) != {"checks"}:
        raise AssertionError(f"{mode}: the test answers with more than its checklist: {payload!r}")
    expect_view_only_checklist()
elif mode == "checklist-no-ui-settings":
    # Every list passes, but without View for UI Settings, Paperless names neither the
    # permissions nor the ID of the account.
    if set(payload) != {"checks"} or list(checks()) != CHECKLIST:
        raise AssertionError(f"{mode}: the test answers with another checklist: {payload!r}")
    for line_id in ("paperless", "documents", "correspondents", "document_types", "storage_paths", "tags", "folder"):
        expect_line(line_id, "passed")
    expect_line(
        "trash",
        "warning",
        hint="Synchronization works despite this note; only deletions in Paperless arrive later. "
        "Paperless shows an account in its trash only its own documents and those without an owner, "
        "so the copy of a deleted document of another owner moves to the deleted folder only after the runs set in \"Required consecutive missing scans\". "
        "Keep \"Also delete copies of documents that disappeared without passing the Paperless trash\" off, so that such a copy is not deleted. "
        "Optional: make the account of the app the owner of the documents to mirror, and deletions arrive with the next run. "
        "This does not go together with per-user ownership. "
        "Give the account the permission View for UI Settings, so that this checklist can check the owners.",
    )
    expect_line(
        "upload",
        "warning",
        "Paperless did not say whether the account may add documents and view the tasks that import them.",
        "In Paperless, under Users & Groups, give the account the permission View for UI Settings, so that this checklist can read its permissions. "
        "The inbox needs Add for Documents and View for Paperless Tasks.",
    )
elif mode == "checklist-redirect":
    # Nextcloud follows no redirect of the app, so the checklist ends with the line that names it.
    if set(payload) != {"checks"} or payload["checks"][0]["id"] != "paperless":
        raise AssertionError(f"{mode}: the test answers with another checklist: {payload!r}")
    expect_line(
        "paperless",
        "failed",
        "Paperless, or a proxy in front of it, redirects to http://paperless-mock:8080/api/documents/ (HTTP 301).",
        "Enter http://paperless-mock:8080 as the URL of Paperless. Paperless Sync follows no redirect: "
        "it would send the token to another address, or turn an upload into a request without its file.",
    )
    if checks()["paperless"]["setting"] != "paperless_url":
        raise AssertionError(f"{mode}: the line of Paperless names no setting: {payload!r}")
elif mode == "saved-with-failures":
    # A permission that one module needs is saved with the settings, and the checklist says what to do.
    expect("tokenConfigured", True)
    expect("connectionTested", True)
    expect_view_only_checklist()
elif mode == "local-network-refused":
    expect(
        "message",
        "Nextcloud blocks connections to local addresses such as paperless-mock. "
        'If Paperless runs in your network, turn on "Paperless runs in my local network" '
        "and save the settings.",
    )
    expect("setting", "paperless_local_network")
    if list(checks()) != ["paperless", "folder"]:
        raise AssertionError(f"{mode}: a refused address ends the checks of Paperless: {payload!r}")
    expect_line("paperless", "failed")
    if checks()["paperless"]["setting"] != "paperless_local_network":
        raise AssertionError(f"{mode}: the line of Paperless names no setting: {payload!r}")
elif mode == "dry-run":
    expect("dryRun", True)
    expect("exported", 1)
    expect("errors", 0)
    if not any(str(action).startswith("EXPORT P123:") for action in payload.get("actions", [])):
        raise AssertionError(f"Dry-run export action missing: {payload!r}")
elif mode == "preview":
    expect("connected", True)
    expect(
        "template",
        "{{ owner_username }}/{{ created_month_name }}/{{ asn }} {{ title }} {{ custom_fields.Invoice number }} ({{ page_count }} pages) [P{{ id }}]",
    )
    expect(
        "paths",
        [
            {
                "id": 123,
                "title": "Monthly invoice",
                "path": "e2e-owner/August/42 Monthly invoice INV-2026-08 (2 pages) [P123].pdf",
                "skipped": False,
            }
        ],
    )
elif mode == "dry-run-unsaved":
    expect("dryRun", True)
    expect("unsavedSettings", True)
    expect("importsSubmitted", 0)
    expect("errors", 0)
    expect_action("EXPORT P123: Documents/Paperless/Archive/2026/Monthly invoice [P123].pdf")
elif mode == "dry-run-other-user":
    expect(
        "message",
        "A dry-run of unsaved settings uses the saved connection to Paperless and the saved users who get the documents. "
        "Save the settings to try others.",
    )
    expect("setting", "target_user")
elif mode == "export":
    expect("dryRun", False)
    expect("exported", 1)
    expect("errors", 0)
    if not any(str(action).startswith("EXPORT P123:") for action in payload.get("actions", [])):
        raise AssertionError(f"The run lists no export: {payload!r}")
elif mode.startswith("exit-"):
    # occ paperless_sync:run exits with 1 when the run had errors of single documents, else with 0.
    code = int(mode.removeprefix("exit-"))
    if (code == 1) != (payload.get("errors", 0) > 0) or payload.get("dryRun") is not False:
        raise AssertionError(f"occ paperless_sync:run exited with {code} after this report: {payload!r}")
elif mode == "queued":
    # "Synchronize now" answers before the run starts, with the status that the page follows.
    expect("queued", True)
    if payload.get("status", {}).get("state") != "queued":
        raise AssertionError(f"The answer of a queued run brings no queued status: {payload!r}")
elif mode == "worker":
    # The second run of "Synchronize now" in a worker that keeps running, after the settings page
    # turned the archive export off: a run that reads no document of Paperless, which the worker
    # makes only when it reads the settings anew, and not one with the export of its first run.
    expect("state", "completed")
    expect("error", "")
    summary = payload.get("summary", {})
    if summary.get("dryRun") is not False or summary.get("activeDocuments") != 0:
        raise AssertionError(f"worker: the run read the documents of Paperless, as with the export of the worker's first run: {summary!r}")
elif mode == "getting-started":
    # The getting-started checklist of a status of the settings page: its five steps in their
    # order, each in the state of the argument, complete once the first run succeeded, and the
    # estimate of the first synchronization, which needs the documents of a dry-run.
    setup = payload.get("setup", {})
    steps = setup.get("steps", [])
    if [step.get("id") for step in steps] != ["connect", "owner", "dry-run", "schedule", "first-run"]:
        raise AssertionError(f"getting-started: the steps are not those of the checklist: {setup!r}")
    states = [step.get("state") for step in steps]
    if " ".join(states) != argument or setup.get("complete") is not (states[4] == "done"):
        raise AssertionError(f"getting-started: expected the states {argument}, got {setup!r}")
    estimate = setup.get("estimate", "")
    expected = ("Paperless has ", "The last dry-run found no document") if states[2] == "done" else ("A dry-run counts the documents",)
    if not estimate.startswith(expected):
        raise AssertionError(f"getting-started: the estimate doesn't match the dry-run: {estimate!r}")
elif mode == "status-export":
    # The run that the background job made, as the status of the settings page shows it.
    expect("state", "completed")
    report = payload.get("report", {})
    if report.get("dryRun") is not False or report.get("exported") != 1:
        raise AssertionError(f"The status keeps no report of the export of the background job: {payload!r}")
    if not any(str(action).startswith("EXPORT P123:") for action in report.get("actions", [])):
        raise AssertionError(f"The status lists no export: {payload!r}")
elif mode == "export-stopped":
    expect("exported", 0)
    expect("errors", 1)
    actions = [str(action) for action in payload.get("actions", [])]
    if not any(action.startswith("ERROR: P123: Not enough free space in Nextcloud") for action in actions):
        raise AssertionError(f"The full quota is not reported as the error of the document: {payload!r}")
    if not any(action.startswith("EXPORT STOPPED:") for action in actions):
        raise AssertionError(f"The full quota does not stop the exports: {payload!r}")
elif mode == "move":
    expect("moved", 1)
    expect("exported", 0)
    expect("errors", 0)
elif mode == "storage-paths-dry-run":
    # With the setting on, the dry-run shows the move of P123 to the path of its storage path.
    expect("dryRun", True)
    expect("moved", 1)
    expect("errors", 0)
    expect_action("MOVE P123: Documents/Paperless/Archive/Household/2026/Monthly invoice corrected [P123].pdf")
elif mode == "storage-paths-logic":
    # A storage path with logic of Jinja keeps its document with the path template, and the
    # report names it once.
    expect("moved", 1)
    expect("errors", 0)
    expect_action(f"MOVE P123: {ARCHIVE}/2026-08-26 - Monthly invoice corrected [P123].pdf")
    notices = [entry for entry in payload.get("entries", []) if entry.get("type") == "storage-paths-unsupported"]
    if notices != [{"type": "storage-paths-unsupported", "values": {"names": "Correspondents", "count": 1}}]:
        raise AssertionError(f"The run does not name the storage path that the archive can't follow once: {payload!r}")
elif mode == "excluded":
    expect("removedExcluded", 1)
    expect("errors", 0)
elif mode == "included":
    # The save takes the spelling of the tag as typed, each name once.
    expect("includedTags", "private")
elif mode == "not-included":
    # The document has no tag to mirror, so the run leaves it out and exports nothing.
    expect("exported", 0)
    expect("skipped", 1)
    expect("errors", 0)
elif mode == "views":
    if payload != {"views": [{"id": 3, "name": "Household invoices"}]}:
        raise AssertionError(f"views: the page gets other saved views: {payload!r}")
elif mode in ("view", "view-renamed"):
    # The view shows both documents, so nothing changes, whatever its name.
    expect("unchanged", 2)
    expect("removedExcluded", 0)
    expect("errors", 0)
    if mode == "view-renamed":
        expect_action("SAVED VIEW RENAMED: Paperless renamed the saved view Household invoices to Invoices of the household, whose documents the archive mirrors as before.")
elif mode == "view-copies-stay":
    # An answer without documents removes no copy, whether the view is empty or its search finds nothing yet.
    expect("removedExcluded", 0)
    expect("moved", 0)
    expect("errors", 0)
    if not any(str(action).startswith("COPIES STAY (2): the saved view Household invoices shows no document at all") for action in payload.get("actions", [])):
        raise AssertionError(f"view-copies-stay: the report doesn't say why the copies stay: {payload!r}")
elif mode in ("user-view-empty", "user-view-deleted"):
    # The archive of the user with the view stays as it is, and the others go on.
    expect("removedReassigned", 0)
    expect("removedExcluded", 0)
    expect("errors", 0 if mode == "user-view-empty" else 1)
    says = "[e2e-other] COPIES STAY (1): the saved view" if mode == "user-view-empty" else "[e2e-other] ERROR: Archive of e2e-other: Paperless does not show the account of the app the saved view"
    if not any(str(action).startswith(says) for action in payload.get("actions", [])):
        raise AssertionError(f"{mode}: the report doesn't say why the copy stays: {payload!r}")
elif mode == "view-followed":
    expect("removedExcluded", 1)
    expect("unchanged", 1)
    expect("errors", 0)
    expect_action(f"REMOVE EXCLUDED P123: {ARCHIVE}/2026-08-26 - Monthly invoice corrected [P123].pdf")
elif mode in ("view-saved", "view-off"):
    expect("savedView", 3 if mode == "view-saved" else 0)
elif mode == "import-fields":
    expect("importsSubmitted", 1)
    expect("errors", 0)
    expect_action("IMPORT: Documents/Paperless/Inbox/Type=Invoice/Correspondent=Example GmbH/Invoice number=INV-7/bill.pdf (tags: Scanned; document type: Invoice; correspondent: Example GmbH; custom fields: Invoice number=INV-7)")
elif mode == "mock-fields":
    bill = [upload for upload in payload.get("uploads", []) if upload.get("filename") == "bill.pdf"]
    if len(bill) != 1 or bill[0].get("fields") != {"correspondent": 4, "document_type": 7}:
        raise AssertionError(f"mock-fields: the upload of bill.pdf has another correspondent or document type: {bill!r}")
    if bill[0].get("values") != {"1": "INV-7"}:
        raise AssertionError(f"mock-fields: the upload of bill.pdf has other values of custom fields: {bill!r}")
elif mode == "trash":
    expect("movedToTrash", 1)
    expect("errors", 0)
elif mode == "scan-incomplete":
    expect("permanentlyDeleted", 0)
    expect("movedToTrash", 0)
    expect("errors", 0)
    actions = [str(action) for action in payload.get("actions", [])]
    if not any(action.startswith("SCAN INCOMPLETE:") for action in actions):
        raise AssertionError(f"The incomplete scan is not reported: {payload!r}")
    if any(action.startswith(("WAIT ", "MISSING ", "DELETE ")) for action in actions):
        raise AssertionError(f"An incomplete scan counted a document as missing: {payload!r}")
elif mode == "missing-wait":
    expect("permanentlyDeleted", 0)
    if not any(str(action).startswith("WAIT P123:") for action in payload.get("actions", [])):
        raise AssertionError(f"Missing-document grace action absent: {payload!r}")
elif mode == "deletion-off":
    expect("dryRun", True)
    expect("permanentlyDeleted", 0)
    expect("movedToTrash", 0)
    expect("errors", 0)
    if any(str(action).startswith(("DELETE ", "MISSING ")) for action in payload.get("actions", [])):
        raise AssertionError(f"With permanent deletion off, a document purged from the trash lost its copy: {payload!r}")
elif mode == "tags-dry-run":
    # A dry-run shows the tag of Paperless that the copy gets, and that a user of Nextcloud made a
    # tag of the name of the other one already, so the copy goes without it.
    expect("dryRun", True)
    expect("tagged", 1)
    expect("errors", 0)
    if "TAGS P123: +insurance" not in payload.get("actions", []):
        raise AssertionError(f"The dry-run lists no tags of the copy: {payload!r}")
    if {"type": "tags-taken", "values": {"names": "Tax, 2026", "count": 1}} not in payload.get("entries", []):
        raise AssertionError(f"The dry-run does not say that a user made the tag Tax, 2026: {payload!r}")
elif mode == "tags-run":
    # The run gives the copy, which stays as it is, its tags.
    expect("unchanged", 1)
    expect("tagged", 1)
    expect("exported", 0)
elif mode == "tags-renamed":
    # Paperless renamed the tag: so does the run in Nextcloud, and no copy changes.
    expect("unchanged", 1)
    expect("tagged", 0)
    expect("errors", 0)
    if {"type": "tag-renamed", "values": {"setting": "nextcloud_tags", "from": "insurance", "to": "Policies", "named": 1}} not in payload.get("entries", []):
        raise AssertionError(f"The run does not say that the tag of Nextcloud took its new name: {payload!r}")
elif mode == "tags-removed":
    # Without the tags in Paperless, the copy loses the tag of the app.
    expect("tagged", 1)
    if "TAGS P123: -insurance" not in payload.get("actions", []):
        raise AssertionError(f"The run lists no removed tag: {payload!r}")
elif mode == "metadata-run":
    # The run that turns the metadata next to the archive on changes no copy.
    expect("unchanged", 1)
    expect("exported", 0)
    expect("errors", 0)
elif mode == "sidecar":
    # The sidecar of P123 holds what Paperless knows of the document, in names instead of IDs.
    expect("version", 1)
    expect("id", 123)
    expect("title", "Monthly invoice corrected")
    expect("correspondent", "Example GmbH")
    expect("document_type", "Invoice")
    expect("created", "2026-08-26")
    expect("archive_serial_number", 42)
    expect("notes", [{"note": "Paid on 1 September.", "created": "2026-09-01T09:00:00+02:00", "user": "e2e-owner"}])
    expect("custom_fields", [{"name": "Invoice number", "type": "string", "value": "INV-2026-08"}])
    expect("url", "http://paperless-mock:8080/documents/123/details")
    file = payload.get("file") or {}
    if file.get("version") != "archive" or len(file.get("sha256") or "") != 64:
        raise AssertionError(f"sidecar: the copy is the archive version with its SHA-256: {payload!r}")
elif mode == "deleted":
    expect("permanentlyDeleted", 1)
    expect("errors", 0)
elif mode == "import-submitted":
    expect("importsSubmitted", int(argument or 1))
    expect("errors", 0)
elif mode == "import-success":
    expect("importsSucceeded", 1)
    expect("errors", 0)
    # The ID of the document that Paperless created, from the result of its task.
    expect_action("IMPORT SUCCESS: Documents/Paperless/Inbox/Insurance/2026/policy.pdf -> P501")
elif mode in ("account-created", "account-updated"):
    # The setup of the account saved the settings with the token of the new account, and the
    # checklist of that token, with the permissions that the setup granted, fails nowhere.
    account = payload.get("account") or {}
    if account.get("username") != "e2e-app" or account.get("created") is not (mode == "account-created"):
        raise AssertionError(f"{mode}: the answer names another account: {account!r}")
    if "View for Documents" not in account.get("permissions", []) or "View for UI Settings" not in account.get("permissions", []):
        raise AssertionError(f"{mode}: the account lacks the permissions of every run: {account!r}")
    expect("tokenConfigured", True)
    expect("connectionTested", True)
    failed = [line for line in checks().values() if line["status"] == "failed"]
    if failed:
        raise AssertionError(f"{mode}: the checklist of the new account failed: {failed!r}")
    expect_line("folder", "passed")
elif mode == "account-exists":
    expect("exists", True)
    if not str(payload.get("message", "")).startswith("The user e2e-app exists in Paperless already."):
        raise AssertionError(f"{mode}: the answer doesn't ask before it changes the user: {payload!r}")
elif mode == "inbox-tags-checklist":
    # Test connection checks the permissions of the tags of the inbox: View and Add for Tags.
    expect_line("inbox_tags", "passed", "The account may view and create the tags that the inbox gives its files.")
elif mode == "inbox-tags-settings":
    if [payload.get("inboxFolderTags"), payload.get("inboxTags"), payload.get("inboxCreateTags")] != [True, "Scanned", True]:
        raise AssertionError(f"inbox-tags-settings: the tags of the inbox were not saved: {payload!r}")
elif mode == "import-tags":
    # The tag for every import and the folder 2026 are new, Insurance finds insurance.
    for action in (
        "NEW TAG: Scanned",
        "NEW TAG: 2026",
        "IMPORT: Documents/Paperless/Inbox/Insurance/2026/policy.pdf (tags: Scanned, insurance, 2026)",
    ):
        expect_action(action)
elif mode == "mock-tags":
    created = [(tag.get("name"), tag.get("matching_algorithm")) for tag in payload.get("createdTags", [])]
    # Without a match, Paperless assigns the new tags to no other document on its own.
    if created != [("Scanned", 0), ("2026", 0)]:
        raise AssertionError(f"mock-tags: unexpected new tags: {created!r}")
    policy = [upload for upload in payload.get("uploads", []) if upload.get("filename") == "policy.pdf"]
    if len(policy) != 1 or policy[0].get("tags") != [100, 11, 101]:
        raise AssertionError(f"mock-tags: the upload of policy.pdf has other tags: {policy!r}")
elif mode == "import-failed":
    expect("importsFailed", int(argument or 1))
    expect("errors", 0)
elif mode == "paperless":
    # The Paperless that the last run reached, and the version of its API that the app uses.
    expect("paperlessVersion", argument)
    expect("paperlessApiVersion", "9")
elif mode == "import-rejected":
    expect("importsFailed", 1)
    expect("importsSubmitted", 0)
    expect("errors", 0)
    if not any(
        str(action).startswith("IMPORT REJECTED: Documents/Paperless/Inbox/notes.bin:")
        and "File type application/octet-stream not supported" in str(action)
        for action in payload.get("actions", [])
    ):
        raise AssertionError(f"The run names no refusal with the reason of Paperless: {payload!r}")
elif mode == "import-set-aside":
    expect("setAside", 3)
    expect("importsSubmitted", 0)
    expect("errors", 0)
    actions = [str(action) for action in payload.get("actions", [])]
    for line in (
        "IMPORT SET ASIDE: Documents/Paperless/Inbox/backup.zip: archive",
        "IMPORT SET ASIDE: Documents/Paperless/Inbox/holiday.mp4: video",
        "IMPORT SET ASIDE: Documents/Paperless/Inbox/setup.EXE: program",
    ):
        if line not in actions:
            raise AssertionError(f"The run doesn't name {line!r}: {payload!r}")
    if not any(action.startswith("SET ASIDE: 3 files of the inbox") and "backup.zip, holiday.mp4, setup.EXE" in action for action in actions):
        raise AssertionError(f"The run has no notice of the files set aside: {payload!r}")
elif mode == "import-waiting":
    expect("importsFailed", 0)
    expect("importsSubmitted", 0)
    expect("skipped", 1)
    expect("errors", 0)
elif mode == "status-errors":
    # The run that the full quota stopped: its error stays in the status, for the settings page.
    expect("state", "completed-with-errors")
    report = payload.get("report", {})
    messages = [str(message) for message in report.get("errorMessages", [])]
    if not any(message.startswith("P123: Not enough free space in Nextcloud") for message in messages):
        raise AssertionError(f"The status keeps no error of the document: {payload!r}")
    if not any(str(action).startswith("EXPORT STOPPED:") for action in report.get("actions", [])):
        raise AssertionError(f"The status keeps no report of the run: {payload!r}")
    if payload.get("lastEnded", 0) < payload.get("lastStarted", 0) or payload.get("lastSuccess", 0) < 1:
        raise AssertionError(f"The times of the runs are wrong: {payload!r}")
elif mode == "status-errors-german":
    # The same status for an administrator who reads German: the settings page translates the
    # errors that the run kept in English, with their texts and parameters, which it leaves out.
    report = payload.get("report", {})
    messages = [str(message) for message in report.get("errorMessages", [])]
    if not any(message.startswith("P123: Nextcloud hat nicht genug freien Speicherplatz: Die Datei braucht ") for message in messages):
        raise AssertionError(f"The status keeps no German error of the document: {payload!r}")
    details = [str(entry.get("detail")) for entry in report.get("entries", []) if entry.get("type") == "error"]
    if not any(detail.startswith("P123: Nextcloud hat nicht genug freien Speicherplatz: ") for detail in details):
        raise AssertionError(f"The report has no German error entry: {payload!r}")
    if "errorRecord" in payload or "errorRecords" in report or any("error" in entry for entry in report.get("entries", [])):
        raise AssertionError(f"The status answers with the records of its errors: {payload!r}")
elif mode == "enabled":
    expect("enabled", True)
elif mode == "disabled":
    expect("enabled", False)
elif mode == "job":
    # The status after the background job: a complete run, not a dry-run, that exported
    # the document, after the last run of an hour ago.
    expect("state", "completed")
    expect("error", "")
    summary = payload.get("summary", {})
    if summary.get("dryRun") is not False or summary.get("exported") != 1 or summary.get("errors") != 0:
        raise AssertionError(f"The background job ran no complete export: {payload!r}")
    if not payload.get("lastCompleted", 0) > int(argument):
        raise AssertionError(f"The background job didn't complete a run after {argument}: {payload!r}")
elif mode == "restored":
    expect("moved", 1)
    expect("exported", 0)
    expect("movedToTrash", 0)
    expect("errors", 0)
    expect_action(f"MOVE P123: {ARCHIVE}/2026-08-26 - Monthly invoice corrected [P123].pdf")
elif mode == "mock-no-download":
    # A run that moved a copy back, or skipped a conflict, downloaded no document.
    expect("downloads", int(argument))
    expect("invalidAuth", 0)
elif mode == "conflict-skip":
    expect("conflictMode", "skip")
elif mode == "conflict-replace":
    expect("conflictMode", "replace")
elif mode == "conflict":
    expect("exported", 0)
    expect("unchanged", 1)
    expect("errors", 1)
    expect_action(f"ERROR: P124: Nextcloud file conflict at {ARCHIVE}/2026-08-26 - Annual statement [P124].pdf.")
elif mode == "conflict-replaced":
    expect("exported", 1)
    expect("unchanged", 1)
    expect("errors", 0)
    expect_action(f"EXPORT P124: {ARCHIVE}/2026-08-26 - Annual statement [P124].pdf")
elif mode == "left-out":
    # The scan left out P123, which Paperless still serves alone: no missing scan counts.
    expect("movedToTrash", 0)
    expect("permanentlyDeleted", 0)
    expect("unchanged", 1)
    expect("errors", 0)
    actions = [str(action) for action in payload.get("actions", [])]
    if any(action.startswith(("WAIT ", "MISSING ", "DELETE ")) for action in actions):
        raise AssertionError(f"left-out: a document that Paperless still has counted as missing: {payload!r}")
elif mode == "mock-left-out":
    # The run asked Paperless once for the document that the scan left out.
    if payload.get("leftOutReads") != [123]:
        raise AssertionError(f"mock-left-out: the run did not ask Paperless for P123 alone: {payload.get('leftOutReads')!r}")
elif mode == "vanished-wait":
    expect("movedToTrash", 0)
    expect("permanentlyDeleted", 0)
    expect("unchanged", 1)
    expect("errors", 0)
    expect_action("WAIT P123: missing run 1/2")
elif mode == "vanished":
    # After the grace runs, the copy of a document that vanished without the trash moves
    # to the deleted folder; it is never deleted, as direct deletion is not allowed.
    expect("movedToTrash", 1)
    expect("permanentlyDeleted", 0)
    expect("errors", 0)
    if not any(
        str(action).startswith("MISSING P123: Documents/Paperless/Archive/_Deleted/")
        for action in payload.get("actions", [])
    ):
        raise AssertionError(f"The vanished document didn't move to the deleted folder: {payload!r}")
elif mode == "vanished-kept":
    expect("movedToTrash", 0)
    expect("permanentlyDeleted", 0)
    expect("unchanged", 1)
    expect("errors", 0)
elif mode == "status":
    expect("state", "completed")
    expect("error", "")
    expect("paperlessVersion", "3.3.0")
    expect("paperlessApiVersion", "9")
    # The schedule is off in these tests.
    expect("nextRun", None)
    if not isinstance(payload.get("summary"), dict):
        raise AssertionError(f"Status summary is missing: {payload!r}")
    report = payload.get("report", {})
    if report.get("errorMessages") != [] or report.get("dryRun") is not False:
        raise AssertionError(f"The status keeps no report of the last run: {payload!r}")
    if payload.get("lastSuccess") != payload.get("lastEnded"):
        raise AssertionError(f"The last run, without errors, is not the last successful one: {payload!r}")
elif mode == "mock-after-move":
    expect("downloads", 1)
    if payload.get("metadataRequests", 0) < 1:
        raise AssertionError(f"Metadata-only move did not request a checksum: {payload!r}")
    expect("invalidAuth", 0)
    # Every run asked for the documents by their IDs, the live path preview for the newest ones,
    # and both for the fields that the app reads, without the text of the documents.
    scans = payload.get("documentScans", [])
    if sum(scan.get("ordering") == "id" for scan in scans) < 4:
        raise AssertionError(f"Expected a scan of the documents by their IDs in every run: {scans!r}")
    for scan in scans:
        fields = scan.get("fields", "").split(",")
        if (
            scan.get("ordering") not in ("id", "-added")
            or "title" not in fields
            or "content" in fields
            or "notes" in fields
        ):
            raise AssertionError(f"A scan asked for more of the documents than the app reads: {scan!r}")
elif mode == "names":
    # Every name within the bytes of Nextcloud, with the marker and the extension whole;
    # the paths go to standard output, for run.sh to read through WebDAV.
    folder = "Example GmbH/Invoice/2026/2026-08-26 - "
    expected = {
        201: folder + "Refund $100 from Shop $1 ${1}0 {{ correspondent }} [P201].pdf",
        202: folder + "株" * 64 + " [P202].pdf",
        203: folder + "😀" * 48 + " [P203].pdf",
        204: "Ж" * 100 + "/Invoice/2026/2026-08-26 - Monthly invoice [P204].pdf",
    }
    expect("exported", 4)
    expect("errors", 0)
    for document_id, relative in expected.items():
        path = f"Documents/Paperless/Archive/{relative}"
        if f"EXPORT P{document_id}: {path}" not in payload.get("actions", []):
            raise AssertionError(f"names: no export of P{document_id} to {path}: {payload!r}")
        *folders, name = relative.split("/")
        if len(name.encode()) > 217 or any(len(part.encode()) > 200 for part in folders):
            raise AssertionError(f"names: {relative} has a name longer than Nextcloud allows")
        print(quote(path))
elif mode == "mock-final":
    # The first export, the revised content and the original one again, the newest version of the
    # document and its first file again, the export that the full quota stopped after its download,
    # and the export after it.
    expect("downloads", 7)
    expect("invalidAuth", 0)
    uploads = payload.get("uploads", [])
    if sorted(item.get("filename") for item in uploads) != ["bill.pdf", "broken.pdf", "cancelled.pdf", "copy.pdf", "policy.pdf"]:
        raise AssertionError(f"Unexpected upload filenames: {uploads!r}")
    if not all(item.get("containsFixture") is True for item in uploads):
        raise AssertionError(f"Uploaded fixtures were not transferred intact: {uploads!r}")
    expect("refusedUploads", ["notes.bin"])
    # Every request of the app asks for version 9 of the API of Paperless.
    if set(payload.get("apiVersions", {})) != {"9"}:
        raise AssertionError(f"Requests asked for other API versions of Paperless than 9: {payload.get('apiVersions')!r}")
    # No request asks for HTTP/2 over http://, which a Paperless may close without an answer (#542).
    expect("h2cUpgrades", [])
elif mode == "activity-none":
    entries = payload["ocs"]["data"]
    if entries:
        raise AssertionError(f"activity-none: the stream has entries: {entries!r}")
elif mode == "activity-export":
    # The run by hand of an administrator: one entry for the target user, which names the
    # file that the run wrote, with its link, and belongs to the archive folder.
    entries = payload["ocs"]["data"]
    if len(entries) != 1:
        raise AssertionError(f"activity-export: expected one entry, got {entries!r}")
    entry = entries[0]
    name = "2026-08-26 - Monthly invoice [P123].pdf"
    if entry.get("app") != "paperless_sync" or entry.get("type") != "paperless_sync":
        raise AssertionError(f"activity-export: the entry is not one of the app: {entry!r}")
    if entry.get("subject") != f"Paperless Sync added or updated 1 document: {name}":
        raise AssertionError(f"activity-export: unexpected subject: {entry!r}")
    template, objects = entry["subject_rich"]
    if template != "Paperless Sync added or updated 1 document: {file1}":
        raise AssertionError(f"activity-export: unexpected rich subject: {entry!r}")
    file = objects.get("file1", {})
    if file.get("type") != "file" or file.get("path") != f"{ARCHIVE}/{name}" or not file.get("link", "").endswith(f"/f/{file.get('id')}"):
        raise AssertionError(f"activity-export: the file has no link: {entry!r}")
    if entry.get("user") != "e2e-admin":
        raise AssertionError(f"activity-export: the run by hand names no author: {entry!r}")
    if entry.get("object_type") != "files" or entry.get("object_name") != "Documents/Paperless/Archive":
        raise AssertionError(f"activity-export: the entry does not belong to the archive folder: {entry!r}")
    if not entry.get("icon", "").endswith("/img/app-dark.svg"):
        raise AssertionError(f"activity-export: the entry has not the black icon of the app, img/app-dark.svg: {entry!r}")
elif mode == "activity-job":
    entry = payload["ocs"]["data"][0]
    if entry.get("user") != "" or not str(entry.get("subject", "")).startswith("Paperless Sync added or updated 1 document: "):
        raise AssertionError(f"activity-job: the scheduled run has no entry of its own: {entry!r}")
elif mode == "activity-imports":
    entries = {str(entry.get("subject")): entry for entry in payload["ocs"]["data"]}
    imported = entries.get("policy.pdf was imported into Paperless as P501")
    if imported is None:
        raise AssertionError(f"activity-imports: no entry of the import: {list(entries)!r}")
    document = imported["subject_rich"][1].get("document", {})
    if document.get("link") != "http://paperless-mock:8080/documents/501/details":
        raise AssertionError(f"activity-imports: the new document has no link to Paperless: {imported!r}")
    failed = entries.get("Paperless could not import broken.pdf")
    if failed is None or failed.get("message") != "broken.pdf: Synthetic unsupported mime type":
        raise AssertionError(f"activity-imports: no entry of the failed import with its reason: {list(entries)!r}")
    cancelled = entries.get("Paperless could not import cancelled.pdf")
    if cancelled is None or not str(cancelled.get("message")).startswith("Paperless cancelled the task before it finished (REVOKED)"):
        raise AssertionError(f"activity-imports: no entry of the revoked import with its reason: {list(entries)!r}")
    duplicate = entries.get("Paperless could not import copy.pdf")
    if duplicate is None or "It is a duplicate of" not in str(duplicate.get("message")):
        raise AssertionError(f"activity-imports: no entry of the duplicate with its reason: {list(entries)!r}")
    if failed["subject_rich"][1]["file"].get("path") != "Documents/Paperless/Errors/broken.pdf":
        raise AssertionError(f"activity-imports: the failed import does not link the file in the error folder: {failed!r}")
    refused = entries.get("Paperless refused notes.bin; it stays in the inbox until it changes")
    if refused is None or "File type application/octet-stream not supported" not in str(refused.get("message")):
        raise AssertionError(f"activity-imports: no entry of the refusal with its reason: {list(entries)!r}")
    submitted = [subject for subject in entries if subject == "Paperless Sync sent 1 file to Paperless"]
    if not submitted:
        raise AssertionError(f"activity-imports: no entry of the uploads: {list(entries)!r}")
elif mode == "notifications-imports":
    # The target user has a notification for every import that failed or was refused, with the
    # reason of Paperless, and one that leads to the file in the error folder.
    entries = {str(entry.get("subject")): entry for entry in payload["ocs"]["data"] if entry.get("app") == "paperless_sync"}
    failed = entries.get("Paperless could not import broken.pdf")
    if failed is None or failed.get("message") != "broken.pdf: Synthetic unsupported mime type":
        raise AssertionError(f"notifications-imports: no notification of the failed import with its reason: {list(entries)!r}")
    if failed.get("object_type") != "import" or not str(failed.get("link", "")).endswith(f"/f/{failed.get('object_id')}"):
        raise AssertionError(f"notifications-imports: the failed import does not lead to its file: {failed!r}")
    if failed["subjectRichParameters"]["file"].get("path") != "Documents/Paperless/Errors/broken.pdf":
        raise AssertionError(f"notifications-imports: the failed import does not name the file in the error folder: {failed!r}")
    refused = entries.get("Paperless refused notes.bin; it stays in the inbox until it changes")
    if refused is None or "File type application/octet-stream not supported" not in str(refused.get("message")):
        raise AssertionError(f"notifications-imports: no notification of the refusal with its reason: {list(entries)!r}")
    if any(subject.endswith("was imported into Paperless") or " as P" in subject for subject in entries):
        raise AssertionError(f"notifications-imports: a successful import notified the user: {list(entries)!r}")
elif mode == "mock-sent":
    # The file sent from Files reached Paperless once, intact.
    sent = [upload for upload in payload.get("uploads", []) if upload.get("filename") == "receipt.pdf"]
    if len(sent) != 1 or sent[0].get("containsFixture") is not True:
        raise AssertionError(f"mock-sent: the sent file did not reach Paperless once and intact: {payload.get('uploads')!r}")
elif mode == "mock-flow":
    # The file that the rule of Flow matched reached Paperless once, intact, with the tags of the
    # rule, Private (10) and insurance (11); the file that it didn't match stayed.
    sent = [upload for upload in payload.get("uploads", []) if upload.get("filename") == "scan-insurance.pdf"]
    if len(sent) != 1 or sent[0].get("containsFixture") is not True:
        raise AssertionError(f"mock-flow: the file of the rule did not reach Paperless once and intact: {payload.get('uploads')!r}")
    if not {10, 11} <= set(sent[0].get("tags", [])):
        raise AssertionError(f"mock-flow: the file of the rule did not get the tags Private and insurance: {sent[0]!r}")
    if any(upload.get("filename") == "holiday.pdf" for upload in payload.get("uploads", [])):
        raise AssertionError(f"mock-flow: a file that the rule did not match reached Paperless: {payload.get('uploads')!r}")
elif mode == "notifications-flow":
    # A rule may send many files, so its owner hears of an import that failed alone.
    entries = [entry for entry in payload["ocs"]["data"] if entry.get("app") == "paperless_sync" and entry.get("object_type") == "send"]
    if entries:
        raise AssertionError(f"notifications-flow: the owner of a file of a rule heard of an import that worked: {entries!r}")
elif mode == "notifications-sent":
    # Its sender hears that Paperless has it, and the notification opens the new document.
    entries = [entry for entry in payload["ocs"]["data"] if entry.get("app") == "paperless_sync" and entry.get("object_type") == "send"]
    if len(entries) != 1 or entries[0].get("subject") != "receipt.pdf is in Paperless now":
        raise AssertionError(f"notifications-sent: expected one notification that Paperless has receipt.pdf: {entries!r}")
    if not re.fullmatch(r"https?://[^/]+/documents/[0-9]+/details", str(entries[0].get("link"))):
        raise AssertionError(f"notifications-sent: the notification does not open the document in Paperless: {entries[0]!r}")
elif mode == "notifications-failing":
    entries = [entry for entry in payload["ocs"]["data"] if entry.get("app") == "paperless_sync" and entry.get("object_type") == "synchronization"]
    if len(entries) != 1:
        raise AssertionError(f"notifications-failing: expected one notification of the failing mirror, got {entries!r}")
    entry = entries[0]
    if not str(entry.get("subject")).startswith("Paperless Sync failed ") or not str(entry.get("subject")).endswith(" times in a row"):
        raise AssertionError(f"notifications-failing: unexpected subject: {entry!r}")
    if not entry.get("message") or len(entry["message"]) > 200:
        raise AssertionError(f"notifications-failing: the notification has no error of at most 200 characters: {entry!r}")
    if "/settings/admin/paperless_sync" not in str(entry.get("link")):
        raise AssertionError(f"notifications-failing: the notification does not lead to the settings: {entry!r}")
elif mode == "notifications-recovered":
    entries = [entry for entry in payload["ocs"]["data"] if entry.get("app") == "paperless_sync" and entry.get("object_type") == "synchronization"]
    if entries:
        raise AssertionError(f"notifications-recovered: a successful run left the notification of the failing mirror: {entries!r}")
elif mode == "status-api-failing":
    data = payload["ocs"]["data"]
    if data.get("healthy") is not False or data.get("health") != "failed" or data.get("failedRuns", 0) < 3 or not data.get("error"):
        raise AssertionError(f"status-api-failing: the status API does not report the failing mirror: {data!r}")
elif mode == "status-api-recovered":
    data = payload["ocs"]["data"]
    # ok, or off while the scheduled runs of the tests are off.
    if data.get("healthy") is not True or data.get("health") not in ("ok", "off") or data.get("failedRuns") != 0 or data.get("error") != "":
        raise AssertionError(f"status-api-recovered: the status API does not report the recovered mirror: {data!r}")
elif mode in ("health-token", "health-refused", "health-failing", "health-recovered"):
    # The health check of a monitor: the answer to the creation of its token, the one time that it
    # shows it, and the answers of the check, which never name the error of a run.
    if mode == "health-token":
        token = payload.get("token")
        if not isinstance(token, str) or len(token) != 48 or not token.isalnum():
            raise AssertionError(f"health-token: no token of 48 letters and digits: {payload!r}")
        expect("configured", True)
        if not str(payload.get("url", "")).endswith("/apps/paperless_sync/api/v1/health"):
            raise AssertionError(f"health-token: the address of the health check is wrong: {payload!r}")
    elif mode == "health-refused":
        if "health" in payload or "token" not in str(payload.get("message", "")):
            raise AssertionError(f"health-refused: a call with a wrong token got more than the refusal: {payload!r}")
    else:
        fields = ["failedRuns", "failingSince", "health", "healthy", "lastSuccess", "state"]
        if sorted(payload) != fields:
            raise AssertionError(f"{mode}: the health check answered other fields than {fields}: {payload!r}")
        if mode == "health-failing" and (payload["healthy"] is not False or payload["health"] != "failed" or payload["failedRuns"] < 3):
            raise AssertionError(f"health-failing: the health check does not report the failing mirror: {payload!r}")
        # ok, or off while the scheduled runs of the tests are off.
        if mode == "health-recovered" and (payload["healthy"] is not True or payload["health"] not in ("ok", "off") or payload["failedRuns"] != 0):
            raise AssertionError(f"health-recovered: the health check does not report the recovered mirror: {payload!r}")
elif mode == "webhook-secret":
    # The answer to the creation of the secret of the webhook, the one time that it shows it.
    secret = payload.get("secret")
    if not isinstance(secret, str) or len(secret) != 48 or not secret.isalnum():
        raise AssertionError(f"webhook-secret: no secret of 48 letters and digits: {payload!r}")
    expect("configured", True)
    if not str(payload.get("url", "")).endswith("/apps/paperless_sync/api/v1/webhook"):
        raise AssertionError(f"webhook-secret: the address of the webhook is wrong: {payload!r}")
elif mode == "webhook-result":
    # The answer of the webhook to a call for P123, or another document, with its result.
    if payload.get("result") != argument:
        raise AssertionError(f"webhook-result: expected the result {argument!r}: {payload!r}")
    expect("document", 999 if argument == "missing" else 123)
elif mode == "webhook-state":
    # The webhook as the settings page shows it after the calls: the last call, and never the secret.
    if argument in serialized or "secret" in payload:
        raise AssertionError("webhook-state: the settings page received the secret of the webhook again")
    expect("configured", True)
    last_call = payload.get("lastCall") or {}
    if last_call.get("document") != 123 or last_call.get("result") != "moved":
        raise AssertionError(f"webhook-state: the last call is not the move of P123: {payload!r}")
elif mode == "mock-after-webhook":
    # Every call read its document alone, with the fields of the scan of a run.
    reads = payload.get("documentReads", [])
    if sorted({read.get("id") for read in reads}) != [123, 999]:
        raise AssertionError(f"mock-after-webhook: the runs of one document read other documents: {reads!r}")
    for read in reads:
        fields = read.get("fields", "").split(",")
        if "title" not in fields or "content" in fields:
            raise AssertionError(f"mock-after-webhook: a read asked for other fields than a run reads: {read!r}")
elif mode == "checklist-per-user":
    # Per-user ownership: the checklist names who gets the documents of each user of Paperless,
    # E2E-Other as e2e-other whatever the case, and those without an owner, with their numbers.
    owners = [line["message"] for line in payload.get("checks", []) if line.get("id") == "owners"]
    expected = [
        "E2E-Other → e2e-other, documents: 1",
        "e2e-owner → e2e-owner, documents: 1",
        "Without an owner → sync-target, the target user, documents: 0",
    ]
    if owners != expected:
        raise AssertionError(f"checklist-per-user: the lines of the users are {owners!r} instead of {expected!r}")
elif mode == "checklist-shared":
    # The documents that Paperless shares: the checklist names who also gets which documents.
    owners = [line["message"] for line in payload.get("checks", []) if line.get("id") == "owners"]
    expected = "e2e-other also gets documents from the archive of e2e-owner: 1"
    if expected not in owners:
        raise AssertionError(f"checklist-shared: the lines of the users are {owners!r} without {expected!r}")
elif mode == "shared-added":
    # P123 of e2e-owner reaches e2e-other through the group of the household, as a copy of their
    # own at the same path, and the copy of e2e-owner stays where it is.
    exports = [(entry.get("user"), entry.get("document")) for entry in payload["entries"] if entry["type"] == "export"]
    if payload.get("errors") != 0 or exports != [("e2e-other", 123)]:
        raise AssertionError(f"shared-added: the run exported {exports!r}: {payload!r}")
    if any(entry["type"].startswith("remove") for entry in payload["entries"]):
        raise AssertionError(f"shared-added: a copy left an archive: {payload!r}")
elif mode == "shared-dry-run":
    # A dry-run says that the copy leaves the archive of e2e-other, and no other.
    removed = [(entry.get("user"), entry.get("document")) for entry in payload["entries"] if entry["type"] == "remove-reassigned"]
    if payload.get("dryRun") is not True or removed != [("e2e-other", 123)]:
        raise AssertionError(f"shared-dry-run: the plan removes {removed!r}: {payload!r}")
elif mode == "shared-removed":
    # Without the permission, the copy of e2e-other leaves their archive, and no copy arrives.
    removed = [(entry.get("user"), entry.get("document")) for entry in payload["entries"] if entry["type"] == "remove-reassigned"]
    if payload.get("errors") != 0 or removed != [("e2e-other", 123)] or payload.get("exported") != 0:
        raise AssertionError(f"shared-removed: the run removed {removed!r}: {payload!r}")
elif mode == "mock-shared-scans":
    # Only the runs of the documents that Paperless shares ask for the permissions of every document.
    scans = payload.get("documentScans", [])
    asked = [scan for scan in scans if scan.get("fullPerms") == "true"]
    if not asked or any("permissions" not in scan["fields"].split(",") for scan in asked):
        raise AssertionError(f"mock-shared-scans: the runs asked for no permissions: {scans!r}")
    if any("permissions" in scan["fields"].split(",") for scan in scans if scan.get("fullPerms") != "true"):
        raise AssertionError(f"mock-shared-scans: a run asked for permissions without full_perms: {scans!r}")
elif mode in ("per-user", "per-user-sent"):
    # Each user gets the documents of their user of Paperless in their own archive, and the copies
    # that the target user had of them leave its archive; the report counts the changes of each.
    users = payload.get("users")
    if payload.get("errors") != 0 or not isinstance(users, dict) or not {"e2e-owner", "e2e-other"} <= set(users):
        raise AssertionError(f"{mode}: the run did not reach the archive of each user: {payload!r}")
    exports = sorted((entry.get("user"), entry.get("document")) for entry in payload["entries"] if entry["type"] == "export")
    expected = [("e2e-other", 124), ("e2e-owner", 123)] if mode == "per-user" else [("e2e-owner", int(argument))]
    if exports != expected:
        raise AssertionError(f"{mode}: the run exported {exports!r} instead of {expected!r}")
    if users["e2e-owner"].get("exported") != 1:
        raise AssertionError(f"{mode}: the counts of e2e-owner are {users['e2e-owner']!r}")
    for entry in payload["entries"]:
        if entry["type"] == "remove-reassigned" and entry.get("user") != "sync-target":
            raise AssertionError(f"{mode}: a copy left the archive of another user than the target user: {entry!r}")
elif mode == "no-owner-checklist":
    expect_line("upload_owner", "passed", "The account may change documents, so the imported ones get no owner.")
elif mode == "no-owner-submitted":
    # A dry-run and the run after it say that the documents are to have no owner.
    expect("errors", 0)
    for name in ("bill.pdf", "pages.pdf"):
        expect_action(f"IMPORT: Documents/Paperless/Inbox/{name}, without an owner")
elif mode == "no-owner":
    # The task of the bill names its document; Paperless split the pages into two documents.
    expect("errors", 0)
    expect("importsSucceeded", 2)
    expect_action("IMPORT SUCCESS: Documents/Paperless/Inbox/pages.pdf, without an owner")
    bills = [entry for entry in payload["entries"] if entry.get("path") == "Documents/Paperless/Inbox/bill.pdf"]
    if len(bills) != 1 or bills[0].get("type") != "import-success" or bills[0].get("values") != {"owner": "none"} or bills[0].get("document", 0) <= 500:
        raise AssertionError(f"{mode}: the report doesn't name the bill without an owner: {payload!r}")
elif mode == "mock-no-owner":
    # Each document of an upload lost its owner once: the bill, the two parts of the pages, and
    # with the argument 4 the file sent from Files.
    taken = payload.get("ownersTaken", [])
    documents = {(task.get("result_data") or {}).get("document_id") for task in payload["tasks"].values()}
    if len(taken) != int(argument) or len(set(taken)) != len(taken) or not set(taken) <= documents:
        raise AssertionError(f"{mode}: the documents {taken!r} lost their owner, not {argument} of the uploads {documents!r}")
elif mode == "per-user-split":
    # Paperless split the upload of e2e-owner by its barcodes: the report says so, and the document
    # of each of the two parts stays with the account of the app, which no archive gets; the report
    # of e2e-owner names each once as an error.
    split = [entry for entry in payload.get("entries", []) if entry.get("type") == "import-success" and (entry.get("values") or {}).get("parts") == 2]
    if [(entry.get("user"), entry.get("path")) for entry in split] != [("e2e-owner", "Documents/Paperless/Inbox/letters.pdf")]:
        raise AssertionError(f"{mode}: the report doesn't say that Paperless split the upload of e2e-owner: {payload!r}")
    waiting = sorted(entry.get("document") for entry in payload["entries"] if entry["type"] == "error" and entry.get("user") == "e2e-owner")
    if payload.get("errors") != 2 or len(waiting) != 2 or any(document <= 500 for document in waiting):
        raise AssertionError(f"{mode}: the report doesn't name the two parts of e2e-owner, which wait for their owner: {payload!r}")
    exports = [entry for entry in payload["entries"] if entry["type"] == "export" and entry.get("document") in waiting]
    if exports:
        raise AssertionError(f"{mode}: an archive got a part that waits for its owner: {exports!r}")
elif mode == "per-user-split-assigned":
    # Someone in Paperless gave both parts to e2e-owner: they went into their archive alone, and
    # nothing waits any more.
    exports = sorted((entry.get("user"), entry.get("document")) for entry in payload["entries"] if entry["type"] == "export")
    if payload.get("errors") != 0 or len(exports) != 2 or any(user != "e2e-owner" or document <= 500 for user, document in exports):
        raise AssertionError(f"{mode}: the run exported {exports!r} instead of the two parts to e2e-owner")
    if any(entry["type"] == "documents-waiting" for entry in payload["entries"]):
        raise AssertionError(f"{mode}: a document still waits: {payload!r}")
elif mode == "mock-owner-changes":
    # The document of the file of the inbox of e2e-owner became that of e2e-owner in Paperless.
    changes = payload.get("ownerChanges")
    if not isinstance(changes, list) or len(changes) != 1 or changes[0].get("owner") != 3 or changes[0].get("document", 0) <= 500:
        raise AssertionError(f"mock-owner-changes: the owners changed as {changes!r}")
elif mode == "per-user-known":
    # Paperless-ngx 2.x found P124 by the MD5 of both copies: e2e-other, whose document it is, has
    # its copy imported as P124, and e2e-owner uploads theirs as a document of its own.
    users = payload.get("users") or {}
    other, owner = users.get("e2e-other") or {}, users.get("e2e-owner") or {}
    if payload.get("errors") != 0 or other.get("importsSucceeded") != 1 or other.get("importsSubmitted") != 0 or owner.get("importsSubmitted") != 1:
        raise AssertionError(f"per-user-known: the inboxes ended as {users!r}")
elif mode == "mock-known":
    # One download of an original confirmed the copy of e2e-other; a document of another user
    # needs none, and the copy of e2e-owner reached Paperless once.
    downloads = payload.get("originalDownloads", [])[int(argument):]
    if downloads != [124]:
        raise AssertionError(f"mock-known: the run downloaded the originals {downloads!r} instead of P124 once")
    copies = [upload for upload in payload.get("uploads", []) if upload.get("filename") == "copy-of-P124.pdf"]
    if len(copies) != 1:
        raise AssertionError(f"mock-known: the copy of e2e-owner reached Paperless {len(copies)} times: {payload.get('uploads')!r}")
elif mode == "recovered":
    if payload.get("errors") != 0 or payload.get("dryRun") is not False:
        raise AssertionError(f"recovered: the run after the failures did not succeed: {payload!r}")
else:
    raise AssertionError(f"Unknown assertion mode: {mode}")
