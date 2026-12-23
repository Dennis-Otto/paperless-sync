#!/usr/bin/env python3

# SPDX-FileCopyrightText: 2026 Dennis Otto
# SPDX-License-Identifier: AGPL-3.0-or-later

"""The contract tests against a real Paperless-ngx, which run-contract.sh runs in the
container of the mock, inside the network of Compose, with Python alone:

    python contract.py api URL LINE   seeds Paperless and checks every answer that the app reads
    python contract.py token          the token of the API that api got
    python contract.py view           makes a saved view of the invoices, and prints its ID
    python contract.py view-gone      deletes that view
    python contract.py rename|trash|restore|new-version
                                      changes the invoice in Paperless for the next run of the app;
                                      new-version (3.x) adds a text as its newest version
    python contract.py pdf NAME       a PDF for the inbox of the app, on standard output
    python contract.py wait           waits until Paperless has consumed every upload
    python contract.py report MODE    checks the report of a run of the app on standard input
    python contract.py content KEY    compares the file on standard input with the document in Paperless
    python contract.py imported NAME ID
                                      checks that the upload NAME of the app became document ID
    python contract.py barcodes on|off
                                      splits the uploads after it at their barcodes, or no longer
    python contract.py ownerless      checks that the documents of the uploads that the app sends
                                      with "No owner" have none
    python contract.py id KEY         the ID of a document of the scenario in Paperless
    python contract.py sidecar KEY TITLE
                                      checks the sidecar of a document on standard input
    python contract.py status         checks the status of the app on standard input
    python contract.py log            checks the log of Nextcloud on standard input
    python contract.py account NAME   checks the answer of the setup of the account NAME on standard
                                      input, and the account in Paperless
    python contract.py checklist      checks that no line of the checklist on standard input failed
    python contract.py snippet        the commands that create the account of the app without its
                                      settings page, from the page of the guide on standard input,
                                      without their first lines, which the environment sets
    python contract.py snippet-token  the token in the output of these commands on standard input
    python contract.py shapes DIR     compares the shapes of the answers with the fixtures in DIR,
                                      and fails when a field is gone or has another type
    python contract.py fixtures       the recorded answers, the same bytes in every run of one image
                                      of Paperless, as a tar archive on standard output
    python contract.py version        the version that Paperless names

The answers that api records become the fixtures of the unit tests (tests/fixtures/), so
that those read the shapes of a real Paperless instead of the shapes that the mock assumes.
LINE is 2 for Paperless-ngx 2.x or 3 for 3.x, where the checksums, the tasks of version 10
and the handling of duplicates differ.
"""

import base64
import hashlib
import io
import json
import re
import sys
import tarfile
import time
import urllib.error
import urllib.request
import uuid
from datetime import datetime
from pathlib import Path
from urllib.parse import quote, urlencode

from assert_log import error_of_the_app

# The version of the API that every request of the app asks for (decision 0012).
API_VERSION = "9"
USERNAME = "contract-admin"
PASSWORD = "contract-only-password"
# The lines of the commands of the guide that its reader fills in, and run-contract.sh in the environment.
SNIPPET_VARIABLES = ("PAPERLESS_URL", "SUPERUSER_TOKEN", "ACCOUNT")
STATE = Path("/tmp/contract/state.json")
RECORDINGS = Path("/tmp/contract/fixtures")
# Paperless takes a few seconds for each PDF, longer for the first one after its start.
TASK_TIMEOUT = 180
BASE = "Documents/Paperless"
ARCHIVE = f"{BASE}/Archive"
DELETED = f"{ARCHIVE}/_Deleted"
INBOX = f"{BASE}/Inbox"
# The folders of the receipt in the inbox, which name its document type, its correspondent and a custom field.
RECEIPT_FOLDERS = "Type=Invoice/Correspondent=Example GmbH/Priority=high"
ERRORS = f"{BASE}/Errors"

# The documents of the scenario: the key, the file, the title after the edit, the
# correspondent, the document type and the created date.
DOCUMENTS = {
    "invoice": ("invoice.pdf", "Monthly invoice", "Example GmbH", "Invoice", "2026-08-26"),
    "statement": ("statement.pdf", "Annual statement", "Example GmbH", "Statement", "2026-08-27"),
    # The tag Inbox of Paperless stays on it, so the app leaves it out.
    "inbox": ("unread.pdf", "Unread letter", "Example Insurance", "Letter", "2026-08-28"),
}
RENAMED = "Monthly invoice corrected"
# The newest version of the invoice on Paperless-ngx 3.x: a text, a file of another type than the
# scan, for which Paperless keeps no archived version.
INVOICE_VERSION = ("invoice.txt", b"Synthetic contract test text, the newest version of the invoice.\n", "text/plain")
# The note on the invoice, which the metadata next to the archive keeps with its author.
NOTE = "Paid on 1 September."
# A file of no type that Paperless takes: the zero bytes first make it application/octet-stream.
UNSUPPORTED = bytes(16) + b"Synthetic unsupported contract test file.\n"

# What differs in every run of one image of Paperless, though it answers the same: stable()
# writes these values into the fixtures instead, so that a change of a fixture is a change of
# Paperless. The day of a recording, and its time with the digits and the offset of the answer.
RECORDED_DAY = "2026-01-01"
RECORDED_TIME = f"{RECORDED_DAY}T00:00:00"
# The size of the archived version, which holds the time of the run.
RECORDED_ARCHIVE_SIZE = 50000
# The checksums of that archived version, which the metadata and the downloads share.
RECORDED_ARCHIVE = b"The archived version of the invoice, whose bytes differ in every run."
UUIDS = re.compile(r"[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}")
TIMES = re.compile(r"\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})")
# The folder of a single run of OCR, which a failed upload names in its reason.
TEMPORARY = re.compile(r"/tmp/[^/\s:]+")


# The bars and gaps of the characters of Code 39 that the separator sheet of Paperless needs,
# PATCHT by default, each narrow (0) or wide (1), a bar first; * starts and ends the code.
CODE39 = {
    "*": "010010100",
    "A": "100001001",
    "C": "101001000",
    "H": "100001100",
    "P": "001010010",
    "T": "000010110",
}
# The upload that Paperless splits by its barcodes, under a name that Paperless cleans: it takes
# the colon and the question mark out, and names the parts after the stem of what is left. The
# document of each part keeps the name of the upload as its original name, before that cleaning,
# by which the note of the upload holds it until someone in Paperless gives it its owner
# (WaitingDocuments). A single file of the account named like the next part keeps its own name.
SPLIT = "split: scan?.pdf"
SPLIT_CLEANED = "split scan.pdf"
SPLIT_PARTS = ["split scan_document_0.pdf", "split scan_document_1.pdf"]
SPLIT_RESULT = "Barcode splitting complete!"
LIKE_A_PART = "split scan_document_2.pdf"
# The files that the app sends with "No owner": one that becomes a document, and a scan that
# Paperless splits by its barcode into two.
OWNERLESS = "ownerless.pdf"
OWNERLESS_SPLIT = "ownerless-letters.pdf"
# The parts of a file named like a part, with a separator sheet of its own, which Paperless splits
# in turn: their documents keep the original name of that file, not that of the split upload.
LIKE_A_PART_PARTS = ["split scan_document_2_document_0.pdf", "split scan_document_2_document_1.pdf"]
# An upload whose second part Paperless splits again: its page in the middle carries the separator
# sheet and a barcode that starts with the prefix of an ASN, which keeps that page, so it starts
# the second part, whose separator on its first page counts once Paperless consumes that part. The
# document of the part of that part keeps the original name of the upload.
SPLIT_AGAIN = "split again.pdf"
SPLIT_AGAIN_PARTS = ["split again_document_0.pdf", "split again_document_1.pdf"]
SPLIT_AGAIN_PART_OF_A_PART = "split again_document_1_document_0.pdf"
ASN_PREFIX = "CA"
# Names of files and what Paperless-ngx 2.x and 3.x name their tasks, which
# UploadNotesTest::namesThatPaperlessGivesFiles() holds as well: names that Paperless cleans as the
# app does, and names that it cleans further, which the app compares on the safe side. Django's
# MultiPartParser.sanitize_file_name() replaces HTML entities, also one without its semicolon, and
# drops what Python doesn't count as printable; 3.x composes the name to NFC; pathvalidate adds
# "_" to a word that Windows reserves before the first dot. The app sends a name without its
# quotation marks, so Django's parser of the header can't end it early or read a second filename.
NAMES = {
    "a;b.pdf": ("a;b.pdf", "a;b.pdf"),
    'a"b.pdf': ("ab.pdf", "ab.pdf"),
    'scan_document_2.pdf";x.pdf': ("scan_document_2.pdf;x.pdf", "scan_document_2.pdf;x.pdf"),
    'a"; filename="scan_document_2.pdf': ("a; filename=scan_document_2.pdf", "a; filename=scan_document_2.pdf"),
    "x\"; filename*=utf-8''scan_document_2.pdf": ("x; filename=utf-8''scan_document_2.pdf", "x; filename=utf-8''scan_document_2.pdf"),
    "Strom\N{NO-BREAK SPACE}August.pdf": ("StromAugust.pdf", "StromAugust.pdf"),
    "Scan 10.15\N{NARROW NO-BREAK SPACE}AM.pdf": ("Scan 10.15AM.pdf", "Scan 10.15AM.pdf"),
    "\N{ZERO WIDTH SPACE}scan.pdf": ("scan.pdf", "scan.pdf"),
    "Strom\N{LINE SEPARATOR}August.pdf": ("StromAugust.pdf", "StromAugust.pdf"),
    "Rech\N{SOFT HYPHEN}nung.pdf": ("Rechnung.pdf", "Rechnung.pdf"),
    "aux.pdf": ("aux_.pdf", "aux_.pdf"),
    "CON.pdf": ("CON_.pdf", "CON_.pdf"),
    "con.scan.pdf": ("con_.scan.pdf", "con_.scan.pdf"),
    "aux_document_2.pdf": ("aux_document_2.pdf", "aux_document_2.pdf"),
    "Strom&amp;Gas.pdf": ("Strom&Gas.pdf", "Strom&Gas.pdf"),
    "Hans&notes.pdf": ("Hans\N{NOT SIGN}es.pdf", "Hans\N{NOT SIGN}es.pdf"),
    "Mu\N{COMBINING DIAERESIS}ller.pdf": ("Mu\N{COMBINING DIAERESIS}ller.pdf", "M\N{LATIN SMALL LETTER U WITH DIAERESIS}ller.pdf"),
}
# The original name that Paperless-ngx 2.x and 3.x keep of the names of NAMES where it differs
# from the name of the task: the name as Django gave it, composed to NFC on 3.x, before
# pathvalidate cleans it for the file that names the task. The app compares a note with that
# original name (WaitingDocuments), which keeps the whole name. Paperless names the file in the reason
# of a failed task by that original name, as it names a document.
ORIGINALS = {
    "x\"; filename*=utf-8''scan_document_2.pdf": "x; filename*=utf-8''scan_document_2.pdf",
    "aux.pdf": "aux.pdf",
    "CON.pdf": "CON.pdf",
    "con.scan.pdf": "con.scan.pdf",
}


class ContractError(AssertionError):
    """A difference between what the app reads and what Paperless answers."""


def fixture_text(entry):
    """A recording as a file of tests/fixtures/."""
    return json.dumps(entry, indent=2, ensure_ascii=False, sort_keys=True) + "\n"


def check(condition, message):
    if not condition:
        raise ContractError(message)


def text_page(text):
    """The content of a page with the text, which Paperless reads without OCR."""
    escaped = text.replace("\\", "\\\\").replace("(", "\\(").replace(")", "\\)")
    return f"BT /F1 14 Tf 72 720 Td ({escaped}) Tj ET\n".encode("latin-1")


def barcode_page(value):
    """The content of a page with the value as a barcode of Code 39, black bars on white, as a
    separator sheet of a scanner prints it."""
    narrow, wide, height = 1.5, 4.5, 120.0
    x, bars = 72.0, []
    for character in f"*{value}*":
        for index, kind in enumerate(CODE39[character]):
            width = wide if kind == "1" else narrow
            # Bars and gaps take turns, a bar first.
            if index % 2 == 0:
                bars.append(f"{x:.2f} 600.00 {width:.2f} {height:.2f} re")
            x += width
        x += narrow
    return ("0 g\n" + "\n".join(bars) + "\nf\n").encode("latin-1")


def pdf(text):
    """A one-page PDF with the text, which Paperless reads without OCR."""
    return pdf_of([text_page(text)])


