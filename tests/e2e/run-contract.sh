#!/usr/bin/env bash

# SPDX-FileCopyrightText: 2026 Dennis Otto
# SPDX-License-Identifier: AGPL-3.0-or-later

# The contract tests against a real Paperless-ngx, which the job paperless of
# .github/workflows/e2e.yml runs for each line of Paperless:
#
#   bash tests/e2e/run-contract.sh 2    the last release of Paperless-ngx 2.x
#   bash tests/e2e/run-contract.sh 3    the current release of Paperless-ngx 3.x
#
# The mock of run.sh answers as the app expects; this one answers as Paperless does.
# contract.py seeds a fresh Paperless through its API, as a household does, and checks
# every answer that the app reads: the fields of the documents and the trash, the pages
# of a list, the tasks of an upload, a failed and a refused upload, and the checksums of
# the metadata against those of the downloads, and on 3.x the versions of a document. Then the
# app runs against it in Nextcloud: the export, with the metadata next to the archive, a new
# title, the trash of Paperless and back, a saved view, on 3.x a new version of another type, and
# the inbox, with a file that Paperless takes, in a folder that names its document type and its
# correspondent, and one that it can't read.
#
# The answers of Paperless become the fixtures of the unit tests in
# tests/fixtures/paperless-ngx-<line>/, the same bytes in every run of one image: contract.py
# writes fixed values for its times, IDs and the rest of what differs from run to run. The
# script compares their shapes with those of the fixtures and fails when a field is gone or
# has another type; CONTRACT_RECORD=1 writes the new answers there instead.
# CONTRACT_RECORDINGS=<folder> keeps them in that folder. CONTRACT_FIXES=<folder> keeps, once
# the app has passed against them, the fixtures that differ, as an artifact fixes-* holds
# them, with the version of Paperless next to them, for the bot of paperless-fixtures.yml;
# with CONTRACT_BOT_COMMITS=1, that bot commits them, so a new shape no longer fails the run:
# the unit tests judge it in the commit of the bot, and the next run compares it.

set -euo pipefail

# Git Bash on Windows would turn the paths inside the containers into paths of Windows.
export MSYS2_ARG_CONV_EXCL="${MSYS2_ARG_CONV_EXCL:+${MSYS2_ARG_CONV_EXCL};}/mock/;/fixtures/"

LINE="${1:-3}"
if [[ "${LINE}" != 2 && "${LINE}" != 3 ]]; then
	echo "Usage: bash tests/e2e/run-contract.sh 2|3, for Paperless-ngx 2.x or 3.x." >&2
	exit 2
fi
SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
REPOSITORY_ROOT="$(cd -- "${SCRIPT_DIR}/../.." && pwd)"
DOCKER_BIN="${DOCKER_BIN:-docker}"
# A port and a Compose project of each line, so that both lines can run side by side.
E2E_PORT="${E2E_PORT:-1809${LINE}}"
PROJECT_NAME="${E2E_PROJECT_NAME:-paperless_sync_contract_${LINE}}"
PASSWORD="e2e-only-password"
BASE_URL="http://127.0.0.1:${E2E_PORT}"
DAV_BASE="${BASE_URL}/remote.php/dav/files/sync-target"
PAPERLESS_URL="http://paperless-${LINE}:8000"
FIXTURES="tests/fixtures/paperless-ngx-${LINE}"
COMPOSE=("${DOCKER_BIN}" compose --project-name "${PROJECT_NAME}"
	--file "${SCRIPT_DIR}/compose.yaml" --file "${SCRIPT_DIR}/compose.paperless.yaml" --profile "paperless-${LINE}")
TMP_DIR="$(mktemp -d)"
PATHS=()
FIXES_KEPT=0

export E2E_PORT

cleanup() {
	status=$?
	trap - EXIT
	if [[ "${status}" -ne 0 ]]; then
		# The line where tests/e2e/failure.py stops reading: the logs below aren't the tests.
		echo "The contract tests fail with exit code ${status}." >&2
		"${COMPOSE[@]}" ps || true
		"${COMPOSE[@]}" logs --no-color --tail 200 || true
	fi
	rm -rf "${TMP_DIR}"
	if [[ "${KEEP_E2E:-0}" == "1" ]]; then
		echo "Contract environment kept at ${BASE_URL} (project ${PROJECT_NAME})."
	elif [[ "${CI:-}" != "true" ]]; then
		"${COMPOSE[@]}" down --volumes --remove-orphans --timeout 1 >/dev/null 2>&1 || true
	fi
	exit "${status}"
}
trap cleanup EXIT
trap 'exit 143' TERM

