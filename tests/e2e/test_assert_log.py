# SPDX-FileCopyrightText: 2026 Dennis Otto
# SPDX-License-Identifier: AGPL-3.0-or-later

"""The tests of tests/e2e/assert_log.py, which finds the errors of the app and the tokens of
Paperless in the log of Nextcloud after the end-to-end tests, with a record of each kind as
Nextcloud 35 writes it: a check that misses a crash of the background job lets the run pass.

scripts/check-project.sh runs them with the Python of the machine alone:
python3 tests/e2e/test_assert_log.py. They need no pytest; pytest finds them all the same.
"""

from __future__ import annotations

import json
import re
import subprocess
import sys
import traceback
from collections.abc import Callable
from pathlib import Path

SCRIPT = Path(__file__).resolve().parent / "assert_log.py"


def record(app: str, message: str, level: int = 3, **more: object) -> str:
    return json.dumps({"reqId": "a1", "level": level, "time": "2026-12-22T10:00:00+00:00", "user": "--", "app": app, "message": message, **more})


def trace(*files: str) -> dict[str, object]:
    """An exception as Nextcloud writes it, with the files of its frames."""
    return {"Exception": "TypeError", "Message": "Argument #1 must be of type string", "Trace": [{"file": file, "line": 7, "function": "run"} for file in files]}


def run(*lines: str) -> subprocess.CompletedProcess[str]:
    return subprocess.run([sys.executable, "-B", str(SCRIPT)], input="\n".join(lines), capture_output=True, text=True, check=False)


def fails(line: str, message: str = "logged an application error") -> None:
    result = run(record("core", "Nothing of the app", 1), line)
    assert result.returncode == 1, f"The log passed with {line}"
    assert message in result.stderr, result.stderr


def passes(*lines: str) -> None:
    result = run(*lines)
    assert result.returncode == 0, result.stderr


def test_an_error_that_the_app_logs() -> None:
    fails(record("paperless_sync", "Paperless synchronization failed"))
    fails(record("paperless_sync", "Fatal", 4))
    passes(record("paperless_sync", "A document waits", 2))


def test_an_error_that_nextcloud_logs_for_the_app() -> None:
    fails(record("core", "Error while running background job OCA\\PaperlessSync\\Cron\\SyncJob (id: 7, arguments: null)"))
    fails(record("index", "Argument #1 must be of type string", exception=trace("/var/www/html/lib/base.php", "/var/www/html/custom_apps/paperless_sync/lib/Service/SyncService.php")))
    fails(record("no app in context", "Could not load the app paperless_sync"))


def test_a_warning_of_php_in_the_code_of_the_app() -> None:
    fails(record("PHP", 'Undefined array key "owner" at /var/www/html/custom_apps/paperless_sync/lib/Service/Owners.php#12', 2))
    passes(record("PHP", 'Undefined array key "x" at /var/www/html/lib/private/Files/View.php#12', 2))


def test_an_error_of_another_part_of_nextcloud() -> None:
    passes(record("core", "Error while running background job OCA\\Files\\BackgroundJob\\ScanFiles"), record("files", "Not found", exception=trace("/var/www/html/lib/base.php")))


def test_the_known_error_of_the_activity_app_alone() -> None:
    message = "Error while sending 'before share deleted' event"
    app = "/var/www/html/custom_apps/paperless_sync/lib/Service/TagShares.php"
    passes(record("no app in context", message, exception=trace("/var/www/html/apps/activity/lib/FilesHooks.php", app)))
    fails(record("no app in context", message, exception=trace(app)))
    fails(record("index", "Not found", exception=trace("/var/www/html/apps/activity/lib/FilesHooks.php", app)))


def test_a_token_in_any_line() -> None:
    for token in ("e2e-only-token", "e2e-superuser-only-token", "e2e-token-of-e2e-app"):
        fails(record("core", f"Authorization: Token {token}", 0), "exposed a synthetic Paperless token")
    fails("no JSON with e2e-only-token", "exposed a synthetic Paperless token")


def test_a_line_that_is_no_record() -> None:
    passes("", "no JSON", "[3]", '{"level": "high", "app": "paperless_sync"}')


def main() -> int:
    """Run every test of this file, as pytest would, and count the failures."""
    tests: list[tuple[str, Callable[[], None]]] = [
        (name, test) for name, test in globals().items() if re.match(r"test_\w+$", name) and callable(test)
    ]
    failures = 0
    for name, test in tests:
        try:
            test()
        except AssertionError as error:
            failures += 1
            frame = traceback.extract_tb(error.__traceback__)[-1]
            print(f"FAIL {name}, line {frame.lineno}: {frame.line} {error}")
    print(f"{len(tests) - failures} of {len(tests)} tests of tests/e2e/assert_log.py pass.")
    return 1 if failures else 0


if __name__ == "__main__":
    sys.exit(main())
