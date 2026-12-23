# SPDX-FileCopyrightText: 2026 Dennis Otto
# SPDX-License-Identifier: AGPL-3.0-or-later

"""The synthetic archive of the screenshots of the documentation.

The scenario showcase is a small household archive in Paperless; showcase-update is
the same archive a few days later, with one document renamed, one in the trash, one
excluded by a tag and two new ones, so that a dry-run shows every kind of change;
showcase-error adds a document whose file Paperless doesn't hand out, so that a run
ends with an error. A week later, in showcase-moved, a letter becomes a contract with
a new title, so that its copy moves and is renamed; in showcase-trashed a bill goes to
the trash as well, and in showcase-restored it is back. screenshots.mjs switches
between them. Every name, date and text is invented.
"""

import hashlib

# The archive a week later, each scenario one step of the story after the other.
WEEK_LATER = ("showcase-moved", "showcase-trashed", "showcase-restored")
SCENARIOS = {"showcase", "showcase-update", "showcase-error", *WEEK_LATER}

CORRESPONDENTS = [
    {"id": 1, "name": "Example GmbH"},
    {"id": 2, "name": "Example Insurance"},
    {"id": 3, "name": "City Utilities"},
    {"id": 4, "name": "Example Bank"},
    {"id": 5, "name": "Tax Office"},
    {"id": 6, "name": "Riverside Clinic"},
    {"id": 7, "name": "Example Housing"},
]

DOCUMENT_TYPES = [
    {"id": 1, "name": "Invoice"},
    {"id": 2, "name": "Contract"},
    {"id": 3, "name": "Letter"},
    {"id": 4, "name": "Statement"},
    {"id": 5, "name": "Tax assessment"},
    {"id": 6, "name": "Payslip"},
]

# The tags of the household; the settings offer them for the excluded tags.
TAGS = [
    {"id": 1, "name": "Inbox", "is_inbox_tag": True},
    # The ID of the same tag in the other scenarios of the mock: the settings name it before the
    # showcase starts, and the app knows a tag by its ID.
    {"id": 10, "name": "Private", "is_inbox_tag": False},
    # The tag of the subfolder Receipts of the inbox, which the screenshots turn into tags.
    {"id": 3, "name": "Receipts", "is_inbox_tag": False},
    # Tags that no document has, which the pickers of the settings offer.
    {"id": 4, "name": "Draft", "is_inbox_tag": False},
    {"id": 5, "name": "Tax return", "is_inbox_tag": False},
    {"id": 6, "name": "Warranty", "is_inbox_tag": False},
    # Tags of the electricity bills, which their copies carry in Files as tags of Nextcloud.
    {"id": 7, "name": "Electricity", "is_inbox_tag": False},
    {"id": 8, "name": "Paid", "is_inbox_tag": False},
]

# The saved views of the household, each with its ID, its name and its rules, by the numbers of
# Paperless: 28 is one of several document types, 26 one of several correspondents.
VIEWS = [
    (1, "Bills to keep", [{"rule_type": 28, "value": "1"}]),
    (2, "Contracts and insurance", [{"rule_type": 28, "value": "2"}]),
    (3, "Tax return", [{"rule_type": 26, "value": "5"}]),
]

# The ID, the title, the correspondent, the document type and the date of every
# document. The content of a file keeps its first title, as a scan does when its
# metadata changes, so that a new title moves the file instead of writing it again.
ARCHIVE = [
    (123, "Example invoice", 1, 1, "2026-08-26"),
    (124, "Payslip August", 1, 6, "2026-08-31"),
    (125, "Employment contract", 1, 2, "2024-03-01"),
    (130, "Home insurance policy", 2, 2, "2026-01-15"),
    (131, "Car insurance policy", 2, 2, "2025-11-20"),
    (132, "Premium adjustment", 2, 3, "2026-02-03"),
    (140, "Electricity bill March", 3, 1, "2026-03-31"),
    (141, "Electricity bill June", 3, 1, "2026-06-30"),
    (142, "Water bill", 3, 1, "2025-12-15"),
    (150, "Account statement Q1", 4, 4, "2026-04-01"),
    (151, "Account statement Q2", 4, 4, "2026-07-01"),
    (160, "Income tax assessment 2025", 5, 5, "2026-05-12"),
    (170, "Dental treatment", 6, 1, "2026-02-18"),
    (180, "Rental agreement", 7, 2, "2024-09-01"),
]
# Still in the inbox of Paperless, so the app leaves it out until it is finished.
UNFINISHED = (190, "Scan 2026-10-07", None, None, "2026-10-07")
# What arrives in the days after the first synchronization.
LATER = [
    (143, "Electricity bill September", 3, 1, "2026-09-30"),
    (190, "Credit card terms", 4, 3, "2026-10-07"),
]
# Listed by Paperless, but without a file: its download fails.
UNAVAILABLE = (191, "Annual statement 2026", 4, 4, "2026-10-08")
RENAMED = {132: "Premium adjustment 2026"}
# The tags of the electricity bills; the bill of June is paid a few days later.
TAGGED = {140: [7, 8], 141: [7], 143: [7]}
PAID_LATER = {141: [7, 8]}
TRASHED = {142: "2026-10-06T09:30:00+02:00"}
PRIVATE = {125}
# A week later: the credit card terms become a contract, with a new title, which moves their
# copy from the folder Letter of Example Bank to Contract; the content stays the same.
MOVED = {190: ("Credit card agreement", 2, "2026-10-25T08:28:00+02:00")}
# Then the electricity bill of March goes to the trash, and comes back in the next scenario.
TRASHED_LATER = {140: "2026-10-25T08:32:00+02:00"}