occ() {
	"${COMPOSE[@]}" exec -T --user www-data nextcloud php occ "$@"
}

# contract.py in the container of the mock, inside the network of Compose: Python alone.
contract() {
	"${COMPOSE[@]}" exec -T paperless-mock python /mock/contract.py "$@"
}

nextcloud_request() {
	curl --fail-with-body --silent --show-error \
		--user "e2e-admin:${PASSWORD}" \
		--header 'Accept: application/json' \
		--header 'OCS-APIRequest: true' \
		"$@"
}

# A run of the app, whose report contract.py checks; the paths of the files that the run
# wrote, URL-encoded for WebDAV, go into the array PATHS. "Synchronize now" of the settings
# page only queues a background job, so the run goes through occ, which runs it at once and
# answers with its report. Its exit code 1 means errors of single documents, which
# contract.py judges; a higher one means a run that didn't end.
sync_run() {
	local code=0
	occ paperless_sync:run --output=json > "${TMP_DIR}/$1.json" || code=$?
	if ((code > 1)); then
		echo "occ paperless_sync:run ended with exit code ${code}: $(cat "${TMP_DIR}/$1.json")" >&2
		exit 1
	fi
	contract report "$1" < "${TMP_DIR}/$1.json" > "${TMP_DIR}/$1.paths"
	mapfile -t PATHS < "${TMP_DIR}/$1.paths"
}

# The bytes of a file of the target user, by its path as contract.py prints it.
dav_get() {
	curl --fail-with-body --silent --show-error --user "sync-target:${PASSWORD}" "${DAV_BASE}/$1"
}

dav_put() {
	curl --fail-with-body --silent --show-error --user "sync-target:${PASSWORD}" --upload-file - "${DAV_BASE}/$1" >/dev/null
}

dav_status() {
	curl --silent --output /dev/null --write-out '%{http_code}' --user "sync-target:${PASSWORD}" --request "$1" "${DAV_BASE}/$2"
}

file_id() {
	curl --fail-with-body --silent --show-error --user "sync-target:${PASSWORD}" --request PROPFIND --header 'Depth: 0' \
		--data '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>' \
		"${DAV_BASE}/$1" | grep -oE '<oc:fileid>[0-9]+</oc:fileid>' | grep -oE '[0-9]+'
}

# The file of a document in Nextcloud has the bytes of its archived version in Paperless.
assert_content() {
	dav_get "$2" | contract content "$1"
}

assert_missing() {
	status="$(dav_status GET "$1")"
	if [[ "${status}" != 404 ]]; then
		echo "Nextcloud still has $1: HTTP ${status}." >&2
		exit 1
	fi
}

cd "${REPOSITORY_ROOT}"
"${COMPOSE[@]}" down --volumes --remove-orphans --timeout 1 >/dev/null 2>&1 || true
# Paperless starts with its database and its search index, Nextcloud next to it.
"${COMPOSE[@]}" up --detach --wait --wait-timeout 600
echo "Paperless and Nextcloud run after ${SECONDS} s."

contract api "${PAPERLESS_URL}" "${LINE}"
echo "The API contract passes after ${SECONDS} s."

if ! occ status --output=json 2>/dev/null | grep --fixed-strings '"installed":true' >/dev/null; then
	occ maintenance:install --admin-user=e2e-admin --admin-pass="${PASSWORD}" >/dev/null
fi
occ config:system:set trusted_domains 1 --value=127.0.0.1 >/dev/null
# The app reaches Paperless in the network of Compose with its own setting for the local
# network, as run.sh does, without allow_local_remote_servers for every app.
occ config:system:delete allow_local_remote_servers >/dev/null
occ config:app:set password_policy enforceHaveIBeenPwned --type=boolean --value=false >/dev/null
"${COMPOSE[@]}" exec -T --user www-data --env "OC_PASS=${PASSWORD}" nextcloud \
	php occ user:add --password-from-env sync-target >/dev/null