def pdf_of(pages):
    """A PDF of pages, each the content of one page."""
    kids = " ".join(f"{3 + 2 * index} 0 R" for index in range(len(pages)))
    font = 3 + 2 * len(pages)
    objects = [b"<< /Type /Catalog /Pages 2 0 R >>", f"<< /Type /Pages /Kids [{kids}] /Count {len(pages)} >>".encode()]
    for index, stream in enumerate(pages):
        objects.append(
            f"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents {4 + 2 * index} 0 R"
            f" /Resources << /Font << /F1 {font} 0 R >> >> >>".encode()
        )
        objects.append(b"<< /Length " + str(len(stream)).encode() + b" >>\nstream\n" + stream + b"endstream")
    objects.append(b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>")
    document = bytearray(b"%PDF-1.4\n")
    offsets = []
    for number, body in enumerate(objects, start=1):
        offsets.append(len(document))
        document += f"{number} 0 obj\n".encode() + body + b"\nendobj\n"
    xref = len(document)
    document += f"xref\n0 {len(objects) + 1}\n0000000000 65535 f \n".encode()
    document += b"".join(f"{offset:010d} 00000 n \n".encode() for offset in offsets)
    document += f"trailer\n<< /Size {len(objects) + 1} /Root 1 0 R >>\nstartxref\n{xref}\n%%EOF\n".encode()
    return bytes(document)


def content_of(name):
    """The content of a file of the tests by its name: the same bytes in every run."""
    if name == OWNERLESS_SPLIT:
        return pdf_of([text_page("Synthetic letter without an owner, page one."), barcode_page("PATCHT"), text_page("Synthetic letter without an owner, page two.")])
    return pdf(f"Synthetic contract test document {name} of Paperless Sync.")


def load_state():
    return json.loads(STATE.read_text(encoding="utf-8"))


def save_state(state):
    STATE.parent.mkdir(parents=True, exist_ok=True)
    STATE.write_text(json.dumps(state, indent=2), encoding="utf-8")


def ended(task):
    """Whether a task has ended with its final result.

    Paperless-ngx 2.x marks a failed task in two steps: its handler of task_failure writes
    FAILURE with the traceback object as the result, "<traceback object at 0x…>", and its
    handler of task_postrun the reason a moment later. A poll between the two reads the
    placeholder, so a failure ends only with its reason, as it does for the app in
    PaperlessApiService::taskStatus().
    """
    status = str(task.get("status", "")).upper()
    if status == "FAILURE":
        return not str(task.get("result") or "").startswith("<traceback object at ")
    return status in ("SUCCESS", "REVOKED")


class Paperless:
    """The REST API of a Paperless-ngx, as the app calls it: with a token and version 9."""

    def __init__(self, url, token=None):
        self.url = url.rstrip("/")
        self.token = token

    def request(self, method, path, body=None, *, version=API_VERSION, expect=200, raw=False, record=None, host=None, **form):
        headers = {"Accept": f"application/json; version={version}"}
        if host:
            headers["Host"] = host
        if self.token:
            headers["Authorization"] = f"Token {self.token}"
        data = None
        if form:
            boundary = uuid.uuid4().hex
            name, content, mime = form["upload"]
            # What else Paperless is to know of the new document, before its file.
            fields = "".join(
                f'--{boundary}\r\nContent-Disposition: form-data; name="{field}"\r\n\r\n{value}\r\n' for field, value in form.get("fields", {}).items()
            )
            # As Guzzle writes it for the app, which sends the name without its quotation marks
            # (PaperlessApiService::sentName()).
            data = (
                f'{fields}--{boundary}\r\nContent-Disposition: form-data; name="document"; filename="{name.replace(chr(34), "")}"\r\n'
                f"Content-Type: {mime}\r\n\r\n"
            ).encode() + content + f"\r\n--{boundary}--\r\n".encode()
            headers["Content-Type"] = f"multipart/form-data; boundary={boundary}"
        elif body is not None:
            data = json.dumps(body).encode()
            headers["Content-Type"] = "application/json"
        request = urllib.request.Request(self.url + path, data=data, method=method, headers=headers)
        try:
            with urllib.request.urlopen(request, timeout=60) as response:
                status, received, payload = response.status, response.headers, response.read()
        except urllib.error.HTTPError as error:
            status, received, payload = error.code, error.headers, error.read()
        decoded = payload
        if not raw:
            try:
                decoded = json.loads(payload) if payload else None
            except ValueError:
                decoded = payload.decode("utf-8", "replace")
        if record:
            kept = {key: received[key] for key in ("Content-Type", "X-Version", "X-Api-Version") if received[key]}
            entry = {"request": f"{method} {path}", "status": status, "headers": kept}
            if not raw:
                entry["body"] = decoded
            RECORDINGS.mkdir(parents=True, exist_ok=True)
            (RECORDINGS / f"{record}.json").write_text(fixture_text(entry), encoding="utf-8")
        if expect is not None and status != expect:
            raise ContractError(f"{method} {path} answered HTTP {status} instead of {expect}: {payload[:500]!r}")
        return status, received, decoded

    def get(self, path, **options):
        return self.request("GET", path, **options)[2]

    def results(self, path, **options):
        """The results of a list, in pages (version 10) or as a plain list (tasks in version 9)."""
        body = self.get(path, **options)
        return body if isinstance(body, list) else body["results"]

    def upload(self, name, content, mime="application/pdf", **options):
        return self.request("POST", "/api/documents/post_document/", upload=(name, content, mime), **options)

    def task(self, task_id, *, version=API_VERSION, record=None):
        """The task of an upload once it has ended, as the app polls it."""
        deadline = time.monotonic() + TASK_TIMEOUT
        while True:
            tasks = self.results(f"/api/tasks/?task_id={task_id}&page_size=10", version=version)
            check(len(tasks) <= 1, f"Paperless lists {len(tasks)} tasks of the ID {task_id}.")
            if tasks and ended(tasks[0]):
                if record:
                    self.request("GET", f"/api/tasks/?task_id={task_id}&page_size=10", version=version, record=record)
                return tasks[0]
            check(time.monotonic() < deadline, f"The task {task_id} didn't end within {TASK_TIMEOUT} s: {tasks!r}")
            time.sleep(1)

    def create(self, kind, name, **fields):
        # Without a match, Paperless doesn't assign them to documents on its own.
        body = {"name": name, "matching_algorithm": 0, **fields}
        return self.request("POST", f"/api/{kind}/", body, expect=201)[2]["id"]


def refused_host(paperless, line, version):
    """A host name that PAPERLESS_URL leaves out, such as that of the container under which Nextcloud
    reaches Paperless: Paperless-ngx 3.5 and newer refuse it once PAPERLESS_URL is set, with Django's
    plain page and without the header X-Version, which the app recognises by REFUSED_HOST_PAGE of
    lib/Service/PaperlessApiService.php (#532); 2.x answers it as any other."""
    status, headers, body = paperless.request("GET", "/api/documents/?page=1&page_size=1", expect=None, host="paperless:8000")
    if line == "2":
        check(status == 200, f"Another host name answered HTTP {status} instead of 200 on {version}.")
        return
    check(
        status == 400 and not headers["X-Version"] and re.search(r"<title>\s*Bad Request \(400\)\s*</title>", str(body), re.IGNORECASE),
        f"Another host name answered HTTP {status} with X-Version {headers['X-Version']!r} on {version}, not the page that the app recognises: {str(body)[:200]!r}",
    )


def is_id(value):
    return isinstance(value, int) and not isinstance(value, bool) and value > 0


def is_text(value):
    return isinstance(value, str)


def is_date(value):
    return isinstance(value, str) and re.match(r"^\d{4}-\d{2}-\d{2}", value) is not None


def is_time(value):
    return isinstance(value, str) and re.match(r"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}", value) is not None


def optional(predicate):
    return lambda value: value is None or predicate(value)


def is_ids(value):
    return isinstance(value, list) and all(is_id(item) for item in value)


def is_count(value):
    return isinstance(value, int) and not isinstance(value, bool) and value >= 0


def is_field_values(value):
    """The custom fields of a document: the ID of each field and its value."""
    return isinstance(value, list) and all(
        isinstance(item, dict) and is_id(item.get("field")) and "value" in item for item in value
    )


def is_versions(value):
    """The versions of a document, the newest first, as FileVersions reads them: the ID of each and
    whether it is the first file of the document, which comes last."""
    return (
        isinstance(value, list)
        and len(value) > 0
        and all(isinstance(item, dict) and is_id(item.get("id")) and isinstance(item.get("is_root"), bool) for item in value)
        and value[-1]["is_root"] is True
    )


# Every field of a document that the app reads (SyncService, PathTemplateService, FileVersions),
# with the shape that it reads it in. A run asks for these alone, in this order
# (PaperlessApiService::DOCUMENT_FIELDS), and the answer has no other: Paperless-ngx 2.x keeps no
# versions and leaves that field out (document_fields()).
DOCUMENT_FIELDS = {
    "id": is_id,
    "title": is_text,
    "correspondent": optional(is_id),
    "document_type": optional(is_id),
    "storage_path": optional(is_id),
    "created": is_date,
    "added": is_time,
    "modified": is_time,
    "tags": is_ids,
    "original_file_name": optional(is_text),
    "archived_file_name": optional(is_text),
    "mime_type": is_text,
    "owner": optional(is_id),
    "archive_serial_number": optional(is_count),
    "page_count": optional(is_count),
    "custom_fields": is_field_values,
    "versions": is_versions,
}
# The query of the documents of a run, as PaperlessApiService::documents() sends it.
FIELDS = ",".join(DOCUMENT_FIELDS)


def document_fields(line):
    """The fields of a document in the answer of a line of Paperless: 2.x knows no versions."""
    return {key: value for key, value in DOCUMENT_FIELDS.items() if line == "3" or key != "versions"}


DOCUMENTS_QUERY = f"ordering=id&fields={FIELDS}&truncate_content=true"


def is_list(value):
    return isinstance(value, list)


def is_user(value):
    return isinstance(value, dict) and is_id(value.get("id")) and is_text(value.get("username"))


# A note of a document, as the metadata next to the archive reads it (MetadataSidecars::notes()).
NOTE_FIELDS = {"note": is_text, "created": is_time, "user": is_user}
# The fields of a run that writes the metadata next to the archive: those of a run and the
# notes (PaperlessApiService::documentFields()).
NOTES_FIELDS = f"{FIELDS},notes"
NOTES_QUERY = f"ordering=id&fields={NOTES_FIELDS}&truncate_content=true"
# The first release of Paperless-ngx that sends the notes of a document only to an account that
# may view notes, and none to any other (paperless-ngx/paperless-ngx#15077); those before it send
# them to every account that may view the document.
NOTES_NEED_VIEW = (3, 6, 2)


def release(version):
    """The numbers of a version of Paperless, such as (3, 6, 2) for 3.6.2."""
    return tuple(int(number) for number in re.findall(r"\d+", version)[:3])


def expect_fields(what, item, fields):
    check(isinstance(item, dict), f"{what} is no object: {item!r}")
    for key, predicate in fields.items():
        check(key in item, f"{what} has no field {key}, which the app reads: {sorted(item)!r}")
        check(predicate(item[key]), f"{what} has {key}={item[key]!r}, which the app can't read.")


def expect_page(what, page, count):
    """A page of a list in the shape the app reads: count, next and results."""
    check(isinstance(page, dict), f"{what} is no page of a list: {page!r}")
    for key in ("count", "next", "previous", "results"):
        check(key in page, f"{what} has no field {key}: {sorted(page)!r}")
    check(page["count"] == count, f"{what} counts {page['count']!r} instead of {count}.")
    check(isinstance(page["results"], list), f"{what} has results={page['results']!r}.")


def digests(data):
    return {"md5": hashlib.md5(data).hexdigest(), "sha256": hashlib.sha256(data).hexdigest()}


def checksum_kind(line):
    """Paperless-ngx 2.x keeps MD5 checksums, 3.x SHA-256 (decision 0009)."""
    return "md5" if line == "2" else "sha256"


def api(url, line):
    """Seeds Paperless as a household does and checks each answer that the app reads."""
    check(line in ("2", "3"), f"LINE is {line!r}, neither 2 nor 3.")
    paperless = Paperless(url)
    _, _, answer = paperless.request("POST", "/api/token/", {"username": USERNAME, "password": PASSWORD})
    check(is_text(answer.get("token")) and answer["token"], f"/api/token/ answered no token: {answer!r}")
    paperless.token = answer["token"]

    # The test of the connection: one document, the version in the header X-Version.
    _, headers, page = paperless.request("GET", "/api/documents/?page=1&page_size=1", record="connection")
    version = headers["X-Version"] or ""
    check(re.match(rf"^{line}\.\d+\.\d+", version), f"Paperless names its version {version!r}, not one of {line}.x.")
    expect_page("The first page of the documents", page, 0)
    # Paperless refuses a version of the API that it doesn't serve with 406, which the app
    # turns into the message about the Paperless it needs.
    status = paperless.request("GET", "/api/documents/?page=1&page_size=1", version="10", expect=None)[0]
    check(status == (406 if line == "2" else 200), f"Version 10 of the API answered HTTP {status} on {version}.")
    status = paperless.request("GET", "/api/documents/?page=1&page_size=1", version="99", expect=None)[0]
    check(status == 406, f"Version 99 of the API answered HTTP {status} instead of 406 on {version}.")
    refused_host(paperless, line, version)

    inbox_tag = paperless.create("tags", "Inbox", is_inbox_tag=True)
    contract_tag = paperless.create("tags", "Contract")
    correspondents = {name: paperless.create("correspondents", name) for name in ("Example GmbH", "Example Insurance")}
    types = {name: paperless.create("document_types", name) for name in ("Invoice", "Statement", "Letter")}
    storage_path = paperless.create("storage_paths", "Contracts", path="{{ correspondent }}/{{ title }}")
    # A select field, whose choices the path template names by their labels.
    _, _, priority = paperless.request(
        "POST",
        "/api/custom_fields/",
        {"name": "Priority", "data_type": "select", "extra_data": {"select_options": [{"label": "High"}, {"label": "Low"}]}},
        expect=201,
    )
    choices = priority["extra_data"]["select_options"]
    check(
        [choice.get("label") for choice in choices] == ["High", "Low"] and all(is_text(choice.get("id")) for choice in choices),
        f"Paperless gave the choices of the select field no IDs: {priority!r}",
    )

    # The uploads, as the app sends a file of its inbox: the file alone, without metadata.
    ids = {}
    for key, (name, *_rest) in DOCUMENTS.items():
        _, _, task_id = paperless.upload(name, content_of(name), record="upload" if key == "invoice" else None)
        check(is_text(task_id) and re.match(r"^[0-9a-f-]{36}$", task_id), f"The upload answered {task_id!r}, no task.")
        task = paperless.task(task_id, record="task-success" if key == "invoice" else None)
        check(task["status"] == "SUCCESS", f"Paperless didn't consume {name}: {task!r}")
        check("New document id" in (task.get("result") or ""), f"The task of {name} names no document: {task!r}")
        ids[key] = int(task["related_document"])
        check(str(ids[key]) in task["result"], f"The task of {name} names another document: {task!r}")
        if line == "3" and key == "invoice":
            v10 = paperless.task(task_id, version="10", record="task-success.v10")
            check(v10["status"] == "success", f"The task of version 10 has the status {v10['status']!r}.")
            check(v10["result_data"] == {"document_id": ids[key]}, f"The task of version 10 has {v10!r}.")
            check(v10["related_document_ids"] == [ids[key]], f"The task of version 10 has {v10!r}.")
    check(len(set(ids.values())) == 3, f"Paperless made the documents {ids!r} of three uploads.")

    # A file that is no PDF, though it says so: the task fails with a reason, which the app
    # writes into the .error.txt next to the file.
    _, _, task_id = paperless.upload("broken.pdf", b"%PDF-1.4 Synthetic broken contract test file.\n")
    task = paperless.task(task_id, record="task-failure")
    check(task["status"] == "FAILURE", f"The broken PDF ended as {task!r}.")
    check("broken.pdf" in (task.get("result") or ""), f"The failed task names no file: {task!r}")
    check(task.get("related_document") is None, f"The failed task names a document: {task!r}")
    if line == "3":
        v10 = paperless.task(task_id, version="10", record="task-failure.v10")
        data = v10.get("result_data") or {}
        check(v10["status"] == "failure", f"The failed task of version 10 has {v10!r}.")
        check("broken.pdf" in (data.get("error_message") or ""), f"The failed task of version 10 has {v10!r}.")

    # The same file again. Paperless-ngx 2.x refuses a duplicate; 3.x consumes it as a
    # document of its own unless PAPERLESS_CONSUMER_DELETE_DUPLICATES is on, as by default.
    _, _, task_id = paperless.upload("copy.pdf", content_of("invoice.pdf"))
    task = paperless.task(task_id, record="task-duplicate")
    if line == "2":
        check(task["status"] == "FAILURE", f"Paperless-ngx 2.x consumed a duplicate: {task!r}")
        check("It is a duplicate of" in (task.get("result") or ""), f"The duplicate says {task!r}.")
        check(task.get("related_document") == str(ids["invoice"]), f"The duplicate names another original: {task!r}")
    else:
        check(task["status"] == "SUCCESS", f"Paperless-ngx 3.x refused a duplicate by default: {task!r}")
        duplicate = int(task["related_document"])
        # Two documents of one content: the look-up gives the highest ID first, so that the record of
        # an upload tells the document of that upload from one that Paperless had before.
        checksum = digests(content_of("invoice.pdf"))[checksum_kind(line)]
        both = paperless.get(f"/api/documents/?checksum__iexact={checksum}&fields=id&ordering=-id&page_size=1")
        check(
            duplicate > ids["invoice"] and both["count"] == 2 and both["results"] == [{"id": duplicate}],
            f"The look-up of the content of the documents {ids['invoice']} and {duplicate} found {both!r}, not the newer one first.",
        )
        paperless.request("DELETE", f"/api/documents/{duplicate}/", expect=204)
        paperless.request("POST", "/api/trash/", {"action": "empty", "documents": [duplicate]})
    # A task that Paperless doesn't know, such as one that its results expired from.
    unknown = paperless.results(f"/api/tasks/?task_id={uuid.uuid4()}&page_size=10", record="task-unknown")
    check(unknown == [], f"An unknown task lists {unknown!r}.")

    # A file of a type that Paperless doesn't take: refused at once, with the reason. Paperless
    # tells the type by the content, not by the name or the type of the upload.
    _, _, refused = paperless.upload("notes.bin", UNSUPPORTED, "application/octet-stream", expect=400, record="upload-refused")
    check(
        isinstance(refused, dict) and refused.get("document") == ["File type application/octet-stream not supported"],
        f"The refused upload says {refused!r}, not the reason that the app shows.",
    )

    # The metadata, as the user sets it in Paperless; the invoice and the statement leave
    # the inbox, the letter stays there.
    for key, (_name, title, correspondent, document_type, created) in DOCUMENTS.items():
        tags = [inbox_tag] if key == "inbox" else [contract_tag]
        fields = {
            "title": title,
            "correspondent": correspondents[correspondent],
            "document_type": types[document_type],
            "created": created,
            "tags": tags,
        }
        if key == "statement":
            fields["storage_path"] = storage_path
        if key == "invoice":
            fields["custom_fields"] = [{"field": priority["id"], "value": choices[0]["id"]}]
        _, _, edited = paperless.request("PATCH", f"/api/documents/{ids[key]}/", fields)
        check(edited["tags"] == tags and edited["created"].startswith(created), f"The edit of {key} gave {edited!r}.")
    # A note on the invoice, as the user writes one in Paperless.
    status = paperless.request("POST", f"/api/documents/{ids['invoice']}/notes/", {"note": NOTE}, expect=None)[0]
    check(status in (200, 201), f"Paperless answered HTTP {status} to a new note.")

    # The documents, as every run reads them: sorted by ID, with the fields of a run alone.
    fields = document_fields(line)
    documents = paperless.get(f"/api/documents/?{DOCUMENTS_QUERY}&page=1&page_size=1000", record="documents")
    expect_page("The documents", documents, 3)
    check([item["id"] for item in documents["results"]] == sorted(ids.values()), f"The documents are {documents!r}.")
    for item in documents["results"]:
        expect_fields(f"The document {item.get('id')}", item, fields)
        # Without the list of fields, each document would bring its text, notes and permissions.
        check(set(item) == set(fields), f"Paperless ignored the fields of a run: {sorted(item)!r}")
        # A document of a single file lists itself as its only version, which costs a run nothing.
        check(
            line == "2" or [(entry["id"], entry["is_root"]) for entry in item["versions"]] == [(item["id"], True)],
            f"The document {item['id']} of one file has the versions {item.get('versions')!r}.",
        )
        check(item["archived_file_name"], f"Paperless kept no archived version of the document {item['id']}.")
        check(item["mime_type"] == "application/pdf", f"The document {item['id']} has {item['mime_type']!r}.")
        check(item["page_count"] == 1, f"The document {item['id']} has page_count={item['page_count']!r}.")
    invoice_fields = next(item for item in documents["results"] if item["id"] == ids["invoice"])["custom_fields"]
    # One document by its ID, as a call of the webhook reads it: the same fields as in the list.
    listed = next(item for item in documents["results"] if item["id"] == ids["invoice"])
    single = paperless.get(f"/api/documents/{ids['invoice']}/?fields={FIELDS}&truncate_content=true", record="document")
    expect_fields("The document read by its ID", single, fields)
    check(set(single) == set(fields), f"Paperless ignored the fields of a run for one document: {sorted(single)!r}")
    check(single == listed, f"The document read by its ID is {single!r}, but the list has {listed!r}.")
    check(invoice_fields == [{"field": priority["id"], "value": choices[0]["id"]}], f"The invoice has {invoice_fields!r}.")
    # The documents with their notes, as a run reads them while it writes the metadata next to
    # the archive, and one by its ID, as a call of the webhook does then.
    noted = paperless.get(f"/api/documents/?{NOTES_QUERY}&page=1&page_size=1000", record="documents-notes")
    expect_page("The documents with their notes", noted, 3)
    for item in noted["results"]:
        expect_fields(f"The document {item.get('id')} with its notes", item, {**fields, "notes": is_list})
        check(set(item) == {*fields, "notes"}, f"Paperless ignored the fields of a run with notes: {sorted(item)!r}")
        for note in item["notes"]:
            expect_fields(f"A note of the document {item['id']}", note, NOTE_FIELDS)
    noted_invoice = next(item for item in noted["results"] if item["id"] == ids["invoice"])
    check(
        [(note["note"], note["user"]["username"]) for note in noted_invoice["notes"]] == [(NOTE, USERNAME)],
        f"The invoice has the notes {noted_invoice['notes']!r}.",
    )
    check(
        all(item["notes"] == [] for item in noted["results"] if item["id"] != ids["invoice"]),
        f"A document without a note has notes: {noted!r}",
    )
    single = paperless.get(
        f"/api/documents/{ids['invoice']}/?fields={NOTES_FIELDS}&truncate_content=true", record="document-notes"
    )
    check(single == noted_invoice, f"The invoice read by its ID is {single!r}, but the list has {noted_invoice!r}.")
    # The pages of a list that is longer than a page, which the app reads one by one.
    first = paperless.get(f"/api/documents/?{DOCUMENTS_QUERY}&page=1&page_size=2")
    second = paperless.get(f"/api/documents/?{DOCUMENTS_QUERY}&page=2&page_size=2")
    expect_page("The first page of two", first, 3)
    expect_page("The second page of two", second, 3)
    check(len(first["results"]) == 2 and first["next"], f"The first page of two is {first!r}.")
    check(len(second["results"]) == 1 and second["next"] is None, f"The second page of two is {second!r}.")
    check(
        [item["id"] for item in first["results"] + second["results"]] == sorted(ids.values()),
        f"The pages of two are {first!r} and {second!r}.",
    )
    paperless.request("GET", f"/api/documents/?{DOCUMENTS_QUERY}&page=3&page_size=2", expect=404)
    # The newest documents, which the preview of the path template shows.
    newest = paperless.get(f"/api/documents/?page=1&page_size=2&ordering=-added&fields={FIELDS}&truncate_content=true")
    expected = [ids["inbox"], ids["statement"]]
    check([item["id"] for item in newest["results"]] == expected, f"The newest documents are {newest!r}.")

    for kind, labels in (
        ("tags", {"Inbox", "Contract"}),
        ("correspondents", set(correspondents)),
        ("document_types", set(types)),
        ("storage_paths", {"Contracts"}),
        ("custom_fields", {"Priority"}),
    ):
        listed = paperless.get(f"/api/{kind}/?page=1&page_size=1000", record=kind)
        expect_page(f"The list {kind}", listed, len(labels))
        check({item["name"] for item in listed["results"]} == labels, f"The list {kind} is {listed!r}.")
        for item in listed["results"]:
            expect_fields(f"The entry {item.get('id')} of {kind}", item, {"id": is_id, "name": is_text})
            if kind == "tags":
                check(item["is_inbox_tag"] is (item["id"] == inbox_tag), f"The tag {item!r} has is_inbox_tag wrong.")
            if kind == "storage_paths":
                # The template, which a document follows with "Use the storage path of a document in Paperless".
                check(item.get("path") == "{{ correspondent }}/{{ title }}", f"The storage path {item!r} has no template in its field path.")
            if kind == "custom_fields":
                check(item["data_type"] == "select" and item["extra_data"]["select_options"] == choices, f"{item!r}")

    # The owners, by their usernames, for {{ owner_username }} of the path template.
    users = paperless.get("/api/users/?page=1&page_size=1000", record="users")
    check(USERNAME in [user.get("username") for user in users["results"]], f"The users are {users!r}.")
    for user in users["results"]:
        expect_fields(f"The user {user.get('id')}", user, {"id": is_id, "username": is_text})
    # The account and its permissions, which the connection checklist reads.
    settings = paperless.get("/api/ui_settings/", record="ui_settings")
    account = settings.get("user") if isinstance(settings, dict) else None
    expect_fields("The account of /api/ui_settings/", account, {"id": is_id, "is_superuser": lambda value: value is True})
    permissions = settings["permissions"]
    check(isinstance(permissions, list) and all(is_text(item) for item in permissions), f"The permissions are {permissions!r}.")
    # The names of the permissions that the checklist looks for, with those of the tags of the inbox.
    for permission in ("view_document", "add_document", "view_paperlesstask", "view_uisettings", "view_tag", "add_tag"):
        check(permission in permissions, f"The administrator lacks the permission {permission}: {permissions!r}")

    saved_views(paperless, line, ids, {
        "INSURANCE": correspondents["Example Insurance"],
        "LETTER": types["Letter"],
        "INVOICE": types["Invoice"],
        "CONTRACTS": storage_path,
        "CONTRACT": contract_tag,
        "INBOX": inbox_tag,
        "PRIORITY": priority["id"],
        "OWNER": account["id"],
    })

    # The checksums of the metadata, which tell a change of the metadata from one of the
    # content without a download, are those of the downloads, MD5 on 2.x, SHA-256 on 3.x.
    kind = checksum_kind(line)
    invoice = ids["invoice"]
    metadata = paperless.get(f"/api/documents/{invoice}/metadata/", record="metadata")
    downloads = {}
    for original in ("true", "false"):
        _, received, data = paperless.request("GET", f"/api/documents/{invoice}/download/?original={original}", raw=True)
        downloads[original] = digests(data)
        check(received["Content-Type"] == "application/pdf", f"The download has the type {received['Content-Type']!r}.")
        if original == "true":
            check(data == content_of("invoice.pdf"), "The original download differs from the uploaded file.")
            # The bytes of the original, for the unit tests to compute its checksums themselves.
            downloads[original]["base64"] = base64.b64encode(data).decode("ascii")
    check(metadata.get("has_archive_version") is True, f"The metadata has no archived version: {metadata!r}")
    for field, original in (("original_checksum", "true"), ("archive_checksum", "false")):
        check(
            metadata.get(field) == downloads[original][kind],
            f"{field} is {metadata.get(field)!r}, not the {kind} {downloads[original][kind]} of the download.",
        )
    RECORDINGS.mkdir(parents=True, exist_ok=True)
    (RECORDINGS / "downloads.json").write_text(fixture_text(downloads), encoding="utf-8")

    # The look-up of a file of the inbox whose upload's answer got lost: by its checksum, the
    # ID alone, the highest first, which the record of an upload keeps before the upload. A filter that Paperless doesn't know would return every document instead. Only
    # the checksum that the line keeps finds it, MD5 on 2.x, so that the app confirms a document
    # that the MD5 alone found with the SHA-256 of the original download, checked above.
    found = {}
    for name in ("sha256", "md5"):
        checksum = digests(content_of("invoice.pdf"))[name]
        page = paperless.get(f"/api/documents/?checksum__iexact={checksum}&fields=id&ordering=-id&page_size=1", record=f"lookup-{name}")
        found[name] = page["results"]
    expected = {name: [{"id": invoice}] if name == kind else [] for name in ("sha256", "md5")}
    check(found == expected, f"The look-up by checksum found {found!r} instead of the invoice {invoice} by its {kind} alone.")
    nothing = paperless.get(f"/api/documents/?checksum__iexact={'0' * 64}&fields=id&ordering=-id&page_size=1")
    check(nothing["results"] == [], f"The look-up of an unknown checksum found {nothing!r}.")

    # The trash, which the app mirrors: deleted_at, and the way back.
    letter = ids["inbox"]
    paperless.request("DELETE", f"/api/documents/{letter}/", expect=204)
    trash = paperless.get("/api/trash/?page=1&page_size=1000", record="trash")
    expect_page("The trash", trash, 1)
    expect_fields("The document in the trash", trash["results"][0], {**fields, "deleted_at": is_time})
    check(paperless.get("/api/documents/?page=1&page_size=1000")["count"] == 2, "The trash still lists as active.")
    # A call of the webhook for a document in the trash finds none: the scheduled runs mirror it.
    paperless.request(
        "GET", f"/api/documents/{letter}/?fields={FIELDS}&truncate_content=true", expect=404, record="document-trashed"
    )
    paperless.request("POST", "/api/trash/", {"action": "restore", "documents": [letter]})
    restored = paperless.get(f"/api/documents/{letter}/")
    check(restored["deleted_at"] is None, f"The restored document has {restored['deleted_at']!r}.")

    app, app_user = per_user(paperless, url)
    notes_of_an_account(paperless, app, app_user, ids["invoice"], version)
    saved_views_of_an_account(paperless, app, app_user, line)
    shared(paperless, app, app_user)
    setup(paperless, url)
    if line == "3":
        versions(paperless)
    split(paperless, app, app_user)
    split_beside_a_file_named_like_a_part(paperless, app)
    split_of_a_file_named_like_a_part(paperless, app)
    split_of_a_part_again(paperless, app)
    names(app, line)
    values_of_an_upload(paperless, app, line)

    save_state({"url": url, "line": line, "token": paperless.token, "version": version, "ids": ids, "invoice_type": types["Invoice"]})
    print(f"Paperless-ngx {version} answers as the app reads it.")


# The filter of each rule of a saved view, by the number of the rule, with a value that leaves out
# at least one of the three documents, and the documents that it leaves: SavedViewQuery makes the
# same filters, which test_contract.py compares. A filter that Paperless doesn't know lists every
# document, as if the view had no rule, and so would bring documents into the archive that the view
# doesn't show. The words in capitals stand for the IDs of what the scenario made.
VIEW_FILTERS = {
    0: ("title__icontains", "statement", {"statement"}),
    1: ("content__icontains", "no such text", set()),
    2: ("archive_serial_number", "9999", set()),
    3: ("correspondent__id", "INSURANCE", {"inbox"}),
    4: ("document_type__id", "LETTER", {"inbox"}),
    5: ("is_in_inbox", "true", {"inbox"}),
    6: ("tags__id__all", "CONTRACT", {"invoice", "statement"}),
    7: ("is_tagged", "false", set()),
    8: ("created__date__lt", "2026-08-27", {"invoice"}),
    9: ("created__date__gt", "2026-08-27", {"inbox"}),
    10: ("created__year", "2025", set()),
    11: ("created__month", "7", set()),
    12: ("created__day", "27", {"statement"}),
    13: ("added__date__lt", "2000-01-01", set()),
    14: ("added__date__gt", "2100-01-01", set()),
    15: ("modified__date__lt", "2000-01-01", set()),
    16: ("modified__date__gt", "2100-01-01", set()),
    17: ("tags__id__none", "CONTRACT", {"inbox"}),
    18: ("archive_serial_number__isnull", "false", set()),
    19: ("title_content", "Unread letter", {"inbox"}),
    20: ("query", "title:unread", {"inbox"}),
    22: ("tags__id__in", "INBOX", {"inbox"}),
    23: ("archive_serial_number__gt", "1", set()),
    24: ("archive_serial_number__lt", "1", set()),
    25: ("storage_path__id", "CONTRACTS", {"statement"}),
    26: ("correspondent__id__in", "INSURANCE", {"inbox"}),
    27: ("correspondent__id__none", "INSURANCE", {"invoice", "statement"}),
    28: ("document_type__id__in", "LETTER,INVOICE", {"inbox", "invoice"}),
    29: ("document_type__id__none", "LETTER", {"invoice", "statement"}),
    30: ("storage_path__id__in", "CONTRACTS", {"statement"}),
    31: ("storage_path__id__none", "CONTRACTS", {"invoice", "inbox"}),
    32: ("owner__id", "9999", set()),
    33: ("owner__id__in", "9999", set()),
    34: ("owner__isnull", "true", set()),
    35: ("owner__id__none", "OWNER", set()),
    36: ("custom_fields__icontains", "no such text", set()),
    37: ("shared_by__id", "9999", set()),
    38: ("custom_fields__id__all", "PRIORITY", {"invoice"}),
    39: ("custom_fields__id__in", "PRIORITY", {"invoice"}),
    40: ("custom_fields__id__none", "PRIORITY", {"statement", "inbox"}),
    41: ("has_custom_fields", "true", {"invoice"}),
    42: ("custom_field_query", '["AND",[[PRIORITY,"exists",true]]]', {"invoice"}),
    43: ("created__date__lte", "2026-08-26", {"invoice"}),
    44: ("created__date__gte", "2026-08-28", {"inbox"}),
    45: ("added__date__lte", "2000-01-01", set()),
    46: ("added__date__gte", "2100-01-01", set()),
    47: ("mime_type", "text/plain", set()),
}
# The rules that Paperless-ngx 3.x has beside them, and those for the title and the text, which its
# page searches for instead.
VIEW_FILTERS_OF_3 = {
    0: ("title_search", "statement", {"statement"}),
    19: ("text", "unread", {"inbox"}),
    48: ("title_search", "statement", {"statement"}),
    49: ("text", "unread", {"inbox"}),
    50: ("has_duplicates", "true", set()),
}


def saved_views(paperless, line, ids, named):
    """The saved view that an archive mirrors: Paperless keeps each rule as SavedViewQuery reads it,
    knows the filter of each, answers a filter together with a list of IDs, as the run of one
    document asks, and finds every document by the time at which it was added, by which the app asks
    what the search index holds. A view that is gone answers 404, and an ID that is no number is
    ignored, which is why the app refuses one."""

    def found(**query):
        page = paperless.get(f"/api/documents/?{urlencode({'ordering': 'id', 'fields': 'id', 'truncate_content': 'true', **query, 'page': 1, 'page_size': 1000})}")
        check(all(item["id"] in ids.values() for item in page["results"]), f"The filters {query!r} found {page!r}.")
        check(page["count"] == len(page["results"]), f"The filters {query!r} count otherwise than they list: {page!r}")
        return {key for key, document in ids.items() if any(item["id"] == document for item in page["results"])}

    def value_of(text):
        for name, item in named.items():
            text = re.sub(rf"\b{name}\b", str(item), text)
        return text

    filters = VIEW_FILTERS | (VIEW_FILTERS_OF_3 if line == "3" else {})
    every = set(ids)
    check(found() == every, "Without a filter, Paperless lists every document.")
    for rule, (name, value, left) in filters.items():
        documents = found(**{name: value_of(value)})
        check(documents == left, f"The filter {name}={value_of(value)} of the rule {rule} leaves {documents!r}, not {left!r}.")
    for name, value, left in (
        ("correspondent__isnull", "0", every),
        ("document_type__isnull", "1", set()),
        ("storage_path__isnull", "1", {"invoice", "inbox"}),
    ):
        check(found(**{name: value}) == left, f"The filter {name}={value} leaves other documents than {left!r}.")
    # The reasons for the care of the app: a filter that Paperless doesn't know, and an ID that is none.
    check(found(no_such_filter="1") == every, "Paperless refuses a filter that it doesn't know: the app needn't guard against one any more.")
    check(found(tags__id__all="Contract") == every, "Paperless refuses an ID that is no number: the app needn't guard against one any more.")
    asked = f"{ids['invoice']},{ids['inbox']},99999"
    check(found(id__in=asked, tags__id__all=str(named["CONTRACT"])) == {"invoice"}, "A filter with a list of IDs leaves other documents.")
    indexed = "added:[19700101 to 21000101]"
    check(found(query=indexed) == every, "The search index doesn't hold every document by the time at which it was added.")
    check(found(id__in=asked, query=indexed) == {"invoice", "inbox"}, "The search index doesn't answer for a list of IDs.")

    rules = [{"rule_type": rule, "value": value_of(value)} for rule, (_, value, _) in sorted(filters.items())]
    rules.append({"rule_type": 25, "value": None})
    view = make_view(paperless, "Every rule", rules)
    listed = paperless.get("/api/saved_views/?page=1&page_size=1000")
    expect_page("The saved views", listed, 1)
    single = paperless.get(f"/api/saved_views/{view}/")
    for item in (*listed["results"], single):
        expect_fields("The saved view", item, {"id": is_id, "name": is_text, "filter_rules": is_list})
        check([{"rule_type": rule["rule_type"], "value": rule["value"]} for rule in item["filter_rules"]] == rules, f"Paperless keeps other rules: {item!r}")
    paperless.request("DELETE", f"/api/saved_views/{view}/", expect=204)
    paperless.request("GET", f"/api/saved_views/{view}/", expect=404)


def make_view(paperless, name, rules):
    fields = {"name": name, "show_on_dashboard": False, "show_in_sidebar": False, "sort_field": "created", "sort_reverse": True, "filter_rules": rules}
    return paperless.request("POST", "/api/saved_views/", fields, expect=201)[2]["id"]


def saved_views_of_an_account(paperless, app, app_user, line):
    """Who sees a saved view, as the guide says it: an account needs View for Saved Views, and
    Paperless-ngx 2.x shows it its own views alone, whatever is shared, while 3.x also shows one that
    someone shares with it. On both, an account that may add one sees its own."""
    permissions = [permission.split(".")[-1] for permission in app_user["user_permissions"]]
    view = make_view(paperless, "Contract view of the administrator", [])
    path = f"/api/saved_views/{view}/"
    own = None
    try:
        app.request("GET", path, expect=403)
        app.request("GET", "/api/saved_views/", expect=403)
        paperless.request("PATCH", f"/api/users/{app_user['id']}/", {"user_permissions": [*permissions, "view_savedview", "add_savedview"]})
        app.request("GET", path, expect=404)
        own = make_view(app, "Contract view of the account", [])
        app.request("GET", f"/api/saved_views/{own}/")
        shared_with = {"view": {"users": [app_user["id"]], "groups": []}, "change": {"users": [], "groups": []}}
        paperless.request("PATCH", path, {"set_permissions": shared_with}, expect=None)
        app.request("GET", path, expect=200 if line == "3" else 404)
        seen = {item["id"] for item in app.results("/api/saved_views/?page=1&page_size=1000")}
        check(seen == ({own, view} if line == "3" else {own}), f"The account sees the saved views {seen!r} on {line}.x.")
    finally:
        if own is not None:
            paperless.request("PATCH", f"/api/users/{app_user['id']}/", {"user_permissions": [*permissions, "delete_savedview"]})
            app.request("DELETE", f"/api/saved_views/{own}/", expect=None)
        paperless.request("PATCH", f"/api/users/{app_user['id']}/", {"user_permissions": permissions})
        paperless.request("DELETE", path, expect=204)


def add_version(paperless, document, name, content, mime):
    """Adds a file as the newest version of a document, as the button of Paperless-ngx 3.x does,
    and gives the ID of the version."""
    _, _, task_id = paperless.request("POST", f"/api/documents/{document}/update_version/", upload=(name, content, mime))
    check(is_text(task_id) and re.match(r"^[0-9a-f-]{36}$", task_id), f"The new version answered {task_id!r}, no task.")
    task = paperless.task(task_id)
    check(task["status"] == "SUCCESS", f"Paperless didn't consume {name} as a version of {document}: {task!r}")
    newest = paperless.get(f"/api/documents/{document}/?fields=id,versions")["versions"][0]
    check(newest["is_root"] is False, f"The newest version of {document} is its first file after {name}: {newest!r}")
    return newest["id"]


def expect_version(paperless, document, version, name, mime, content, record):
    """The document lists the version as its newest, and its metadata and its downloads are those
    of the version, a file without an archived version, as FileVersions reads them: no
    archive_checksum, which a run read as an error in every run before, and the original in both
    downloads."""
    item = paperless.get(f"/api/documents/{document}/?fields={FIELDS}&truncate_content=true", record=f"document-{record}")
    expect_fields(f"The document {document} with versions", item, DOCUMENT_FIELDS)
    check(
        item["versions"][0]["id"] == version and item["versions"][-1]["id"] == document,
        f"The document {document} lists the versions {item['versions']!r}, not {version} first.",
    )
    metadata = paperless.get(f"/api/documents/{document}/metadata/", record=f"metadata-{record}")
    expected = {
        "has_archive_version": False,
        "archive_checksum": None,
        "original_filename": name,
        "original_mime_type": mime,
        "original_checksum": digests(content)["sha256"],
    }
    for field, value in expected.items():
        check(metadata.get(field) == value, f"The metadata of {document} has {field}={metadata.get(field)!r}, not {value!r}.")
    for original in ("true", "false"):
        _, received, data = paperless.request("GET", f"/api/documents/{document}/download/?original={original}", raw=True)
        check(data == content, f"The download of {document} with original={original} is not its newest version {name}.")
        check(received["Content-Type"].startswith(mime), f"The download of {name} has the type {received['Content-Type']!r}.")


def versions(paperless):
    """Paperless-ngx 3.x keeps versions of a document (FileVersions): a scan with an archived
    version gets a born-digital PDF without one, as a PDF with text gets unless Paperless archives
    every file, and then a text, a file of another type. The fields of a document describe its
    first file, while its metadata and its downloads are those of the newest version. A version is
    no document of its own, so a document merged into another one is missing for the app. The
    document goes again, so that the runs of the app see the documents of the scenario alone."""
    _, _, task_id = paperless.upload("scan.pdf", pdf("Synthetic scanned contract test letter"))
    task = paperless.task(task_id)
    check(task["status"] == "SUCCESS", f"Paperless didn't consume the scan: {task!r}")
    document = int(task["related_document"])
    scan = paperless.get(f"/api/documents/{document}/?fields={FIELDS}&truncate_content=true")
    check(scan["archived_file_name"], f"Paperless kept no archived version of the scan: {scan!r}")
    # No archived version of a new file for a moment, as with PAPERLESS_ARCHIVE_FILE_GENERATION=never.
    config = paperless.results("/api/config/")[0]
    paperless.request("PATCH", f"/api/config/{config['id']}/", {"archive_file_generation": "never"})
    try:
        born_digital = pdf("Synthetic born-digital contract test letter")
        first = add_version(paperless, document, "digital.pdf", born_digital, "application/pdf")
    finally:
        paperless.request("PATCH", f"/api/config/{config['id']}/", {"archive_file_generation": config["archive_file_generation"]})
    expect_version(paperless, document, first, "digital.pdf", "application/pdf", born_digital, "version")
    text = b"Synthetic contract test notes, a version of another type.\n"
    second = add_version(paperless, document, "notes.txt", text, "text/plain")
    expect_version(paperless, document, second, "notes.txt", "text/plain", text, "version-text")
    for version in (first, second):
        paperless.request("GET", f"/api/documents/{version}/?fields={FIELDS}&truncate_content=true", expect=404)
    paperless.request("DELETE", f"/api/documents/{document}/", expect=204)
    paperless.request("POST", "/api/trash/", {"action": "empty", "documents": [document]})


def per_user(paperless, url):
    """Per-user ownership: an account of the app that is no superuser uploads a file, owns its
    document, as Paperless makes the uploading account the owner, and gives it to its user, as the
    app does with PATCH. Paperless-ngx 2.x reads the document again as the account after the
    change and answers 404 when the account no longer sees it, though the owner changed, which the
    app takes as a success; 3.x answers 200. The counts of the documents of an owner and of those
    without one are those of the connection checklist. The document goes again, so that the runs of
    the app see the documents of the scenario alone. The answer is the account and its user, for
    the next step: Paperless-ngx 3.x allows few requests for a token in a row."""
    permissions = ["view_document", "add_document", "change_document", "view_paperlesstask", "view_uisettings", "view_user", "view_group"]
    _, _, app_user = paperless.request(
        "POST",
        "/api/users/",
        {"username": "contract-app", "password": PASSWORD, "is_superuser": False, "user_permissions": permissions},
        expect=201,
    )
    _, _, owner = paperless.request("POST", "/api/users/", {"username": "contract-alice", "password": PASSWORD}, expect=201)
    app = Paperless(url)
    _, _, answer = app.request("POST", "/api/token/", {"username": "contract-app", "password": PASSWORD})
    app.token = answer["token"]
    settings = app.get("/api/ui_settings/")
    check(settings["user"]["id"] == app_user["id"], f"/api/ui_settings/ names another account: {settings['user']!r}")
    _, _, task_id = app.upload("per-user.pdf", pdf("Synthetic per-user contract test letter"))
    task = paperless.task(task_id)
    check(task["status"] == "SUCCESS", f"Paperless didn't consume the upload of the account: {task!r}")
    document = int(task["related_document"])
    uploaded = paperless.get(f"/api/documents/{document}/?fields=id,owner")
    check(uploaded["owner"] == app_user["id"], f"The upload of the account belongs to {uploaded['owner']!r}, not to it.")
    status, _, body = app.request("PATCH", f"/api/documents/{document}/", {"owner": owner["id"]}, expect=None, record="set-owner")
    check(status in (200, 404), f"The change of the owner answered HTTP {status}: {body!r}")
    changed = paperless.get(f"/api/documents/{document}/?fields=id,owner")
    check(changed["owner"] == owner["id"], f"After HTTP {status}, the document belongs to {changed['owner']!r}, not to {owner['id']}.")
    owned = paperless.get(f"/api/documents/?page=1&page_size=1&owner__id={owner['id']}", record="owned-documents")
    expect_page("The documents of an owner", owned, 1)
    check([item["id"] for item in owned["results"]] == [document], f"The documents of the owner are {owned!r}.")
    # Those of other owners than the account, which the trash of Paperless leaves out, for the note
    # of the checklist: a filter that Paperless doesn't know would count every document.
    foreign = paperless.get(f"/api/documents/?page=1&page_size=1000&owner__isnull=0&owner__id__none={owner['id']}&fields=id,owner")
    check(
        len(foreign["results"]) == 3 and all(item["owner"] not in (None, owner["id"]) for item in foreign["results"]),
        f"The documents of other owners than {owner['id']} are {foreign!r}.",
    )
    unowned = paperless.get("/api/documents/?page=1&page_size=1&owner__isnull=1")
    check(is_count(unowned.get("count")), f"The count of the documents without an owner is {unowned!r}.")
    check(document not in [item["id"] for item in unowned["results"]], f"A document with an owner counts as without one: {unowned!r}")
    without_owner(paperless, app, document, app_user)
    paperless.request("DELETE", f"/api/documents/{document}/", expect=204)
    paperless.request("POST", "/api/trash/", {"action": "empty", "documents": [document]})
    return app, app_user


def without_owner(paperless, app, document, app_user):
    """The owner of imported documents set to "No owner": the account takes itself away from a
    document that it owns, with null, and Paperless answers 200, as the account still sees the
    document. Whoever may view documents sees one without an owner, as the hint of the setting
    says: the account itself, which doesn't see the document of per_user while another user owns
    it. The document goes again there."""
    app.request("GET", f"/api/documents/{document}/?fields=id,owner", expect=404)
    paperless.request("PATCH", f"/api/documents/{document}/", {"owner": None})
    seen = app.get(f"/api/documents/{document}/?fields=id,owner")
    check(seen == {"id": document, "owner": None}, f"The account sees the document without an owner as {seen!r}.")
    paperless.request("PATCH", f"/api/documents/{document}/", {"owner": app_user["id"]})
    app.request("PATCH", f"/api/documents/{document}/", {"owner": None}, record="clear-owner")
    changed = paperless.get(f"/api/documents/{document}/?fields=id,owner")
    check(changed["owner"] is None, f"The document that lost its owner belongs to {changed['owner']!r}.")


def split(paperless, app, app_user):
    """Barcode splitting, which an administrator of Paperless turns on: the account of the app
    uploads a scan with a separator sheet in the middle. The task of the upload ends with "Barcode
    splitting complete!" and names no document, after Paperless queued a task for each part with
    the owner of the upload, named after the stem of the name as Paperless cleaned it, and created
    while the task of the upload ran. The account reads them in its list of tasks of version 9,
    which has no pages, as PaperlessApiService::splitParts() does. Last of the answers, so that the
    IDs of the documents before stay; the parts go again, so that the runs of the app see the
    documents of the scenario alone."""
    paperless.request("PATCH", "/api/config/1/", {"barcodes_enabled": True})
    try:
        scan = pdf_of([text_page("Synthetic contract test letter, page one."), barcode_page("PATCHT"), text_page("Synthetic contract test letter, page two.")])
        _, _, task_id = app.upload(SPLIT, scan)
        task = paperless.task(task_id)
        deadline = time.monotonic() + TASK_TIMEOUT
        while True:
            parts = [item for item in paperless.results("/api/tasks/?task_name=consume_file") if item.get("task_file_name") in SPLIT_PARTS]
            if len(parts) == len(SPLIT_PARTS) and all(ended(item) for item in parts):
                break
            check(time.monotonic() < deadline, f"The parts of the split upload didn't end within {TASK_TIMEOUT} s: {task!r}, {parts!r}")
            time.sleep(1)
    finally:
        paperless.request("PATCH", "/api/config/1/", {"barcodes_enabled": None})
    app.request("GET", f"/api/tasks/?task_id={task_id}&page_size=10", record="task-upload-split")
    listed = app.results("/api/tasks/?task_name=consume_file", record="task-upload-split-parts")
    upload = [item for item in listed if item.get("task_id") == task_id]
    check(len(upload) == 1, f"The account doesn't list the task of its split upload: {listed!r}")
    upload = upload[0]
    check(
        upload["status"] == "SUCCESS" and upload["result"] == SPLIT_RESULT and upload["related_document"] is None,
        f"The task of the split upload ended as {upload!r}.",
    )
    check(upload["task_file_name"] == SPLIT_CLEANED, f"Paperless names the split upload {upload['task_file_name']!r}.")
    check(upload["owner"] == app_user["id"], f"The task of the split upload belongs to {upload['owner']!r}.")
    parts = sorted((item for item in listed if item.get("task_file_name") in SPLIT_PARTS), key=lambda item: item["task_file_name"])
    check([item["task_file_name"] for item in parts] == SPLIT_PARTS, f"The account lists the parts {listed!r}.")
    started, done = (datetime.fromisoformat(upload[key].replace("Z", "+00:00")) for key in ("date_created", "date_done"))
    documents = []
    for part in parts:
        check(part["owner"] == upload["owner"], f"The task of a part belongs to {part['owner']!r}, not to the account: {part!r}")
        created = datetime.fromisoformat(part["date_created"].replace("Z", "+00:00"))
        check(started <= created <= done, f"Paperless created the task of a part outside the task of the upload: {part!r}, {upload!r}")
        check(part["status"] == "SUCCESS" and part["related_document"], f"The part ended as {part!r}.")
        documents.append(int(part["related_document"]))
    for document in documents:
        original = paperless.get(f"/api/documents/{document}/?fields=id,original_file_name")["original_file_name"]
        check(original == SPLIT, f"The document {document} of a part has the original name {original!r}, not that of its upload {SPLIT!r}.")
    # A part in the trash keeps its owner and its original name in the trash that the account
    # lists, by which the note of its upload catches it there, and keeps both once it comes back.
    part = documents[0]
    paperless.request("DELETE", f"/api/documents/{part}/", expect=204)
    trashed = [item for item in app.results("/api/trash/?page=1&page_size=1000") if item.get("id") == part]
    check(
        len(trashed) == 1 and trashed[0].get("owner") == app_user["id"] and trashed[0].get("original_file_name") == SPLIT,
        f"The account lists the part {part} in its trash as {trashed!r}.",
    )
    paperless.request("POST", "/api/trash/", {"action": "restore", "documents": [part]})
    restored = app.get(f"/api/documents/{part}/?fields=id,owner,original_file_name")
    check(
        restored.get("owner") == app_user["id"] and restored.get("original_file_name") == SPLIT,
        f"The part {part} came back from the trash as {restored!r}.",
    )
    for document in documents:
        paperless.request("DELETE", f"/api/documents/{document}/", expect=204)
    paperless.request("POST", "/api/trash/", {"action": "empty", "documents": documents})


def split_beside_a_file_named_like_a_part(paperless, app):
    """A single file of the account named like the next part of a split upload, which the account
    uploads right after the split upload, while Paperless works on it, so that the task of the file
    may look like a part by its name and its time: the document of each part has the name of the
    split upload as its original name, as Paperless got it, and the document of the single file
    has its own, so that a note of the split upload doesn't hold it. After split, recorded nowhere,
    and the documents go again."""
    known = {item.get("task_id") for item in paperless.results("/api/tasks/?task_name=consume_file")}
    paperless.request("PATCH", "/api/config/1/", {"barcodes_enabled": True})
    try:
        scan = pdf_of([text_page("Synthetic contract test letter beside a file, page one."), barcode_page("PATCHT"), text_page("Synthetic contract test letter beside a file, page two.")])
        _, _, split_task = app.upload(SPLIT, scan)
        _, _, single_task = app.upload(LIKE_A_PART, pdf("Synthetic contract test file named like a part."))
        single = paperless.task(single_task)
        deadline = time.monotonic() + TASK_TIMEOUT
        while True:
            listed = paperless.results("/api/tasks/?task_name=consume_file")
            parts = [item for item in listed if item.get("task_id") not in known and item.get("task_file_name") in SPLIT_PARTS]
            if len(parts) == len(SPLIT_PARTS) and all(ended(item) for item in parts):
                break
            check(time.monotonic() < deadline, f"The parts of the split upload beside a file didn't end within {TASK_TIMEOUT} s: {listed!r}")
            time.sleep(1)
    finally:
        paperless.request("PATCH", "/api/config/1/", {"barcodes_enabled": None})
    upload = paperless.task(split_task)
    check(upload["status"] == "SUCCESS" and upload["result"] == SPLIT_RESULT, f"The task of the split upload beside a file ended as {upload!r}.")
    check(single["task_file_name"] == LIKE_A_PART, f"Paperless names the file named like a part {single['task_file_name']!r}.")
    originals, expected = {}, {}
    for task, name in [*((part, SPLIT) for part in parts), (single, LIKE_A_PART)]:
        check(task["status"] == "SUCCESS" and task["related_document"], f"The task {task!r} ended without its document.")
        document = int(task["related_document"])
        originals[document] = paperless.get(f"/api/documents/{document}/?fields=id,original_file_name")["original_file_name"]
        expected[document] = name
    check(originals == expected, f"Paperless gives the documents of the parts and of the file named like a part the original names {originals!r} instead of {expected!r}.")
    for document in originals:
        paperless.request("DELETE", f"/api/documents/{document}/", expect=204)
    paperless.request("POST", "/api/trash/", {"action": "empty", "documents": list(originals)})


def times_of(task):
    """When Paperless created a task and when it ended it, by the clock of Paperless."""
    return tuple(datetime.fromisoformat(task[key].replace("Z", "+00:00")) for key in ("date_created", "date_done"))


def tasks_named(paperless, known, names):
    """The tasks of the account of these names that came after the known ones, once each of them
    ended, sorted by name."""
    deadline = time.monotonic() + TASK_TIMEOUT
    while True:
        listed = paperless.results("/api/tasks/?task_name=consume_file")
        tasks = [item for item in listed if item.get("task_id") not in known and item.get("task_file_name") in names]
        if len(tasks) == len(names) and all(ended(item) for item in tasks):
            return sorted(tasks, key=lambda item: item["task_file_name"])
        check(time.monotonic() < deadline, f"The tasks {names!r} didn't end within {TASK_TIMEOUT} s: {listed!r}")
        time.sleep(1)


def expect_split_into(paperless, task, parts, original):
    """The task ended with the split of its file by barcodes, Paperless created the tasks of its
    parts while it ran, as PaperlessApiService::splitParts() takes them, and each part's task ended
    with a document of the original name. The answer is the documents of the parts."""
    check(
        task["status"] == "SUCCESS" and task["result"] == SPLIT_RESULT and task["related_document"] is None,
        f"The task {task!r} ended otherwise than with the split of its file.",
    )
    started, done = times_of(task)
    documents = []
    for part in parts:
        check(started <= times_of(part)[0] <= done, f"Paperless created the task of a part outside the task that split its file: {part!r}, {task!r}")
        check(part["status"] == "SUCCESS" and part["related_document"], f"The part ended as {part!r}.")
        document = int(part["related_document"])
        name = paperless.get(f"/api/documents/{document}/?fields=id,original_file_name")["original_file_name"]
        check(name == original, f"The document {document} of {part['task_file_name']!r} has the original name {name!r}, not {original!r}.")
        documents.append(document)
    return documents


def delete_documents(paperless, documents):
    for document in documents:
        paperless.request("DELETE", f"/api/documents/{document}/", expect=204)
    paperless.request("POST", "/api/trash/", {"action": "empty", "documents": documents})


def split_of_a_file_named_like_a_part(paperless, app):
    """A file of the account named like the next part of a split upload, with a separator sheet of
    its own, which the account uploads right after the split upload: Paperless splits it in turn,
    and the documents of its parts have its original name, not that of the split upload, at every
    level of the parts, so that a note of the split upload doesn't hold them. After
    split_beside_a_file_named_like_a_part, recorded nowhere, and the documents go again."""
    known = {item.get("task_id") for item in paperless.results("/api/tasks/?task_name=consume_file")}
    paperless.request("PATCH", "/api/config/1/", {"barcodes_enabled": True})
    try:
        scan = pdf_of([text_page("Synthetic contract test letter before a split file, page one."), barcode_page("PATCHT"), text_page("Synthetic contract test letter before a split file, page two.")])
        _, _, split_task = app.upload(SPLIT, scan)
        named = pdf_of([text_page("Synthetic contract test file named like a part, page one."), barcode_page("PATCHT"), text_page("Synthetic contract test file named like a part, page two.")])
        _, _, named_task = app.upload(LIKE_A_PART, named)
        parts = tasks_named(paperless, known, SPLIT_PARTS + LIKE_A_PART_PARTS)
    finally:
        paperless.request("PATCH", "/api/config/1/", {"barcodes_enabled": None})
    named = paperless.task(named_task)
    check(named["task_file_name"] == LIKE_A_PART, f"Paperless names the file named like a part {named['task_file_name']!r}.")
    documents = expect_split_into(paperless, paperless.task(split_task), [part for part in parts if part["task_file_name"] in SPLIT_PARTS], SPLIT)
    documents += expect_split_into(paperless, named, [part for part in parts if part["task_file_name"] in LIKE_A_PART_PARTS], LIKE_A_PART)
    delete_documents(paperless, documents)


def two_barcodes_page(separator, other):
    """The content of a page with two barcodes of Code 39: the separator where barcode_page() puts
    it, and the other one lower on the page."""
    return barcode_page(separator) + barcode_page(other).replace(b" 600.00 ", b" 250.00 ")


def split_of_a_part_again(paperless, app):
    """Barcode splitting with ASN barcodes on, of a scan whose page in the middle carries the
    separator sheet and a barcode with the prefix of an ASN: an ASN barcode keeps its page, which so
    starts the second part, and once Paperless consumes that part, the separator on its first page
    splits it again. Paperless queues each part with the metadata of the file that it splits, so the
    document of the part of that part has the original name of the upload, by which the note of the
    user's upload holds it until someone in Paperless gives it its owner (WaitingDocuments), however
    often Paperless splits its parts. The
    prefix is made of letters that barcode_page() prints, and a barcode without a number gives no
    ASN, so no document gets one; the settings go back to Paperless's own after the scene, so that
    no other scene splits at an ASN barcode. After split_of_a_file_named_like_a_part, recorded
    nowhere, and the documents go again."""
    known = {item.get("task_id") for item in paperless.results("/api/tasks/?task_name=consume_file")}
    paperless.request("PATCH", "/api/config/1/", {"barcodes_enabled": True, "barcode_enable_asn": True, "barcode_asn_prefix": ASN_PREFIX})
    try:
        scan = pdf_of([text_page("Synthetic contract test letter split again, page one."), two_barcodes_page("PATCHT", "CATCH"), text_page("Synthetic contract test letter split again, page two.")])
        _, _, task_id = app.upload(SPLIT_AGAIN, scan)
        first, second, part_of_a_part = tasks_named(paperless, known, SPLIT_AGAIN_PARTS + [SPLIT_AGAIN_PART_OF_A_PART])
    finally:
        paperless.request("PATCH", "/api/config/1/", {"barcodes_enabled": None, "barcode_enable_asn": None, "barcode_asn_prefix": None})
    upload = paperless.task(task_id)
    check(upload["task_file_name"] == SPLIT_AGAIN, f"Paperless names the upload split again {upload['task_file_name']!r}.")
    # The first part of the upload ends with a document; the second ends with the split of its file.
    started, done = times_of(upload)
    check(started <= times_of(second)[0] <= done, f"Paperless created the task of the second part outside the task of the upload: {second!r}, {upload!r}")
    documents = expect_split_into(paperless, upload, [first], SPLIT_AGAIN)
    documents += expect_split_into(paperless, second, [part_of_a_part], SPLIT_AGAIN)
    delete_documents(paperless, documents)


def names(app, line):
    """The names that Paperless gives the files of uploads, which name their tasks and the parts of
    a split upload: the account of the app uploads a file that is no PDF under each name of NAMES,
    so that no document stays, and the task names the file as Paperless cleaned it, while the
    reason of its failure names it by the original name that a document of it would keep
    (ORIGINALS). Last of the answers, as split, and recorded nowhere, so that the fixtures stay as
    they are."""
    for name, cleaned in NAMES.items():
        _, _, task_id = app.upload(name, b"%PDF-1.4 Synthetic broken contract test file.\n" + name.encode())
        task = app.task(task_id)
        expected = cleaned[0 if line == "2" else 1]
        check(task.get("task_file_name") == expected, f"Paperless names the upload {name!r} {task.get('task_file_name')!r} instead of {expected!r}.")
        check(task["status"] == "FAILURE" and task.get("related_document") is None, f"The upload {name!r} ended as {task!r}.")
        original = ORIGINALS.get(name, expected)
        check(str(task.get("result") or "").startswith(f"{original}: "), f"Paperless names the upload {name!r} in the reason {task.get('result')!r} otherwise than {original!r}.")


# A custom field of each type that a folder of the inbox can set, with the value that the app makes of
# its text (CustomFieldValue), and one that Paperless refuses with the whole file.
UPLOAD_VALUES = {
    "string": ("House", "x" * 129),
    "select": ("CHOICE", "no such choice"),
    "integer": (-42, "4.2"),
    "float": (4.25, None),
    "monetary": ("EUR12.50", "12.505"),
    "date": ("2026-12-23", "23.12.2026"),
    "boolean": (True, None),
    "longtext": ("x" * 129, None),
}


def values_of_an_upload(paperless, app, line):
    """The values of custom fields that a folder of the inbox sets, such as Project=House, as one
    JSON object beside the file: Paperless keeps each with the new document, and refuses the whole
    file for a value that isn't one of its field, which is why the app sends none that may not be."""
    kinds = [kind for kind in UPLOAD_VALUES if kind != "longtext" or line == "3"]
    fields = {}
    try:
        for kind in kinds:
            choices = {"extra_data": {"select_options": [{"label": "High"}, {"label": "Low"}]}} if kind == "select" else {}
            fields[kind] = paperless.request("POST", "/api/custom_fields/", {"name": f"Upload {kind}", "data_type": kind, **choices}, expect=201)[2]
        choice = fields["select"]["extra_data"]["select_options"][0]["id"]
        values = {str(fields[kind]["id"]): choice if kind == "select" else UPLOAD_VALUES[kind][0] for kind in kinds}
        content = pdf("Synthetic contract test of the custom fields of an upload")
        for kind in kinds:
            refused = UPLOAD_VALUES[kind][1]
            if refused is not None:
                app.upload("refused.pdf", content, fields={"custom_fields": json.dumps({str(fields[kind]["id"]): refused})}, expect=400)
        task = app.task(app.upload("fields.pdf", content, fields={"custom_fields": json.dumps(values)})[2])
        check(task["status"] == "SUCCESS", f"The upload with the values of custom fields ended as {task!r}.")
        found = paperless.results("/api/documents/?fields=id,custom_fields&title__icontains=fields&page_size=10")
        check(len(found) == 1, f"The upload with the values of custom fields made the documents {found!r}.")
        kept = {str(item["field"]): item["value"] for item in found[0]["custom_fields"]}
        check(kept == values, f"Paperless kept the values {kept!r} instead of {values!r}.")
        delete_documents(paperless, [found[0]["id"]])
    finally:
        for field in fields.values():
            paperless.request("DELETE", f"/api/custom_fields/{field['id']}/", expect=204)


def notes_of_an_account(paperless, app, app_user, invoice, version):
    """The notes of a document for an account of the app that is no superuser and may view the
    document, as a run reads them for the metadata next to the archive: before Paperless-ngx 3.6.2
    with View for Documents alone; from 3.6.2 on none without View for Notes, and the note with it,
    which the setup of the account grants with the metadata (AccountPermissions::of()). The account
    and the invoice get their permissions back, so that the account sees the documents of the
    scenario alone again."""
    path = f"/api/documents/{invoice}/?fields={NOTES_FIELDS}&truncate_content=true"
    before = paperless.get(f"/api/documents/{invoice}/?fields=id,permissions&full_perms=true")["permissions"]
    permissions = [permission.split(".")[-1] for permission in app_user["user_permissions"]]
    viewers = {"users": [*before["view"]["users"], app_user["id"]], "groups": before["view"]["groups"]}
    paperless.request("PATCH", f"/api/documents/{invoice}/", {"set_permissions": {**before, "view": viewers}})
    try:
        notes = [(note["note"], note["user"]["username"]) for note in app.get(path)["notes"]]
        if release(version) < NOTES_NEED_VIEW:
            check(notes == [(NOTE, USERNAME)], f"An account without View for Notes reads the notes {notes!r} of the invoice on {version}.")
            return
        check(notes == [], f"An account without View for Notes reads the notes {notes!r} of the invoice on {version}, not none.")
        paperless.request("PATCH", f"/api/users/{app_user['id']}/", {"user_permissions": [*permissions, "view_note"]})
        notes = [(note["note"], note["user"]["username"]) for note in app.get(path)["notes"]]
        check(notes == [(NOTE, USERNAME)], f"An account with View for Notes reads the notes {notes!r} of the invoice on {version}.")
    finally:
        paperless.request("PATCH", f"/api/users/{app_user['id']}/", {"user_permissions": permissions})
        paperless.request("PATCH", f"/api/documents/{invoice}/", {"set_permissions": before})


def shared(paperless, app, app_user):
    """The documents that Paperless shares, with two users and one document: the owner and a user
    who may view it by itself, and one who may through a group. An account of the app that is no
    superuser reads who may view the document, only with full_perms=true, in the list and alone,
    the groups and the users of each, as PaperlessApiService::documents(), document() and
    groupMembers() do. Whoever may change a document may view it too, and a permission that is
    taken away is gone from the answer. Everything goes again, so that the runs of the app see the
    documents of the scenario alone."""
    _, _, group = paperless.request("POST", "/api/groups/", {"name": "contract-household", "permissions": []}, expect=201)
    created = []
    for name, groups in (("contract-owner", []), ("contract-viewer", []), ("contract-editor", []), ("contract-member", [group["id"]])):
        _, _, user = paperless.request("POST", "/api/users/", {"username": name, "password": PASSWORD, "groups": groups}, expect=201)
        created.append(user)
    owner, viewer, editor, _ = created
    _, _, task_id = paperless.upload("shared.pdf", pdf("Synthetic shared contract test letter"))
    task = paperless.task(task_id)
    check(task["status"] == "SUCCESS", f"Paperless didn't consume the shared letter: {task!r}")
    document = int(task["related_document"])

    def share(view_users, view_groups, change_users):
        paperless.request(
            "PATCH",
            f"/api/documents/{document}/",
            {
                "owner": owner["id"],
                "set_permissions": {
                    # The account of the app sees the document through a permission of its own.
                    "view": {"users": [app_user["id"], *view_users], "groups": view_groups},
                    "change": {"users": change_users, "groups": []},
                },
            },
        )

    share([viewer["id"]], [group["id"]], [])
    query = f"ordering=id&fields={FIELDS},permissions&truncate_content=true&full_perms=true"
    listed = app.get(f"/api/documents/?{query}&page=1&page_size=1000", record="documents-shared")
    check([item["id"] for item in listed["results"]] == [document], f"The account sees other documents than the shared one: {listed!r}")
    item = listed["results"][0]
    check(item["owner"] == owner["id"], f"The shared document belongs to {item['owner']!r}, not to {owner['id']}.")
    view = item["permissions"]["view"]
    check(sorted(view["users"]) == sorted([app_user["id"], viewer["id"]]), f"The users who may view the document are {view!r}.")
    check(view["groups"] == [group["id"]], f"The groups that may view the document are {view!r}.")
    alone = app.get(f"/api/documents/{document}/?fields={FIELDS},permissions&truncate_content=true&full_perms=true", record="document-shared")
    check(alone["permissions"] == item["permissions"], f"The document alone names other permissions: {alone!r}")
    without = app.get(f"/api/documents/?ordering=id&fields={FIELDS},permissions&truncate_content=true&page=1&page_size=1000")
    check("permissions" not in without["results"][0], f"Paperless sends the permissions without full_perms: {without!r}")
    groups = app.get("/api/groups/?page=1&page_size=1000", record="groups")
    expect_page("The groups", groups, 1)
    check(groups["results"][0]["id"] == group["id"], f"The groups are {groups!r}.")
    users = app.get("/api/users/?page=1&page_size=1000")
    of_user = {user["username"]: user["groups"] for user in users["results"]}
    check(of_user["contract-member"] == [group["id"]], f"The users have the groups {of_user!r}.")
    check(of_user["contract-viewer"] == [], f"The users have the groups {of_user!r}.")
    app.get("/api/users/?page=1&page_size=1000&username__iexact=contract-member", record="user-in-group")
    # Whoever may change a document may view it too, so the list of view names everyone.
    share([], [], [editor["id"]])
    view = app.get(f"/api/documents/{document}/?fields={FIELDS},permissions&truncate_content=true&full_perms=true")["permissions"]["view"]
    check(sorted(view["users"]) == sorted([app_user["id"], editor["id"]]), f"Who may change the document may not view it: {view!r}")
    check(view["groups"] == [], f"A permission that was taken away stays: {view!r}")
    paperless.request("DELETE", f"/api/documents/{document}/", expect=204)
    paperless.request("POST", "/api/trash/", {"action": "empty", "documents": [document]})
    for user in created:
        paperless.request("DELETE", f"/api/users/{user['id']}/", expect=204)
    paperless.request("DELETE", f"/api/groups/{group['id']}/", expect=204)


# The permissions that the setup of the account grants for the settings of run-contract.sh:
# the archive with its metadata, whose notes need View for Notes, the inbox with tags that it
# creates, and "Send to Paperless" (AccountPermissions::of()).
SETUP_PERMISSIONS = {
    "view_document",
    "add_document",
    "view_correspondent",
    "view_documenttype",
    "view_storagepath",
    "view_tag",
    "add_tag",
    "view_customfield",
    "view_note",
    "view_paperlesstask",
    "view_uisettings",
}


def setup(paperless, url):
    """The requests of the setup of the account of the app, as AccountSetup sends them with the
    token of a superuser: the user by the filter of its username, which compares without case,
    a new user that is no superuser with its permissions by their codenames, an update with a
    new password and other permissions, and the token of the user for its password, which stays
    the one that it had. The user goes again, so that the setup of the app later meets no user
    of its own."""
    name = "contract-setup"
    users = f"/api/users/?page=1&page_size=1000&username__iexact={name}"
    expect_page("The users of a username that Paperless doesn't have", paperless.get(users, record="user-missing"), 0)
    permissions = ["view_document", "view_uisettings"]
    fields = {"username": name, "password": PASSWORD, "is_active": True, "is_staff": False, "is_superuser": False}
    _, _, created = paperless.request(
        "POST", "/api/users/", {**fields, "user_permissions": permissions}, expect=201, record="user-created"
    )
    expect_fields("The new user", created, {"id": is_id, "username": is_text, "is_superuser": lambda value: value is False})
    found = paperless.get(users.replace(name, name.upper()), record="user-found")
    expect_page("The users of a username", found, 1)
    check([user["id"] for user in found["results"]] == [created["id"]], f"The filter of the username found {found!r}.")
    expect_fields("The user", found["results"][0], {"id": is_id, "username": is_text, "is_superuser": lambda value: value is False})
    status, _, refused = paperless.request("POST", "/api/users/", {**fields, "user_permissions": permissions}, expect=None, record="user-exists")
    check(status == 400 and "username" in refused, f"A second user of the same name answered HTTP {status}: {refused!r}")
    app = Paperless(url)
    _, _, first = app.request("POST", "/api/token/", {"username": name, "password": PASSWORD})
    changed = [*permissions, "add_document"]
    _, _, updated = paperless.request(
        "PATCH",
        f"/api/users/{created['id']}/",
        {"password": PASSWORD + "-new", "is_active": True, "is_staff": False, "user_permissions": changed},
        record="user-updated",
    )
    check(updated.get("is_staff") is False, f"The updated user is staff: {updated!r}")
    _, _, second = app.request("POST", "/api/token/", {"username": name, "password": PASSWORD + "-new"})
    check(is_text(second.get("token")) and second["token"] == first["token"], "A new password gave the user another token.")
    app.request("POST", "/api/token/", {"username": name, "password": PASSWORD}, expect=400)
    app.token = second["token"]
    granted = {permission.split(".")[-1] for permission in app.get("/api/ui_settings/")["permissions"]}
    check(granted >= set(changed), f"The updated user has the permissions {sorted(granted)!r}, not {changed!r}.")
    paperless.request("DELETE", f"/api/users/{created['id']}/", expect=204)


def account(name):
    """The answer of the setup of the account of the app: the settings saved with the token of
    the new account, a checklist in which no line failed, and nowhere the token of the
    superuser. In Paperless, the account is no superuser and has exactly the permissions of
    the settings."""
    state, paperless = connect()
    payload = json.load(sys.stdin)
    check(state["token"] not in json.dumps(payload), "The answer of the setup shows the token of the superuser.")
    check(payload.get("account", {}).get("username") == name and payload["account"].get("created") is True, f"The setup answered {payload!r}")
    check(payload.get("tokenConfigured") is True and payload.get("connectionTested") is True, f"The setup saved nothing: {payload!r}")
    expect_checklist(payload)
    found = paperless.get(f"/api/users/?page=1&page_size=1000&username__iexact={name}")["results"]
    check(len(found) == 1 and found[0]["is_superuser"] is False and found[0]["is_active"] is True, f"The account in Paperless is {found!r}.")
    granted = {permission.split(".")[-1] for permission in found[0]["user_permissions"]}
    check(granted == SETUP_PERMISSIONS, f"The account has the permissions {sorted(granted)!r}, not {sorted(SETUP_PERMISSIONS)!r}.")


def expect_checklist(payload):
    lines = payload.get("checks")
    check(isinstance(lines, list) and lines, f"The answer has no checklist: {payload!r}")
    failed = [line for line in lines if line.get("status") == "failed"]
    check(not failed, f"The checklist of the account failed: {failed!r}")


def checklist():
    expect_checklist(json.load(sys.stdin))


def snippet_of(page):
    """The commands between the markers account-snippet of a page of the documentation, without the
    lines that the reader fills in."""
    found = re.findall(r"^<!-- account-snippet:start -->$(.*?)^<!-- account-snippet:end -->$", page, re.DOTALL | re.MULTILINE)
    check(len(found) == 1, f"The page has {len(found)} times commands for the account between the markers account-snippet, not once.")
    block = re.fullmatch(r"\s*```sh\n((?:(?!```).*\n)+)```\s*", found[0])
    check(block is not None, "Between the markers account-snippet stands no single block of sh.")
    lines = block[1].splitlines(keepends=True)
    filled_in = [f"{name}=" for name in SNIPPET_VARIABLES]
    check([line[: line.find("=") + 1] for line in lines[: len(filled_in)]] == filled_in, f"The commands for the account don't begin with {', '.join(SNIPPET_VARIABLES)}.")
    commands = "".join(lines[len(filled_in) :])
    check("/api/token/" in commands, "The commands for the account ask for no token.")
    return commands


def snippet_token():
    """The token that the last command of the snippet of the guide prints, as JSON."""
    lines = [line for line in sys.stdin.read().splitlines() if line.strip()]
    check(lines, "The commands of the guide printed nothing.")
    token = json.loads(lines[-1]).get("token")
    check(is_text(token) and token, f"The commands of the guide printed no token: {lines[-1]!r}")
    print(token)


def connect():
    state = load_state()
    return state, Paperless(state["url"], state["token"])


def change(what):
    state, paperless = connect()
    invoice = state["ids"]["invoice"]
    if what == "rename":
        paperless.request("PATCH", f"/api/documents/{invoice}/", {"title": RENAMED})
    elif what == "trash":
        paperless.request("DELETE", f"/api/documents/{invoice}/", expect=204)
    elif what == "new-version":
        add_version(paperless, invoice, *INVOICE_VERSION)
    else:
        paperless.request("POST", "/api/trash/", {"action": "restore", "documents": [invoice]})


def view(what):
    """A saved view of the invoices for the runs of the app, or the end of it."""
    state, paperless = connect()
    if what == "view":
        state["view"] = make_view(paperless, "Contract invoices", [{"rule_type": 4, "value": str(state["invoice_type"])}])
        save_state(state)
        print(state["view"])
    else:
        paperless.request("DELETE", f"/api/saved_views/{state['view']}/", expect=204)


def sidecar(key, title):
    """Checks the sidecar of a document in the archive, on standard input, against Paperless."""
    state, paperless = connect()
    document = state["ids"][key]
    metadata = json.load(sys.stdin)
    _name, _title, correspondent, document_type, created = DOCUMENTS[key]
    archived = paperless.request("GET", f"/api/documents/{document}/download/?original=false", raw=True)[2]
    expected = {
        "version": 1,
        "id": document,
        "title": title,
        "correspondent": correspondent,
        "document_type": document_type,
        "tags": ["Contract"],
        "file": {"version": "archive", "sha256": hashlib.sha256(archived).hexdigest()},
        "url": f"{state['url']}/documents/{document}/details",
    }
    for field, value in expected.items():
        check(metadata.get(field) == value, f"The sidecar of P{document} has {field}={metadata.get(field)!r}, not {value!r}.")
    check(str(metadata.get("created")).startswith(created), f"The sidecar of P{document} has created={metadata.get('created')!r}.")
    notes = metadata.get("notes")
    check(
        isinstance(notes, list) and [(note.get("note"), note.get("user")) for note in notes] == [(NOTE, USERNAME)],
        f"The sidecar of P{document} has the notes {notes!r}.",
    )
    check(all(is_time(note.get("created")) for note in notes), f"A note in the sidecar of P{document} has no time: {notes!r}")
    fields = metadata.get("custom_fields")
    check(
        fields == [{"name": "Priority", "type": "select", "value": "High"}],
        f"The sidecar of P{document} has the custom fields {fields!r}, not the label of the choice.",
    )


def wait():
    """Waits until Paperless has ended every task, such as those of the inbox of the app."""
    _, paperless = connect()
    deadline = time.monotonic() + TASK_TIMEOUT
    while True:
        tasks = paperless.results("/api/tasks/")
        running = [task["task_file_name"] for task in tasks if not ended(task)]
        if not running:
            return
        check(time.monotonic() < deadline, f"Paperless didn't end the tasks of {running!r} within {TASK_TIMEOUT} s.")
        time.sleep(1)


def path_of(state, key, title=None):
    _name, first_title, correspondent, document_type, created = DOCUMENTS[key]
    document = state["ids"][key]
    return f"{correspondent}/{document_type}/{created[:4]}/{created} - {title or first_title} [P{document}].pdf"


def barcodes(switch):
    """Barcode splitting of Paperless, which an administrator of Paperless turns on."""
    _, paperless = connect()
    paperless.request("PATCH", "/api/config/1/", {"barcodes_enabled": True if switch == "on" else None})


def ownerless():
    """The documents of the uploads that the app sent with "No owner": one of the letter, and one of
    each part of the scan that Paperless split by its barcode, all without an owner. Every other
    document keeps its owner."""
    _, paperless = connect()
    documents = paperless.results("/api/documents/?page_size=100&fields=id,owner,original_file_name")
    names = sorted(item["original_file_name"] for item in documents if item["owner"] is None)
    check(names == [OWNERLESS_SPLIT, OWNERLESS_SPLIT, OWNERLESS], f"The documents without an owner are {names!r}: {documents!r}")


def report(mode):
    """Checks the report of a run, and prints the paths of its files, for WebDAV."""
    state = load_state()
    payload = json.load(sys.stdin)
    actions = [str(action) for action in payload.get("actions", [])]

    def expect(**counts):
        for key, value in counts.items():
            check(payload.get(key) == value, f"{mode}: the run has {key}={payload.get(key)!r}, not {value}: {payload!r}")

    def action(prefix):
        """The rest of the one line that starts with prefix, up to an arrow."""
        matching = [line for line in actions if line.startswith(prefix)]
        check(len(matching) == 1, f"{mode}: the run lists {len(matching)} actions {prefix}…: {actions!r}")
        return matching[0][len(prefix) :].split(" -> ")[0]

    invoice = state["ids"]["invoice"]
    paths = []
    if mode == "export":
        # The letter in the inbox of Paperless stays out.
        expect(dryRun=False, exported=2, moved=0, errors=0, activeDocuments=3)
        for key in ("invoice", "statement"):
            document = state["ids"][key]
            paths.append(action(f"EXPORT P{document}: "))
            check(paths[-1] == f"{ARCHIVE}/{path_of(state, key)}", f"export: P{document} went to {paths[-1]!r}.")
        check(not any(f"P{state['ids']['inbox']}:" in line for line in actions), f"export: the letter moved: {actions!r}")
    elif mode == "move":
        # A new title alone: the checksum of Paperless says that the content is the same.
        expect(exported=0, moved=1, errors=0)
        paths.append(action(f"MOVE P{invoice}: "))
        check(paths[-1] == f"{ARCHIVE}/{path_of(state, 'invoice', RENAMED)}", f"move: the invoice went to {paths[-1]!r}.")
    elif mode == "trash":
        expect(exported=0, movedToTrash=1, errors=0, trashedDocuments=1)
        paths.append(action(f"TRASH P{invoice}: "))
        suffix = "/" + path_of(state, "invoice", RENAMED)
        check(paths[-1].startswith(f"{DELETED}/") and paths[-1].endswith(suffix), f"trash: the copy went to {paths[-1]!r}.")
    elif mode == "restore":
        # Back from the trash of Paperless, the copy moves back without a download.
        expect(exported=0, moved=1, errors=0, trashedDocuments=0)
        paths.append(action(f"MOVE P{invoice}: "))
        check(paths[-1] == f"{ARCHIVE}/{path_of(state, 'invoice', RENAMED)}", f"restore: the copy is at {paths[-1]!r}.")
    elif mode == "view":
        # The archive of the saved view of the invoices: the statement goes, the invoice stays.
        statement = state["ids"]["statement"]
        expect(exported=0, moved=0, unchanged=1, removedExcluded=1, errors=0)
        action(f"REMOVE EXCLUDED P{statement}: ")
    elif mode == "view-off":
        expect(exported=1, moved=0, unchanged=1, removedExcluded=0, errors=0)
        paths.append(action(f"EXPORT P{state['ids']['statement']}: "))
    elif mode == "versioned":
        # A new version of the invoice of another type, without an archived version: the copy
        # takes its extension and its content, which is the original of the version.
        expect(exported=1, moved=0, errors=0)
        paths.append(action(f"EXPORT P{invoice}: "))
        expected = f"{ARCHIVE}/{path_of(state, 'invoice', RENAMED).removesuffix('.pdf')}.txt"
        check(paths[-1] == expected, f"versioned: the copy of the invoice is at {paths[-1]!r}, not {expected!r}.")
    elif mode == "import-submitted":
        # "Tags for every import" names contract, in lower case, which finds the tag Contract,
        # and Nextcloud, which Paperless lacks, so the run creates it.
        expect(importsSubmitted=2, errors=0)
        check("NEW TAG: Nextcloud" in actions, f"import-submitted: the run created no tag Nextcloud: {actions!r}")
        for name in (f"{RECEIPT_FOLDERS}/receipt.pdf (tags: Contract, Nextcloud; document type: Invoice; correspondent: Example GmbH; custom fields: Priority=high)", "broken.pdf (tags: Contract, Nextcloud)"):
            line = f"IMPORT: {INBOX}/{name}"
            check(line in actions, f"import-submitted: the run lists no {line!r}: {actions!r}")
    elif mode == "import-ended":
        # The ID of the new document comes from the task of Paperless, and the broken file
        # moves to the error folder, with the reason of Paperless next to it.
        expect(importsSucceeded=1, importsFailed=1, errors=0)
        document = action(f"IMPORT SUCCESS: {INBOX}/{RECEIPT_FOLDERS}/receipt.pdf -> P")
        check(document.isdigit(), f"import-ended: the receipt became {document!r}, no document.")
        destination = action(f"IMPORT ERROR: {INBOX}/broken.pdf -> ")
        check(destination == f"{ERRORS}/broken.pdf", f"import-ended: the broken file went to {destination!r}.")
        paths += [document, destination]
    elif mode == "ownerless-submitted":
        expect(importsSubmitted=2, errors=0)
        for name in (OWNERLESS, OWNERLESS_SPLIT):
            line = f"IMPORT: {INBOX}/{name} (tags: Contract, Nextcloud), without an owner"
            check(line in actions, f"{mode}: the run lists no {line!r}: {actions!r}")
    elif mode == "ownerless":
        # The task of the letter names its document, and that of the split scan none.
        expect(importsSucceeded=2, importsFailed=0, errors=0)
        letter = re.compile(re.escape(f"IMPORT SUCCESS: {INBOX}/{OWNERLESS} -> P") + r"\d+, without an owner")
        check(any(letter.fullmatch(line) for line in actions), f"{mode}: the run lists no import of the letter without an owner: {actions!r}")
        check(f"IMPORT SUCCESS: {INBOX}/{OWNERLESS_SPLIT}, without an owner" in actions, f"{mode}: the run lists no import of the split scan without an owner: {actions!r}")
    else:
        raise ContractError(f"No mode {mode!r} of report.")
    for path in paths:
        print(quote(path))


def content(key):
    """The file of a document in Nextcloud has the bytes of its archived version in Paperless."""
    state, paperless = connect()
    received = sys.stdin.buffer.read()
    document = state["ids"][key]
    archived = paperless.request("GET", f"/api/documents/{document}/download/?original=false", raw=True)[2]
    check(received == archived, f"The file of P{document} differs from its archived version in Paperless.")


def imported(name, document):
    """The upload of the inbox of the app became the document, with the bytes of the file."""
    state, paperless = connect()
    item = paperless.get(f"/api/documents/{document}/")
    check(item["original_file_name"] == name, f"P{document} came from {item['original_file_name']!r}, not {name}.")
    original = paperless.request("GET", f"/api/documents/{document}/download/?original=true", raw=True)[2]
    check(original == content_of(name), f"P{document} differs from the file {name} of the inbox.")
    metadata = paperless.get(f"/api/documents/{document}/metadata/")
    kind = checksum_kind(state["line"])
    check(metadata["original_checksum"] == digests(original)[kind], f"P{document} has the checksum {metadata!r}.")
    # The tags of the upload, one form field tags for each, besides the inbox tag of Paperless;
    # the tag that the run created assigns itself to no other document and has no owner.
    tags = {tag["name"]: tag for tag in paperless.results("/api/tags/?page_size=100")}
    check({"Contract", "Nextcloud"} <= set(tags), f"Paperless has the tags {sorted(tags)!r}, without those of the inbox.")
    check(tags["Nextcloud"]["matching_algorithm"] == 0, f"The new tag has a match: {tags['Nextcloud']!r}")
    # Without an owner, as the tags of the consume folder of Paperless, every account sees it.
    check(tags["Nextcloud"]["owner"] is None, f"The new tag has an owner: {tags['Nextcloud']!r}")
    wanted = {tags["Contract"]["id"], tags["Nextcloud"]["id"], tags["Inbox"]["id"]}
    check(set(item["tags"]) == wanted, f"P{document} has the tags {item['tags']!r}, not {sorted(wanted)!r}.")
    # The document type and the correspondent that the folders name.
    for kind, field, name in (("document_types", "document_type", "Invoice"), ("correspondents", "correspondent", "Example GmbH")):
        found = {entry["name"]: entry["id"] for entry in paperless.results(f"/api/{kind}/?page_size=100")}
        check(item[field] == found[name], f"P{document} has {field}={item[field]!r}, not {name}.")
    # And the choice High of the custom field Priority, which the folder writes in small letters.
    priority = next(field for field in paperless.results("/api/custom_fields/?page_size=100") if field["name"] == "Priority")
    high = [{"field": priority["id"], "value": priority["extra_data"]["select_options"][0]["id"]}]
    check(item["custom_fields"] == high, f"P{document} has the custom fields {item['custom_fields']!r}, not {high!r}.")


def status():
    state = load_state()
    payload = json.load(sys.stdin)
    check(payload.get("paperlessVersion") == state["version"], f"The status names {payload.get('paperlessVersion')!r}.")
    check(payload.get("paperlessApiVersion") == API_VERSION, f"The status names {payload.get('paperlessApiVersion')!r}.")
    check(state["token"] not in json.dumps(payload), "The status shows the token of Paperless.")


def log():
    """The log of Nextcloud has no error of the app and never the token."""
    token = load_state()["token"]
    for line in sys.stdin:
        check(token not in line, "The log of Nextcloud shows the token of Paperless.")
        check(not error_of_the_app(line), f"Nextcloud logged an error of the app: {line.strip()}")


def shape(value):
    """The keys and types of an answer, without its values: what a fixture promises."""
    if isinstance(value, dict):
        return {key: shape(item) for key, item in value.items()}
    if isinstance(value, list):
        return [shape(value[0])] if value else []
    return "null" if value is None else type(value).__name__


def differences(recorded, fresh, where=""):
    if isinstance(recorded, dict) and isinstance(fresh, dict):
        found = [f"- {where}.{key}" for key in recorded if key not in fresh]
        found += [f"+ {where}.{key}" for key in fresh if key not in recorded]
        for key in recorded.keys() & fresh.keys():
            found += differences(recorded[key], fresh[key], f"{where}.{key}")
        return found
    if isinstance(recorded, list) and isinstance(fresh, list):
        return differences(recorded[0], fresh[0], f"{where}[]") if recorded and fresh else []
    # A field that is null in one answer and set in the other changes no shape.
    if recorded != fresh and "null" not in (recorded, fresh):
        return [f"~ {where}: {recorded} -> {fresh}"]
    return []


def shapes(directory):
    """Prints how the answers of this run differ in their shape from the committed fixtures.

    A field that Paperless added (+) is a note, as the app doesn't read it yet; a field or an
    answer that is gone (-) or has another type (~) fails, because the unit tests read the
    fixtures as answers that Paperless no longer gives.
    """
    committed = {path.name for path in Path(directory).glob("*.json")}
    found = [f"- {name}" for name in sorted(committed - {path.name for path in RECORDINGS.glob("*.json")})]
    for path in sorted(RECORDINGS.glob("*.json")):
        if path.name not in committed:
            found.append(f"+ {path.name}")
            continue
        recorded = json.loads((Path(directory) / path.name).read_text(encoding="utf-8"))
        fresh = json.loads(path.read_text(encoding="utf-8"))
        found += [f"{line[:2]}{path.stem}: {line[2:]}" for line in differences(shape(recorded), shape(fresh))]
    for line in found:
        print(line)
    return 1 if any(line.startswith(("- ", "~ ")) for line in found) else 0


def leaves(value, key=""):
    """Each value of an answer that is no list or object, in a fixed order, with its key."""
    if isinstance(value, dict):
        for name in sorted(value):
            yield from leaves(value[name], name)
    elif isinstance(value, list):
        for item in value:
            yield from leaves(item, key)
    else:
        yield key, value


def tasks_of(entry):
    """The tasks of a recording, in a plain list (version 9) or in pages (version 10)."""
    body = entry["body"]
    return body if isinstance(body, list) else body["results"]


def stable(recordings):
    """The recordings of a run, by the names of their files, without what differs from run to run.

    Two runs of one image of Paperless give the same bytes, and a value that an answer shares
    with another stays the same in both: the checksums of the archived version in the metadata
    and the downloads, the ID of a task in the upload and the task, the ID of a choice in the
    custom field and the document, the ID of a task of version 9 and of version 10. The types
    stay as well, so that the shapes of the answers don't change. What the app reads of a
    document, its ID, title, tags and owner, is the same in every run of a fresh Paperless;
    only the IDs of the tasks can differ, when Paperless runs a task of its own in between.
    """
    made_up = digests(RECORDED_ARCHIVE)
    texts = {value: made_up[kind] for kind, value in recordings["downloads.json"]["false"].items()}
    choices = [
        choice["id"]
        for field in recordings["custom_fields.json"]["body"]["results"]
        for choice in field["extra_data"]["select_options"]
    ]
    texts |= {choice: f"choice{index:010d}" for index, choice in enumerate(choices, 1)}
    found = [(key, value) for name in sorted(recordings) for key, value in leaves(recordings[name]) if isinstance(value, str)]
    uuids = dict.fromkeys(match for _, value in found for match in UUIDS.findall(value))
    texts |= {match: f"00000000-0000-4000-8000-{index:012d}" for index, match in enumerate(uuids, 1)}
    # Paperless dates a document without a date of its own, and names its file, by that day.
    days = {value[:10] for key, value in found if key == "added"}

    def stable_time(match):
        fraction = "." + "0" * (len(match[1]) - 1) if match[1] else ""
        return f"{RECORDED_TIME}{fraction}{match[2]}"

    def stable_text(value):
        for old, new in texts.items():
            value = value.replace(old, new)
        value = TEMPORARY.sub("/tmp/contract", TIMES.sub(stable_time, value))
        for day in days:
            value = value.replace(day, RECORDED_DAY)
        return value

    def clean(value, key=""):
        if isinstance(value, dict):
            return {name: clean(item, name) for name, item in value.items()}
        if isinstance(value, list):
            items = [clean(item, key) for item in value]
            # A set inside Paperless, in another order in every run.
            is_set = key.endswith("permissions") and all(isinstance(item, str) for item in items)
            return sorted(items) if is_set else items
        if key == "base64" or isinstance(value, bool) or value is None:
            return value
        if isinstance(value, str):
            return stable_text(value)
        if key.endswith("_seconds"):
            return type(value)(1)
        return RECORDED_ARCHIVE_SIZE if key == "archive_size" else value

    result = {name: clean(entry) for name, entry in recordings.items()}
    tasks = [task for name in result if name.startswith("task-") for task in tasks_of(result[name])]
    # Nothing has checked the shapes yet: a task without an ID is for `contract shapes` to report.
    ranks = {task: rank for rank, task in enumerate(sorted({task["id"] for task in tasks if "id" in task}), 1)}
    for task in tasks:
        if "id" in task:
            task["id"] = ranks[task["id"]]
    return result


def fixtures():
    """The recorded answers as a tar archive, which run-contract.sh unpacks into tests/fixtures/."""
    recordings = {path.name: json.loads(path.read_text(encoding="utf-8")) for path in RECORDINGS.glob("*.json")}
    buffer = io.BytesIO()
    with tarfile.open(fileobj=buffer, mode="w") as archive:
        for name, entry in sorted(stable(recordings).items()):
            info = tarfile.TarInfo(name)
            data = fixture_text(entry).encode("utf-8")
            info.size = len(data)
            info.mode = 0o644
            archive.addfile(info, io.BytesIO(data))
    sys.stdout.buffer.write(buffer.getvalue())


def main(arguments):
    command, *rest = arguments or ["help"]
    if command == "api":
        api(*rest)
    elif command == "token":
        print(load_state()["token"])
    elif command in ("rename", "trash", "restore", "new-version"):
        change(command)
    elif command in ("view", "view-gone"):
        view(command)
    elif command == "pdf":
        sys.stdout.buffer.write(content_of(rest[0]))
    elif command == "wait":
        wait()
    elif command == "report":
        report(*rest)
    elif command == "content":
        content(*rest)
    elif command == "imported":
        imported(rest[0], int(rest[1]))
    elif command == "barcodes":
        barcodes(rest[0])
    elif command == "ownerless":
        ownerless()
    elif command == "id":
        print(load_state()["ids"][rest[0]])
    elif command == "sidecar":
        sidecar(*rest)
    elif command == "status":
        status()
    elif command == "log":
        log()
    elif command == "account":
        account(rest[0])
    elif command == "checklist":
        checklist()
    elif command == "snippet":
        print(snippet_of(sys.stdin.read()), end="")
    elif command == "snippet-token":
        snippet_token()
    elif command == "shapes":
        return shapes(*rest)
    elif command == "fixtures":
        fixtures()
    elif command == "version":
        print(load_state()["version"])
    else:
        print(__doc__, file=sys.stderr)
        return 2
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main(sys.argv[1:]))
    except ContractError as error:
        print(f"Contract broken: {error}", file=sys.stderr)
        sys.exit(1)