def _document(entry, title=None, tags=None):
    document_id, first_title, correspondent, document_type, created = entry
    modified = f"{created}T09:00:00+02:00" if title is None else "2026-10-05T18:00:00+02:00"
    return {
        "id": document_id,
        "title": title or first_title,
        "correspondent": correspondent,
        "document_type": document_type,
        "storage_path": None,
        "tags": tags or [],
        "created": created,
        "added": f"{created}T09:00:00+02:00",
        "modified": modified,
        "original_file_name": f"scan-{document_id}.pdf",
        "archived_file_name": f"{document_id}.pdf",
        "mime_type": "application/pdf",
    }


def documents(scenario):
    """The active documents and the trash of a scenario."""
    if scenario == "showcase":
        return [_document(entry, tags=TAGGED.get(entry[0])) for entry in ARCHIVE] + [_document(UNFINISHED, tags=[1])], []
    week_later = scenario in WEEK_LATER
    in_trash = TRASHED | (TRASHED_LATER if scenario == "showcase-trashed" else {})
    active, trash = [], []
    for entry in ARCHIVE + LATER:
        document_id = entry[0]
        if document_id in in_trash:
            trashed = _document(entry)
            trashed["deleted_at"] = in_trash[document_id]
            trash.append(trashed)
            continue
        tags = [10] if document_id in PRIVATE else PAID_LATER.get(document_id, TAGGED.get(document_id))
        document = _document(entry, RENAMED.get(document_id), tags)
        if week_later and document_id in MOVED:
            document["title"], document["document_type"], document["modified"] = MOVED[document_id]
        active.append(document)
    if scenario == "showcase-error":
        active.append(_document(UNAVAILABLE))
    return active, trash


def _pdf_text(value):
    return value.replace("\\", "\\\\").replace("(", "\\(").replace(")", "\\)")


def content(document_id):
    """A one-page PDF of the document, with its first title, or None for an unknown ID."""
    entry = next((entry for entry in ARCHIVE + LATER + [UNFINISHED] if entry[0] == document_id), None)
    if entry is None:
        return None
    _, title, correspondent, document_type, created = entry
    sender = next((item["name"] for item in CORRESPONDENTS if item["id"] == correspondent), "Unknown sender")
    kind = next((item["name"] for item in DOCUMENT_TYPES if item["id"] == document_type), "Document")
    lines = [
        ("F2", 11, 72, 770, sender),
        ("F1", 10, 72, 755, "Example Street 1, 12345 Example City"),
        ("F1", 10, 430, 700, created),
        ("F2", 20, 72, 650, title),
        ("F1", 11, 72, 625, f"{kind} - Paperless document {document_id}"),
        ("F1", 11, 72, 580, "Dear customer,"),
        ("F1", 11, 72, 560, "this synthetic document fills the archive of the screenshots of Paperless Sync."),
        ("F1", 11, 72, 542, "It contains no personal data and belongs to no real person or company."),
        ("F1", 11, 72, 510, "Kind regards"),
        ("F1", 11, 72, 492, sender),
    ]
    stream = "".join(
        f"BT /{font} {size} Tf {x} {y} Td ({_pdf_text(text)}) Tj ET\n" for font, size, x, y, text in lines
    ).encode("latin-1")
    objects = [
        b"<< /Type /Catalog /Pages 2 0 R >>",
        b"<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R"
        b" /Resources << /Font << /F1 5 0 R /F2 6 0 R >> >> >>",
        b"<< /Length " + str(len(stream)).encode() + b" >>\nstream\n" + stream + b"endstream",
        b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
        b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>",
    ]
    pdf = bytearray(b"%PDF-1.4\n")
    offsets = []
    for number, body in enumerate(objects, start=1):
        offsets.append(len(pdf))
        pdf += f"{number} 0 obj\n".encode() + body + b"\nendobj\n"
    xref = len(pdf)
    pdf += f"xref\n0 {len(objects) + 1}\n0000000000 65535 f \n".encode()
    pdf += b"".join(f"{offset:010d} 00000 n \n".encode() for offset in offsets)
    pdf += f"trailer\n<< /Size {len(objects) + 1} /Root 1 0 R >>\nstartxref\n{xref}\n%%EOF\n".encode()
    return bytes(pdf)


def checksum(document_id):
    data = content(document_id)
    return None if data is None else hashlib.sha256(data).hexdigest()
