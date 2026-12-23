"""The tests of .github/checks.project.toml, the explanations of the checks of this app
alone, which the PR coach shows when one of them fails, and the commands of their autofix,
which the fix bot runs.

scripts/check-project.sh runs them with the Python of the machine alone, 3.11 or newer for
tomllib: python3 tests/coach/test_checks_project.py. They need no pytest, since the job
that runs them has none; pytest finds them all the same. They read the catalog as the
coach reads it, with .github/blueprint/coach.py.
"""

from __future__ import annotations

import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import tomllib
import traceback
from collections.abc import Callable, Iterator
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / ".github"))

from blueprint.coach import (  # noqa: E402 - after the folder of blueprint.py
    Catalog,
    Entry,
    check_steps,
    missing,
    required_checks,
    undeclared,
)

PROJECT_CATALOG = ROOT / ".github" / "checks.project.toml"
# The settings of this project, whose required_checks the rules of main require.
PROJECT_SETTINGS = ROOT / ".github" / "repository.project.toml"
# The end-to-end tests and the contract tests against a real Paperless-ngx.
E2E = ROOT / ".github" / "workflows" / "e2e.yml"
# The workflows of this app alone, whose jobs explain their failures themselves; the
# blueprint's workflows do so in the blueprint.
PROJECT_WORKFLOWS = (
    E2E,
    ROOT / ".github" / "workflows" / "visual.yml",
)
# The step of the job contract tests that sums up both lines of Paperless-ngx.
CONTRACT_STEP = "Require both lines of Paperless-ngx to pass"
# The step of scripts/check.sh that runs scripts/check-project.sh.
PROJECT_STEP = "Checks of this project"
# The files of the repository that the checks build and Git doesn't track.
BUILT = ("build/",)


def project_entries() -> Iterator[tuple[str, Entry]]:
    """Each explanation of .github/checks.project.toml, as the coach reads it."""
    data = tomllib.loads(PROJECT_CATALOG.read_text(encoding="utf-8"))
    source = PROJECT_CATALOG.relative_to(ROOT).as_posix()
    for kind in ("check", "step"):
        for key, table in data.get(kind, {}).items():
            yield kind, Entry.parse(kind, key, table, source)


def project_checks() -> list[str]:
    """The checks of scripts/check-project.sh, by the names that it prints."""
    text = (ROOT / "scripts" / "check-project.sh").read_text(encoding="utf-8")
    return re.findall(r"""^printf '\\n== %s\\n' "([^"]+)"$""", text, re.M)


def jobs(workflow: Path) -> dict[str, str]:
    """The jobs of a workflow, each by its id with its text: those of jobs: are indented
    by two spaces, and everything of a job by more."""
    text = workflow.read_text(encoding="utf-8")
    body = text[text.index("\njobs:\n") :]
    parts = re.split(r"^  ([A-Za-z0-9_-]+):\n", body, flags=re.M)
    return dict(zip(parts[1::2], parts[2::2], strict=True))


def name_of(job: str) -> str:
    """The name of a job, with the expressions of its matrix."""
    name = re.search(r"^    name: (.+)$", job, re.M)
    assert name, "a job without a name shows its id, which no explanation names"
    return name.group(1).strip()


def names_of(job: str) -> list[str]:
    """The names that GitHub shows for the checks of a job: its name, once for each
    value of the matrix that the name uses."""
    names = [name_of(job)]
    for key in re.findall(r"\$\{\{ matrix\.(\w+) \}\}", names[0]):
        values = re.search(rf"^        {key}: \[(.+)\]$", job, re.M)
        assert values, f"the matrix of the job lacks {key}"
        expression = f"${{{{ matrix.{key} }}}}"
        names = [
            each.replace(expression, value.strip())
            for each in names
            for value in values.group(1).split(",")
        ]
    return names


def condition_of(job: str) -> str:
    """The if of a job, on one line, also when it is folded with >-."""
    folded = re.search(r"^    if: >-\n((?:      .+\n)+)", job, re.M)
    if folded:
        return " ".join(line.strip() for line in folded.group(1).splitlines())
    single = re.search(r"^    if: (.+)$", job, re.M)
    assert single, "the job has no if"
    return single.group(1).strip()


def script_of(job: str, step: str) -> str:
    """The run of a step of a job, as bash gets it."""
    found = re.search(
        rf"^      - name: {re.escape(step)}\n(?:        .*\n)*?        run: \|\n"
        r"((?:          .*\n)+)",
        job,
        re.M,
    )
    assert found, f"the job has no step {step} with a run"
    return "".join(line[10:] + "\n" for line in found.group(1).splitlines())


def heading_anchors(markdown: Path) -> set[str]:
    """The anchors that GitHub and MkDocs give the headings of a Markdown file."""
    anchors = set()
    fence = False
    for line in markdown.read_text(encoding="utf-8").splitlines():
        if line.startswith("```"):
            fence = not fence
        heading = re.match(r"#{1,6} (.+)", line)
        if heading and not fence:
            words = re.sub(r"[^\w\- ]", "", heading.group(1).strip().lower())
            anchors.add(words.replace(" ", "-"))
    return anchors


