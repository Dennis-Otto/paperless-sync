// SPDX-FileCopyrightText: 2026 Dennis Otto
// SPDX-License-Identifier: AGPL-3.0-or-later

// Checks the settings page in Chromium as an administrator uses it. Saving needs the
// password of the administrator, confirmed in the last 30 minutes
// (#[PasswordConfirmationRequired]), and right after the login it counts as confirmed.
// So the check makes the page and the server 30 minutes older: the page must show
// Nextcloud's dialog for the password, confirm it with the server and save again. The
// stored token goes only to the URL that it was saved with, so the page asks for the
// token as soon as the URL changes. Nextcloud refuses the mock at its address of the
// network of Compose unless "Paperless runs in my local network" is on, and the page
// leads there. Test connection lists every Paperless permission that the modules need,
// with what to grant, for the token of an account with too few permissions as well, and
// the checklist goes when a setting that it checked changes. The form always shows what
// the server stored, says when it holds unsaved
// changes, and shows every result and error next to the buttons, translated, also when
// a proxy answers with a page of its own. The CSS of Nextcloud, which styles every button
// and input, leaves Disconnect at the end of the bar and every checkbox next to its label.
// The target user comes from the users of Nextcloud and the excluded tags from the tags of
// Paperless, while a tag that Paperless doesn't have yet can still be typed. Getting started,
// which run.sh walks through on the new installation, hides after the first successful run,
// comes back on request, leads each step to its place on the page and follows Disconnect,
// connecting again and the schedule as they happen. Only the answer to the newest request of the
// preview shows, and the next run, the last call of the webhook and the entries of a report show
// each of their ways on purpose, so that the coverage counts the same branches in every run.
// run.sh starts it in the image of Playwright,
// inside the network of the Compose project, after the accessibility check, while
// Paperless and the saved configuration of run.sh are there, and it leaves that
// configuration as it found it. At its end, a member of the group that run.sh delegated the
// settings to uses the page: the pickers answer them, and they test, save and start a dry-run.

import { request } from 'playwright-core'
import { launch, showEverySetting } from './browser.mjs'

const BASE_URL = process.env.E2E_BASE_URL ?? 'http://nextcloud'
const USER = process.env.E2E_USER ?? 'e2e-admin'
// The member of the group that run.sh delegated the settings to, who is no administrator.
const DELEGATE = process.env.E2E_DELEGATE ?? 'e2e-delegate'
const PASSWORD = process.env.E2E_PASSWORD ?? 'e2e-only-password'
// The synthetic token of the mock, which run.sh saved, to connect again after Disconnect.
const TOKEN = process.env.E2E_TOKEN ?? 'e2e-only-token'
// The synthetic token of an account of the mock that may neither view the tags nor add documents.
const VIEW_ONLY_TOKEN = process.env.E2E_VIEW_ONLY_TOKEN ?? 'e2e-view-only-token'
// The synthetic token of the superuser of the mock, which the setup of the account takes once.
const SUPERUSER_TOKEN = process.env.E2E_SUPERUSER_TOKEN ?? 'e2e-superuser-only-token'
const PAGE = '/index.php/settings/admin/paperless_sync'
const SETTINGS = '/apps/paperless_sync/settings'
const RUN = '/apps/paperless_sync/sync/run'
const STATUS = '/apps/paperless_sync/sync/status'
const FORGET = '/apps/paperless_sync/sync/forget'
const LOOKUP = '/apps/paperless_sync/settings/document'
// What Nextcloud answers to a route with #[PasswordConfirmationRequired] before the
// password is confirmed.
const NOT_CONFIRMED = { message: 'Password confirmation is required' }
// The page of a proxy that stopped waiting for a long run.
const GATEWAY_TIMEOUT = '<html><head><title>504 Gateway Time-out</title></head><body><center><h1>504 Gateway Time-out</h1></center><hr><center>nginx</center></body></html>'
const SAVED = 'Connection successful. Configuration saved.'
const SAVED_UNTESTED = 'Saved. Scheduled synchronization is off; the connection was not tested.'

function expect(condition, message) {
	if (!condition) {
		throw new Error(message)
	}
}

// The language of the administrator, through the provisioning API of Nextcloud, which
// answers without a challenge for the password, so the request sends it at once.
async function setLanguage(language) {
	const api = await request.newContext({ baseURL: BASE_URL, httpCredentials: { username: USER, password: PASSWORD, send: 'always' } })
	try {
		const response = await api.put(`/ocs/v2.php/cloud/users/${USER}`, {
			headers: { 'OCS-APIRequest': 'true' },
			form: { key: 'language', value: language },
		})
		expect(response.ok(), `Nextcloud didn't set the language ${language}: HTTP ${response.status()}`)
	} finally {
		await api.dispose()
	}
}

// A value of the app in the configuration of Nextcloud, through the same API, or none for null.
async function setValue(key, value) {
	const api = await request.newContext({ baseURL: BASE_URL, httpCredentials: { username: USER, password: PASSWORD, send: 'always' } })
	try {
		const address = `/ocs/v2.php/apps/provisioning_api/api/v1/config/apps/paperless_sync/${key}`
		const headers = { 'OCS-APIRequest': 'true' }
		const response = await (value === null ? api.delete(address, { headers }) : api.post(address, { headers, form: { value } }))
		expect(response.ok(), `Nextcloud didn't set ${key}: HTTP ${response.status()}`)
	} finally {
		await api.dispose()
	}
}

