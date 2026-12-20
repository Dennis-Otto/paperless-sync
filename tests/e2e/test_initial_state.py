#!/usr/bin/env python3

# SPDX-FileCopyrightText: 2026 Dennis Otto
# SPDX-License-Identifier: AGPL-3.0-or-later

"""The tests of tests/e2e/initial_state.py, which reads an initial state of a page of Nextcloud
for the end-to-end tests: in the one JSON document of Nextcloud 36 and newer, and in the hidden
inputs of Nextcloud 35 and older, with samples of each form as Nextcloud renders it.

scripts/check-project.sh runs them with the Python of the machine alone:
python3 tests/e2e/test_initial_state.py. They need no pytest; pytest finds them all the same.
"""

from __future__ import annotations

import base64
import json
import subprocess
import sys
import traceback
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

import initial_state  # noqa: E402

SCRIPT = Path(initial_state.__file__)

STATUS = {"lastEnded": 7, "error": "</script> Größe"}
SECTIONS = [{"id": "paperless_sync", "name": "Paperless Sync"}]


def hidden_inputs(states: dict[str, object]) -> str:
    """A page as Nextcloud 35 and older render it: a hidden input of Base64 for each state."""
    inputs = "".join(
        f'<input type="hidden" id="initial-state-{name}" '
        f'value="{base64.b64encode(json.dumps(value).encode()).decode()}">'
        for name, value in states.items()
    )
    return f'<div id="initial-state-container" style="display: none;">{inputs}</div>'


def one_document(states: dict[str, dict[str, object]]) -> str:
    """A page as Nextcloud 36 and newer render it, with JSON_HEX_TAG as Nextcloud encodes it."""
    text = json.dumps(states).replace("<", "\\u003C").replace(">", "\\u003E")
    return f'<head></head><script type="application/json" id="initial-state">{text}</script>'


def test_reads_a_state_of_the_one_document_of_nextcloud_36() -> None:
    page = one_document({"settings": {"sections": SECTIONS}, "paperless_sync": {"status": STATUS, "empty": None}})
    assert initial_state.initial_state(page, "paperless_sync", "status") == STATUS
    assert initial_state.initial_state(page, "settings", "sections") == SECTIONS
    # A state can be null, which is not a missing one.
    assert initial_state.initial_state(page, "paperless_sync", "empty") is None


def test_reads_a_state_of_the_hidden_inputs_of_nextcloud_35() -> None:
    page = hidden_inputs({"paperless_sync-status": STATUS, "settings-sections": SECTIONS})
    assert initial_state.initial_state(page, "paperless_sync", "status") == STATUS
    assert initial_state.initial_state(page, "settings", "sections") == SECTIONS


def test_a_missing_state_is_missing_in_either_form() -> None:
    for page in (
        one_document({"paperless_sync": {"config": {}}, "core": []}),
        hidden_inputs({"paperless_sync-config": {}}),
        "<html></html>",
    ):
        assert initial_state.initial_state(page, "paperless_sync", "status") is initial_state.MISSING
        assert initial_state.initial_state(page, "core", "config") is initial_state.MISSING
        assert initial_state.initial_state(page, "other", "config") is initial_state.MISSING


def test_a_broken_page_has_no_state() -> None:
    for page in (
        '<script type="application/json" id="initial-state">{"paperless_sync":</script>',
        '<script type="application/json" id="initial-state">[1]</script>',
        '<input type="hidden" id="initial-state-paperless_sync-status" value="%%%">',
        f'<input type="hidden" id="initial-state-paperless_sync-status" value="{base64.b64encode(b"{").decode()}">',
    ):
        assert initial_state.initial_state(page, "paperless_sync", "status") is initial_state.MISSING


def run(page: str, *arguments: str) -> subprocess.CompletedProcess[str]:
    return subprocess.run(
        [sys.executable, "-B", str(SCRIPT), *arguments],
        input=page,
        capture_output=True,
        text=True,
        encoding="utf-8",
        check=False,
    )


def test_the_script_prints_the_state_as_compact_json_as_nextcloud_encodes_it() -> None:
    page = one_document({"settings": {"sections": SECTIONS}})
    done = run(page, "settings", "sections")
    assert done.returncode == 0, done.stderr
    # run.sh looks for "id":"paperless_sync" in it, without a blank.
    assert '"id":"paperless_sync"' in done.stdout
    assert json.loads(done.stdout) == SECTIONS


def test_the_script_fails_without_output_on_a_missing_state_and_on_wrong_arguments() -> None:
    done = run("<html></html>", "paperless_sync", "status")
    assert (done.returncode, done.stdout) == (1, "")
    done = run("<html></html>", "paperless_sync")
    assert done.returncode == 2
    assert "Usage" in done.stderr


def main() -> int:
    tests = [value for name, value in globals().items() if name.startswith("test_") and callable(value)]
    failures = 0
    for test in tests:
        try:
            test()
        except Exception:  # noqa: BLE001 - every failing test is reported, not only the first
            failures += 1
            print(f"FAIL {test.__name__}", file=sys.stderr)
            traceback.print_exc()
    print(f"{len(tests) - failures} of {len(tests)} tests of initial_state.py pass.")
    return 1 if failures else 0


if __name__ == "__main__":
    sys.exit(main())