occ app:enable paperless_sync >/dev/null
occ background:cron >/dev/null
# The web server reads the routes of the app that it enabled only after a restart, as in run.sh.
"${COMPOSE[@]}" restart nextcloud >/dev/null
"${COMPOSE[@]}" up --detach --wait --wait-timeout 120 >/dev/null
echo "Nextcloud and the app are set up after ${SECONDS} s."

# The settings of run.sh, with the token of Paperless that contract.py got.
nextcloud_request --request POST \
	--data-urlencode "settings[paperless_url]=${PAPERLESS_URL}" \
	--data-urlencode 'settings[paperless_local_network]=1' \
	--data-urlencode 'settings[target_user]=sync-target' \
	--data-urlencode 'settings[base_path]=Documents/Paperless' \
	--data-urlencode 'settings[archive_folder]=Archive' \
	--data-urlencode 'settings[inbox_folder]=Inbox' \
	--data-urlencode 'settings[error_folder]=Errors' \
	--data-urlencode 'settings[deleted_folder]=_Deleted' \
	--data-urlencode 'settings[export_enabled]=1' \
	--data-urlencode 'settings[inbox_enabled]=1' \
	--data-urlencode 'settings[skip_inbox]=1' \
	--data-urlencode 'settings[trash_mode]=move' \
	--data-urlencode 'settings[missing_grace_runs]=2' \
	--data-urlencode 'settings[delete_inbox_after_success]=1' \
	--data-urlencode 'settings[inbox_tags]=contract, Nextcloud' \
	--data-urlencode 'settings[inbox_create_tags]=1' \
	--data-urlencode 'settings[inbox_folder_tags]=1' \
	--data-urlencode 'settings[conflict_mode]=replace' \
	--data-urlencode 'settings[write_metadata]=1' \
	--data-urlencode "token=$(contract token)" \
	--output "${TMP_DIR}/config.json" \
	"${BASE_URL}/apps/paperless_sync/settings"

# The export: the invoice and the statement, each with the bytes of its archived version.
sync_run export
EXPORTED=("${PATHS[@]}")
assert_content invoice "${EXPORTED[0]}"
assert_content statement "${EXPORTED[1]}"
FILE_ID="$(file_id "${EXPORTED[0]}")"
# The sidecar of the invoice, with its note, its author and the label of its custom field.
SIDECAR="Documents/Paperless/Archive/.paperless/P$(contract id invoice).json"
dav_get "${SIDECAR}" | contract sidecar invoice 'Monthly invoice'

# A new title in Paperless moves the file, which keeps its ID in Nextcloud.
contract rename
sync_run move
MOVED="${PATHS[0]}"
assert_missing "${EXPORTED[0]}"
assert_content invoice "${MOVED}"
if [[ "$(file_id "${MOVED}")" != "${FILE_ID}" ]]; then
	echo "The file of the invoice lost its ID ${FILE_ID} when it moved." >&2
	exit 1
fi
dav_get "${SIDECAR}" | contract sidecar invoice 'Monthly invoice corrected'

# The trash of Paperless, and back.
contract trash
sync_run trash
TRASHED="${PATHS[0]}"
assert_missing "${MOVED}"
assert_content invoice "${TRASHED}"
contract restore
sync_run restore
RESTORED="${PATHS[0]}"
assert_missing "${TRASHED}"
assert_content invoice "${RESTORED}"
echo "The export, the move and the trash pass after ${SECONDS} s."

# The archive of a saved view of the invoices: the copy of the statement goes. Once someone deletes
# the view, no run changes a copy, which the lookup says without a line in the log, that of a run
# that fails. Without the view, the statement comes back.
occ config:app:set paperless_sync saved_view --value="$(contract view)" --type=integer --lazy >/dev/null
sync_run view
assert_content invoice "${RESTORED}"
assert_missing "${EXPORTED[1]}"
contract view-gone
occ paperless_sync:explain "P$(contract id invoice)" > "${TMP_DIR}/view-gone.txt" 2>&1 || true
if ! grep --fixed-strings 'Paperless does not show the account of the app the saved view Contract invoices' "${TMP_DIR}/view-gone.txt" >/dev/null; then
	echo "The lookup does not say that the saved view is gone: $(cat "${TMP_DIR}/view-gone.txt")" >&2
	exit 1
