#!/usr/bin/env python3

# SPDX-FileCopyrightText: 2026 Dennis Otto
# SPDX-License-Identifier: AGPL-3.0-or-later

"""Checks the log of Nextcloud on standard input after the scenarios of run.sh: no error of the
app, whoever logs it, and never a token of Paperless.

The app logs its own errors as paperless_sync. What it doesn't catch, Nextcloud logs under a name
of its own, with the class or the file of the app in the message or in the trace: an exception in
its background job as core, one in a request as index, and a warning of PHP in its code as PHP,
with the level of a warning. contract.py asks error_of_the_app() as well, for its own log.
"""

from __future__ import annotations

import json
import sys

APP_ID = "paperless_sync"
# The classes of the app, as a message or a trace names them, and the files of its code.
CLASSES = "OCA\\PaperlessSync\\"
CODE = "apps/paperless_sync/"
# The level of an error in the log of Nextcloud; 4 is a fatal one.
ERROR = 3
# What Nextcloud logs of its own while the app works as it should: a text of the message and the
# file that throws. Name the reason with each; another error of the same kind still counts.
KNOWN = (
    # The Activity app of Nextcloud 33 to 35 looks for the path of a removed share among the files of
    # whoever removes it, so it fails when an administrator removes the share of another user, as the
    # settings page does for "Tags that a user may see". Nextcloud goes on, and the share is gone;
    # only its owner and its recipient find no entry about it in their activity.
    ("before share deleted", "apps/activity/lib/FilesHooks.php"),
)
# The token of the account of the app, the token of the superuser that the setup of the
# account takes once, and the start of the tokens of the accounts that it creates.
TOKENS = ("e2e-only-token", "e2e-superuser-only-token", "e2e-token-of-")


def texts(value: object) -> list[str]:
    """Every text in a record of the log, such as those of the trace of an exception."""
    if isinstance(value, dict):
        return [text for item in value.values() for text in texts(item)]
    if isinstance(value, list):
        return [text for item in value for text in texts(item)]
    return [value] if isinstance(value, str) else []


def error_of_the_app(line: str) -> bool:
    """Whether a line of the log is an error of the app, or a warning of PHP in its code."""
    try:
        record = json.loads(line)
    except json.JSONDecodeError:
        return False
    if not isinstance(record, dict):
        return False
    app = str(record.get("app", ""))
    level = record.get("level", 0)
    named = texts([record.get("message"), record.get("exception")])
    if app == "PHP" and any(CODE in text for text in named):
        return True
    if not isinstance(level, int) or level < ERROR:
        return False
    if any(message in str(record.get("message")) and any(file in text for text in named) for message, file in KNOWN):
        return False
    return app == APP_ID or any(name in text for text in named for name in (APP_ID, CLASSES))


def main() -> None:
    for line in sys.stdin:
        if any(token in line for token in TOKENS):
            raise AssertionError("Nextcloud log exposed a synthetic Paperless token")
        if error_of_the_app(line):
            raise AssertionError(f"Nextcloud logged an application error: {line.strip()}")


if __name__ == "__main__":
    main()