def named_paths(entry: Entry) -> set[str]:
    """The files and folders of the repository that an explanation names: in code in its
    texts, and in its commands and its autofix."""
    texts = " ".join([entry.problem, entry.why, entry.fix])
    tokens = [
        token
        for token in re.findall(r"`([^`\s]+)`", texts)
        if "/" in token or re.search(r"\.\w+$", token)
    ]
    for command in (*entry.commands, *entry.autofix):
        words = command.split("#", 1)[0].split()
        tokens += [word for word in words if "/" in word and "=" not in word]
    return {token.rstrip("/") for token in tokens if not token.startswith(BUILT)}


# ---------------------------------------------------------------- the tests


def test_every_check_and_step_is_explained_with_its_autofix() -> None:
    catalog = Catalog.load(ROOT)
    gaps = missing(catalog, required_checks(ROOT), check_steps(ROOT))
    assert not gaps, f"without an explanation: {gaps}"
    silent = undeclared(catalog)
    assert not silent, f"without an autofix: {silent}"


def test_the_step_of_this_project_explains_each_of_its_checks() -> None:
    step = Catalog.load(ROOT).step(PROJECT_STEP)
    assert step is not None
    assert step.problem.startswith("A check of this app alone"), (
        "the explanation of the blueprint, not that of this project"
    )
    checks = project_checks()
    assert len(checks) >= 10, checks
    unexplained = [name for name in checks if f"*{name}*" not in step.problem]
    assert not unexplained, f"scripts/check-project.sh runs {unexplained} unexplained"


def test_every_job_of_this_project_that_runs_its_code_explains_its_failure() -> None:
    catalog = Catalog.load(ROOT)
    own = {entry.key for kind, entry in project_entries() if kind == "check"}
    explained = 0
    for workflow in PROJECT_WORKFLOWS:
        for job_id, job in jobs(workflow).items():
            # A job that checks nothing out runs no code of the repository, such as the
            # one that writes the issue of the canary, and can't run blueprint.py.
            if "actions/checkout@" not in job:
                continue
            step = re.search(
                r"- name: Explain the failure\n\s+if: failure\(\)\n\s+env:\n"
                r"\s+CHECK: (.+)\n\s+run: \|\n(?:\s+.*\n)*?"
                r'\s+python3 "\$script" coach explain "\$CHECK"\n',
                job,
            )
            assert step, f"the job {job_id} of {workflow.name} doesn't explain a failure"
            assert step.group(1).strip() == name_of(job), (
                f"the job {job_id} explains another check than its own"
            )
            for name in names_of(job):
                entry = catalog.check(name)
                assert entry is not None, f"the check {name} has no explanation"
                assert entry.key in own, f"the blueprint explains {name} by {entry.key}"
                explained += 1
    assert explained >= 7, explained


def test_the_contract_tests_are_one_required_check_that_sums_up_both_lines() -> None:
    workflow = jobs(E2E)
    gate, lines = workflow.get("contract"), workflow["paperless"]
    assert gate is not None, "e2e.yml has no job contract that sums up both lines"
    assert name_of(gate) == "contract tests"
    assert re.search(r"^    needs: paperless$", gate, re.M), "it doesn't need paperless"
    # !cancelled(): with the default success(), a line that failed would skip the gate,
    # and GitHub counts a required check that was skipped as passed. Under always(), the
    # gate of a run that a newer push cancelled waited for a runner only to fail, and the
    # run of the new commit waited with it (decision 1466 of the blueprint).
    assert condition_of(gate) == f"!cancelled() && ({condition_of(lines)})", (
        "the gate runs on other events than the lines, or without !cancelled()"
    )
    assert "pull_request" in condition_of(lines), "the lines skip every pull request"
    assert "continue-on-error" not in gate, "a gate that can't fail guards nothing"
    required = tomllib.loads(PROJECT_SETTINGS.read_text(encoding="utf-8"))["branch"][
        "required_checks"
    ]
    assert "contract tests" in required, "the rules of main don't require the gate"
    # A line by its name would never report once a push or a night skips the matrix.
    single = sorted(set(names_of(lines)) & set(required_checks(ROOT)))
    assert not single, f"the rules of main require the single lines {single}"


def test_the_gate_of_the_contract_tests_passes_only_when_both_lines_passed() -> None:
    bash = shutil.which("bash")
    if bash is None:
        print("     (skipped: the step needs bash, which the CI has)")
        return
    gate = jobs(E2E).get("contract")
    assert gate is not None, "e2e.yml has no job contract that sums up both lines"
    script = script_of(gate, CONTRACT_STEP)
    assert "::error" not in script, "the gate prints an error of its own"
    # The result of a matrix: success also when the filter skipped each line's tests.
    for result, passes in (
        ("success", True),
        ("failure", False),
        ("cancelled", False),
        ("skipped", False),
    ):
        run = subprocess.run(
            [bash, "-c", script],
            env={"RESULT": result, "PATH": os.environ.get("PATH", "")},
            capture_output=True,
            text=True,
            check=False,
        )
        assert (run.returncode == 0) is passes, f"{result}: {run.stdout}{run.stderr}"
        assert result in run.stdout, f"the log of the gate doesn't say {result}"
        assert "::error" not in run.stdout + run.stderr, (
            f"{result}: the flaky-test bot would count the gate as well"
        )