fi
nextcloud_request --request POST --data-urlencode 'settings[saved_view]=0' \
	--output "${TMP_DIR}/view-off-settings.json" "${BASE_URL}/apps/paperless_sync/settings"
sync_run view-off
assert_content statement "${PATHS[0]}"
echo "The archive of a saved view passes after ${SECONDS} s."

# Paperless-ngx 3.x keeps versions of a document and serves the newest: a text as the newest
# version of the invoice, without an archived version, gives the copy its content and its
# extension, and the copy keeps its ID through the move.
if [[ "${LINE}" == 3 ]]; then
	contract new-version
	sync_run versioned
	VERSIONED="${PATHS[0]}"
	assert_missing "${RESTORED}"
	assert_content invoice "${VERSIONED}"
	if [[ "$(file_id "${VERSIONED}")" != "${FILE_ID}" ]]; then
		echo "The file of the invoice lost its ID ${FILE_ID} with the new version in Paperless." >&2
		exit 1
	fi
	echo "The new version of a document passes after ${SECONDS} s."
fi

# The inbox: a PDF that Paperless takes, and one that it can't read. The first run uploads
# both, with the tag Contract, which contract.py made, and the tag Nextcloud, which the run
# creates, and the first one in folders that name its document type, its correspondent and a custom field; the
# second reads their tasks once Paperless has ended them.
FIELDS='Documents/Paperless/Inbox/Type%3DInvoice/Correspondent%3DExample%20GmbH/Priority%3Dhigh'
for folder in "${FIELDS%/*/*}" "${FIELDS%/*}" "${FIELDS}"; do
	dav_status MKCOL "${folder}" >/dev/null
done
contract pdf receipt.pdf | dav_put "${FIELDS}/receipt.pdf"
printf '%%PDF-1.4 Synthetic broken contract test file.\n' | dav_put 'Documents/Paperless/Inbox/broken.pdf'
sync_run import-submitted
contract wait
sync_run import-ended
contract imported receipt.pdf "${PATHS[0]}"
assert_missing "${FIELDS}/receipt.pdf"
assert_missing 'Documents/Paperless/Inbox/broken.pdf'
# The reason of Paperless next to the file in the error folder.
if ! dav_get "${PATHS[1]}.error.txt" | grep --fixed-strings 'broken.pdf: Error occurred while consuming document broken.pdf' >/dev/null; then
	echo "The error folder has no reason of Paperless for broken.pdf: $(dav_get "${PATHS[1]}.error.txt" || true)" >&2
	exit 1
fi
echo "The inbox passes after ${SECONDS} s."

# The same with "No owner" as the owner of imported documents: Paperless makes the account the
# owner of each upload, and the run that reads its task takes the owner away, also from the
# documents of the parts of a scan that Paperless splits by its barcode. No other document loses
# its owner.
nextcloud_request --request POST --data-urlencode 'settings[upload_owner]=none' \
	--output "${TMP_DIR}/ownerless-settings.json" "${BASE_URL}/apps/paperless_sync/settings"
contract barcodes on
for name in ownerless.pdf ownerless-letters.pdf; do
	contract pdf "${name}" | dav_put "Documents/Paperless/Inbox/${name}"
done
sync_run ownerless-submitted
contract wait
sync_run ownerless
contract ownerless
contract barcodes off
nextcloud_request --request POST --data-urlencode 'settings[upload_owner]=account' \
	--output "${TMP_DIR}/owner-settings.json" "${BASE_URL}/apps/paperless_sync/settings"
echo "The imported documents without an owner pass after ${SECONDS} s."

# The setup of the account of the app, with the token of the superuser of the contract:
# the app creates the account with the permissions of the settings above, saves them with
# its token, and the checklist of that token fails nowhere. The token of the superuser is
# in no answer, not in the configuration of the app, and, as contract.py log checks below,
# in no line of the log.
SUPERUSER_TOKEN="$(contract token)"
nextcloud_request --request POST \
	--data-urlencode "superuserToken=${SUPERUSER_TOKEN}" \
	--data-urlencode 'username=contract-nextcloud' \
	--output "${TMP_DIR}/account.json" \
	"${BASE_URL}/apps/paperless_sync/settings/account"
contract account contract-nextcloud < "${TMP_DIR}/account.json"
if occ config:list paperless_sync --private | grep --fixed-strings "${SUPERUSER_TOKEN}" >/dev/null; then
	echo "The configuration of the app holds the token of the superuser of Paperless." >&2
	exit 1