const started = Date.now()
const browser = await launch('settings')
try {
	const page = await browser.newPage({ viewport: { width: 1280, height: 900 } })
	await page.goto(`${BASE_URL}/index.php/login`)
	await page.locator('input[name="user"]').fill(USER)
	await page.locator('input[name="password"]').fill(PASSWORD)
	await page.locator('input[name="password"]').press('Enter')
	await page.waitForURL((url) => !url.pathname.endsWith('/login'))
	await page.goto(`${BASE_URL}${PAGE}`)

	const url = page.locator('#paperless-sync-paperless-url')
	const token = page.locator('#paperless-sync-token')
	const schedule = page.locator('[data-setting="enabled"]')
	const localNetwork = page.locator('[data-setting="paperless_local_network"]')
	const batchSize = page.locator('[data-setting="batch_size"]')
	const save = page.locator('#paperless-sync-save')
	const test = page.locator('#paperless-sync-test')
	const checklist = page.locator('#paperless-sync-checks')
	// The state of a line of the checklist, from its class: passed, warning or failed.
	const lineState = (id) => page.locator(`[data-check="${id}"]`).evaluate((line) => line.className.replace(/.*paperless-sync-check--/, ''))
	const dryRun = page.locator('#paperless-sync-dry-run')
	const run = page.locator('#paperless-sync-run')
	const reset = page.locator('#paperless-sync-reset')
	const refresh = page.locator('#paperless-sync-refresh-status')
	const unsaved = page.locator('#paperless-sync-unsaved')
	const message = page.locator('#paperless-sync-message')
	const state = page.locator('#paperless-sync-last-state')
	const spinner = page.locator('#paperless-sync-running')
	const required = () => token.evaluate((input) => input.required)
	const focused = (locator) => locator.evaluate((element) => element === document.activeElement)
	const gettingStarted = page.locator('#paperless-sync-getting-started')
	const showGettingStarted = page.locator('#paperless-sync-getting-started-show')
	const announcement = page.locator('#paperless-sync-getting-started-announcement')
	// The steps of Getting started as the page shows them: the state of each, its label and the
	// step that is current, once they are in the states of the server, which a status brings.
	const expectSteps = async (expected, why) => {
		const states = expected.join(' ')
		await page.waitForFunction((wanted) => Array.from(document.querySelectorAll('#paperless-sync-getting-started [data-step]'), (step) => step.dataset.state).join(' ') === wanted, states, { timeout: 5000 }).catch(() => {})
		const labels = { done: 'Done', next: 'Next', todo: 'To do' }
		const wanted = ['connect', 'owner', 'dry-run', 'schedule', 'first-run'].map((step, index) => `${step} ${expected[index]} ${labels[expected[index]]}${expected[index] === 'next' ? ' (current)' : ''}`).join(', ')
		const shown = await gettingStarted.evaluate((panel) => Array.from(panel.querySelectorAll('[data-step]'), (step) => `${step.dataset.step} ${step.dataset.state} ${step.querySelector('.paperless-sync-getting-started-state').textContent}${step.getAttribute('aria-current') === 'step' ? ' (current)' : ''}`).join(', '))
		expect(shown === wanted, `${why}: Getting started must show ${wanted}, not ${shown}`)
	}
	// The buttons are busy until an action has its answer; the save button stays enabled
	// with unsaved changes, "Synchronize now" doesn't.
	const settle = () => page.locator('#paperless-sync-save:enabled').waitFor()
	// The message that follows the progress message of an action, once the page has its answers.
	const messageAfter = async (progress) => {
		await page.waitForFunction((text) => document.querySelector('#paperless-sync-message').textContent !== text, progress)
		return message.textContent()
	}
	// What the form shows, as the page sends it.
	const form = () => page.locator('#paperless-sync-settings').evaluate((root) => Object.fromEntries(
		Array.from(root.querySelectorAll('[data-setting]'), (input) => [input.dataset.setting, input.type === 'checkbox' ? input.checked : input.value]),
	))
	// Whether leaving the page asks first, as the browser asks the page before it unloads.
	const asksBeforeLeaving = () => page.evaluate(() => {
		const event = new Event('beforeunload', { cancelable: true })
		window.dispatchEvent(event)
		return event.defaultPrevented
	})

	// The settings are in groups by what people want to do, folded once the app is connected, and
	// each says in a line what it is set to.
	const group = (name) => page.locator(`#paperless-sync-group-${name}`)
	const groupLines = () => page.locator('[data-group]').evaluateAll((groups) => Object.fromEntries(groups.map((each) => [each.dataset.group, `${each.open ? 'open' : 'folded'}: ${each.querySelector('[data-summary]').textContent}${each.querySelector('[data-changed]').hidden ? '' : ` (${each.querySelector('[data-changed]').textContent})`}`])))
	const savedLines = await groupLines()
	const wantedLines = {
		connection: `folded: ${await url.inputValue()}`,
		owner: 'folded: The target user, all of them · sync-target · Documents/Paperless',
		schedule: 'folded: Off · Changes within seconds',
		documents: 'folded: Every document · without the inbox of Paperless',
		folders: 'folded: Archive/{{ correspondent }}/{{ document_type }}/{{ created_year }}/{{ created }} - {{ title }} [P{{ id }}]{{ extension }}',
		send: `folded: Documents/Paperless/Inbox${await page.locator('#paperless-sync-send-group').inputValue() === '' ? '' : ` · Group ${await page.locator('#paperless-sync-send-group').inputValue()}`}`,
		deletion: 'folded: Move to deleted folder · Permanent deletion is on',
		monitoring: `folded: The health check is ${await page.locator('#paperless-sync-health-create').textContent() === 'Create token' ? 'off' : 'on'}`,
	}
	expect(JSON.stringify(savedLines) === JSON.stringify(wantedLines), `Each group must be folded and say what it is set to: ${JSON.stringify(savedLines)}`)
	expect(await url.isHidden() && await reset.isHidden(), 'The fields of a folded group are hidden, and Disconnect, which ends the mirror, with them.')
	// A link to a setting, such as that of a notification, opens its group and the fold in it.
	const publicUrl = page.locator('#paperless-sync-paperless-public-url')
	await page.evaluate(() => {
		window.location.hash = 'paperless_public_url'
	})
	await page.waitForFunction(() => document.activeElement?.id === 'paperless-sync-paperless-public-url')
	expect(await publicUrl.isVisible() && (await groupLines()).connection.startsWith('open: '), 'A link to a setting must open its group and its fold.')
	// So does a link to a fold by its ID, and one that names nothing changes nothing.
	await page.evaluate(() => {
		window.location.hash = 'paperless-sync-webhook'
	})
	await page.waitForFunction(() => document.activeElement?.parentElement?.id === 'paperless-sync-webhook')
	expect(await page.locator('#paperless-sync-webhook-address').isVisible(), 'A link to a fold must open it.')
	await page.evaluate(() => {
		window.location.hash = 'no%such"setting'
	})
	await page.goto(`${BASE_URL}${PAGE}#included_tags`)
	await page.reload()
	await page.waitForFunction(() => document.activeElement?.id === 'paperless-sync-included-tags-input')
	expect((await groupLines()).documents.startsWith('open: ') && (await groupLines()).connection.startsWith('folded: '), 'A link to a setting must open its group alone as the page loads.')
	await page.goto(`${BASE_URL}${PAGE}`)
	await page.reload()
	// A field that the browser refuses, such as an empty one that is required, opens its group:
	// the browser can't name a field that it can't focus, and the save would do nothing without a word.
	const basePath = page.locator('[data-setting="base_path"]')
	const savedBasePath = await basePath.inputValue()
	const setHidden = (input, value) => input.evaluate((field, text) => {
		field.value = text
		field.dispatchEvent(new Event('input', { bubbles: true }))
	}, value)
	await setHidden(basePath, '')
	expect((await groupLines()).owner === 'folded: The target user, all of them · sync-target (Not saved)', `A folded group must say that a change in it is not saved: ${(await groupLines()).owner}`)
	await save.click()
	await page.waitForFunction(() => document.activeElement?.dataset.setting === 'base_path')
	expect(await basePath.isVisible(), 'A field that the browser refuses must be in view.')
	await basePath.fill(savedBasePath)
	expect((await groupLines()).owner === wantedLines.owner.replace('folded', 'open'), `Without the change, nothing in the group is unsaved: ${(await groupLines()).owner}`)
	// The error of a run leads to the setting that it names, with the count of the runs that failed.
	const failedStatus = { state: 'failed', lastStarted: 1, lastCompleted: 1, lastEnded: 1, lastSuccess: 1, summary: {}, error: 'Paperless has no tag named "Contracts".', errorSetting: 'included_tags', failedRuns: 3, report: { dryRun: false, completedAt: 0, errors: 0, actions: [], entries: [] }, nextRun: null }
	const errorsTitle = page.locator('#paperless-sync-errors-title')
	const errorsSetting = page.locator('#paperless-sync-errors-setting')
	await page.route(`**${STATUS}`, (route) => route.fulfill({ json: failedStatus }))
	await refresh.click()
	await errorsTitle.filter({ hasText: 'The last 3 runs failed' }).waitFor()
	expect((await page.locator('#paperless-sync-report-entries').textContent()) === 'The run stopped before it changed a file.', 'The report of a run that stopped at once must say so, not that nothing had to change.')
	await errorsSetting.click()
	expect(await focused(page.locator('#paperless-sync-included-tags-input')), 'An error must lead to the setting that it names.')
	await page.unroute(`**${STATUS}`)
	await page.route(`**${STATUS}`, (route) => route.fulfill({ json: { ...failedStatus, error: 'Paperless could not be reached.', errorSetting: '', failedRuns: 1 } }))
	await refresh.click()
	await errorsTitle.filter({ hasText: /^The last run failed$/ }).waitFor()
	expect(await errorsSetting.isHidden(), 'An error that names no setting leads nowhere.')
	await page.unroute(`**${STATUS}`)
	// A long run says how far it is, as of its last sign of life, and nothing of it once it has ended.
	const progress = page.locator('#paperless-sync-progress')
	await page.route(`**${STATUS}`, (route) => route.fulfill({ json: { ...failedStatus, state: 'running', error: '', errorSetting: '', progress: 250 } }))
	await refresh.click()
	await progress.filter({ hasText: '250 files so far' }).waitFor()
	await page.unroute(`**${STATUS}`)
	await refresh.click()
	await progress.waitFor({ state: 'hidden' })
	expect(await progress.textContent() === '' && await page.locator('#paperless-sync-errors').isHidden(), 'A run that has ended has no progress.')
	// One button opens every group with its folds, and folds them all again.
	const openAll = page.locator('#paperless-sync-open-all')
	const openFolds = () => page.locator('#paperless-sync-form details').evaluateAll((folds) => folds.map((fold) => fold.open))
	await openAll.click()
	expect((await openFolds()).every(Boolean) && (await openAll.textContent()) === 'Fold the settings', 'Show every setting must open every group and its folds.')
	await openAll.click()
	expect(!(await openFolds()).some(Boolean) && (await openAll.textContent()) === 'Show every setting', 'Fold the settings must fold them again.')
	console.log('Settings: each group is folded and says what it is set to, and a link, a refused field and the error of a run open the one of theirs.')
	await page.reload()
	await showEverySetting(page)

	// The CSS of Nextcloud gives every button a margin and every input the height of a
	// button. A checkbox must sit on the first line of its label, not below it.
	expect(await group('connection').locator('#paperless-sync-reset').count() === 1, 'Disconnect, which ends the mirror, belongs to the connection, away from the buttons of every day.')
	const misaligned = await page.locator('.paperless-sync-switches label').evaluateAll((labels) => labels.flatMap((label) => {
		const box = label.querySelector('input').getBoundingClientRect()
		const text = document.createRange()
		text.selectNodeContents(label.querySelector('span'))
		const line = text.getClientRects()[0]
		const offset = (box.top + box.height / 2) - (line.top + line.height / 2)
		return Math.abs(offset) < 4 && box.height <= 24 ? [] : [`${label.textContent.trim()}: ${box.height} px high, ${offset.toFixed(1)} px off the middle of its first line`]
	}))
	expect(misaligned.length === 0, `Checkboxes must align with the first line of their labels: ${misaligned.join('; ')}`)
	const interval = page.locator('[data-setting="sync_interval_minutes"]')
	expect((await interval.getAttribute('min')) === '5', 'The interval must be at least the 5 minutes between two background jobs.')
	const helpLinks = await page.locator('.paperless-sync-help').evaluateAll((links) => links.map((link) => [link.href, link.getAttribute('aria-label')]))
	expect(
		helpLinks.length === 26 && helpLinks.every(([href, label]) => href.startsWith('https://dennis-otto.github.io/paperless-sync/guide.html#') && label.startsWith('Help on ')),
		`Getting started, the lookup of a document, every group and every explanation that the page keeps short must link to their parts of the guide: ${helpLinks.length} ${JSON.stringify(helpLinks)}`,
	)
	console.log('Settings: checkboxes align with their labels, and every group links to the guide.')
	// Who gets the documents: both options of each user show the table and the group, which the target user alone doesn't need.
	const ownership = page.locator('#paperless-sync-ownership')
	const stored = await ownership.inputValue()
	for (const [option, hidden] of [['per-user', false], ['per-user-shared', false], ['single', true]]) {
		await ownership.selectOption(option)
		const states = await page.locator('[data-per-user]').evaluateAll((fields) => fields.map((field) => field.hidden))
		expect(states.length > 0 && states.every((state) => state === hidden), `With "${option}", the fields of per-user ownership must have hidden=${hidden}: ${JSON.stringify(states)}`)
	}
	// The CSS of Nextcloud makes a text area as narrow as a short field, which breaks each line of the table.
	await ownership.selectOption('per-user')
	// The owner of imported documents is off then, with the reason in its hint, and keeps its choice; otherwise it takes one.
	const uploadOwner = page.locator('#paperless-sync-upload-owner')
	const uploadOwnerHint = page.locator('#paperless-sync-upload-owner-hint')
	const noEffect = 'This choice has no effect while "Who gets the documents" is set to "Each user"'
	expect(await uploadOwner.isDisabled() && (await uploadOwnerHint.innerText()).startsWith(noEffect), `With an archive for each user, the owner of imported documents must be off and say why: ${await uploadOwnerHint.innerText()}`)
	await ownership.selectOption('single')
	expect(await uploadOwner.isEnabled() && !(await uploadOwnerHint.innerText()).includes(noEffect), `For the target user alone, the owner of imported documents must be on: ${await uploadOwnerHint.innerText()}`)
	expect(await uploadOwner.inputValue() === 'account', 'The account of the app owns the imported documents until someone chooses otherwise.')
	await ownership.selectOption('per-user')
	const [tableWidth, fieldWidth] = await page.locator('[data-setting="user_map"]').evaluate((area) => [area.offsetWidth, area.closest('.paperless-sync-field').offsetWidth])
	expect(tableWidth === fieldWidth, `The users with another ID must have the width of their field, ${fieldWidth} px, not ${tableWidth} px.`)
	await ownership.selectOption(stored)
	console.log('Settings: each option of who gets the documents shows the fields that it needs.')

	// After the first successful run of run.sh, Getting started is hidden, and its button brings
	// it back with the focus on its heading: every step is done but the schedule, which run.sh
	// turned off again, and the list says that the app is set up.
	expect(await gettingStarted.isHidden() && await showGettingStarted.isVisible(), 'After the first successful run, Getting started hides behind its button.')
	await showGettingStarted.click()
	expect(await gettingStarted.isVisible() && await showGettingStarted.isHidden(), 'Show getting started must show the list.')
	expect(await focused(page.locator('#paperless-sync-getting-started-title')), 'The focus must move to the heading of the list.')
	await expectSteps(['done', 'done', 'done', 'next', 'done'], 'After the runs of run.sh, with the schedule off')
	expect(await page.locator('#paperless-sync-getting-started-complete').isVisible(), 'The list must say that the first run succeeded.')
	// Each step leads to its place on the page, in view: the connection to the test of the
	// connection, as the token is saved.
	const targets = { connect: '#paperless-sync-test', owner: '#paperless-sync-target-user', 'dry-run': '#paperless-sync-dry-run', schedule: '[data-setting="enabled"]', 'first-run': '#paperless-sync-status' }
	for (const [step, target] of Object.entries(targets)) {
		await page.locator(`[data-step-target="${step}"]`).click()
		expect(await focused(page.locator(target)), `The button of the step ${step} must move the focus to ${target}.`)
		expect(await page.locator(target).evaluate((element) => {
			const box = element.getBoundingClientRect()
			return box.top >= 0 && box.bottom <= window.innerHeight
		}), `The button of the step ${step} must scroll ${target} into view.`)
	}
	await page.locator('#paperless-sync-getting-started-hide').click()
	expect(await gettingStarted.isHidden() && await focused(showGettingStarted), 'Hide getting started must hide the list and leave the focus on the button that shows it again.')
	console.log('Settings: Getting started hides after the first successful run, comes back on request and leads each step to its place on the page.')

	const savedUrl = await url.inputValue()
	expect(!(await required()), 'With the saved URL, the stored token must be enough.')
	await url.fill(`${savedUrl}/other-app`)
	expect(await required(), 'Another URL must ask for the token again.')
	expect((await token.getAttribute('placeholder')) === 'Required again for a new URL', 'The token must say why it is required again.')
	await url.fill(`${savedUrl}/`)
	expect(!(await required()), 'The saved URL with a slash at its end is the same URL.')
	await url.fill(savedUrl)
	// People paste the address of the page that is open: the page of Paperless goes, with a word
	// about it. An address that is entered again stays, as Paperless may run under such a path.
	const urlNote = page.locator('#paperless-sync-paperless-url-note')
	const enter = async (address) => {
		await url.fill(address)
		await url.blur()
		return url.inputValue()
	}
	for (const [address, taken, part] of [
		['https://paperless.example.com/dashboard', 'https://paperless.example.com', '/dashboard'],
		['https://example.com/paperless/documents/12/details?page=2', 'https://example.com/paperless', '/documents/12/details'],
		['http://paperless:8000/accounts/login/?next=/dashboard', 'http://paperless:8000', '/accounts/login/'],
	]) {
		expect(await enter(address) === taken, `The page of Paperless must go from ${address}: ${await url.inputValue()}`)
		expect((await urlNote.textContent()) === `${part} is a page of Paperless, so the address is ${taken} without it. If Paperless runs under that path, enter it again.`, `The page must say what it took away: ${await urlNote.textContent()}`)
		expect(await enter(address) === address && (await urlNote.textContent()) === '', 'An address that is entered again stays.')
	}
	for (const address of ['https://example.com/paperless', 'https://documents.example.com', 'https://user:secret@example.com/dashboard', 'paperless:8000/dashboard', 'https://[/dashboard', savedUrl]) {
		expect(await enter(address) === address && (await urlNote.textContent()) === '', `Nothing of this address is a page of Paperless: ${address}`)
	}
	console.log('Settings: another URL asks for the token again, the saved one does not, and a page of Paperless goes from a pasted address.')

	// The save button says whether saving tests the connection, as the server decides it:
	// when the schedule will run or a token was entered.
	expect((await save.textContent()) === 'Save', `With the schedule off, saving tests nothing: ${await save.textContent()}`)
	await schedule.check()
	expect((await save.textContent()) === 'Test connection and save', 'With the schedule on, saving tests the connection.')
	await schedule.uncheck()
	await token.fill(TOKEN)
	expect((await save.textContent()) === 'Test connection and save', 'A token that was entered is tested.')
	await token.fill('')
	expect((await save.textContent()) === 'Save', 'Without the token, saving tests nothing again.')
	console.log('Settings: the save button says whether saving tests the connection.')

	// The target user comes from the users of Nextcloud, and a user ID that Nextcloud doesn't
	// know is marked before the save.
	const targetUserField = page.locator('#paperless-sync-target-user')
	const userOptions = page.locator('#paperless-sync-target-user-options [role="option"]')
	const userHint = page.locator('#paperless-sync-target-user-hint')
	const savedUser = await targetUserField.inputValue()
	expect((await userHint.textContent()) === '' && (await targetUserField.getAttribute('aria-invalid')) === null, 'The saved target user exists.')
	await targetUserField.fill('sync')
	await userOptions.first().waitFor()
	const offeredUsers = await userOptions.allTextContents()
	expect(
		JSON.stringify(offeredUsers) === JSON.stringify(['sync-target']) && (await targetUserField.getAttribute('aria-expanded')) === 'true',
		`Typing must offer the users whose ID holds the text: ${JSON.stringify(offeredUsers)}`,
	)
	await targetUserField.press('ArrowDown')
	const activeUser = await targetUserField.getAttribute('aria-activedescendant')
	expect(activeUser !== null && (await page.locator(`[id="${activeUser}"]`).getAttribute('aria-selected')) === 'true', 'The down arrow must reach the first user.')
	await targetUserField.press('Enter')
	expect((await targetUserField.inputValue()) === 'sync-target', `Enter must pick the user: ${await targetUserField.inputValue()}`)
	expect((await targetUserField.getAttribute('aria-expanded')) === 'false' && (await message.textContent()) === '', 'Picking a user closes the list and doesn\'t submit the form.')
	await targetUserField.fill('nobody-here')
	await page.locator('#paperless-sync-target-user-hint:not(:empty)').waitFor()
	expect(
		(await userHint.textContent()) === 'No user of Nextcloud has "nobody-here" in their ID, name or e-mail address.' && (await targetUserField.getAttribute('aria-invalid')) === null,
		`A search that finds nobody must say so, before the field is left: ${await userHint.textContent()}`,
	)
	await targetUserField.press('Tab')
	await page.locator('#paperless-sync-target-user[aria-invalid="true"]').waitFor()
	await page.locator('#paperless-sync-target-user-hint:not(:empty)').waitFor()
	expect(
		(await userHint.textContent()) === 'Nextcloud has no user with the ID nobody-here. Pick one from the list.' && (await targetUserField.getAttribute('aria-invalid')) === 'true',
		`A user that Nextcloud doesn't know must be marked: ${await userHint.textContent()}`,
	)
	await targetUserField.fill(savedUser)
	await targetUserField.press('Tab')
	await page.locator('#paperless-sync-target-user-hint:empty').waitFor({ state: 'attached' })
	expect((await targetUserField.getAttribute('aria-invalid')) === null && await unsaved.isHidden(), 'The saved user again is no change.')
	console.log('Settings: the target user is picked from the users of Nextcloud, and an unknown user ID is marked before the save.')

	// The excluded tags come from the tags of Paperless; a name that Paperless doesn't have is
	// possible and marked, and the save sends what is typed but not yet added.
	const excludedTags = () => page.locator('[data-setting="excluded_tags"]').inputValue()
	const tagInput = page.locator('#paperless-sync-excluded-tags-input')
	const tagOptions = page.locator('#paperless-sync-excluded-tags-options [role="option"]')
	const chips = page.locator('#paperless-sync-excluded-tags-list li')
	expect((await excludedTags()) === '', `run.sh saves no excluded tags: ${await excludedTags()}`)
	await tagInput.click()
	await tagOptions.first().waitFor()
	// The tags of the mock, and those that the scenario of the inbox created, in the order of
	// their letters, case aside.
	const offeredTags = await tagOptions.allTextContents()
	const inOrder = offeredTags.every((tag, index) => index === 0 || offeredTags[index - 1].localeCompare(tag, 'en', { sensitivity: 'base', numeric: true }) < 0)
	expect(
		['Draft', 'Inbox', 'Private'].every((tag) => offeredTags.includes(tag)) && !offeredTags.includes('Tax, 2026') && inOrder,
		`The field must offer the tags of Paperless that the setting can hold, in order, without "Tax, 2026": ${JSON.stringify(offeredTags)}`,
	)
	await tagInput.fill('pri')
	await page.locator('#paperless-sync-excluded-tags-options [role="option"]', { hasText: 'Private' }).click()
	expect((await excludedTags()) === 'Private' && (await chips.allTextContents()).join('|') === 'Private×', `A click must add the tag: ${await excludedTags()}`)
	expect(await unsaved.isVisible() && await focused(tagInput), 'A new tag is an unsaved change, and the focus stays in the field.')
	await tagInput.fill('Drfat')
	const addTyped = page.locator('#paperless-sync-excluded-tags-options [role="option"]', { hasText: 'Add "Drfat"' })
	await addTyped.waitFor()
	expect((await addTyped.textContent()).includes('not in Paperless'), 'Adding a name that Paperless doesn\'t have must say so.')
	await save.click()
	await settle()
	expect((await message.textContent()) === SAVED_UNTESTED, `The save of the tags failed: ${await message.textContent()}`)
	expect((await excludedTags()) === 'Private, Drfat', `The save must send the name that was typed too: ${await excludedTags()}`)
	expect((await chips.nth(1).textContent()).includes('not in Paperless') && !(await chips.nth(0).textContent()).includes('not in Paperless'), 'A tag that Paperless doesn\'t have must be marked.')
	expect(await unsaved.isHidden(), 'After the save, the tags are saved.')
	await tagInput.fill('draft')
	await tagInput.press('Enter')
	expect((await excludedTags()) === 'Private, Drfat, Draft', `A typed name must take the spelling of Paperless: ${await excludedTags()}`)
	expect((await tagInput.getAttribute('aria-expanded')) === 'false', 'Enter adds the name and closes the list.')
	await tagInput.press('Backspace')
	expect((await excludedTags()) === 'Private, Drfat' && await unsaved.isHidden(), 'Backspace in the empty field must remove the last tag.')
	await tagInput.fill('private')
	expect(await unsaved.isVisible(), 'A typed name is an unsaved change.')
	await tagInput.press('Enter')
	expect((await excludedTags()) === 'Private, Drfat' && await unsaved.isHidden(), 'A name that is already in the list changes nothing.')
	await page.getByRole('button', { name: 'Remove Drfat' }).click()
	await page.getByRole('button', { name: 'Remove Private' }).click()
	expect((await excludedTags()) === '' && await chips.count() === 0 && await focused(tagInput), 'The buttons of the tags must remove them and leave the focus in the field.')
	await save.click()
	await settle()
	expect((await message.textContent()) === SAVED_UNTESTED && (await excludedTags()) === '', `Removing the tags again failed: ${await message.textContent()}`)
	console.log('Settings: the excluded tags are picked from the tags of Paperless, a tag that Paperless doesn\'t have yet can be typed and is marked, and the save sends what is typed.')

	// The tags that a user may see: a row for each user, with the users of Nextcloud and the tags of
	// Paperless, which the page stores as one line each. A share of the archive that the target user
	// made by hand would still show that user everything, so the page lists it after the save and
	// removes it on a click, and no other share.
	const userTags = () => page.locator('[data-setting="user_tags"]').inputValue()
	const userTagsTable = page.locator('#paperless-sync-user-tags-table')
	const tagRows = page.locator('#paperless-sync-user-tags-rows [data-user-tags-row]')
	const sharesPanel = page.locator('#paperless-sync-user-tags-shares')
	expect((await userTags()) === '' && await userTagsTable.isHidden(), `run.sh saves no tags that a user may see: ${await userTags()}`)
	await page.locator('#paperless-sync-user-tags-add').click()
	const rowUser = tagRows.first().locator('[data-row-user]')
	expect(await tagRows.count() === 1 && await userTagsTable.isVisible() && await focused(rowUser), 'Add a user must add a row and move the focus to its user.')
	// A user who is disabled stays in the list, with a note, as for the target user.
	await page.route(`**${SETTINGS}/users?*`, (route) => route.fulfill({ json: { users: [{ id: 'e2e-former', displayname: 'Former', enabled: false }] } }))
	await rowUser.fill('former')
	const formerUser = tagRows.first().locator('[data-row-user-options] [role="option"]', { hasText: 'Former' })
	await formerUser.waitFor()
	expect((await formerUser.textContent()) === 'Former e2e-former · disabled', `A disabled user must be marked in the row: ${await formerUser.textContent()}`)
	await page.unroute(`**${SETTINGS}/users?*`)
	await rowUser.fill('e2e-del')
	await tagRows.first().locator('[data-row-user-options] [role="option"]', { hasText: DELEGATE }).click()
	const rowTags = tagRows.first().locator('[data-row-tags] [role="combobox"]')
	await rowTags.fill('insur')
	await tagRows.first().locator('[data-row-tags] [role="option"]', { hasText: 'insurance' }).click()
	await rowTags.fill('Drfat')
	await rowTags.press('Enter')
	expect((await userTags()) === `${DELEGATE} = insurance, Drfat` && await unsaved.isVisible(), `The row must write the user and the tags of Paperless: ${await userTags()}`)
	expect((await tagRows.first().locator('.paperless-sync-chip--new').textContent()).includes('not in Paperless'), 'A tag that Paperless doesn\'t have must be marked in the row too.')
	await tagRows.first().getByRole('button', { name: 'Remove Drfat' }).click()
	expect((await userTags()) === `${DELEGATE} = insurance`, `The button of a tag must remove it from the row: ${await userTags()}`)
	// The target user shares the base folder with the user, as one might have for the family.
	const owner = await request.newContext({ baseURL: BASE_URL, httpCredentials: { username: 'sync-target', password: PASSWORD, send: 'always' } })
	const shared = await owner.post('/ocs/v2.php/apps/files_sharing/api/v1/shares', {
		headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' },
		form: { path: '/Documents/Paperless', shareType: '0', shareWith: DELEGATE },
	})
	expect(shared.ok(), `The share of the archive failed: ${shared.status()} ${await shared.text()}`)
	const shareId = (await shared.json()).ocs.data.id
	// A tag that is being typed in the row while the server answers stays there, as an unsaved
	// change. Drawing the rows anew took the field away, which wrote an empty table into the form,
	// and the next save would have taken every limit away.
	let answerRow = () => {}
	const rowAnswered = new Promise((resolve) => {
		answerRow = resolve
	})
	await page.route(`**${SETTINGS}`, async (route) => {
		if (route.request().method() === 'POST') {
			await rowAnswered
		}
		await route.continue()
	})
	await save.click()
	await rowTags.click()
	await rowTags.pressSequentially('Dra')
	answerRow()
	await settle()
	await page.unroute(`**${SETTINGS}`)
	expect((await message.textContent()) === SAVED_UNTESTED && (await userTags()) === `${DELEGATE} = insurance`, `The save of the row failed: ${await message.textContent()} ${await userTags()}`)
	expect((await rowTags.inputValue()) === 'Dra' && await focused(rowTags) && await unsaved.isVisible(), 'What is typed in a row during the save must stay, with the focus, as an unsaved change.')
	await rowTags.fill('')
	expect(await unsaved.isHidden() && (await userTags()) === `${DELEGATE} = insurance`, 'Without the typed text, the row is as the server stored it.')
	await rowTags.press('Escape')
	await sharesPanel.waitFor()
	// A share that shows someone more than their tags opens its group by itself as the page loads.
	await page.reload()
	await sharesPanel.waitFor()
	expect((await groupLines()).owner.startsWith('open: '), 'A share that shows a user more than their tags must not wait behind a folded group.')
	await showEverySetting(page)
	const listedShares = await page.locator('#paperless-sync-user-tags-share-list li').allTextContents()
	expect(JSON.stringify(listedShares) === JSON.stringify([`/Documents/Paperless, shared with ${DELEGATE}`]), `The page must list the share that shows the user every document: ${JSON.stringify(listedShares)}`)
	// Removing them asks first, as everyone in a share loses it.
	let shareQuestion = ''
	page.once('dialog', (dialog) => {
		shareQuestion = dialog.message()
		return dialog.dismiss()
	})
	const removeShares = page.locator('#paperless-sync-user-tags-remove-shares')
	await removeShares.click()
	expect(shareQuestion === 'Remove 1 share? Everyone whom it reaches loses it, not only the users with tags. The files stay.', `Removing the shares must ask first: ${shareQuestion}`)
	const kept = await owner.get(`/ocs/v2.php/apps/files_sharing/api/v1/shares/${shareId}`, { headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' } })
	expect(kept.ok() && await sharesPanel.isVisible(), `A dismissed question must keep the share: ${kept.status()}`)
	page.once('dialog', (dialog) => dialog.accept())
	await removeShares.click()
	await sharesPanel.waitFor({ state: 'hidden' })
	expect(await focused(page.locator('#paperless-sync-user-tags-add')), 'Once the list of the shares is gone, the focus goes to Add a user.')
	expect((await page.locator('#paperless-sync-user-tags-shares-status').textContent()) === 'Removed 1 share.', `The page must say what it removed: ${await page.locator('#paperless-sync-user-tags-shares-status').textContent()}`)
	const gone = await owner.get(`/ocs/v2.php/apps/files_sharing/api/v1/shares/${shareId}`, { headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' } })
	expect(gone.status() === 404, `The share must be gone: ${gone.status()}`)
	await owner.dispose()
	// The list offers the saved views of Paperless as well, by their names, and the line keeps the ID.
	// A page that loads names the view before Paperless answers, and says why when it doesn't.
	const ROW_VIEWS = '/apps/paperless_sync/settings/paperless/views'
	const rowChips = () => tagRows.first().locator('.paperless-sync-chip span:first-child').allTextContents()
	await page.route(`**${ROW_VIEWS}`, (route) => route.fulfill({ status: 502, json: { message: 'To choose a saved view, give the account the permission.' } }))
	await rowTags.fill('house')
	await tagRows.first().locator('[data-row-tags] [role="option"]', { hasText: 'Add "house"' }).waitFor()
	expect((await tagRows.first().locator('[data-part="status"]').textContent()) === '', 'Without a view in the row, nobody has to hear that Paperless lists none.')
	await rowTags.press('Escape')
	await page.unroute(`**${ROW_VIEWS}`)
	await rowTags.fill('house')
	const viewOption = tagRows.first().locator('[data-row-tags] [role="option"]', { hasText: 'Household invoices' })
	await viewOption.waitFor()
	expect((await viewOption.textContent()) === 'Household invoices Saved view', `The list must say what is a view: ${await viewOption.textContent()}`)
	await viewOption.click()
	expect((await userTags()) === `${DELEGATE} = insurance, view:3`, `The row must keep the ID of the view: ${await userTags()}`)
	expect(JSON.stringify(await rowChips()) === '["insurance","Saved view: Household invoices"]', `The row must name the view: ${JSON.stringify(await rowChips())}`)
	expect((await tagRows.first().locator('[data-part="announcement"]').textContent()) === 'Added: Saved view: Household invoices', 'A screen reader must hear the name of the view.')
	await rowTags.fill('house')
	await tagRows.first().locator('[data-row-tags] [role="option"]', { hasText: 'Add "house"' }).waitFor()
	expect(await viewOption.count() === 0, 'A view that the row has already must not be offered again.')
	await rowTags.fill('')
	await save.click()
	await settle()
	expect((await message.textContent()) === SAVED_UNTESTED && (await userTags()) === `${DELEGATE} = insurance, view:3`, `The save of the view failed: ${await message.textContent()} ${await userTags()}`)
	await page.route(`**${ROW_VIEWS}`, (route) => route.fulfill({ status: 502, json: { message: 'To choose a saved view, give the account the permission.' } }))
	await page.reload()
	await showEverySetting(page)
	await tagRows.first().locator('[data-part="status"]', { hasText: 'give the account the permission' }).waitFor()
	expect((await rowChips())[1].startsWith('Saved view'), `The row must show a view that Paperless doesn't list: ${JSON.stringify(await rowChips())}`)
	await page.route(`**${ROW_VIEWS}`, (route) => route.fulfill({ json: { views: [{ id: 7, name: 'Taxes' }, { id: 9, name: 'Taxes' }] } }))
	await page.reload()
	await showEverySetting(page)
	await tagRows.first().locator('.paperless-sync-chip--new', { hasText: 'Saved view' }).waitFor()
	// On a phone, a view with its note takes two lines instead of a table wider than the window.
	const viewport = page.viewportSize()
	await page.setViewportSize({ width: 320, height: 700 })
	const [tableEdge, boxEdge] = await userTagsTable.evaluate((table) => [table, table.parentElement].map((element) => Math.round(element.getBoundingClientRect().right)))
	expect(tableEdge <= boxEdge, `On a phone, the table of the users must stay in its box: it ends at ${tableEdge} px, its box at ${boxEdge} px.`)
	await page.setViewportSize(viewport)
	await rowTags.fill('taxes')
	await tagRows.first().locator('[data-row-tags] [role="option"]', { hasText: 'Taxes (9)' }).click()
	expect((await userTags()) === `${DELEGATE} = insurance, view:3, view:9` && (await rowChips())[2] === 'Saved view: Taxes (9)', `Two views of one name must show their IDs: ${JSON.stringify(await rowChips())}`)
	await tagRows.first().getByRole('button', { name: 'Remove Saved view: Taxes (9)' }).click()
	await tagRows.first().locator('.paperless-sync-chip--new button').click()
	await page.unroute(`**${ROW_VIEWS}`)
	await save.click()
	await settle()
	expect((await message.textContent()) === SAVED_UNTESTED && (await userTags()) === `${DELEGATE} = insurance`, `Without the view, the row is as before: ${await message.textContent()} ${await userTags()}`)
	// A user whom Nextcloud doesn't know is marked in the row at once, and a refused save leads to
	// that row, not to the first one; so does tags without a user, which only the save refuses.
	await page.locator('#paperless-sync-user-tags-add').click()
	const secondRow = tagRows.nth(1)
	const secondUser = secondRow.locator('[data-row-user]')
	await secondUser.fill('nobody-here')
	await secondUser.press('Tab')
	await secondRow.locator('[data-row-user-problem]:not(:empty)').waitFor()
	expect(
		(await secondRow.locator('[data-row-user-problem]').textContent()) === 'Nextcloud has no user with the ID nobody-here. Pick one from the list.'
			&& (await secondUser.getAttribute('aria-invalid')) === 'true' && (await rowUser.getAttribute('aria-invalid')) === null,
		`An unknown user must be marked in its row alone: ${await secondRow.locator('[data-row-user-problem]').textContent()}`,
	)
	await save.click()
	await settle()
	expect((await message.textContent()).endsWith('line 2: Nextcloud has no user with the ID nobody-here.') && await focused(secondUser), `The refusal must lead to the row that it names: ${await message.textContent()}`)
	await secondUser.fill('')
	await secondUser.press('Tab')
	expect((await secondUser.getAttribute('aria-invalid')) === null, 'Without a user, the row is no longer marked.')
	await secondRow.locator('[data-row-tags] [role="combobox"]').fill('Draft')
	await secondRow.locator('[data-row-tags] [role="combobox"]').press('Enter')
	await save.click()
	await settle()
	expect((await message.textContent()).includes('line 2: write the user ID of Nextcloud') && await focused(secondUser), `Tags without a user must lead to their row: ${await message.textContent()}`)
	await secondUser.fill(DELEGATE)
	await save.click()
	await settle()
	expect((await message.textContent()).endsWith(`line 2: the user ${DELEGATE} has a line already.`) && await focused(secondUser), `A second row of a user must be the one that gets the focus: ${await message.textContent()}`)
	await secondRow.getByRole('button', { name: 'Remove this user' }).click()
	expect((await userTags()) === `${DELEGATE} = insurance` && await unsaved.isHidden(), 'Without the second row, nothing is unsaved.')
	// Removing the row is a change, and its save leaves the setting empty, as run.sh expects it.
	await tagRows.first().getByRole('button', { name: 'Remove this user' }).click()
	expect((await userTags()) === '' && await userTagsTable.isHidden() && await unsaved.isVisible() && await focused(page.locator('#paperless-sync-user-tags-add')), 'Remove this user must remove the row and leave the focus on Add a user.')
	await save.press('Enter')
	await settle()
	expect((await message.textContent()) === SAVED_UNTESTED && (await userTags()) === '' && await unsaved.isHidden(), `Removing the row again failed: ${await message.textContent()}`)
	expect(await focused(save), 'A button that the keyboard pressed must have the focus again after its action.')
	// The page looks at the shares after the save, which clears what it said about the last ones.
	await page.locator('#paperless-sync-user-tags-shares-status:empty').waitFor({ state: 'attached' })
	console.log('Settings: the tags that a user may see are a row for each user, picked from the users of Nextcloud and the tags and saved views of Paperless, and a share of the archive with that user is listed and removed with one click.')

	// The tags for every import come from the same tags of Paperless, picked with the keyboard.
	const inboxTags = () => page.locator('[data-setting="inbox_tags"]').inputValue()
	const inboxTagInput = page.locator('#paperless-sync-inbox-tags-input')
	const inboxTagOptions = page.locator('#paperless-sync-inbox-tags-options [role="option"]')
	expect((await inboxTags()) === '', `run.sh leaves no tags for every import: ${await inboxTags()}`)
	await inboxTagInput.focus()
	await inboxTagInput.press('ArrowDown')
	await page.locator('#paperless-sync-inbox-tags-options [aria-selected="true"]').waitFor()
	const offeredInboxTags = await inboxTagOptions.allTextContents()
	expect(JSON.stringify(offeredInboxTags) === JSON.stringify(offeredTags), `The tags for every import must offer the same tags: ${JSON.stringify(offeredInboxTags)}`)
	await inboxTagInput.press('Enter')
	expect((await inboxTags()) === offeredTags[0] && await unsaved.isVisible(), `Enter must add the tag that the arrow reached: ${await inboxTags()}`)
	expect((await page.locator('#paperless-sync-inbox-tags-announcement').textContent()) === `Added: ${offeredTags[0]}`, 'A screen reader must hear which tag was added.')
	await inboxTagInput.press('Backspace')
	expect((await inboxTags()) === '' && await unsaved.isHidden(), 'Backspace must remove the tag again.')
	// Enter that takes a word of an input method, as for Chinese, is not the Enter that adds the tag.
	await inboxTagInput.fill('Dra')
	await inboxTagInput.dispatchEvent('keydown', { key: 'Enter', isComposing: true })
	expect((await inboxTags()) === '' && (await inboxTagInput.inputValue()) === 'Dra', `A key of an input method must add no tag: ${await inboxTags()}`)
	await inboxTagInput.fill('')
	console.log('Settings: the tags for every import are picked from the tags of Paperless as well, also with the keyboard.')

	// The tags to mirror come from the same tags of Paperless, and a change shows the paths of the
	// preview anew, which then marks the newest documents that lack every tag to mirror.
	const includedTags = () => page.locator('[data-setting="included_tags"]').inputValue()
	const includedTagInput = page.locator('#paperless-sync-included-tags-input')
	const includedTagOptions = page.locator('#paperless-sync-included-tags-options [role="option"]')
	expect((await includedTags()) === '', `run.sh leaves no tags to mirror: ${await includedTags()}`)
	await includedTagInput.click()
	await includedTagOptions.first().waitFor()
	const offeredIncludedTags = await includedTagOptions.allTextContents()
	expect(JSON.stringify(offeredIncludedTags) === JSON.stringify(offeredTags), `The tags to mirror must offer the same tags: ${JSON.stringify(offeredIncludedTags)}`)
	await includedTagInput.fill('draft')
	await includedTagInput.press('Enter')
	expect((await includedTags()) === 'Draft' && await unsaved.isVisible(), `A typed tag to mirror must take the spelling of Paperless: ${await includedTags()}`)
	// No document of the mock has Draft, so the preview marks each of the newest as skipped.
	await page.waitForFunction(() => {
		const items = [...document.querySelectorAll('#paperless-sync-path-preview-list li')]
		return items.length > 0 && items.every((item) => item.querySelector('.paperless-sync-path-preview-skipped') !== null)
	}, null, { timeout: 5000 })
	await includedTagInput.press('Backspace')
	expect((await includedTags()) === '' && await unsaved.isHidden(), 'Backspace must remove the tag to mirror again.')
	// A tag to mirror that Paperless lacks stops the runs, so the preview says why and marks the
	// tag field, not the valid path template.
	await includedTagInput.fill('Nextclod,')
	await page.locator('#paperless-sync-path-preview-status', { hasText: 'Paperless has no tag named "Nextclod"' }).waitFor({ timeout: 5000 })
	expect(
		(await page.locator('#paperless-sync-path-template').getAttribute('aria-invalid')) === null && (await includedTagInput.getAttribute('aria-invalid')) === 'true',
		'A missing tag to mirror marks the tag field as invalid, not the path template.',
	)
	await includedTagInput.press('Backspace')
	await page.locator('#paperless-sync-path-preview-list li').first().waitFor({ timeout: 5000 })
	expect((await includedTags()) === '' && (await includedTagInput.getAttribute('aria-invalid')) === null, 'Without the missing tag, the tag field is valid again.')
	console.log('Settings: the tags to mirror are picked from the tags of Paperless, and the preview marks the documents without one of them.')

	// The saved views of Paperless are asked for once their fold is open, and a view shows the paths
	// of the preview anew. One that Paperless no longer shows stays chosen and is marked, and two of
	// one name have their IDs.
	const VIEWS = '/apps/paperless_sync/settings/paperless/views'
	const viewFold = page.locator('#paperless-sync-saved-view')
	const view = page.locator('#paperless-sync-view')
	const viewStatus = page.locator('#paperless-sync-view-status')
	const viewOptions = () => view.locator('option').allTextContents()
	const reopen = async () => {
		await viewFold.locator('summary').click()
		await viewFold.locator('summary').click()
	}
	await page.goto(`${BASE_URL}${PAGE}`)
	expect(JSON.stringify(await viewOptions()) === '["Every document"]', `Before the fold is open, the page asks for no view: ${JSON.stringify(await viewOptions())}`)
	await page.route(`**${VIEWS}`, (route) => route.fulfill({ status: 502, json: { message: 'To choose a saved view, give the account the permission.' } }))
	await showEverySetting(page)
	await viewStatus.filter({ hasText: 'give the account the permission' }).waitFor()
	await page.route(`**${VIEWS}`, (route) => route.fulfill({ json: { views: [] } }))
	await reopen()
	await viewStatus.filter({ hasText: 'Paperless shows the account of the app no saved view yet.' }).waitFor()
	await page.unroute(`**${VIEWS}`)
	await page.reload()
	await showEverySetting(page)
	await view.locator('option', { hasText: 'Household invoices' }).waitFor({ state: 'attached' })
	expect(JSON.stringify(await viewOptions()) === '["Every document","Household invoices"]' && (await viewStatus.textContent()) === '', `The list must offer the views of Paperless: ${JSON.stringify(await viewOptions())}`)
	await view.selectOption('Household invoices')
	expect((await groupLines()).documents === 'open: Saved view: Household invoices · without the inbox of Paperless (Not saved)' && await unsaved.isVisible(), `The group must say which view it mirrors: ${(await groupLines()).documents}`)
	await save.click()
	await settle()
	expect((await message.textContent()) === SAVED_UNTESTED && (await view.inputValue()) === '3' && await unsaved.isHidden(), `Saving a view failed: ${await message.textContent()}`)
	// The page as it loads names the chosen view before Paperless answers, and marks one that is gone.
	await page.route(`**${VIEWS}`, (route) => route.fulfill({ json: { views: [{ id: 7, name: 'Taxes' }, { id: 9, name: 'Taxes' }] } }))
	await page.reload()
	await view.locator('option', { hasText: 'not in Paperless' }).waitFor({ state: 'attached' })
	expect(JSON.stringify((await viewOptions()).map((name) => name.replace(/^(Saved view 3|Household invoices) /, '3 '))) === '["Every document","Taxes (7)","Taxes (9)","3 — not in Paperless"]' && (await view.inputValue()) === '3', `A view that Paperless no longer shows stays chosen: ${JSON.stringify(await viewOptions())}`)
	await page.unroute(`**${VIEWS}`)
	await page.reload()
	await showEverySetting(page)
	await view.locator('option', { hasText: 'Household invoices' }).waitFor({ state: 'attached' })
	await view.selectOption('Every document')
	await save.click()
	await settle()
	expect((await message.textContent()) === SAVED_UNTESTED && (await groupLines()).documents === 'open: Every document · without the inbox of Paperless', `Without a view, the archive mirrors every document again: ${await message.textContent()}`)
	console.log('Settings: the archive mirrors a saved view, picked from those of Paperless, and the page says why there is none and marks one that is gone.')

	const saves = []
	await page.route(`**${SETTINGS}`, async (route) => {
		if (route.request().method() !== 'POST') {
			await route.continue()
			return
		}
		saves.push(route.request().postDataJSON())
		if (saves.length === 1) {
			await route.fulfill({ status: 403, contentType: 'application/json', body: JSON.stringify(NOT_CONFIRMED) })
		} else {
			await route.continue()
		}
	})
	// Nextcloud's dialog asks only when the last confirmation that the page knows of is
	// older than 30 minutes; after the confirmation, it knows of the new one.
	await page.evaluate(() => {
		window.nc_lastLogin = 1
	})
	await save.click()
	const password = page.getByRole('dialog').locator('input[type="password"]')
	await password.fill(PASSWORD)
	await page.getByRole('dialog').locator('button[type="submit"]').click()
	await settle()
	// Without the schedule and a new token, saving needs no test of the connection.
	expect((await message.textContent()) === SAVED_UNTESTED, `The save failed: ${await message.textContent()}`)
	expect(saves.length === 2, `The page saved ${saves.length} times instead of once more after the password.`)
	expect(JSON.stringify(saves[1]) === JSON.stringify(saves[0]), 'The page must send the same settings again after the password.')
	await page.unroute(`**${SETTINGS}`)
	console.log('Settings: saving asks for the password when Nextcloud requires it, and saves after it.')

	expect((await url.inputValue()) === savedUrl, `The form must show the URL as the server stored it, without the slash: ${await url.inputValue()}`)
	expect(await unsaved.isHidden(), 'After the save, nothing is unsaved.')
	console.log('Settings: the form shows the settings as the server stored them, normalized.')

	const savedBatchSize = await batchSize.inputValue()
	await batchSize.fill(String(Number(savedBatchSize) + 1))
	expect(await unsaved.isVisible(), 'A change must show the note about unsaved changes.')
	expect(await run.isDisabled(), '"Synchronize now" must wait for the save of a change.')
	expect(await dryRun.isEnabled(), 'A dry-run of the unsaved settings stays possible.')
	expect(await asksBeforeLeaving(), 'Leaving the page with a change must ask first.')
	// 1e2 is a valid number to the browser, so the page sends 100 and not its first digit. A
	// refusal that names the setting moves the focus there, also from the button of the save.
	const numbers = []
	await page.route(`**${SETTINGS}`, (route) => {
		numbers.push(route.request().postDataJSON().settings.batch_size)
		return route.fulfill({ status: 400, json: { message: 'Synthetic refusal.', setting: 'batch_size' } })
	})
	await batchSize.fill('1e2')
	await save.click()
	await page.waitForFunction(() => document.querySelector('#paperless-sync-message').textContent === 'Synthetic refusal.')
	await settle()
	await page.unroute(`**${SETTINGS}`)
	expect(JSON.stringify(numbers) === '[100]' && await focused(batchSize), `1e2 is 100, and the refusal moves the focus to it: ${JSON.stringify(numbers)}`)
	await batchSize.fill(savedBatchSize)
	expect(await unsaved.isHidden(), 'Undoing the change leaves nothing unsaved.')
	expect(await run.isEnabled(), '"Synchronize now" is possible again.')
	expect(!(await asksBeforeLeaving()), 'Leaving the page without a change asks nothing.')
	console.log('Settings: a change shows the note, holds "Synchronize now" back and asks before leaving the page.')

	// The preview under the path template shows where the newest documents of Paperless go
	// with the template of the form, once the typing pauses, without a save; an invalid
	// template says why, as a save would, and a variable goes in at the cursor.
	const template = page.locator('#paperless-sync-path-template')
	const previewList = page.locator('#paperless-sync-path-preview-list')
	const savedTemplate = await template.inputValue()
	await template.fill('{{ created_year }}/{{ title }} [P{{ id }}]')
	await previewList.locator('li', { hasText: /^\d{4}\/[^/]+ \[P\d+\]\.\w+/ }).first().waitFor({ timeout: 5000 })
	expect(await unsaved.isVisible(), 'A new template is an unsaved change.')
	await template.fill('{{ titel }} [P{{ id }}]')
	await page.locator('#paperless-sync-path-preview-status', { hasText: 'Unknown archive path variable: {{ titel }}.' }).waitFor({ timeout: 5000 })
	expect((await template.getAttribute('aria-invalid')) === 'true' && await previewList.isHidden(), 'An invalid template is marked as invalid, without paths.')
	await template.fill('[P{{ id }}]')
	await template.press('Home')
	await page.locator('[data-variable="created_year"]').click()
	expect((await template.inputValue()) === '{{ created_year }}[P{{ id }}]', `The variable must go in at the cursor: ${await template.inputValue()}`)
	// A custom field in the spelling of Paperless goes in at the cursor, with its name selected to type over.
	await page.locator('[data-variable^="custom_fields|get_cf_value("]').click()
	const [withField, selectedName] = await template.evaluate((input) => [input.value, input.value.slice(input.selectionStart, input.selectionEnd)])
	expect(withField === '{{ created_year }}{{ custom_fields|get_cf_value("Name", "none") }}[P{{ id }}]' && selectedName === 'Name', `The custom field must go in at the cursor with its name selected: ${withField}, ${selectedName}`)
	await template.fill(savedTemplate)
	await previewList.locator('li').first().waitFor({ timeout: 5000 })
	expect((await template.getAttribute('aria-invalid')) === null && await unsaved.isHidden(), 'The saved template is valid and nothing is unsaved.')
	console.log('Settings: the preview shows the paths of the newest documents with the template of the form, and a variable goes in at the cursor.')

	// The switch of the storage paths of Paperless shows the paths anew with the switch of the
	// form, and the preview names the storage paths of the newest documents that the archive
	// can't follow once, under their paths; the answer of the server is the mock's here.
	const preview = `${SETTINGS}/preview`
	const followStoragePaths = page.locator('[data-setting="follow_storage_paths"]')
	const unsupported = page.locator('#paperless-sync-path-preview-storage-paths')
	await page.route(`**${preview}`, async (route) => {
		const follows = route.request().postDataJSON().settings.follow_storage_paths === true
		await route.fulfill({
			status: 200,
			contentType: 'application/json',
			body: JSON.stringify({ template: savedTemplate, connected: true, paths: [{ id: 7, title: 'Rent', path: 'Rent [P7].pdf', skipped: false }], unsupportedStoragePaths: follows ? ['Correspondents', 'Taxes'] : [] }),
		})
	})
	await followStoragePaths.check()
	await unsupported.filter({ hasText: 'The archive can\'t follow the storage paths Correspondents, Taxes of Paperless' }).waitFor({ timeout: 5000 })
	expect(await unsaved.isVisible(), 'The switch of the storage paths is an unsaved change.')
	await followStoragePaths.uncheck()
	await unsupported.waitFor({ state: 'hidden', timeout: 5000 })
	await page.unroute(`**${preview}`)
	expect(await unsaved.isHidden(), 'Without the switch, nothing is unsaved.')
	console.log('Settings: the switch of the storage paths shows the paths anew, and the preview names the storage paths that the archive can\'t follow.')

	// Only the answer to the newest request of the preview is shown: an answer that comes after
	// the next request went out shows neither its paths nor its error, and the preview stays busy
	// until the newest answer is there. The route holds every request, so the order is fixed and
	// no timing decides it: the late answer comes once the next request is out, and the newest
	// answer only after it. Whether a late answer happened by chance in the rest of the checks
	// would otherwise decide which blocks of updatePreview() V8 reports, and so the count of the
	// branches of js/settings.js.
	const previewArea = page.locator('#paperless-sync-path-preview')
	const previewStatus = page.locator('#paperless-sync-path-preview-status')
	const heldPreviews = []
	let previewHeld = () => {}
	await page.route(`**${preview}`, (route) => {
		heldPreviews.push(route)
		previewHeld(route)
	})
	// The template changes, the typing pauses, and the request of the preview waits in the route.
	const heldPreview = async (value) => {
		const held = new Promise((resolve) => {
			previewHeld = resolve
		})
		await template.fill(value)
		return held
	}
	// An answer, which the browser has whole before the check goes on.
	const answerPreview = async (route, answer) => {
		await route.fulfill(answer)
		await (await route.request().response()).finished()
	}
	const previewAnswer = (paths) => ({ json: { template: savedTemplate, connected: true, paths, unsupportedStoragePaths: [] } })
	// Everything that the preview shows on the way, from each change of the page.
	await previewArea.evaluate((area) => {
		window.shownPreviews = []
		new MutationObserver(() => {
			window.shownPreviews.push(area.textContent)
		}).observe(area, { childList: true, subtree: true, characterData: true })
	})
	const late = await heldPreview('Late/{{ title }} [P{{ id }}]')
	const newest = await heldPreview('Newest/{{ title }} [P{{ id }}]')
	await answerPreview(late, previewAnswer([{ id: 3, title: 'Late', path: 'Late/Late [P3].pdf', skipped: false }]))
	expect((await previewArea.getAttribute('aria-busy')) === 'true', 'The preview stays busy while the newest request waits for its answer.')
	await answerPreview(newest, previewAnswer([{ id: 7, title: 'Rent', path: 'Newest/Rent [P7].pdf', skipped: false }]))
	await previewList.locator('li', { hasText: 'Newest/Rent [P7].pdf' }).waitFor({ timeout: 5000 })
	await page.locator('#paperless-sync-path-preview:not([aria-busy])').waitFor({ timeout: 5000 })
	// A late error shows nothing either, and marks no field, while the newest answer comes after it.
	const lateError = await heldPreview('{{ late }} [P{{ id }}]')
	const newestEmpty = await heldPreview('Empty/{{ title }} [P{{ id }}]')
	await answerPreview(lateError, { status: 400, json: { message: 'Unknown archive path variable: {{ late }}.', setting: 'path_template' } })
	expect((await previewArea.getAttribute('aria-busy')) === 'true', 'The preview stays busy after a late error.')
	await answerPreview(newestEmpty, previewAnswer([]))
	await previewStatus.filter({ hasText: 'Paperless has no documents yet, so there is no path to show.' }).waitFor({ timeout: 5000 })
	await page.locator('#paperless-sync-path-preview:not([aria-busy])').waitFor({ timeout: 5000 })
	const shownPreviews = await page.evaluate(() => window.shownPreviews)
	expect(heldPreviews.length === 4, `The preview must have asked four times, not ${heldPreviews.length}.`)
	expect(!shownPreviews.some((text) => text.includes('Late/Late [P3].pdf') || text.includes('{{ late }}')), `A late answer must show nothing: ${JSON.stringify(shownPreviews)}`)
	expect((await template.getAttribute('aria-invalid')) === null && await previewList.isHidden(), 'A late error marks no field, and Paperless without documents shows no paths.')
	await page.unroute(`**${preview}`)
	await template.fill(savedTemplate)
	await previewList.locator('li').first().waitFor({ timeout: 5000 })
	expect(await unsaved.isHidden(), 'With the saved template, nothing is unsaved.')
	console.log('Settings: only the answer to the newest request of the preview shows, with its paths or that Paperless has no documents, and a late answer or error shows nothing.')

	// A dry-run tries the unsaved settings of the form, and the report says so; without a
	// change, it sends none. The status that a save asked for before it, which the server
	// answered with the report from before the dry-run, may arrive after the report of the
	// dry-run, and never shows the older report in its place.
	const sentRuns = []
	await page.route(`**${RUN}`, async (route) => {
		sentRuns.push(route.request().postDataJSON())
		await route.continue()
	})
	let releaseStatus = () => {}
	const statusReleased = new Promise((resolve) => {
		releaseStatus = resolve
	})
	await page.route(`**${STATUS}`, async (route) => {
		// With maxRetries, as a browser does when Apache closed an idle connection as it is reused.
		const response = await route.fetch({ maxRetries: 3 })
		await statusReleased
		await route.fulfill({ response })
	}, { times: 1 })
	await save.click()
	await settle()
	expect((await message.textContent()) === SAVED_UNTESTED, `The save failed: ${await message.textContent()}`)
	await template.fill('{{ created_year }}/{{ title }} [P{{ id }}]')
	await previewList.locator('li', { hasText: /^\d{4}\/[^/]+ \[P\d+\]\.\w+/ }).first().waitFor({ timeout: 5000 })
	await dryRun.click()
	await settle()
	expect(sentRuns[0].dryRun === true && sentRuns[0].settings?.path_template === '{{ created_year }}/{{ title }} [P{{ id }}]', `The dry-run must send the template of the form: ${JSON.stringify(sentRuns[0])}`)
	// The page asks for the status after the dry-run as well, and draws the report of the
	// dry-run again, as the server kept it.
	const reportMeta = page.locator('#paperless-sync-report-meta')
	await reportMeta.filter({ hasText: /^Dry-run of unsaved settings, finished/ }).waitFor({ timeout: 5000 })
	// Once the late status has its answer, the save asks for the preview, as after every save.
	const previewAfterSave = page.waitForRequest((sent) => new URL(sent.url()).pathname.endsWith('/apps/paperless_sync/settings/preview'))
	releaseStatus()
	await previewAfterSave
	expect((await reportMeta.textContent()).startsWith('Dry-run of unsaved settings, finished'), `A status asked for before the dry-run must not show the report from before it: ${await reportMeta.textContent()}`)
	expect(await unsaved.isVisible(), 'The dry-run saves nothing.')
	await template.fill(savedTemplate)
	await dryRun.click()
	await settle()
	expect(sentRuns[1].settings === undefined, `Without a change, the dry-run sends no settings: ${JSON.stringify(sentRuns[1])}`)
	await page.unroute(`**${RUN}`)
	console.log('Settings: a dry-run tries the unsaved settings without saving them.')

	// A change made while the server answers a save stays in the form, as an unsaved change.
	let answer = () => {}
	const answered = new Promise((resolve) => {
		answer = resolve
	})
	await page.route(`**${SETTINGS}`, async (route) => {
		if (route.request().method() === 'POST') {
			await answered
		}
		await route.continue()
	})
	await save.click()
	const changedBatchSize = String(Number(savedBatchSize) + 2)
	await batchSize.fill(changedBatchSize)
	answer()
	await settle()
	await page.unroute(`**${SETTINGS}`)
	expect((await message.textContent()) === SAVED_UNTESTED, `The save failed: ${await message.textContent()}`)
	expect((await batchSize.inputValue()) === changedBatchSize, 'A change made during the save must stay in the form.')
	expect(await unsaved.isVisible() && await run.isDisabled(), 'A change made during the save is unsaved.')
	await batchSize.fill(savedBatchSize)
	expect(await unsaved.isHidden(), 'The saved settings are the ones that the save sent.')
	console.log('Settings: a change made while the server answers a save stays, as an unsaved change.')

	// A token that is entered is tested, also with the schedule off. The setting that the
	// message names lies under the bar of the buttons, which sticks to the bottom of the
	// window, and the focus must bring it into view.
	await token.fill(TOKEN)
	await localNetwork.uncheck()
	// Test connection leads to the setting that its failed check names, as a refused save does.
	await test.click()
	await settle()
	expect(await lineState('paperless') === 'failed', 'Test connection must report the refused local address.')
	expect(await focused(localNetwork), 'The focus must move to the setting that the failed check names.')
	await localNetwork.evaluate((input) => input.scrollIntoView({ block: 'end' }))
	await save.click()
	await settle()
	const refusal = await message.textContent()
	expect(
		refusal === 'Nextcloud blocks connections to local addresses such as paperless-mock. If Paperless runs in your network, turn on "Paperless runs in my local network" and save the settings.',
		`A refused local address must say what to do: ${refusal}`,
	)
	expect(await focused(localNetwork), 'The focus must move to the setting that the message names.')
	const inView = () => {
		const input = document.querySelector('[data-setting="paperless_local_network"]').getBoundingClientRect()
		const bar = document.querySelector('.paperless-sync-actions').getBoundingClientRect()
		return input.top >= 0 && input.bottom <= bar.top
	}
	const covered = await page.waitForFunction(inView, null, { timeout: 5000 }).then(() => false, () => true)
	expect(!covered, `The setting with the focus must be in view, above the bar of the buttons: ${JSON.stringify(await localNetwork.boundingBox())}`)
	await localNetwork.check()
	await save.click()
	await settle()
	expect((await message.textContent()) === SAVED, `The save with the local network allowed failed: ${await message.textContent()}`)
	expect((await token.inputValue()) === '', 'The page forgets the token once it is saved.')
	console.log('Settings: Nextcloud refuses a Paperless in the local network until its setting allows it, and the page leads there.')

	// The save tested every permission that the export and the inbox need, and shows how.
	const lines = await page.locator('#paperless-sync-checks-list > li').evaluateAll((items) => items.map((item) => item.dataset.check))
	expect(await checklist.isVisible(), 'A save that tested the connection shows its checklist.')
	expect(
		JSON.stringify(lines) === JSON.stringify(['paperless', 'documents', 'trash', 'correspondents', 'document_types', 'storage_paths', 'tags', 'upload', 'folder']),
		`The checklist must list every check of the export and the inbox: ${JSON.stringify(lines)}`,
	)
	expect((await page.locator('.paperless-sync-check--passed').count()) === lines.length, 'Every check passes with the token of the mock.')

	// The token of an account that may view the documents but not the tags passed the old test
	// of the documents alone; every export failed afterwards. Test connection names the
	// permissions to grant, without saving anything.
	await token.fill(VIEW_ONLY_TOKEN)
	expect(await checklist.isHidden(), 'A new token makes the checklist outdated.')
	await test.click()
	await settle()
	const tested = await message.textContent()
	expect(tested === '2 checks failed. The connection checklist says what to do.', `The test must count the failed checks: ${tested}`)
	expect(await lineState('tags') === 'failed' && await lineState('upload') === 'failed', 'The tags and the upload must fail.')
	expect(
		(await page.locator('[data-check="tags"] .paperless-sync-check-hint').textContent()) === 'In Paperless, under Users & Groups, give the account the permission View for Tags.',
		'The line of the tags must name the permission to grant.',
	)
	expect(await lineState('trash') === 'warning', 'An account that sees documents of another owner gets a note: the trash leaves them out.')
	expect((await page.locator('[data-check="tags"] .paperless-sync-check-state').textContent()) === 'Failed', 'The state of a line is a word, not a color alone.')
	expect(await unsaved.isVisible(), 'The test saves nothing: the token stays an unsaved change.')
	// The group that may send files decides whether the checklist tests the upload, so a change
	// of it makes the checklist outdated as well.
	const sendGroup = page.locator('#paperless-sync-send-group')
	const savedSendGroup = await sendGroup.inputValue()
	await sendGroup.fill(savedSendGroup === '' ? 'admin' : '')
	expect(await checklist.isHidden(), 'A change of the group that may send files makes the checklist outdated.')
	const sendGroupHint = page.locator('#paperless-sync-send-group-problem')
	await sendGroup.fill('no-such-group')
	await page.locator('#paperless-sync-send-group-problem:not(:empty)').waitFor()
	expect((await sendGroupHint.textContent()) === 'No group of Nextcloud has "no-such-group" in its ID or name.', `A search that finds no group must say so: ${await sendGroupHint.textContent()}`)
	await sendGroup.fill(savedSendGroup)
	await page.locator('#paperless-sync-send-group-problem:empty').waitFor({ state: 'attached' })
	await sendGroup.press('Escape')
	await token.fill('')
	expect(await unsaved.isHidden() && await checklist.isHidden(), 'Without the token, nothing is unsaved, and the checklist of the other token is gone.')
	console.log('Settings: Test connection names every Paperless permission that a token lacks, with what to grant, and saves nothing.')

	// The message sits next to the buttons, which stick to the bottom of the window, also
	// while the top of the long page is in view.
	await page.locator('#paperless-sync-settings').evaluate((root) => root.scrollIntoView({ block: 'start' }))
	await url.fill('ftp://paperless-mock:8080')
	await token.fill(TOKEN)
	await save.click()
	await settle()
	expect((await message.textContent()) === 'The Paperless URL must use HTTP or HTTPS.', `An invalid URL must be refused: ${await message.textContent()}`)
	const box = await message.boundingBox()
	expect(box !== null && box.y >= 0 && box.y + box.height <= 900, `The message must be in view, not at ${JSON.stringify(box)}.`)
	expect((await message.getAttribute('role')) === 'alert', 'An error must be an alert.')
	expect(await focused(url), 'The focus must move to the setting that the error names.')
	await url.fill(savedUrl)
	// So must the refusal of a folder, which names the field of the folder.
	const archiveFolder = page.locator('[data-setting="archive_folder"]')
	const savedArchiveFolder = await archiveFolder.inputValue()
	await archiveFolder.fill('Archiv/2026')
	await save.click()
	await settle()
	expect((await message.textContent()) === 'Folder names must contain exactly one path component.', `A nested folder name must be refused: ${await message.textContent()}`)
	expect(await focused(archiveFolder), 'The refusal of a folder must lead to its field.')
	await archiveFolder.fill(savedArchiveFolder)
	await token.fill('')
	expect(await unsaved.isHidden(), 'Undoing the changes leaves nothing unsaved.')
	console.log('Settings: an error appears next to the buttons, in view, and moves the focus to the setting that it names, or takes it.')

	// A proxy in front of Nextcloud stops waiting for a long run and answers with a page of
	// its own, while the run continues, as the status shows.
	await page.route(`**${RUN}`, (route) => route.fulfill({ status: 504, contentType: 'text/html', body: GATEWAY_TIMEOUT }))
	await page.route(`**${STATUS}`, async (route) => {
		const response = await route.fetch({ maxRetries: 3 })
		await route.fulfill({ response, json: { ...(await response.json()), state: 'dry-run-running' } })
	})
	await dryRun.click()
	const timeout = await messageAfter('Calculating synchronization changes…')
	await settle()
	expect(
		timeout === 'The run takes longer than the web server waits for an answer. It continues in the background, and the status above shows when it ends.',
		`A gateway timeout must say that the run continues: ${timeout}`,
	)
	expect(!timeout.includes('<'), 'The page must never show the HTML of an answer.')
	await page.unroute(`**${STATUS}`)
	// The same for "Synchronize now", whose run waits for the background jobs by then.
	await page.route(`**${STATUS}`, async (route) => {
		const response = await route.fetch({ maxRetries: 3 })
		await route.fulfill({ response, json: { ...(await response.json()), state: 'queued' } })
	})
	page.once('dialog', (dialog) => dialog.accept())
	await run.click()
	const queuedTimeout = await messageAfter('Queuing the synchronization…')
	await settle()
	expect(queuedTimeout === timeout, `A gateway timeout of a queued run must say that it continues: ${queuedTimeout}`)
	await page.unroute(`**${STATUS}`)
	// A bad gateway after which the status shows no running run: PHP ended without an answer.
	await page.route(`**${RUN}`, (route) => route.fulfill({ status: 502, contentType: 'text/html', body: '<html><body><h1>502 Bad Gateway</h1></body></html>' }))
	await dryRun.click()
	const badGateway = await messageAfter('Calculating synchronization changes…')
	await settle()
	expect(
		badGateway === 'The web server answered with status 502. The status above shows how the run ended.',
		`A bad gateway after the run ended must not say that it continues: ${badGateway}`,
	)
	expect(await focused(message), 'The error of a bad gateway must take the focus.')
	await page.unroute(`**${RUN}`)
	console.log('Settings: a gateway timeout of a run says that it continues while the status shows it running, without the page of the proxy.')

	// Neither the run nor the status answers: how the run ended is unknown, and the status
	// shows the last state that the server sent, not a dry-run that never ends.
	const stateBefore = await state.textContent()
	await page.route(`**${RUN}`, (route) => route.fulfill({ status: 504, contentType: 'text/html', body: GATEWAY_TIMEOUT }))
	await page.route(`**${STATUS}`, (route) => route.fulfill({ status: 503, contentType: 'text/html', body: '<html><body>Service Unavailable</body></html>' }))
	await dryRun.click()
	const unknown = await messageAfter('Calculating synchronization changes…')
	await settle()
	expect(
		unknown === 'The web server answered with status 504, and the state of the run could not be read. Choose "Refresh" to see how the run ended.',
		`Without the status, the page must not point to it: ${unknown}`,
	)
	expect(
		(await state.textContent()) === stateBefore && await spinner.isHidden(),
		`The status must show the last state that the server sent, ${stateBefore}, not ${await state.textContent()}.`,
	)
	await page.unroute(`**${STATUS}`)
	await page.unroute(`**${RUN}`)
	console.log('Settings: when neither the run nor the status answers, the status keeps the last state that the server sent.')

	// A run that the background jobs of Nextcloud don't start: once the status says that it has
	// not started, the page says so in the color of errors, with the last run of the background
	// jobs, and stops asking for the status, as only the background jobs can start the run (#438).
	const waitingStatus = { state: 'queued', lastStarted: 0, lastCompleted: 0, lastEnded: 0, lastSuccess: 0, summary: {}, error: '', report: {}, nextRun: null }
	const lastBackgroundJobs = Math.floor(Date.now() / 1000) - 3600
	let stalledAnswers = 0
	await page.route(`**${RUN}`, (route) => route.fulfill({ status: 202, json: { queued: true, status: waitingStatus } }))
	await page.route(`**${STATUS}`, (route) => {
		stalledAnswers++
		return route.fulfill({ json: { ...waitingStatus, state: 'stalled', lastQueued: lastBackgroundJobs + 600, lastBackgroundJobs } })
	})
	page.once('dialog', (dialog) => dialog.accept())
	await run.click()
	await page.waitForFunction(() => document.querySelector('#paperless-sync-message').textContent.startsWith('The synchronization has not started:'))
	const stalled = await message.textContent()
	expect(
		stalled.startsWith('The synchronization has not started: the background jobs of Nextcloud have not run it for 15 minutes. Check that they run; Nextcloud last ran them: ') && !stalled.includes('—'),
		`A run that the background jobs don't start must name their last run: ${stalled}`,
	)
	expect(await message.evaluate((element) => element.classList.contains('paperless-sync-message--error')), 'A run that does not start is an error.')
	expect((await state.textContent()) === 'Not started' && await spinner.isHidden(), `The status must show that the run has not started, not ${await state.textContent()}.`)
	const stalledBefore = stalledAnswers
	await page.waitForTimeout(2500)
	expect(stalledAnswers === stalledBefore, `The page must stop asking for the status of a run that does not start: ${stalledAnswers - stalledBefore} more requests.`)
	await page.unroute(`**${STATUS}`)
	await page.unroute(`**${RUN}`)
	console.log('Settings: a run that the background jobs don\'t start says so, with their last run, and the page stops asking.')

	// "Synchronize now" queues the run as a background job and answers at once. The page
	// follows the status, also past an answer that fails, until the run ends, and then says
	// how it ended, with the count of its errors.
	const now = Math.floor(Date.now() / 1000)
	const queuedStatus = { state: 'queued', lastStarted: 0, lastCompleted: 0, lastEnded: 0, lastSuccess: 0, summary: {}, error: '', report: {}, nextRun: null }
	const statusAnswers = [
		{ status: 503, contentType: 'text/html', body: '<html><body>Service Unavailable</body></html>' },
		{ json: { ...queuedStatus, state: 'running', lastStarted: now } },
		{
			json: {
				...queuedStatus,
				state: 'completed-with-errors',
				lastStarted: now,
				lastCompleted: now + 1,
				lastEnded: now + 1,
				report: {
					dryRun: false,
					completedAt: now + 1,
					exported: 1,
					errors: 2,
					unchanged: 11,
					skipped: 1,
					omittedActions: 0,
					errorMessages: ['P7: Synthetic failure.', 'P8: Synthetic failure.'],
					actions: ['EXPORT P9: Documents/Paperless/Archive/P9.pdf', 'ERROR: P7: Synthetic failure.', 'ERROR: P8: Synthetic failure.'],
					entries: [
						{ type: 'export', document: 9, path: 'Documents/Paperless/Archive/P9.pdf' },
						{ type: 'error', document: 7, detail: 'P7: Synthetic failure.' },
						{ type: 'error', document: 8, detail: 'P8: Synthetic failure.' },
					],
				},
			},
		},
	]
	// The status at the end of the run, whose report the page shows in German too.
	const finishedStatus = statusAnswers[statusAnswers.length - 1]
	await page.route(`**${RUN}`, (route) => route.fulfill({ status: 202, json: { queued: true, status: queuedStatus } }))
	await page.route(`**${STATUS}`, (route) => route.fulfill(statusAnswers.length > 1 ? statusAnswers.shift() : statusAnswers[0]))
	// The report opens the folder of a file only for the owner of the archive, the target user,
	// so the administrator of the check takes that role here.
	const targetUser = await page.locator('[data-setting="target_user"]').inputValue()
	await page.evaluate((uid) => {
		window.OC.getCurrentUser = () => ({ uid, displayName: uid })
	}, targetUser)
	page.once('dialog', (dialog) => dialog.accept())
	await run.click()
	const queued = await messageAfter('Queuing the synchronization…')
	expect(
		queued === 'The synchronization starts with the next background jobs of Nextcloud, within a few minutes. The status above follows it, and this message says how it ends.',
		`A queued run must say that it waits for the background jobs: ${queued}`,
	)
	expect((await state.textContent()) === 'Queued', 'The status must show the queued run.')
	expect(await spinner.isVisible(), 'The status must show that a run is coming.')
	const withErrors = await messageAfter(queued)
	expect(withErrors === 'Synchronization completed with 2 errors. See the report.', `A run with errors must count them: ${withErrors}`)
	expect(await page.locator('#paperless-sync-report').isVisible(), 'The report of the run must be shown.')
	expect((await state.textContent()) !== 'Queued' && await spinner.isHidden(), 'The status must show that the run has ended.')
	await page.unroute(`**${RUN}`)
	console.log('Settings: "Synchronize now" queues the run, follows it through the status past a failed answer, and counts its errors.')

	// "Write all copies again" asks first and says what it costs, sends nothing when the question
	// is dismissed, and then says how many copies the next runs write; an active run is refused
	// (SyncController::forget(), #448). The answers are mocked: writing every copy again would
	// download every document in the runs of the checks after this one.
	const rewrite = page.locator('#paperless-sync-rewrite')
	const rewriteRequests = []
	await page.route(`**${FORGET}`, (route) => {
		rewriteRequests.push(route.request().postDataJSON())
		return route.fulfill({ json: { forgotten: 3, unknown: [], message: 'The next runs write 3 copies again from Paperless.' } })
	})
	let rewriteQuestion = ''
	page.once('dialog', (dialog) => {
		rewriteQuestion = dialog.message()
		return dialog.dismiss()
	})
	await rewrite.click()
	await page.waitForTimeout(500)
	expect(rewriteQuestion.startsWith('Write every copy again from Paperless? The next runs download each document again, batch by batch,'), `"Write all copies again" must say what it costs first: ${rewriteQuestion}`)
	expect(rewriteRequests.length === 0, 'A dismissed question must write no copy again.')
	page.once('dialog', (dialog) => dialog.accept())
	await rewrite.click()
	await page.waitForFunction(() => document.querySelector('#paperless-sync-message').textContent === 'The next runs write 3 copies again from Paperless.')
	expect(JSON.stringify(rewriteRequests) === JSON.stringify([{ all: true }]), `"Write all copies again" must ask for every copy: ${JSON.stringify(rewriteRequests)}`)
	expect(await message.evaluate((element) => element.classList.contains('paperless-sync-message--success')), 'The answer is a success.')
	await page.unroute(`**${FORGET}`)
	await page.route(`**${FORGET}`, (route) => route.fulfill({ status: 409, json: { message: 'Another synchronization run is already active.' } }))
	page.once('dialog', (dialog) => dialog.accept())
	await rewrite.click()
	await page.waitForFunction(() => document.querySelector('#paperless-sync-message').textContent === 'Another synchronization run is already active.')
	expect(await message.evaluate((element) => element.classList.contains('paperless-sync-message--error')), 'An active run is an error.')
	expect(await rewrite.isEnabled(), '"Write all copies again" is possible again.')
	await page.unroute(`**${FORGET}`)
	console.log('Settings: "Write all copies again" asks first, says how many copies the next runs write, and refuses while a run is active.')

	// "Look up a document" answers from Paperless itself for an ID that it doesn't have, refuses
	// what is no ID, and shows every kind of line, here of a mocked answer, with a link to the
	// document. Enter in its field starts it, not a save of the settings.
	const lookup = page.locator('#paperless-sync-lookup')
	const lookupId = page.locator('#paperless-sync-lookup-id')
	const lookupResult = page.locator('#paperless-sync-lookup-result')
	const lookedUp = async (id) => {
		await lookupId.fill(id)
		await lookupId.press('Enter')
		await page.locator('#paperless-sync-lookup-start:not([disabled])').waitFor()
		return lookupResult.locator('li').allTextContents()
	}
	await lookup.locator('summary').click()
	const unknownDocument = await lookedUp('P999999')
	expect(
		unknownDocument.length === 1 && unknownDocument[0].includes('Failed Paperless shows the account of the app no document P999999: it was deleted for good, or the account may not view it.'),
		`A document that Paperless doesn't have must be named as one: ${JSON.stringify(unknownDocument)}`,
	)
	const noDocument = await lookedUp('Letter')
	expect(noDocument.length === 1 && noDocument[0].includes('Name the documents by their IDs in Paperless, such as 123 or P123.'), `A text without an ID must be refused: ${JSON.stringify(noDocument)}`)
	await page.route(`**${LOOKUP}?*`, (route) => route.fulfill({ json: {
		document: 123,
		url: 'https://paperless.example.com/documents/123/details',
		lines: [
			{ status: 'passed', message: 'Copy of alice: Letter <1> [P123].pdf', setting: '' },
			{ status: 'warning', message: 'The next run removes the copy of bob.', setting: '' },
		],
	} }))
	const lookupLines = await lookedUp('https://paperless.example.com/documents/123/details')
	expect(
		JSON.stringify(lookupLines) === JSON.stringify(['✓Copy of alice: Letter <1> [P123].pdf', '!Note The next run removes the copy of bob.']),
		`The lines must say what becomes of the document: ${JSON.stringify(lookupLines)}`,
	)
	expect((await lookupResult.locator('a').getAttribute('href')) === 'https://paperless.example.com/documents/123/details', 'The result leads to the document in Paperless.')
	expect(await unsaved.isHidden(), 'A lookup is no change of the settings.')
	await page.unroute(`**${LOOKUP}?*`)
	await lookup.locator('summary').click()
	console.log('Settings: "Look up a document" says where its copies are and why there is none, and refuses what is no ID.')

	// The report: a heading of its own, only the counts that aren't 0 and a sentence for the
	// rest, the errors first with their badges, a filter for each kind, and a link to the
	// folder of a file that the run wrote, inside a region that scrolls with the keyboard.
	const shownReport = () => page.locator('#paperless-sync-report').evaluate((report) => ({
		title: report.querySelector('#paperless-sync-report-title').textContent,
		counts: Array.from(report.querySelectorAll('.paperless-sync-count'), (count) => `${count.lastChild.textContent} ${count.firstChild.textContent}`),
		rest: report.querySelector('#paperless-sync-report-rest').textContent,
		badges: Array.from(report.querySelectorAll('#paperless-sync-report-entries li:not([hidden]) .paperless-sync-badge'), (badge) => badge.textContent),
		filters: Array.from(report.querySelectorAll('#paperless-sync-report-filters button'), (button) => `${button.textContent}${button.getAttribute('aria-pressed') === 'true' ? ' (on)' : ''}`),
		links: Array.from(report.querySelectorAll('a.paperless-sync-entry-file'), (link) => link.getAttribute('href').replace(/^.*(?=\/apps\/files\/)/, '')),
		region: `${report.querySelector('#paperless-sync-report-actions').getAttribute('role')} ${report.querySelector('#paperless-sync-report-actions').tabIndex}`,
	}))
	const shown = await shownReport()
	const expected = {
		title: 'Run report',
		counts: ['Errors 2', 'Exported 1'],
		rest: '11 unchanged, 1 skipped',
		badges: ['Error', 'Error', 'Export'],
		filters: ['All3 (on)', 'Error2', 'Export1'],
		links: ['/apps/files/?dir=%2FDocuments%2FPaperless%2FArchive'],
		region: 'region 0',
	}
	expect(JSON.stringify(shown) === JSON.stringify(expected), `The report must show ${JSON.stringify(expected)}, not ${JSON.stringify(shown)}`)
	await page.locator('#paperless-sync-report-filters button[data-filter="export"]').click()
	const filtered = await shownReport()
	expect(JSON.stringify(filtered.badges) === '["Export"]' && filtered.filters[2] === 'Export1 (on)', `The filter must show the export alone: ${JSON.stringify(filtered)}`)
	await page.locator('#paperless-sync-report-filters button[data-filter=""]').click()
	// "Copy report" copies the heading, the counts and the lines in English, for a bug report.
	// The page of the check is plain HTTP, where the browser has no Clipboard API, so the page
	// copies the text that it selects; the check takes the text from the copy command.
	await page.evaluate(() => {
		document.execCommand = (command) => {
			window.copiedReport = command === 'copy' ? document.querySelector('.paperless-sync-copy-area').value : ''
			return command === 'copy'
		}
	})
	await page.locator('#paperless-sync-report-copy').click()
	await page.waitForFunction(() => document.querySelector('#paperless-sync-message').textContent === 'The report is copied to the clipboard.')
	const copied = await page.evaluate(() => window.copiedReport)
	expect(
		copied.startsWith('Run report\nRun, finished ') && copied.includes('\nErrors: 2, Exported: 1\n11 unchanged, 1 skipped\n\nEXPORT P9: Documents/Paperless/Archive/P9.pdf\nERROR: P7: Synthetic failure.\n'),
		`The copied report must have its heading, its counts and its lines: ${copied}`,
	)
	console.log('Settings: the report shows the errors first, only the counts that are not 0, a filter for each kind, links to the files and copies itself.')

	// The buttons Copy take the same way, and leave the text selected when the browser refuses.
	const webhookAddress = page.locator('#paperless-sync-webhook-address')
	await page.locator('#paperless-sync-webhook-copy-address').click()
	await page.waitForFunction(() => document.querySelector('#paperless-sync-message').textContent === 'Copied.')
	expect((await page.evaluate(() => window.copiedReport)) === await webhookAddress.inputValue(), 'Copy must copy the webhook URL, also on plain HTTP.')
	await page.evaluate(() => {
		document.execCommand = () => false
	})
	await page.locator('#paperless-sync-webhook-copy-address').click()
	await page.waitForFunction(() => document.querySelector('#paperless-sync-message').textContent.startsWith('Selected: copy it with Ctrl+C'))
	expect(await focused(webhookAddress) && await webhookAddress.evaluate((input) => input.selectionStart === 0 && input.selectionEnd === input.value.length), 'A refused copy must leave the text selected.')
	console.log('Settings: the buttons Copy copy also on plain HTTP, and leave the text selected when the browser refuses.')

	// Errors without an answer of the app: no connection, and a session that ended.
	await page.unroute(`**${STATUS}`)
	await page.route(`**${STATUS}`, (route) => route.abort('failed'))
	await refresh.click()
	await settle()
	expect((await message.textContent()) === 'Nextcloud could not be reached. Check the connection and try again.', `A failed connection must be explained: ${await message.textContent()}`)
	await page.unroute(`**${STATUS}`)
	await page.route(`**${STATUS}`, (route) => route.fulfill({ status: 412, json: { message: 'CSRF check failed' } }))
	await refresh.click()
	await settle()
	expect((await message.textContent()) === 'Your session has expired. Reload the page and try again.', `An ended session must be explained: ${await message.textContent()}`)
	await page.unroute(`**${STATUS}`)
	await refresh.click()
	await settle()
	expect((await message.textContent()) === 'Status refreshed.', `The status must refresh again: ${await message.textContent()}`)
	console.log('Settings: a failed connection and an ended session say what to do.')

	// The next run, the last call of the webhook and the entries of a report, each in every way
	// that the page words it. The routes change only that part of the answers of the server, and
	// Refresh, which asks for the status and the webhook together, brings each answer; once the
	// buttons are free again, the page shows it. So every way runs on purpose: V8 reports a block
	// only when it ran a different number of times than the block around it, and a way that only
	// the timing of a run brought about, such as a next run whose time has just passed, would
	// move the count of the branches of js/settings.js.
	let statusChanges = {}
	let webhookChanges = {}
	await page.route(`**${STATUS}`, async (route) => {
		const response = await route.fetch({ maxRetries: 3 })
		await (response.ok() ? route.fulfill({ status: response.status(), json: { ...(await response.json()), ...statusChanges } }) : route.fulfill({ response }))
	})
	await page.route(`**${SETTINGS}/webhook`, async (route) => {
		if (route.request().method() !== 'GET') {
			await route.continue()
			return
		}
		const response = await route.fetch({ maxRetries: 3 })
		await (response.ok() ? route.fulfill({ status: response.status(), json: { ...(await response.json()), ...webhookChanges } }) : route.fulfill({ response }))
	})
	const refreshed = async (why) => {
		await refresh.click()
		await settle()
		expect((await message.textContent()) === 'Status refreshed.', `${why}: the status must refresh: ${await message.textContent()}`)
	}
	const nextRunLine = page.locator('#paperless-sync-next-run')
	const inSeconds = Math.floor(Date.now() / 1000)
	for (const [nextRun, shown] of [[inSeconds + 3600, /^≈ \S/], [inSeconds - 3600, /^With the next background job$/], [null, /^Off$/]]) {
		statusChanges = { nextRun }
		await refreshed(`A next run of ${nextRun}`)
		const text = await nextRunLine.textContent()
		expect(shown.test(text), `A next run of ${nextRun} must show ${shown}: ${text}`)
	}
	console.log('Settings: the next run shows its time, the next background job once that time has passed, and Off without a schedule.')

	const lastCall = page.locator('#paperless-sync-webhook-last-call')
	const lastCalls = [
		['exported', 'P7 exported.'],
		['moved', 'P7 moved.'],
		['removed', 'the copy of P7 removed, as the settings exclude the document.'],
		['reassigned', 'the copy of P7 removed, as the document goes to another user now.'],
		['tagged', 'the tags of P7 changed.'],
		['unchanged', 'the copy of P7 was current already.'],
		['excluded', 'the settings exclude P7, such as a document in the inbox of Paperless.'],
		['waiting', 'P7 waits until its owner in Paperless is clear, such as that of an upload. A scheduled run handles it then.'],
		['missing', 'Paperless shows no active document P7. A scheduled run handles a document in the trash or deleted.'],
		['queued', 'P7 waits for the next background jobs.'],
		['off', 'nothing changed for P7, as scheduled synchronization or the export is off.'],
		['failed', 'P7 failed: Synthetic failure.'],
	]
	statusChanges = {}
	for (const [result, words] of lastCalls) {
		webhookChanges = { configured: true, lastCall: { at: inSeconds, document: 7, result, message: result === 'failed' ? 'Synthetic failure.' : '' } }
		await refreshed(`A last call that ${result} the document`)
		const text = await lastCall.textContent()
		expect(await lastCall.isVisible() && text.startsWith('Last call, ') && text.endsWith(`: ${words}`), `A last call that ${result} the document must say so: ${text}`)
	}
	// A result of a newer version of the app, which this page doesn't know, shows no line.
	webhookChanges = { configured: true, lastCall: { at: inSeconds, document: 7, result: 'renamed', message: '' } }
	await refreshed('A last call of an unknown result')
	expect(await lastCall.isHidden() && (await lastCall.textContent()) === '', `A last call of an unknown result shows nothing: ${await lastCall.textContent()}`)
	webhookChanges = { configured: false, lastCall: null }
	await refreshed('A webhook without a secret')
	expect(
		(await page.locator('#paperless-sync-webhook-state').textContent()) === 'The webhook is off: it refuses every call until you create its secret.'
			&& (await page.locator('#paperless-sync-webhook-create').textContent()) === 'Create secret'
			&& await page.locator('#paperless-sync-webhook-remove').isHidden(),
		'A webhook without a secret says that it is off, offers to create one and nothing to turn off.',
	)
	webhookChanges = {}
	console.log('Settings: the last call of the webhook says what came of it for each result, shows nothing for an unknown one, and a webhook without a secret says that it is off.')

	// The report of a dry-run with the entries that no other check shows, and one whose dry-run
	// stopped before its end and changed nothing.
	const reportEntries = [
		[{ type: 'tag-renamed', values: { setting: 'excluded_tags', from: 'Private', to: 'Personal', named: 1 } }, 'TAG RENAMED: Paperless renamed the tag Private to Personal, which works as before in "Additional excluded Paperless tags".'],
		[{ type: 'tag-renamed', values: { setting: 'user_tags', from: 'Rent', to: 'Rent, flat', named: 0 } }, 'TAG RENAMED: Paperless renamed the tag Rent to Rent, flat'],
		[{ type: 'tag-renamed', values: { setting: 'inbox_folder_tags', from: 'Taxes', to: 'Taxes 2026', named: 1 } }, 'TAG RENAMED: Paperless renamed the tag Taxes to Taxes 2026, which the folders named Taxes go on giving their files.'],
		[{ type: 'field-renamed', values: { from: 'Nr', to: 'Invoice number' } }, 'FIELD RENAMED: Paperless renamed the custom field Nr to Invoice number, the archive path template takes the new name, and the files stay where they are.'],
		[{ type: 'tag-renamed', values: { setting: 'nextcloud_tags', from: 'rent', to: 'Rent', named: 1 } }, 'TAG RENAMED: Paperless renamed the tag rent to Rent, and the tag of Nextcloud takes the new name and stays on its files.'],
		[{ type: 'user-renamed', values: { from: 'jdoe', to: 'john', user: 'john.doe' } }, 'USER RENAMED: Paperless renamed the user jdoe to john'],
		[{ type: 'excluded-tags-missing', values: { names: 'Drfat', count: 1 } }, 'EXCLUDED TAGS NOT FOUND: Drfat'],
		[{ type: 'remove-excluded', document: 11, path: 'Documents/Paperless/Archive/Excluded [P11].pdf' }, 'REMOVE EXCLUDED P11: Documents/Paperless/Archive/Excluded [P11].pdf'],
		[{ type: 'remove-reassigned', document: 12, path: 'Documents/Paperless/Archive/Reassigned [P12].pdf', user: DELEGATE }, 'REMOVE REASSIGNED P12: Documents/Paperless/Archive/Reassigned [P12].pdf'],
		[{ type: 'scan-incomplete', values: { list: 'documents', received: 40, listed: 41 } }, 'SCAN INCOMPLETE: documents (40 of 41 received)'],
		[{ type: 'scan-incomplete', values: { list: 'trashed documents', received: 2, listed: 3 } }, 'SCAN INCOMPLETE: trashed documents (2 of 3 received)'],
		[{ type: 'trash-empty', values: { missing: 2, scans: 3, deletes: 1 } }, 'TRASH EMPTY: documents of the archive are gone from Paperless (2)'],
		[{ type: 'import-success', path: 'Documents/Paperless/Inbox/Letter.pdf' }, 'IMPORT SUCCESS: Documents/Paperless/Inbox/Letter.pdf'],
		[{ type: 'import-success', path: 'Documents/Paperless/Inbox/Split.pdf', values: { parts: 1 } }, 'IMPORT SUCCESS: Documents/Paperless/Inbox/Split.pdf: split by its barcodes into 1 documents, which stay with the account of the app until someone in Paperless gives them their owner'],
		[{ type: 'import-success', path: 'Documents/Paperless/Inbox/Parts.pdf', values: { parts: 0 } }, 'IMPORT SUCCESS: Documents/Paperless/Inbox/Parts.pdf: split by its barcodes into documents, which stay with the account of the app until someone in Paperless gives them their owner'],
		[{ type: 'documents-waiting', values: { user: DELEGATE, documents: 'P77', count: 1 } }, 'DOCUMENTS WAITING: no archive gets the documents of the account of the app that may come from uploads of ' + DELEGATE + ' until someone in Paperless gives them their owner: P77.'],
		[{ type: 'import-hidden', values: { documents: 'P88, P89', count: 2 } }, 'NO COPY COMES BACK: the account of the app may not view these imported documents, which belong to their user in Paperless now, so no archive gets a copy: P88, P89.'],
		[{ type: 'import-error', path: 'Documents/Paperless/Inbox/Broken.pdf', target: 'Documents/Paperless/Inbox/Error/Broken.pdf' }, 'IMPORT ERROR: Documents/Paperless/Inbox/Broken.pdf'],
		[{ type: 'import-rejected', path: 'Documents/Paperless/Inbox/Twice.pdf' }, 'IMPORT REJECTED: Documents/Paperless/Inbox/Twice.pdf'],
		// Names and reasons with the characters of HTML, which Nextcloud would clean out of a text.
		[{ type: 'import-rejected', path: 'Documents/Paperless/Inbox/Costs <2026> & more.pdf', detail: 'Costs <2026> & more [P412].pdf is a duplicate.' }, 'IMPORT REJECTED: Documents/Paperless/Inbox/Costs <2026> & more.pdf: Costs <2026> & more [P412].pdf is a duplicate.'],
		[{ type: 'tags-unknown', values: { names: '"R&D <new>"', count: 1 } }, 'TAGS UNKNOWN: "R&D <new>"'],
		[{ type: 'fields-unknown', values: { names: 'Type=Invoce', count: 1 } }, 'FOLDERS UNKNOWN: Type=Invoce'],
		[{ type: 'view-renamed', values: { from: 'Taxes', to: 'Taxes 2026' } }, 'SAVED VIEW RENAMED: Paperless renamed the saved view Taxes to Taxes 2026, whose documents the archive mirrors as before.'],
		[{ type: 'copies-go', values: { count: 250, limit: 100 } }, 'COPIES GO (250): the settings or Paperless no longer give the archive their documents.'],
		// As version 1.14.0 stored it.
		[{ type: 'view-copies-go', values: { name: 'Taxes', count: 300, limit: 100 } }, 'COPIES GO: the archive has copies of 300 documents that the saved view Taxes doesn\'t show.'],
		[{ type: 'view-copies-stay', values: { name: 'Taxes', count: 2, reason: 'empty' } }, 'COPIES STAY (2): the saved view Taxes shows no document at all, and an empty view never empties the archive.'],
		[{ type: 'view-copies-stay', values: { name: 'Taxes', count: 1, reason: 'search' } }, 'COPIES STAY (1): the search of Paperless doesn\'t find them at all'],
		[{ type: 'view-copies-stay', values: { name: 'Taxes', count: 3, reason: 'incomplete' } }, 'COPIES STAY (3): the list of the saved view Taxes came back incomplete or changed while the run read it.'],
		[{ type: 'import', path: 'Documents/Paperless/Inbox/Type=Invoice/Power.pdf', values: { documentType: 'Invoice', correspondent: 'Example GmbH', customFields: 'Project=House' } }, 'IMPORT: Documents/Paperless/Inbox/Type=Invoice/Power.pdf (document type: Invoice; correspondent: Example GmbH; custom fields: Project=House)'],
		[{ type: 'import', path: 'Documents/Paperless/Inbox/Scan.pdf', values: { tags: 'Invoices, Taxes' } }, 'IMPORT: Documents/Paperless/Inbox/Scan.pdf'],
		[{ type: 'import', path: 'Documents/Paperless/Inbox/Bill.pdf', values: { tags: 'Household', owner: 'none' } }, 'IMPORT: Documents/Paperless/Inbox/Bill.pdf (tags: Household), without an owner'],
		[{ type: 'import-success', path: 'Documents/Paperless/Inbox/Rent.pdf', document: 88, values: { owner: 'none' } }, 'IMPORT SUCCESS: Documents/Paperless/Inbox/Rent.pdf -> P88, without an owner'],
		[{ type: 'tags', document: 9, path: 'Documents/Paperless/Archive/P9.pdf', values: { added: 'Taxes', removed: 'Rent' } }, 'TAGS P9: +Taxes -Rent'],
	]
	statusChanges = {
		report: {
			dryRun: true,
			unsavedSettings: false,
			completedAt: inSeconds,
			actions: reportEntries.map(([, line]) => line),
			entries: reportEntries.map(([entry]) => entry),
			omittedActions: 0,
		},
	}
	await refreshed('A report with every kind of entry')
	const entryTexts = await page.locator('#paperless-sync-report-entries').evaluate((list) => Array.from(list.querySelectorAll('.paperless-sync-entry-text'), (text) => text.textContent))
	// A run whose batch was full says how many documents wait for the next runs, apart from those
	// that it skips for good.
	const everyEntry = statusChanges
	for (const [counts, words] of [[{ skipped: 3915, postponed: 3900 }, '15 skipped, 3900 wait for the next runs'], [{ skipped: 1, postponed: 1 }, '1 waits for the next runs']]) {
		statusChanges = { report: { ...everyEntry.report, ...counts } }
		await refreshed(`A report with ${words}`)
		expect((await page.locator('#paperless-sync-report-rest').textContent()) === words, `The report must say ${words}: ${await page.locator('#paperless-sync-report-rest').textContent()}`)
	}
	statusChanges = everyEntry
	await refreshed('The report with every kind of entry again')
	// The ID of a document in the report looks it up: the field takes it, and the result is below it.
	const lookedUpIds = []
	await page.route(`**${LOOKUP}?*`, (route) => {
		lookedUpIds.push(new URL(route.request().url()).searchParams.get('id'))
		return route.fulfill({ json: { document: 11, url: 'https://paperless.example.com/documents/11/details', lines: [{ status: 'warning', message: 'It has the tag Private.', setting: 'excluded_tags' }] } })
	})
	await page.getByRole('button', { name: 'Look up P11', exact: true }).click()
	await lookupResult.locator('li').waitFor()
	expect(
		JSON.stringify(lookedUpIds) === '["P11"]' && (await lookupId.inputValue()) === 'P11' && await focused(lookupId) && await lookupResult.isVisible(),
		`The ID of a document in the report must look it up: ${JSON.stringify(lookedUpIds)}`,
	)
	await lookupResult.getByRole('button', { name: 'Go to the setting' }).click()
	expect(await focused(page.locator('#paperless-sync-excluded-tags-input')), 'A line of the lookup must lead to the setting that decides it.')
	await page.unroute(`**${LOOKUP}?*`)
	await lookup.locator('summary').click()
	const expectedTexts = [
		'Paperless renamed the tag Private to Personal: "Additional excluded Paperless tags" takes the new name, and the tag works as before.',
		'Paperless renamed the tag Rent to Rent, flat: it works as before, but "Tags that a user may see" cannot name it, as commas separate its tags. Give the tag a name without a comma.',
		'Paperless renamed the tag Taxes to Taxes 2026: the folders named Taxes go on giving it to their files.',
		'Paperless renamed the custom field Nr to Invoice number: the archive path template takes the new name, and the files stay where they are.',
		'Paperless renamed the tag rent to Rent: the tag of Nextcloud takes the new name and stays on its files.',
		'Paperless renamed the user jdoe to john: "Paperless users with another Nextcloud ID" takes the new name, and their documents go to john.doe as before.',
		'Paperless has no tag named Drfat, which "Additional excluded Paperless tags" names, so it keeps no document out of the archive. Correct the name, or create the tag in Paperless.',
		'The settings leave the document out, with an excluded tag, without a tag to mirror or outside the saved view: its copy is removed.',
		'This user no longer gets the document, as its owner or its permissions in Paperless or the settings changed: this copy is removed.',
		'The list of documents of Paperless came back incomplete or changed while the run read it (40 of 41 received), so no document counts as missing in this run.',
		'The trash of Paperless came back incomplete or changed while the run read it (2 of 3 received), so no document counts as missing in this run.',
		'2 documents of the archive are gone from Paperless, and its trash lists none. Paperless shows in its trash only the documents that the account of the app owns and those without an owner, so documents in the trash of other owners count as missing: their copies are deleted after 3 missing scans in a row, although the documents can still be restored in Paperless. Optional: make the account of the app their owner, and deletions arrive with the next run. This does not go together with per-user ownership.',
		'Paperless imported it.',
		'Paperless split it by its barcodes into 1 document, which stays with the account of the app until someone in Paperless gives it its owner.',
		'Paperless split it by its barcodes into documents, which stay with the account of the app until someone in Paperless gives them their owner.',
		`No archive gets the document P77 of the account of the app, which may come from an upload of ${DELEGATE}, until someone in Paperless gives it its owner.`,
		'The account of the app may not view these imported documents, which belong to their user in Paperless now, so no archive gets a copy: P88, P89. Give the account the permission View on new documents, such as with a workflow of Paperless.',
		'Paperless could not import it, so it moves to the error folder: ',
		'Paperless refused it, so it stays in the inbox until it changes: ',
		'Paperless refused it, so it stays in the inbox until it changes: Costs <2026> & more [P412].pdf is a duplicate.',
		'Paperless shows the account no tag named "R&D <new>", so the files of the inbox go to Paperless without it. Create the tag in Paperless or share it with the account, or turn on "Create missing tags".',
		'Paperless shows the account no document type, correspondent or value of a custom field for the folder Type=Invoce, so its files go to Paperless without it. Correct the folder, create it in Paperless, or share it with the account.',
		'Paperless renamed the saved view Taxes to Taxes 2026: the archive mirrors its documents as before.',
		'The archive loses 250 copies in all, as the settings or Paperless no longer give it their documents. They go to the trash bin of their user in Nextcloud, at most 100 in each run.',
		'The archive loses 300 copies in all, as the settings or Paperless no longer give it their documents. They go to the trash bin of their user in Nextcloud, at most 100 in each run.',
		'Paperless shows no document in the saved view Taxes. An empty view never empties the archive, so 2 copies stay until the view shows a document again.',
		'The saved view Taxes no longer shows 1 document that the search of Paperless does not find at all, as while Paperless builds its search index anew, so its copy stays. If this lasts, run document_index reindex in Paperless.',
		'The list of the saved view Taxes came back incomplete or changed while the run read it, so 3 copies that it does not name stay until the next run.',
		'Document type: Invoice · Correspondent: Example GmbH · Custom fields: Project=House',
		'Tags: Invoices, Taxes',
		'Tags: Household · Without an owner: everyone in Paperless who may view documents sees it.',
		'Paperless imported it as document P88. Without an owner: everyone in Paperless who may view documents sees it.',
		'Tags in Nextcloud added: Taxes · Tags in Nextcloud removed: Rent',
	]
	const missingTexts = expectedTexts.filter((text) => !entryTexts.includes(text))
	expect(missingTexts.length === 0 && entryTexts.length === expectedTexts.length, `The report must word each entry: missing ${JSON.stringify(missingTexts)} in ${JSON.stringify(entryTexts)}`)
	const entryUsers = await page.locator('#paperless-sync-report-entries .paperless-sync-entry-user').allTextContents()
	expect(JSON.stringify(entryUsers) === JSON.stringify([DELEGATE]), `An entry of per-user ownership names its user: ${JSON.stringify(entryUsers)}`)
	statusChanges = { report: { dryRun: true, actions: [], entries: [] } }
	await refreshed('A dry-run that stopped before its end')
	const stopped = await page.locator('#paperless-sync-report').evaluate((report) => [
		report.querySelector('#paperless-sync-report-title').textContent,
		report.querySelector('#paperless-sync-report-meta').textContent,
		report.querySelector('#paperless-sync-report-entries').textContent,
	])
	expect(
		JSON.stringify(stopped) === JSON.stringify(['Dry-run — nothing was changed', 'Dry-run, stopped before its end', 'The run stopped before it changed a file.']),
		`A dry-run that stopped before its end and changed nothing must say so: ${JSON.stringify(stopped)}`,
	)
	statusChanges = {}
	await page.unroute(`**${SETTINGS}/webhook`)
	await page.unroute(`**${STATUS}`)
	await refreshed('The answers of the server again')
	expect((await page.locator('#paperless-sync-webhook-create').textContent()) === 'Create a new secret', 'Without the route, the page shows the webhook as the server keeps it.')
	console.log('Settings: the report words every kind of entry, also without a reason or a document, and a dry-run that stopped before its end and changed nothing.')

	// Disconnect deletes the token and turns off the schedule, and the form shows what
	// stays, as a reload of the page shows it too.
	let question = ''
	page.once('dialog', (dialog) => {
		question = dialog.message()
		dialog.accept()
	})
	await reset.click()
	await settle()
	expect(question.startsWith('Disconnect Paperless? This deletes the stored API token'), `Disconnect must say what it does: ${question}`)
	expect(
		(await message.textContent()) === 'Paperless disconnected: the API token is deleted and scheduled synchronization is off. The other settings and the files are unchanged.',
		`Disconnect failed: ${await message.textContent()}`,
	)
	const disconnected = await form()
	expect(
		disconnected.paperless_url === savedUrl && disconnected.target_user === 'sync-target' && disconnected.base_path === 'Documents/Paperless',
		`Disconnect must keep the connection settings: ${JSON.stringify(disconnected)}`,
	)
	expect(disconnected.permanent_delete === true, 'Disconnect must keep the deletion policy of the administrator.')
	expect(disconnected.enabled === false && disconnected.paperless_local_network === false, 'Disconnect turns off the schedule and the local network.')
	expect(await required() && (await token.getAttribute('placeholder')) === 'Required', 'Without a stored token, the token is required.')
	expect(await unsaved.isHidden(), 'The form shows what the server stored.')
	await page.reload()
	expect((await groupLines()).connection === `open: ${savedUrl} · Not connected yet`, `Without a token, the group of the connection is open, as the next step: ${(await groupLines()).connection}`)
	await showEverySetting(page)
	expect(JSON.stringify(await form()) === JSON.stringify(disconnected), 'After a reload, the form shows the same settings as after Disconnect.')
	console.log('Settings: Disconnect deletes the token and turns off the schedule, and the form shows the settings that stay.')

	// Getting started follows Disconnect: the connection is next again, while the steps that
	// stay done, such as the dry-run, stay done.
	await showGettingStarted.click()
	await expectSteps(['next', 'done', 'done', 'todo', 'done'], 'After Disconnect')
	// Without a token, the connection leads to the setup of the account of the app, which opens.
	await page.locator('[data-step-target="connect"]').click()
	expect(
		await focused(page.locator('#paperless-sync-account-token')) && await page.locator('#paperless-sync-account').evaluate((details) => details.open),
		'Without a saved token, the button of the connection must open the setup of the account and move the focus to its token.',
	)
	await page.locator('#paperless-sync-account').evaluate((details) => { details.open = false })

	await token.fill(TOKEN)
	await localNetwork.check()
	await save.click()
	await settle()
	expect((await message.textContent()) === SAVED, `Connecting again failed: ${await message.textContent()}`)
	expect(!(await schedule.isChecked()), 'The schedule stays off, as run.sh saved it.')
	console.log('Settings: connecting again needs the token and the local network.')

	// And connecting again and the schedule as they happen, which a screen reader hears.
	await expectSteps(['done', 'done', 'done', 'next', 'done'], 'After connecting again')
	expect(
		(await announcement.textContent()) === 'Step done: Connect to Paperless. Next step: Turn on scheduled synchronization.',
		`A screen reader must hear that the connection is done and what comes next: ${await announcement.textContent()}`,
	)
	await schedule.check()
	await save.click()
	await settle()
	expect((await message.textContent()) === SAVED, `Turning on the schedule failed: ${await message.textContent()}`)
	await expectSteps(['done', 'done', 'done', 'done', 'done'], 'With the schedule on')
	expect((await announcement.textContent()) === 'Step done: Turn on scheduled synchronization. Every step is done.', `A screen reader must hear the last step: ${await announcement.textContent()}`)
	await schedule.uncheck()
	await save.click()
	await settle()
	expect((await message.textContent()) === SAVED_UNTESTED && !(await schedule.isChecked()), `Turning the schedule off again failed: ${await message.textContent()}`)
	await expectSteps(['done', 'done', 'done', 'next', 'done'], 'With the schedule off again')
	console.log('Settings: Getting started follows Disconnect, connecting again and the schedule, and a screen reader hears each step that is done.')

	// The webhook of Paperless, whose secret run.sh created: a new secret replaces it, after a
	// question, and the page shows it this once, selected for copying; a reload has it no more.
	const webhookCreate = page.locator('#paperless-sync-webhook-create')
	const webhookSecret = page.locator('#paperless-sync-webhook-secret')
	expect((await webhookCreate.textContent()) === 'Create a new secret', `run.sh created the secret of the webhook: ${await webhookCreate.textContent()}`)
	expect(await page.locator('#paperless-sync-webhook-remove').isVisible(), 'A webhook with a secret can be turned off.')
	expect(await webhookSecret.isHidden(), 'The page shows no secret before one is created.')
	let webhookQuestion = ''
	page.once('dialog', (dialog) => {
		webhookQuestion = dialog.message()
		dialog.accept()
	})
	await webhookCreate.click()
	await settle()
	expect(webhookQuestion.startsWith('Create a new secret? The secret before stops working at once'), `A new secret must say what it does: ${webhookQuestion}`)
	expect((await message.textContent()) === 'Secret created. Copy it now: it is shown only this once.', `Creating the secret failed: ${await message.textContent()}`)
	const secret = await webhookSecret.inputValue()
	expect(/^[A-Za-z0-9]{48}$/.test(secret) && await focused(webhookSecret), 'The new secret shows once, with the focus on it for copying.')
	await page.reload()
	await showEverySetting(page)
	expect(await webhookSecret.isHidden() && !(await page.content()).includes(secret), 'After a reload, the page has the secret no more.')
	expect((await page.locator('#paperless-sync-webhook-state').textContent()) === 'The webhook accepts calls with its secret.', 'The webhook keeps its new secret.')
	console.log('Settings: a new secret of the webhook replaces the old one, shows once, and a reload has it no more.')

	// The token of the health check of a monitor: the page shows it this once, selected for
	// copying, and revokes it after a question. A scenario before may have left one, which a new
	// token replaces after a question too.
	const healthCreate = page.locator('#paperless-sync-health-create')
	const healthRemove = page.locator('#paperless-sync-health-remove')
	const healthToken = page.locator('#paperless-sync-health-token')
	const healthState = page.locator('#paperless-sync-health-state')
	const healthQuestions = []
	const answerHealthQuestion = (dialog) => {
		healthQuestions.push(dialog.message())
		dialog.accept()
	}
	page.on('dialog', answerHealthQuestion)
	const hadHealthToken = await healthRemove.isVisible()
	expect(await healthToken.isHidden(), 'The page shows no token of the health check before one is created.')
	await healthCreate.click()
	await settle()
	expect(hadHealthToken === (healthQuestions.length === 1), `Only a token that replaces one asks first: ${healthQuestions}`)
	expect((await message.textContent()) === 'Token created. Copy it now: it is shown only this once.', `Creating the token failed: ${await message.textContent()}`)
	const healthTokenValue = await healthToken.inputValue()
	expect(/^[A-Za-z0-9]{48}$/.test(healthTokenValue) && await focused(healthToken), 'The new token shows once, with the focus on it for copying.')
	expect((await healthCreate.textContent()) === 'Create a new token' && await healthRemove.isVisible(), 'A health check with a token offers a new one and its revocation.')
	expect((await healthState.textContent()) === 'The health check answers calls with its token.', `The health check keeps its token: ${await healthState.textContent()}`)
	await healthRemove.click()
	await settle()
	expect((healthQuestions.at(-1) || '').startsWith('Revoke the token? The health check refuses the calls of the monitor'), `Revoking the token must say what it does: ${healthQuestions}`)
	expect((await message.textContent()) === 'The token is revoked.', `Revoking the token failed: ${await message.textContent()}`)
	expect(await healthToken.isHidden() && (await healthToken.inputValue()) === '' && await healthRemove.isHidden(), 'A revoked token leaves the page.')
	expect((await healthState.textContent()) === 'The health check is off: it refuses every call until you create its token.', `The health check is off again: ${await healthState.textContent()}`)
	page.off('dialog', answerHealthQuestion)
	console.log('Settings: the token of the health check shows once, and is revoked after a question.')

	// The setup of the account of the app in Paperless: Enter in its fields sets the account up
	// instead of saving the form without it, the settings are saved with the token of the new
	// account, and the token of the superuser leaves its field. A second setup asks before it
	// changes the user, and a token that Paperless refuses gets the focus.
	const accountToken = page.locator('#paperless-sync-account-token')
	const accountUsername = page.locator('#paperless-sync-account-username')
	const accountCreate = page.locator('#paperless-sync-account-create')
	expect((await accountUsername.inputValue()) === 'nextcloud-sync', 'The setup suggests the username nextcloud-sync.')
	await page.locator('#paperless-sync-account').evaluate((details) => {
		details.open = true
	})
	await accountUsername.fill('e2e-browser')
	await accountToken.fill(SUPERUSER_TOKEN)
	await accountToken.press('Enter')
	const created = await messageAfter('Creating the account in Paperless…')
	await settle()
	expect(created.startsWith('Paperless Sync created the account e2e-browser in Paperless and saved the settings with its token.'), `The setup must say what it did: ${created}`)
	expect((await accountToken.inputValue()) === '' && !(await page.content()).includes(SUPERUSER_TOKEN), 'The token of the superuser leaves the page.')
	expect(await checklist.isVisible() && (await page.locator('.paperless-sync-check--failed').count()) === 0, 'The checklist of the new account fails nowhere.')
	expect(await unsaved.isHidden() && !(await required()), 'The settings are saved, with a token.')
	let existing = ''
	page.once('dialog', (dialog) => {
		existing = dialog.message()
		dialog.dismiss()
	})
	await accountToken.fill(SUPERUSER_TOKEN)
	await accountCreate.click()
	await settle()
	expect(existing.startsWith('The user e2e-browser exists in Paperless already. Updating it gives it exactly these permissions: View for Documents,'), `A second setup must ask first: ${existing}`)
	expect((await message.textContent()).startsWith('The user exists in Paperless already and stays as it is.') && await focused(accountUsername), 'Dismissing the question keeps the user.')
	page.once('dialog', (dialog) => dialog.accept())
	await accountCreate.click()
	await settle()
	expect((await message.textContent()).startsWith('Paperless Sync updated the account e2e-browser in Paperless'), `Agreeing updates the user: ${await message.textContent()}`)
	await accountToken.fill('e2e-unknown-token')
	await accountCreate.click()
	await settle()
	expect((await message.textContent()).startsWith('Paperless refused this token (HTTP 401).') && await focused(accountToken), `A refused token must get the focus: ${await message.textContent()}`)
	await accountToken.fill('')
	await page.locator('#paperless-sync-account').evaluate((details) => {
		details.open = true
	})
	// The checks after this one use the token of the account of the guide again.
	await token.fill(TOKEN)
	await save.click()
	await settle()
	expect((await message.textContent()) === SAVED, `The token of the account must connect again: ${await message.textContent()}`)
	console.log('Settings: the setup of the account creates it, asks before it updates a user, and keeps no token of the superuser.')

	// The questions of the page are in the language of the administrator.
	await setLanguage('de')
	try {
		await page.reload()
		await showEverySetting(page)
		let german = ''
		page.once('dialog', (dialog) => {
			german = dialog.message()
			dialog.dismiss()
		})
		await reset.click()
		expect(german.startsWith('Paperless trennen? Das gespeicherte API-Token wird gelöscht'), `The question must be German: ${german}`)
		expect((await save.textContent()) === 'Speichern', `The save button must be German: ${await save.textContent()}`)
		expect(!(await required()), 'Dismissing the question keeps the token.')
		console.log('Settings: the questions of the page are in the language of the administrator.')

		// So are the Help links, which open the German guide, at the same parts as in English.
		const germanHelpLinks = await page.locator('.paperless-sync-help').evaluateAll((links) => links.map((link) => [link.href, link.getAttribute('aria-label')]))
		expect(
			germanHelpLinks.length === helpLinks.length
				&& germanHelpLinks.every(([href, label], index) => href === helpLinks[index][0].replace('/paperless-sync/guide.html#', '/paperless-sync/de/guide.html#') && label.startsWith('Hilfe zu ')),
			`The Help links must open the German guide: ${JSON.stringify(germanHelpLinks)}`,
		)
		console.log('Settings: the Help links open the guide in the language of the administrator.')

		// The times of the runs are in the format of the locale of Nextcloud, not in that of the
		// browser, which is en-US here and would write "Oct 14, 2026".
		await page.waitForFunction(() => /\d/.test(document.querySelector('#paperless-sync-last-ended').textContent), null, { timeout: 10000 })
		const time = await page.locator('#paperless-sync-last-ended').textContent()
		expect(/^\d{1,2}\.\d{1,2}\.\d{4}/.test(time), `The time of the last run must be in the German format: ${time}`)
		console.log('Settings: the times of the runs are in the format of the locale of Nextcloud.')

		// The report is German too, but for the lines of the errors, which stay as the run wrote them.
		await page.route(`**${STATUS}`, (route) => route.fulfill(finishedStatus))
		await refresh.click()
		await page.waitForFunction(() => document.querySelector('#paperless-sync-report-title').textContent === 'Laufbericht')
		const germanReport = await page.locator('#paperless-sync-report').evaluate((report) => [
			...Array.from(report.querySelectorAll('.paperless-sync-badge'), (badge) => badge.textContent),
			report.querySelector('#paperless-sync-report-rest').textContent,
			report.querySelector('#paperless-sync-report-copy').textContent,
		])
		const germanExpected = ['Fehler', 'Fehler', 'Export', '11 unverändert, 1 übersprungen', 'Bericht kopieren']
		expect(JSON.stringify(germanReport) === JSON.stringify(germanExpected), `The report must be German: ${JSON.stringify(germanReport)}`)
		await page.unroute(`**${STATUS}`)
		console.log('Settings: the report is in the language of the administrator.')

		// So is what the server refuses, and the setting that it names gets the focus. The
		// browser checks the numbers itself, so a URL that only the server refuses.
		const urlBefore = await url.inputValue()
		await url.fill('ftp://paperless-mock:8080')
		await token.fill(TOKEN)
		await save.click()
		await settle()
		const refusal = await message.textContent()
		expect(refusal === 'Die Paperless-Adresse muss HTTP oder HTTPS verwenden.', `The refusal must be German: ${refusal}`)
		expect(await focused(url), 'The focus must move to the setting that the refusal names.')
		await url.fill(urlBefore)
		await token.fill('')
		console.log('Settings: what the server refuses is in the language of the administrator, and the setting that it names gets the focus.')
	} finally {
		await setLanguage('en')
	}

	// The warning on top of the page that the runs fail is from when the page loaded: it stays while
	// no run has succeeded since, and goes with the first status of one that did.
	await setValue('status_failures', JSON.stringify({ runs: 3, since: 1787909405, failed: true, errors: 0, error: 'A synthetic failure of <b>P7</b>.' }))
	try {
		await page.goto(`${BASE_URL}${PAGE}`)
		const warning = page.locator('[data-health="runs"]')
		await warning.waitFor()
		const warned = await warning.textContent()
		expect(warned.includes('The last 3 runs of Paperless Sync failed, the last one with: A synthetic failure of <b>P7</b>.'), `The warning must name the error as it is written: ${warned}`)
		const current = await page.evaluate(async (address) => (await fetch(address, { headers: { Accept: 'application/json', 'OCS-APIRequest': 'true' } })).json(), STATUS)
		for (const [lastSuccess, shown] of [[current.lastSuccess, true], [current.lastSuccess + 60, false]]) {
			await page.route(`**${STATUS}`, (route) => route.fulfill({ json: { ...current, lastSuccess, state: 'completed' } }))
			const answered = page.waitForResponse(`**${STATUS}`)
			await refresh.click()
			await answered
			await page.locator('#paperless-sync-refresh-status:enabled').waitFor()
			await warning.waitFor({ state: shown ? 'visible' : 'hidden' })
			await page.unroute(`**${STATUS}`)
		}
	} finally {
		await setValue('status_failures', null)
	}
	console.log('Settings: the warning that the runs fail names the error as it is written, and goes once a run has succeeded.')

	// A member of the delegated group has the page as an administrator has it. The fields of the
	// target user and the groups answer them too, and don't call a user who exists unknown.
	const delegated = await browser.newPage({ viewport: { width: 1280, height: 900 } })
	await delegated.goto(`${BASE_URL}/index.php/login`)
	await delegated.locator('input[name="user"]').fill(DELEGATE)
	await delegated.locator('input[name="password"]').fill(PASSWORD)
	await delegated.locator('input[name="password"]').press('Enter')
	await delegated.waitForURL((address) => !address.pathname.endsWith('/login'))
	await delegated.goto(`${BASE_URL}${PAGE}`)
	const delegatedSave = delegated.locator('#paperless-sync-save')
	await delegatedSave.waitFor()
	await showEverySetting(delegated)
	expect(await delegated.locator('#paperless-sync-delegation-hint').isVisible(), 'The page says what a delegation gives.')
	const delegatedTarget = delegated.locator('#paperless-sync-target-user')
	const delegatedTargetUser = await delegatedTarget.inputValue()
	const delegatedUsers = delegated.locator('#paperless-sync-target-user-options [role="option"]')
	await delegatedTarget.fill('sync')
	await delegatedUsers.first().waitFor()
	const usersOfTheDelegate = await delegatedUsers.allTextContents()
	expect(JSON.stringify(usersOfTheDelegate) === JSON.stringify(['sync-target']), `The target user must offer the users to a delegate as well: ${JSON.stringify(usersOfTheDelegate)}`)
	const otherUser = delegated.waitForResponse((response) => response.url().endsWith('/settings/users/e2e-other'))
	await delegatedTarget.fill('e2e-other')
	await delegatedTarget.press('Tab')
	expect((await otherUser).ok(), 'A user who exists must be known to a delegate as well.')
	const delegatedHint = delegated.locator('#paperless-sync-target-user-hint')
	expect((await delegatedHint.textContent()) === '' && (await delegatedTarget.getAttribute('aria-invalid')) === null, `A user who exists must not be marked: ${await delegatedHint.textContent()}`)
	await delegatedTarget.fill(delegatedTargetUser)
	await delegatedTarget.press('Tab')
	const delegatedGroup = delegated.locator('#paperless-sync-send-group')
	const delegatedSendGroup = await delegatedGroup.inputValue()
	await delegatedGroup.fill('e2e-del')
	const delegatedGroups = delegated.locator('#paperless-sync-send-group-options [role="option"]')
	await delegatedGroups.first().waitFor()
	expect((await delegatedGroups.first().textContent()) === 'e2e-delegates', `The group that may send files must offer the groups to a delegate as well: ${await delegatedGroups.first().textContent()}`)
	await delegatedGroup.fill(delegatedSendGroup)
	await delegatedGroup.press('Escape')
	const settleDelegated = () => delegated.locator('#paperless-sync-save:enabled').waitFor()
	await delegated.locator('#paperless-sync-test').click()
	await settleDelegated()
	const delegatedPaperless = await delegated.locator('[data-check="paperless"]').evaluate((line) => line.className)
	expect(delegatedPaperless.includes('paperless-sync-check--passed'), `A delegate must test the connection: ${delegatedPaperless}`)
	await delegatedSave.click()
	await settleDelegated()
	const delegatedMessage = await delegated.locator('#paperless-sync-message').textContent()
	expect([SAVED, SAVED_UNTESTED].includes(delegatedMessage), `A delegate must save the settings: ${delegatedMessage}`)
	await delegated.locator('#paperless-sync-dry-run').click()
	await settleDelegated()
	await delegated.locator('#paperless-sync-report-meta').filter({ hasText: /^Dry-run, finished/ }).waitFor({ timeout: 5000 })
	await delegated.context().close()
	console.log('Settings: a member of the delegated group picks a user and a group, tests the connection, saves and starts a dry-run.')
} catch (error) {
	await browser.keep(error)
	throw error
} finally {
	await browser.close()
}
console.log(`Settings: every check passes, after ${Math.round((Date.now() - started) / 1000)} s.`)