def test_the_files_and_headings_that_the_explanations_name_exist() -> None:
    for kind, entry in project_entries():
        gone = sorted(path for path in named_paths(entry) if not (ROOT / path).exists())
        assert not gone, f"the {kind} {entry.key} names {gone}, which don't exist"
        assert entry.docs, f"the {kind} {entry.key} has no docs"
        if entry.docs.startswith("https://"):
            continue
        page, _, anchor = entry.docs.partition("#")
        assert (ROOT / page).is_file(), f"the {kind} {entry.key} links to {page}"
        if anchor:
            assert anchor in heading_anchors(ROOT / page), (
                f"the {kind} {entry.key} links to {entry.docs}, a heading that is gone"
            )


def test_the_autofix_of_this_project_fixes_what_it_promises() -> None:
    bash, node, npm = shutil.which("bash"), shutil.which("node"), shutil.which("npm")
    if bash is None or node is None or npm is None:
        print("     (skipped: the commands need bash, Node.js and npm, which the CI has)")
        return
    step = Catalog.load(ROOT).step(PROJECT_STEP)
    assert step is not None and step.autofix
    with tempfile.TemporaryDirectory() as folder:
        copy = Path(folder)
        for name in ("appinfo", "img", "docs/images", "js", "templates", "lib", "l10n"):
            shutil.copytree(ROOT / name, copy / name)
        (copy / "scripts").mkdir()
        shutil.copy2(ROOT / "scripts" / "check-l10n.mjs", copy / "scripts")
        # ESLint, which scripts/eslint.sh installs on its first run, for the copy too.
        subprocess.run(
            [bash, "scripts/eslint.sh", "--version"], cwd=ROOT, capture_output=True, check=True
        )
        shutil.copy2(ROOT / "scripts" / "eslint.sh", copy / "scripts")
        shutil.copytree(ROOT / "scripts" / "eslint", copy / "scripts" / "eslint")
        shutil.copy2(ROOT / ".gitignore", copy)
        # What a pull request may bring: an icon of the website that differs from that
        # of the app, a var in a script of the app, a text that no code translates, and
        # a copy for the browser with other words.
        (copy / "docs/images/app.svg").write_text("<svg/>\n", encoding="utf-8")
        flow = copy / "js" / "flow.js"
        script = flow.read_bytes()
        assert b"\tconst OPERATION = " in script
        flow.write_bytes(script.replace(b"\tconst OPERATION = ", b"\tvar OPERATION = "))
        catalog_path = copy / "l10n" / "de.json"
        catalog = json.loads(catalog_path.read_text(encoding="utf-8"))
        catalog["translations"]["A text that no code translates"] = "Ein Text"
        catalog_path.write_text(
            json.dumps(catalog, ensure_ascii=False, indent="\t") + "\n", encoding="utf-8"
        )
        browser = copy / "l10n" / "de.js"
        words = browser.read_text(encoding="utf-8")
        assert '"Files": "Dateien"' in words
        browser.write_text(
            words.replace('"Files": "Dateien"', '"Files": "Ordner"'), encoding="utf-8"
        )
        for command in step.autofix:
            subprocess.run(
                [bash, "-c", command], cwd=copy, capture_output=True, check=False
            )
        assert (copy / "docs/images/app.svg").read_bytes() == (
            ROOT / "img/app.svg"
        ).read_bytes()
        assert flow.read_bytes() == (ROOT / "js" / "flow.js").read_bytes(), (
            "js/flow.js differs after the autofix"
        )
        for name in sorted(path.name for path in (ROOT / "l10n").iterdir()):
            assert (copy / "l10n" / name).read_bytes() == (
                ROOT / "l10n" / name
            ).read_bytes(), f"l10n/{name} differs after the autofix"
        check = subprocess.run(
            [node, "scripts/check-l10n.mjs"], cwd=copy, capture_output=True, check=False
        )
        assert check.returncode == 0, check.stdout + check.stderr


def main() -> int:
    """Run every test of this file, as pytest would, and count the failures."""
    tests: list[tuple[str, Callable[[], None]]] = [
        (name, test)
        for name, test in globals().items()
        if re.match(r"test_\w+$", name) and callable(test)
    ]
    failures = 0
    for name, test in tests:
        try:
            test()
        except AssertionError as error:
            failures += 1
            frame = traceback.extract_tb(error.__traceback__)[-1]
            print(f"FAIL {name}, line {frame.lineno}: {frame.line} {error}")
        else:
            print(f"ok   {name}")
    print(f"{len(tests) - failures} of {len(tests)} tests of the explanations pass.")
    return 1 if failures else 0


if __name__ == "__main__":
    sys.exit(main())