fi

# The commands of the guide that create the account without the settings page, as an
# administrator runs them, with the first three lines as their environment: curl in the
# container of Nextcloud, which reaches Paperless. The token that they print passes the
# checklist with the modules that they grant, the archive and the inbox without its tags.
# test_contract.py reads them from that page as well, in every pull request.
contract snippet < docs/guide.md > "${TMP_DIR}/account-snippet.sh"
"${COMPOSE[@]}" exec -T --env "PAPERLESS_URL=${PAPERLESS_URL}" --env "SUPERUSER_TOKEN=${SUPERUSER_TOKEN}" \
	--env ACCOUNT=contract-snippet nextcloud sh -eu < "${TMP_DIR}/account-snippet.sh" > "${TMP_DIR}/account-snippet.out"
nextcloud_request --request POST \
	--data-urlencode 'settings[inbox_tags]=' \
	--data-urlencode 'settings[inbox_create_tags]=0' \
	--data-urlencode "token=$(contract snippet-token < "${TMP_DIR}/account-snippet.out")" \
	--output "${TMP_DIR}/account-snippet.json" \
	"${BASE_URL}/apps/paperless_sync/settings/test"
contract checklist < "${TMP_DIR}/account-snippet.json"
echo "The setup of the account and the commands of the guide pass after ${SECONDS} s."

nextcloud_request --output "${TMP_DIR}/status.json" "${BASE_URL}/apps/paperless_sync/sync/status"
contract status < "${TMP_DIR}/status.json"
"${COMPOSE[@]}" exec -T nextcloud sh -c 'test ! -f /var/www/html/data/nextcloud.log || cat /var/www/html/data/nextcloud.log' \
	| contract log

# The fixtures that differ from the answers, for the bot; it changes fixtures and adds none.
keep_fixes() {
	local answer name
	for answer in "${RECORDINGS}"/*.json; do
		name="${answer##*/}"
		if [[ -f "${FIXTURES}/${name}" ]] && ! cmp --silent "${answer}" "${FIXTURES}/${name}"; then
			mkdir -p "${CONTRACT_FIXES}/files/${FIXTURES}"
			cp "${answer}" "${CONTRACT_FIXES}/files/${FIXTURES}/${name}"
			FIXES_KEPT=$((FIXES_KEPT + 1))
		fi
	done
	if ((FIXES_KEPT > 0)); then
		contract version >"${CONTRACT_FIXES}/version.txt"
		echo "${FIXES_KEPT} of the fixtures in ${FIXTURES} differ from the answers of Paperless-ngx $(cat "${CONTRACT_FIXES}/version.txt")."
	fi
}

# The answers of Paperless: into the fixtures, or compared with them.
RECORDINGS="${CONTRACT_RECORDINGS:-${TMP_DIR}/recordings}"
if [[ "${CONTRACT_RECORD:-0}" == "1" ]]; then
	RECORDINGS="${FIXTURES}"
	rm -rf "${RECORDINGS}"
fi
mkdir -p "${RECORDINGS}"
contract fixtures | tar -xf - -C "${RECORDINGS}"
if [[ "${CONTRACT_RECORD:-0}" == "1" ]]; then
	echo "The answers of Paperless are the fixtures in ${FIXTURES} now."
else
	if [[ -n "${CONTRACT_FIXES:-}" ]]; then
		keep_fixes
	fi
	if ! contract shapes "/fixtures/paperless-ngx-${LINE}"; then
		if [[ "${CONTRACT_BOT_COMMITS:-0}" == "1" ]] && ((FIXES_KEPT > 0)); then
			echo "Paperless answers in another shape than the fixtures in ${FIXTURES}, and the app passes against it:"
			echo "the bot commits the new fixtures, and the unit tests read them in that commit."
		else
			echo "Paperless answers in another shape than the fixtures in ${FIXTURES}: a field that the unit tests" >&2
			echo "read is gone or has another type. Adapt the app, then record them anew:" >&2
			echo "CONTRACT_RECORD=1 bash tests/e2e/run-contract.sh ${LINE}" >&2
			exit 1
		fi
	fi
fi
echo "Paperless Sync works with Paperless-ngx ${LINE}.x after ${SECONDS} s."
