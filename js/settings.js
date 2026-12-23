/**
 * SPDX-FileCopyrightText: 2026 Dennis Otto
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

(function() {
	'use strict'

	function translate(text, parameters) {
		// Every text of this page goes into textContent, an attribute or a question of the browser,
		// never into HTML. So the parameters stay as they are: escaped for HTML or cleaned as HTML,
		// which Nextcloud does unless it is told not to, a name such as "Costs <2026>" would change.
		if (window.t) {
			return window.t('paperless_sync', text, parameters, undefined, { escape: false, sanitize: false })
		}
		return text.replace(/{(\w+)}/g, function(placeholder, name) {
			return parameters && name in parameters ? String(parameters[name]) : placeholder
		})
	}

	function translatePlural(singular, plural, count, parameters) {
		if (window.n) {
			return window.n('paperless_sync', singular, plural, count, parameters, { escape: false, sanitize: false })
		}
		return translate(count === 1 ? singular : plural, parameters).replace('%n', String(count))
	}

	// The locale of Nextcloud for dates and times, which the administrator chose in the personal
	// settings and the page names on its html element, such as de_DE, or else its language: that of
	// the browser may be another one. A name that the browser doesn't know leaves it to the browser.
	function nextcloudLocale() {
		const html = document.documentElement
		for (const name of [html.dataset.locale, html.lang]) {
			const tag = (name || '').replace(/@.*$/, '').replace(/_/g, '-')
			try {
				if (tag !== '' && Intl.DateTimeFormat.supportedLocalesOf([tag]).length > 0) {
					return tag
				}
			} catch {
				// Not a language tag, such as a name of Nextcloud that the browser can't read.
			}
		}
		return undefined
	}

	// What the server put into the page, as @nextcloud/initial-state reads it: the status of the
	// last run, and the stored configuration without the token.
	// Nextcloud 36 and newer render the states of every app as one JSON document, in
	// <script type="application/json" id="initial-state">, grouped by app and key; the older
	// ones JSON in Base64, in a hidden input of each key.
	function initialState(key) {
		try {
			const states = document.getElementById('initial-state')
			if (states) {
				const value = JSON.parse(states.textContent).paperless_sync?.[key]
				return value === undefined ? null : value
			}
			const input = document.getElementById('initial-state-paperless_sync-' + key)
			if (!input) {
				return null
			}
			const bytes = Uint8Array.from(window.atob(input.value), function(character) {
				return character.charCodeAt(0)
			})
			return JSON.parse(new TextDecoder().decode(bytes))
		} catch {
			return null
		}
	}

	// The answer of Nextcloud to a request to a route with #[PasswordConfirmationRequired] while the
	// password of the administrator wasn't confirmed in the last 30 minutes.
	const PASSWORD_CONFIRMATION_REQUIRED = 'Password confirmation is required'

	// Nextcloud's own dialog asks for the password and confirms it with the server.
	function confirmPassword() {
		return new Promise(function(resolve, reject) {
			const confirmation = window.OC.PasswordConfirmation
			const notConfirmed = function() {
				reject(new Error(translate('Your password was not confirmed, so nothing was changed.')))
			}
			if (!confirmation) {
				notConfirmed()
				return
			}
			confirmation.requirePasswordConfirmation(resolve, {}, notConfirmed)
		})
	}

	// An error with the text for the page, the HTTP status of the answer, 0 without one, the
	// setting that the text names as the way out, if any, and the lines of the connection
	// checklist that the answer had, if any.
	function requestError(text, status, setting, checks) {
		const error = new Error(text)
		error.status = status
		error.setting = setting
		error.checks = checks
		return error
	}

	// The data of an answer, or null when it has none. The app answers with JSON; a proxy, the web
	// server or a login page in between answer with HTML, which the page never shows.
	async function answerData(response) {
		if (!(response.headers.get('Content-Type') || '').includes('application/json')) {
			return null
		}
		try {
			const data = await response.json()
			return data !== null && typeof data === 'object' ? data : null
		} catch {
			return null
		}
	}

	// A request to Nextcloud with the request token of the page. options.confirmed tells the request
	// again after the password was confirmed.
	async function request(url, method, body, options = {}) {
		let response
		try {
			response = await window.fetch(url, {
				method,
				credentials: 'same-origin',
				headers: {
					Accept: 'application/json',
					'Content-Type': 'application/json',
					requesttoken: window.OC.requestToken,
				},
				body: body === undefined ? undefined : JSON.stringify(body),
			})
		} catch {
			// fetch() fails only when no answer arrives: the network or Nextcloud is down.
			throw requestError(translate('Nextcloud could not be reached. Check the connection and try again.'), 0)
		}
		const data = await answerData(response)
		if (response.status === 403 && data !== null && data.message === PASSWORD_CONFIRMATION_REQUIRED && !options.confirmed) {
			await confirmPassword()
			return request(url, method, body, { confirmed: true })
		}
		if (response.ok && data !== null) {
			return data
		}
		// Nextcloud's answers when the session ended, "Current user is not logged in", and when the
		// request token of the page is no longer valid, "CSRF check failed".
		if (response.status === 401 || response.status === 412) {
			throw requestError(translate('Your session has expired. Reload the page and try again.'), response.status)
		}
		if (data !== null && typeof data.message === 'string' && data.message !== '') {
			throw requestError(data.message, response.status, data.setting, data.checks)
		}
		throw requestError(translate('The server answered with status {status}.', { status: response.status }), response.status)
	}

	// A text field that offers the options of a list below it while the administrator types, as the
	// combobox of WAI-ARIA 1.2 with a list does. The focus stays in the field, and the option that
	// the arrow keys reach is its active descendant: Enter or a click picks it, Escape closes the
	// list. A click into the field or the down arrow opens the list as well. search(text) answers
	// the options for the text of the field, each with its value, its label and a note, which may
	// be empty; pick(option) takes the one that was picked.
	function combobox(input, listbox, search, pick) {
		let options = []
		let active = -1
		// Each search counts up, so that the answer of an earlier one, which may arrive later,
		// changes nothing; closing the list counts up as well.
		let generation = 0
		let timer = 0

		function isOpen() {
			return !listbox.hidden
		}

		function activate(index) {
			active = index
			Array.from(listbox.children).forEach(function(item, position) {
				item.setAttribute('aria-selected', String(position === index))
			})
			if (index < 0) {
				input.removeAttribute('aria-activedescendant')
				return
			}
			const item = listbox.children[index]
			input.setAttribute('aria-activedescendant', item.id)
			item.scrollIntoView({ block: 'nearest' })
		}

		function close() {
			window.clearTimeout(timer)
			generation++
			listbox.hidden = true
			input.setAttribute('aria-expanded', 'false')
			activate(-1)
		}

		function show(found, first) {
			options = found
			if (found.length === 0) {
				close()
				return
			}
			listbox.replaceChildren(...found.map(function(option, index) {
				const item = document.createElement('li')
				item.id = listbox.id + '-' + index
				item.className = 'paperless-sync-option'
				item.setAttribute('role', 'option')
				const label = document.createElement('span')
				label.textContent = option.label
				item.append(label)
				if (option.note) {
					const note = document.createElement('span')
					note.className = 'paperless-sync-option-note'
					note.textContent = option.note
					item.append(' ', note)
				}
				return item
			}))
			listbox.hidden = false
			input.setAttribute('aria-expanded', 'true')
			activate(first ? 0 : -1)
		}

		// Searches after a short pause of the typing, and shows the options while the field has the
		// focus; first activates the first option, as the down arrow does when it opens the list.
		function update(delay, first) {
			window.clearTimeout(timer)
			const current = ++generation
			timer = window.setTimeout(async function() {
				const found = await search(input.value.trim())
				if (current === generation && document.activeElement === input) {
					show(found, first)
				}
			}, delay)
		}

		function choose(index) {
			const option = options[index]
			close()
			pick(option)
		}

		input.addEventListener('keydown', function(event) {
			// The keys of an input method, such as Enter that takes a word of Chinese, are its own.
			if (event.isComposing) {
				return
			}
			if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
				event.preventDefault()
				if (!isOpen()) {
					update(0, event.key === 'ArrowDown')
					return
				}
				const count = options.length
				activate(event.key === 'ArrowDown' ? (active + 1) % count : (active <= 0 ? count : active) - 1)
			} else if (event.key === 'Enter' && isOpen() && active >= 0) {
				// Picks the option instead of submitting the form.
				event.preventDefault()
				choose(active)
			} else if (event.key === 'Escape' && isOpen()) {
				event.preventDefault()
				event.stopPropagation()
				close()
			}
		})
		input.addEventListener('input', function() {
			update(200, false)
		})
		input.addEventListener('click', function() {
			if (!isOpen()) {
				update(0, false)
			}
		})
		input.addEventListener('blur', close)
		// A press on the list keeps the focus in the field, so that the field doesn't lose it before
		// the click picks the option.
		listbox.addEventListener('mousedown', function(event) {
			event.preventDefault()
		})
		listbox.addEventListener('click', function(event) {
			const item = event.target.closest('[role="option"]')
			if (item !== null) {
				choose(Array.prototype.indexOf.call(listbox.children, item))
			}
		})
		return { close }
	}

	document.addEventListener('DOMContentLoaded', function() {
		const root = document.getElementById('paperless-sync-settings')
		if (!root) {
			return
		}
		// The elements of the page, only inside its root.
		function element(name) {
			return root.querySelector('#paperless-sync-' + name)
		}
		const form = element('form')
		const paperlessUrl = element('paperless-url')
		const token = element('token')
		const schedule = root.querySelector('[data-setting="enabled"]')
		const save = element('save')
		const test = element('test')
		// The setup of the account of the app in Paperless: the token of a superuser of Paperless,
		// which no setting holds, and the username of the account.
		const accountToken = element('account-token')
		const account = element('account')
		const accountUsername = element('account-username')
		const accountCreate = element('account-create')
		const checks = element('checks')
		const checksList = element('checks-list')
		const dryRun = element('dry-run')
		const run = element('run')
		const reset = element('reset')
		const refresh = element('refresh-status')
		const rewrite = element('rewrite')
		const unsaved = element('unsaved')
		const message = element('message')
		const report = element('report')
		const reportTitle = element('report-title')
		const reportCopy = element('report-copy')
		const reportSummary = element('report-summary')
		const reportRest = element('report-rest')
		const reportFilters = element('report-filters')
		const reportEntries = element('report-entries')
		const reportMeta = element('report-meta')
		const reportBrief = element('report-brief')
		const reportOmitted = element('report-omitted')
		const reportUsers = element('report-users')
		const reportUsersList = element('report-users-list')
		const ownership = element('ownership')
		const uploadOwner = element('upload-owner')
		const lastState = element('last-state')
		const running = element('running')
		const progress = element('progress')
		const lastEnded = element('last-ended')
		const lastSuccess = element('last-success')
		const runsWarning = root.querySelector('[data-health="runs"]')
		const nextRun = element('next-run')
		const paperlessVersion = element('paperless-version')
		const errors = element('errors')
		const errorsTitle = element('errors-title')
		const errorsList = element('errors-list')
		const errorsSetting = element('errors-setting')
		const openAll = element('open-all')
		const pathTemplate = element('path-template')
		const includedTagsInput = element('included-tags-input')
		const savedView = element('view')
		const savedViewFold = element('saved-view')
		const savedViewStatus = element('view-status')
		const preview = element('path-preview')
		const previewStatus = element('path-preview-status')
		const previewList = element('path-preview-list')
		const previewStoragePaths = element('path-preview-storage-paths')
		const targetUser = element('target-user')
		const webhookCreate = element('webhook-create')
		const webhookRemove = element('webhook-remove')
		const webhookState = element('webhook-state')
		const webhookLastCall = element('webhook-last-call')
		const webhookSecretField = element('webhook-secret-field')
		const webhookSecret = element('webhook-secret')
		const healthCreate = element('health-create')
		const healthRemove = element('health-remove')
		const healthState = element('health-state')
		const healthTokenField = element('health-token-field')
		const healthToken = element('health-token')
		const gettingStarted = element('getting-started')
		const gettingStartedTitle = element('getting-started-title')
		const gettingStartedShow = element('getting-started-show')
		const gettingStartedHide = element('getting-started-hide')
		const gettingStartedEstimate = element('getting-started-estimate')
		const gettingStartedComplete = element('getting-started-complete')
		const gettingStartedAnnouncement = element('getting-started-announcement')
		const statusRegion = element('status')
		const buttons = [save, test, accountCreate, dryRun, run, reset, refresh, rewrite, webhookCreate, webhookRemove, healthCreate, healthRemove]
		// The bar of the buttons sticks to the bottom of the window, and css/settings.css keeps its
		// height free below a control that the focus moves to, so that the bar never covers it. The
		// bar grows with its message and wraps on a narrow screen, so the page measures it.
		const actions = root.querySelector('.paperless-sync-actions')
		if (actions !== null && window.ResizeObserver) {
			new window.ResizeObserver(function() {
				root.style.setProperty('--paperless-sync-actions-height', Math.ceil(actions.getBoundingClientRect().height) + 'px')
			}).observe(actions)
		}
		// The settings that the connection checklist depends on: a change of one outdates its lines.
		const checkedSettings = ['paperless_url', 'paperless_local_network', 'target_user', 'base_path', 'export_enabled', 'saved_view', 'inbox_enabled', 'inbox_folder_tags', 'inbox_tags', 'inbox_create_tags', 'send_group', 'ownership', 'user_map', 'user_group', 'user_tags', 'upload_owner']
		// While a run is queued or active, the page asks for its status: after a change of the state
		// three times every second, so that a run that a worker of Nextcloud starts at once shows at
		// once, then every five seconds, and after five minutes in the same state every thirty
		// seconds, as long as the run takes.
		const quickPolls = 3
		const quickPollInterval = 1000
		const pollInterval = 5000
		const slowPollInterval = 30000
		const pollLimit = 60
		let pollTimer = 0
		let polls = 0
		let watchedState = ''
		// "Synchronize now" queued a run in a background job; the page says how it ended, once the
		// status shows its end.
		let awaitedRun = false
		// Whether the page has said that a run by hand waits for background jobs that don't start it.
		let stallShown = false
		// When the last run succeeded, as the status said it when the page loaded.
		let successAtLoad = null
		// The status answers in any order, and a dry-run answers with a report newer than every
		// status asked for before its answer: each status that the page asks for, and each answer
		// that brings a newer status or report, takes the next number, and an answer to a status
		// asked for before the one that the page shows would show an older one again, such as the
		// report from before a dry-run in place of the report of that dry-run.
		let statusAsked = 0
		let statusShown = 0
		let busy = false
		// The settings that the server stored, as settings() reads them from the form, to tell
		// unsaved changes.
		let savedSettings = ''
		// The same by the names of the settings, to tell the groups with unsaved changes.
		let savedValues = {}
		// Whether the server holds a token, and the URL that it belongs to. The server sends the
		// stored token only there, so another URL needs the token again.
		let tokenConfigured = false
		let savedUrl = ''
		// The saved target user: the report opens the folder of a file in the Files app when the
		// administrator who reads it is that user, the owner of the archive.
		let savedTargetUser = ''
		// The report on the page, which "Copy report" copies, the kind of changes that its list
		// shows, or '' for all, and what it was drawn from: the status of an active run, which the
		// page asks for again and again, draws the same report only once, so that a filter keeps
		// the keyboard focus.
		let shownReport = null
		let reportFilter = ''
		let drawnReport = ''
		// The state of the last run as the server last sent it. A run shows that it is running
		// before the server answers; when the status can't be refreshed after it, the status
		// shows this state again, not a run that never ends.
		let serverState = lastState.dataset.state || 'never-run'
		// The settings that decide the path of a document, or whether a run skips it, which the
		// preview of the path template sends, as SettingsController::preview() takes them. A change
		// of one of them shows the paths anew, once the typing pauses for previewDelay.
		const previewSettings = ['path_template', 'follow_storage_paths', 'prefer_archive', 'skip_inbox', 'excluded_tags', 'included_tags', 'saved_view', 'empty_correspondent', 'empty_document_type', 'empty_date', 'untitled']
		const previewDelay = 400
		let previewTimer = 0
		// The number of the last request of the preview: an answer to an earlier one, which may
		// arrive after it, is not shown.
		let previewRequest = 0
		// Where the cursor was in the path template when it lost the focus, such as to the button
		// of a variable; null until it had the focus, and a variable then goes to its end.
		let templateSelection = null
		// The labels of the states of the getting-started steps, as the template has them, and the
		// state of each step as the page shows it, by its ID, to announce a step once it is done.
		const setupStates = {
			done: translate('Done'),
			next: translate('Next'),
			todo: translate('To do'),
		}
		const shownSetup = {}
		gettingStarted.querySelectorAll('[data-step]').forEach(function(item) {
			shownSetup[item.dataset.step] = item.dataset.state
		})

		// The settings that the form shows, or a copy of it, as the page sends them.
		function settings(scope = root) {
			const values = {}
			scope.querySelectorAll('[data-setting]').forEach(function(input) {
				if (input.type === 'checkbox') {
					values[input.dataset.setting] = input.checked
				} else if (input.type === 'number') {
					// NaN for an empty field, which goes out as null, and 100 for 1e2, which is a valid
					// number to the browser.
					values[input.dataset.setting] = input.valueAsNumber
				} else {
					values[input.dataset.setting] = input.value
				}
			})
			return values
		}

		// The name of a setting in the configuration of the server: paperless_url is paperlessUrl.
		function property(setting) {
			return setting.replace(/_([a-z])/g, function(underscore, letter) {
				return letter.toUpperCase()
			})
		}

		// The URL as the server compares it with the stored one.
		function normalizeUrl(url) {
			return url.trim().replace(/\/+$/, '')
		}

		// Shows the configuration in the inputs of the form, or of a copy of it.
		function fill(scope, config) {
			scope.querySelectorAll('[data-setting]').forEach(function(input) {
				const value = config[property(input.dataset.setting)]
				if (value === undefined) {
					return
				}
				if (input.type === 'checkbox') {
					input.checked = value === true
				} else {
					if (input.id === savedView.id) {
						offerView(input, String(value))
					}
					input.value = String(value)
				}
			})
		}

		// What the form holds when a save or a disconnect starts, to tell the changes that the
		// administrator makes while the server answers.
		function snapshot() {
			return { settings: settings(), token: token.value }
		}

		// Shows the configuration that the server stored, normalized, as on load and in its answer
		// to a save or a disconnect, and takes it as the saved state of the form. A change made
		// while the server answered, since the snapshot that the request started with, stays in
		// the form as an unsaved change: a copy of the form shows the configuration instead. A tag
		// that is typed in a row of the tags that a user may see is such a change as well, as the
		// configuration draws the rows anew.
		function applyConfig(config, sent) {
			const changed = sent !== undefined && (JSON.stringify(settings()) !== JSON.stringify(sent.settings) || userTagRows.some(function(row) {
				return row.picker.typed()
			}))
			const tokenChanged = sent !== undefined && token.value !== sent.token
			if (changed) {
				const copy = form.cloneNode(true)
				fill(copy, config)
				savedValues = settings(copy)
			} else {
				fill(root, config)
				showUserTags()
				savedValues = settings()
			}
			savedSettings = JSON.stringify(savedValues)
			if (!tokenChanged) {
				token.value = ''
			}
			tokenConfigured = config.tokenConfigured === true
			savedUrl = normalizeUrl(String(config.paperlessUrl || ''))
			savedTargetUser = String(config.targetUser || '')
			// The tags of Paperless come with the saved connection, which may be another one now.
			if (tokenConfigured) {
				reloadTags()
			} else {
				forgetTags()
			}
			forgetViews()
			loadViews()
			loadUserViews()
			tagPickers.forEach(function(picker) {
				picker.show()
			})
			targetUserField.check()
			refreshShares()
			updateForm()
		}

		// A name of a tag that is typed but not yet added counts as a change too.
		function isDirty() {
			return token.value !== '' || tagPickers.some(function(picker) {
				return picker.typed()
			}) || JSON.stringify(settings()) !== savedSettings
		}

		function updateToken() {
			const newUrl = tokenConfigured && normalizeUrl(paperlessUrl.value) !== savedUrl
			token.required = !tokenConfigured || newUrl
			if (!tokenConfigured) {
				token.placeholder = translate('Required')
			} else if (newUrl) {
				token.placeholder = translate('Required again for a new URL')
			} else {
				token.placeholder = translate('Configured — leave blank to keep it')
			}
		}

		// A dry-run uses the settings of the form, so that it shows what the changes do before
		// they are saved; "Synchronize now" uses the saved settings and waits for the save, so
		// that it never applies settings that the page doesn't show.
		function updateButtons() {
			const dirty = isDirty()
			unsaved.hidden = !dirty
			buttons.forEach(function(button) {
				button.disabled = busy || (button === run && dirty)
			})
		}

		// Saving tests the connection when the schedule will run or a token was entered, as
		// SettingsController::save() decides, and its button says whether it will.
		function willTest() {
			return schedule.checked || token.value.trim() !== ''
		}

		// The fields of per-user ownership show only while "Who gets the documents" asks for it. It
		// gives each imported document its user, so the choice of its owner is off then.
		function showOwnership() {
			const perUser = ownership.value !== 'single'
			root.querySelectorAll('[data-per-user]').forEach(function(field) {
				field.hidden = !perUser
			})
			uploadOwner.disabled = perUser
		}

		// The text of the option that a setting has, without the reasons of its hint.
		function chosenOption(setting) {
			return root.querySelector('[data-setting="' + setting + '"]').selectedOptions[0]?.textContent || ''
		}

		// What the settings of each group say in a line below its title, so that the page tells what
		// the app does before a group is open; the parts that are empty stay out.
		const summaries = {
			connection: function(values) {
				return [values.paperless_url.trim(), tokenConfigured || token.value !== '' ? '' : translate('Not connected yet')]
			},
			owner: function(values) {
				return [chosenOption('ownership'), values.target_user, values.base_path]
			},
			schedule: function(values) {
				const minutes = values.sync_interval_minutes || 0
				return [values.enabled ? translatePlural('Every %n minute', 'Every %n minutes', minutes) : translate('Off'), webhookRemove.hidden ? '' : translate('Changes within seconds')]
			},
			documents: function(values) {
				if (!values.export_enabled) {
					return [translate('Off')]
				}
				const view = values.saved_view === '0' ? '' : translate('Saved view: {name}', { name: chosenOption('saved_view') })
				return [
					view,
					values.included_tags !== '' ? translate('Only with {tags}', { tags: values.included_tags }) : (view === '' ? translate('Every document') : ''),
					values.skip_inbox ? translate('without the inbox of Paperless') : '',
					values.excluded_tags === '' ? '' : translate('without {tags}', { tags: values.excluded_tags }),
				]
			},
			folders: function(values) {
				return [values.archive_folder + '/' + values.path_template]
			},
			send: function(values) {
				const parts = [
					values.inbox_enabled ? values.base_path + '/' + values.inbox_folder : '',
					values.send_group === '' ? '' : translate('Group {group}', { group: values.send_group }),
				]
				return parts.some(Boolean) ? parts : [translate('Off')]
			},
			deletion: function(values) {
				return [chosenOption('trash_mode'), values.permanent_delete ? translate('Permanent deletion is on') : '']
			},
			monitoring: function() {
				return [healthRemove.hidden ? translate('The health check is off') : translate('The health check is on')]
			},
		}

		function showGroups() {
			const values = settings()
			form.querySelectorAll('[data-group]').forEach(function(group) {
				setText(group.querySelector('[data-summary]'), summaries[group.dataset.group](values).filter(Boolean).join(' · '))
				const mark = group.querySelector('[data-changed]')
				mark.hidden = !Array.from(group.querySelectorAll('[data-setting]')).some(function(input) {
					return JSON.stringify(values[input.dataset.setting]) !== JSON.stringify(savedValues[input.dataset.setting])
				})
				setText(mark, mark.hidden ? '' : translate('Not saved'))
			})
		}

		function updateForm() {
			showOwnership()
			updateToken()
			updateButtons()
			showGroups()
			setText(save, willTest() ? translate('Test connection and save') : translate('Save'))
		}

		// The button that had the focus as an action turned the buttons off, or null. The browser takes
		// the focus from a button that is off, so it goes back there after the action, unless the
		// action moved it, such as to the setting of an error; from a button that the action hid, such
		// as "Turn the webhook off", it goes to the one before it.
		let busyButton = null

		function setBusy(value) {
			if (value) {
				busyButton = buttons.includes(document.activeElement) ? document.activeElement : null
			}
			busy = value
			updateButtons()
			if (!value && busyButton !== null) {
				if (document.activeElement === document.body || document.activeElement === busyButton) {
					(busyButton.hidden ? busyButton.previousElementSibling : busyButton).focus({ preventScroll: true })
				}
				busyButton = null
			}
		}

		// The tone is "progress" while an action runs, "success", or "error", which a screen reader
		// reads out at once.
		function showMessage(text, tone) {
			const error = tone === 'error'
			message.setAttribute('role', error ? 'alert' : 'status')
			message.setAttribute('aria-live', error ? 'assertive' : 'polite')
			message.classList.toggle('paperless-sync-message--error', error)
			message.classList.toggle('paperless-sync-message--success', tone === 'success')
			message.textContent = text
		}

		// The element of a setting of the form by its name, or null.
		function settingNamed(name) {
			return name ? root.querySelector('[data-setting="' + window.CSS.escape(name) + '"]') : null
		}

		// Says why an action failed and moves the focus there, or to the setting that the message
		// names as the way out, such as "Paperless runs in my local network", so that it is one
		// key press away; a screen reader reads its hint with it.
		function showError(error, fallback) {
			showMessage(error.message || fallback, 'error')
			const setting = settingNamed(error.setting)
			if (setting === null) {
				message.focus()
				return
			}
			focusSetting(setting)
		}

		// Opens the group and the folds around an element, and the element when it is a fold itself.
		function reveal(target) {
			for (let fold = target.closest('details'); fold !== null; fold = fold.parentElement.closest('details')) {
				fold.open = true
			}
		}

		// Moves the focus to a setting or another control, in view and out of its fold. The bar of
		// the buttons sticks to the bottom of the window and may cover it, where focus() would leave
		// it: it scrolls only to an element outside the window.
		function focusSetting(setting) {
			reveal(setting)
			const target = control(setting)
			target.scrollIntoView({ block: 'center' })
			target.focus({ preventScroll: true })
		}

		// The visible control of a setting, which the page moves the focus to: the field of a tag
		// picker for its hidden setting.
		function control(setting) {
			if (setting.matches('details')) {
				return setting.querySelector('summary')
			}
			if (setting === userTagsSetting) {
				return userTagRows.length > 0 ? refusedRowUser() : addUserTags
			}
			const picker = setting.type === 'hidden' ? setting.closest('[data-tag-picker]') : null
			return picker === null ? setting : picker.querySelector('[role="combobox"]')
		}

		// The sign of a line of the connection checklist, which a screen reader skips, and the word
		// for its state, which everyone reads.
		const checkStates = {
			passed: { sign: '✓', label: translate('Passed') },
			warning: { sign: '!', label: translate('Note') },
			failed: { sign: '✗', label: translate('Failed') },
		}

		function paragraph(className, text) {
			const item = document.createElement('p')
			item.className = className
			item.textContent = text
			return item
		}

		// A line of the connection checklist, or, without a label, of what "Look up a document" found,
		// with the word for its state, which a line of a copy that is as it should be needs none of.
		function checkItem(line, status, word = checkStates[status].label) {
			const item = document.createElement('li')
			item.className = 'paperless-sync-check paperless-sync-check--' + status
			if (line.id) {
				item.dataset.check = line.id
			}
			const sign = document.createElement('span')
			sign.className = 'paperless-sync-check-sign'
			sign.setAttribute('aria-hidden', 'true')
			sign.textContent = checkStates[status].sign
			// The label, the state and what the check found, on one line.
			const title = paragraph('paperless-sync-check-title', '')
			const label = document.createElement('strong')
			label.textContent = line.label
			const state = document.createElement('span')
			state.className = 'paperless-sync-check-state'
			state.textContent = word
			const found = document.createElement('span')
			found.className = 'paperless-sync-check-message'
			found.textContent = line.message
			title.append(...(line.label ? [label, ' '] : []), ...(word !== '' ? [state, ' '] : []), found)
			const body = document.createElement('div')
			body.append(title)
			if (line.hint) {
				body.append(paragraph('paperless-sync-check-hint', line.hint))
			}
			item.append(sign, body)
			return item
		}

		// Shows the lines of the connection checklist in the connection settings: what each check
		// found and, when it failed or has a note, what to do. Answers how many failed and how
		// many have a note.
		function showChecks(lines) {
			const counts = { passed: 0, warning: 0, failed: 0 }
			if (!Array.isArray(lines) || lines.length === 0) {
				return counts
			}
			checksList.replaceChildren(...lines.map(function(line) {
				const status = line.status in checkStates ? line.status : 'failed'
				counts[status]++
				return checkItem(line, status)
			}))
			checks.hidden = false
			return counts
		}

		// Shows the checklist of a test or a save, and scrolls to it when a check failed, as the
		// message next to the buttons says.
		function revealChecks(lines) {
			const counts = showChecks(lines)
			if (counts.failed > 0) {
				reveal(checks)
				checks.scrollIntoView({ behavior: 'smooth', block: 'nearest' })
			}
			return counts
		}

		// After a change of a setting that the checklist depends on, its lines no longer apply.
		function outdateChecks(event) {
			if (event.target === token || checkedSettings.includes(event.target.dataset.setting)) {
				checks.hidden = true
			}
		}

		function formatTime(timestamp) {
			if (!timestamp) {
				return '—'
			}
			return new Date(timestamp * 1000).toLocaleString(nextcloudLocale(), { dateStyle: 'medium', timeStyle: 'short' })
		}

		// Changes a text only when it differs, so that a screen reader doesn't read it out again
		// with every refresh.
		function setText(target, text) {
			if (target.textContent !== text) {
				target.textContent = text
			}
		}

		// Null when scheduled runs are off; a time that has passed, or 0, means the next background job.
		function formatNextRun(timestamp) {
			if (timestamp === null || timestamp === undefined) {
				return translate('Off')
			}
			if (timestamp * 1000 <= Date.now()) {
				return translate('With the next background job')
			}
			return translate('≈ {time}', { time: formatTime(timestamp) })
		}

		// The Paperless that the last run reached: its version, as it names itself, and the version
		// of its API that the app uses; a line below the times, hidden before the first run.
		function showPaperless(status) {
			paperlessVersion.hidden = !status.paperlessApiVersion
			if (paperlessVersion.hidden) {
				return
			}
			setText(paperlessVersion, status.paperlessVersion
				? translate('The last run reached Paperless-ngx {version} through version {api} of its API.', { version: status.paperlessVersion, api: status.paperlessApiVersion })
				: translate('The last run reached Paperless-ngx, which named no version, through version {api} of its API.', { api: status.paperlessApiVersion }))
		}

		// The state of the last run as StatusService stores it, and its label; templates/settings.php has the same.
		const stateLabels = {
			'never-run': translate('Never run'),
			queued: translate('Queued'),
			stalled: translate('Not started'),
			running: translate('Running'),
			'dry-run-running': translate('Dry-run running'),
			completed: translate('Completed'),
			'dry-run-completed': translate('Dry-run completed'),
			'completed-with-errors': translate('Completed with errors'),
			failed: translate('Failed'),
			interrupted: translate('Interrupted'),
		}

		// A run waits for its background job or runs.
		function active(state) {
			return state === 'queued' || state.endsWith('running')
		}

		function showState(state) {
			setText(lastState, stateLabels[state] || state)
			lastState.dataset.state = state
			running.hidden = !active(state)
		}

		// The error of a run that failed and the errors of single documents, with the count of
		// those that the report leaves out.
		function showErrors(status, lastReport) {
			const messages = []
			if (status.error) {
				messages.push(status.error)
			}
			const errorMessages = Array.isArray(lastReport.errorMessages) ? lastReport.errorMessages : []
			messages.push(...errorMessages)
			const more = (lastReport.errors || 0) - errorMessages.length
			if (more > 0) {
				messages.push(translatePlural('… and %n more error', '… and %n more errors', more))
			}
			errors.hidden = messages.length === 0
			if (messages.length === 0) {
				return
			}
			if (status.state !== 'failed') {
				setText(errorsTitle, translate('Errors of the last run'))
			} else {
				setText(errorsTitle, status.failedRuns > 1 ? translatePlural('The last %n run failed', 'The last %n runs failed', status.failedRuns) : translate('The last run failed'))
			}
			// The setting that the error names as the way out, such as the tags to mirror.
			errorsSetting.dataset.target = status.errorSetting || ''
			errorsSetting.hidden = settingNamed(errorsSetting.dataset.target) === null
			const shown = Array.from(errorsList.children, function(item) {
				return item.textContent
			})
			if (shown.length === messages.length && shown.every(function(text, index) { return text === messages[index] })) {
				return
			}
			errorsList.replaceChildren(...messages.map(function(text) {
				const item = document.createElement('li')
				item.textContent = text
				return item
			}))
		}

		// Shows the steps of the getting-started checklist as the server sends them with the status
		// (GettingStarted): the state of each in words, the next one as the current step, and the
		// estimate of the first synchronization. A screen reader hears when a step is done, and which
		// one comes next. The list stays shown or hidden as it is: it hides on its own only when the
		// page loads after the first successful run.
		function showSetup(setup) {
			if (!setup || !Array.isArray(setup.steps)) {
				return
			}
			const done = []
			let next = ''
			setup.steps.forEach(function(step) {
				const item = gettingStarted.querySelector('[data-step="' + window.CSS.escape(step.id) + '"]')
				if (item === null || !(step.state in setupStates)) {
					return
				}
				const title = item.querySelector('strong').textContent
				if (step.state === 'done' && shownSetup[step.id] !== 'done') {
					done.push(title)
				}
				if (step.state === 'next') {
					next = title
					item.setAttribute('aria-current', 'step')
				} else {
					item.removeAttribute('aria-current')
				}
				item.dataset.state = step.state
				shownSetup[step.id] = step.state
				setText(item.querySelector('.paperless-sync-getting-started-state'), setupStates[step.state])
			})
			if (typeof setup.estimate === 'string') {
				setText(gettingStartedEstimate, setup.estimate)
			}
			gettingStartedComplete.hidden = setup.complete !== true
			if (done.length > 0) {
				const sentences = done.map(function(title) {
					return translate('Step done: {step}.', { step: title })
				})
				sentences.push(next !== '' ? translate('Next step: {step}.', { step: next }) : translate('Every step is done.'))
				setText(gettingStartedAnnouncement, sentences.join(' '))
			}
		}

		// Shows or hides the getting-started checklist, and moves the focus to its heading or back
		// to the button that shows it again.
		function showGettingStarted(visible) {
			gettingStarted.hidden = !visible
			gettingStartedShow.hidden = visible
			if (visible) {
				gettingStartedTitle.focus()
			} else {
				gettingStartedShow.focus()
			}
		}

		// The place on the page that a step of the checklist leads to: the field of the connection
		// that is still empty, the target user, the dry-run, the schedule or the status.
		function stepTarget(step) {
			switch (step) {
			case 'connect':
				// The URL first; without a saved token the setup of the account of the app, which
				// opens; with one, whose checklist failed, the test that lists the lines again.
				if (paperlessUrl.value.trim() === '') {
					return paperlessUrl
				}
				if (!tokenConfigured) {
					account.open = true
					return accountToken
				}
				return test
			case 'owner':
				return targetUser
			case 'dry-run':
				return dryRun
			case 'schedule':
				return schedule
			default:
				return statusRegion
			}
		}

		function updateStatus(status) {
			const state = status.state || 'never-run'
			const lastReport = status.report && typeof status.report === 'object' ? status.report : {}
			serverState = state
			showState(state)
			// How far a long run is, such as the first one of a large archive, as of its last sign of life.
			progress.hidden = !(status.progress > 0)
			setText(progress, progress.hidden ? '' : translatePlural('%n file so far', '%n files so far', status.progress))
			setText(lastEnded, formatTime(status.lastEnded))
			setText(lastSuccess, formatTime(status.lastSuccess))
			setText(nextRun, formatNextRun(status.nextRun))
			showPaperless(status)
			showErrors(status, lastReport)
			// The warning that the runs fail or stopped is from when the page loaded: a run that has
			// succeeded since, which is never a dry-run, ends it, and the errors of the last run say
			// the same with their way out.
			successAtLoad ??= status.lastSuccess
			if (runsWarning !== null) {
				runsWarning.hidden = status.lastSuccess > successAtLoad || !errors.hidden
			}
			showSetup(status.setup)
			if (Object.keys(lastReport).length > 0) {
				showReport(lastReport, false)
			}
			// The run that "Synchronize now" queued has ended: it failed, was interrupted or left the
			// report of a run, not of a dry-run that started while it waited.
			if (awaitedRun && !active(state) && (state === 'failed' || state === 'interrupted' || lastReport.dryRun === false)) {
				awaitedRun = false
				announce(status, lastReport)
			}
			// A run by hand waits for background jobs that don't start it: the page says so once, with
			// their last run, and stops asking, as only the background jobs can start it (#438).
			if (state === 'stalled' && !stallShown) {
				awaitedRun = false
				showMessage(translate('The synchronization has not started: the background jobs of Nextcloud have not run it for 15 minutes. Check that they run; Nextcloud last ran them: {time}.', { time: formatTime(status.lastBackgroundJobs) }), 'error')
			}
			stallShown = state === 'stalled'
			watch(state)
		}

		// Asks for the status again while a run is queued or active, such as a scheduled one, until
		// it ends, and while the run that "Synchronize now" queued has not ended.
		function watch(state) {
			window.clearTimeout(pollTimer)
			pollTimer = 0
			if (state !== watchedState) {
				watchedState = state
				polls = 0
			}
			if (!active(state) && !awaitedRun) {
				return
			}
			pollTimer = window.setTimeout(async function() {
				polls++
				try {
					await refreshStatus()
				} catch {
					watch(state)
				}
			}, pollDelay())
		}

		function pollDelay() {
			if (polls < quickPolls) {
				return quickPollInterval
			}
			return polls < pollLimit ? pollInterval : slowPollInterval
		}

		// How the run that "Synchronize now" queued ended, as its status shows it.
		function announce(status, lastReport) {
			if (status.state === 'interrupted') {
				showError(requestError(translate('The synchronization was interrupted before its end. The next run continues where it stopped.'), 0), '')
			} else if (status.state === 'failed') {
				showError(requestError(status.error || translate('Synchronization failed.'), 0), '')
			} else {
				showResult(lastReport, false)
				revealReport()
			}
		}

		// The kinds of changes of a report, by the type of their entry (SyncReport): the badge in
		// the language of the reader, its tone, and the filter that shows them, which the three
		// notices share. The errors come first in the list, then the notices, then the changes
		// in the order of the run.
		const entryKinds = {
			error: { label: translate('Error'), tone: 'error', rank: 0 },
			'import-error': { label: translate('Import failed'), tone: 'error', rank: 0 },
			'import-rejected': { label: translate('Refused'), tone: 'error', rank: 0 },
			'scan-incomplete': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			'export-stopped': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			'trash-empty': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			'tags-unknown': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			'fields-unknown': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			'tag-renamed': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			'view-renamed': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			'copies-go': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			// The same in a report that version 1.14.0 stored, for a saved view alone.
			'view-copies-go': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			'view-copies-stay': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			'field-renamed': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			'user-renamed': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			'excluded-tags-missing': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			'tags-taken': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			'tags-not-created': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			'inbox-set-aside': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			'storage-paths-unsupported': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			'uploads-waiting': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			'documents-waiting': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			'import-hidden': { label: translate('Notice'), tone: 'warning', rank: 1, filter: 'notice' },
			delete: { label: translate('Deletion'), tone: 'warning', rank: 2 },
			'remove-excluded': { label: translate('Excluded'), tone: 'warning', rank: 2 },
			'remove-reassigned': { label: translate('Other user'), tone: 'warning', rank: 2 },
			trash: { label: translate('Trash'), tone: 'warning', rank: 2 },
			missing: { label: translate('Missing'), tone: 'warning', rank: 2 },
			wait: { label: translate('Waiting'), tone: 'neutral', rank: 2 },
			export: { label: translate('Export'), tone: 'info', rank: 2 },
			move: { label: translate('Move'), tone: 'info', rank: 2 },
			import: { label: translate('Upload'), tone: 'info', rank: 2 },
			'import-success': { label: translate('Imported'), tone: 'success', rank: 2 },
			'import-set-aside': { label: translate('Set aside'), tone: 'warning', rank: 2 },
			'new-tag': { label: translate('New tag'), tone: 'info', rank: 2 },
			tags: { label: translate('Tags'), tone: 'info', rank: 2 },
		}

		// The counts of a report that name a change, with their tone; those that are 0 stay out.
		const reportCounts = [
			['errors', translate('Errors'), 'error'],
			['exported', translate('Exported'), 'info'],
			['moved', translate('Moved'), 'info'],
			['movedToTrash', translate('Moved to deleted folder'), 'warning'],
			['permanentlyDeleted', translate('Deleted'), 'warning'],
			['removedExcluded', translate('Excluded copies removed'), 'warning'],
			['removedReassigned', translate('Copies of another user now'), 'warning'],
			['importsSubmitted', translate('Imports submitted'), 'info'],
			['importsSucceeded', translate('Imports succeeded'), 'success'],
			['importsFailed', translate('Imports failed'), 'error'],
			['setAside', translate('Set aside'), 'warning'],
			['foldersPruned', translate('Folders removed'), 'neutral'],
			['tagged', translate('Tags changed'), 'info'],
		]

		// What an entry of an upload says of its document that gets no owner in Paperless, or ''.
		function withoutOwner(values) {
			return values.owner === 'none' ? translate('Without an owner: everyone in Paperless who may view documents sees it.') : ''
		}

		// What an entry says besides its badge, its document and its file, in the language of the
		// reader. The reasons of Paperless and the errors of a run stay as the run wrote them.
		function entryText(entry) {
			const values = entry.values && typeof entry.values === 'object' ? entry.values : {}
			switch (entry.type) {
			case 'trash':
				return translate('In the trash of Paperless: the copy moves to the deleted folder.')
			case 'missing':
				return translate('Gone from Paperless: the copy moves to the deleted folder.')
			case 'delete':
				return translate('Gone from Paperless: the copy goes to the trash bin of its user in Nextcloud.')
			case 'remove-excluded':
				return translate('The settings leave the document out, with an excluded tag, without a tag to mirror or outside the saved view: its copy is removed.')
			case 'remove-reassigned':
				return translate('This user no longer gets the document, as its owner or its permissions in Paperless or the settings changed: this copy is removed.')
			case 'wait':
				return translate('Gone from Paperless in {scans} of {limit} scans in a row: the copy stays until then.', { scans: values.scans, limit: values.limit })
			case 'import':
				return [
					values.tags ? translate('Tags: {tags}', { tags: values.tags }) : '',
					values.documentType ? translate('Document type: {name}', { name: values.documentType }) : '',
					values.correspondent ? translate('Correspondent: {name}', { name: values.correspondent }) : '',
					values.customFields ? translate('Custom fields: {fields}', { fields: values.customFields }) : '',
					withoutOwner(values),
				].filter(Boolean).join(' · ')
			case 'new-tag':
				return translate('The tag {name} is created in Paperless.', { name: entry.detail || '' })
			case 'tags':
				return [
					values.added ? translate('Tags in Nextcloud added: {tags}', { tags: values.added }) : '',
					values.removed ? translate('Tags in Nextcloud removed: {tags}', { tags: values.removed }) : '',
				].filter(Boolean).join(' · ')
			case 'field-renamed':
				return translate('Paperless renamed the custom field {from} to {to}: the archive path template takes the new name, and the files stay where they are.', { from: values.from, to: values.to })
			case 'user-renamed':
				return translate('Paperless renamed the user {from} to {to}: "Paperless users with another Nextcloud ID" takes the new name, and their documents go to {user} as before.', { from: values.from, to: values.to, user: values.user })
			case 'tag-renamed': {
				if (values.setting === 'inbox_folder_tags') {
					return translate('Paperless renamed the tag {from} to {to}: the folders named {from} go on giving it to their files.', { from: values.from, to: values.to })
				}
				if (values.setting === 'nextcloud_tags') {
					return translate('Paperless renamed the tag {from} to {to}: the tag of Nextcloud takes the new name and stays on its files.', { from: values.from, to: values.to })
				}
				const setting = {
					excluded_tags: translate('Additional excluded Paperless tags'),
					included_tags: translate('Only mirror documents with these tags'),
					inbox_tags: translate('Tags for every import'),
				}[values.setting] || translate('Tags that a user may see')
				return Number(values.named) === 1
					? translate('Paperless renamed the tag {from} to {to}: "{setting}" takes the new name, and the tag works as before.', { from: values.from, to: values.to, setting })
					: translate('Paperless renamed the tag {from} to {to}: it works as before, but "{setting}" cannot name it, as commas separate its tags. Give the tag a name without a comma.', { from: values.from, to: values.to, setting })
			}
			case 'view-renamed':
				return translate('Paperless renamed the saved view {from} to {to}: the archive mirrors its documents as before.', { from: values.from, to: values.to })
			case 'copies-go':
			case 'view-copies-go':
				return translatePlural(
					'The archive loses %n copy, as the settings or Paperless no longer give it the document. It goes to the trash bin of its user in Nextcloud with one of the next runs, at most {limit} in each.',
					'The archive loses %n copies in all, as the settings or Paperless no longer give it their documents. They go to the trash bin of their user in Nextcloud, at most {limit} in each run.',
					Number(values.count) || 0,
					{ limit: values.limit },
				)
			case 'view-copies-stay': {
				const count = Number(values.count) || 0
				if (values.reason === 'empty') {
					return translatePlural(
						'Paperless shows no document in the saved view {name}. An empty view never empties the archive, so %n copy stays until the view shows a document again.',
						'Paperless shows no document in the saved view {name}. An empty view never empties the archive, so %n copies stay until the view shows a document again.',
						count,
						{ name: values.name },
					)
				}
				if (values.reason === 'search') {
					return translatePlural(
						'The saved view {name} no longer shows %n document that the search of Paperless does not find at all, as while Paperless builds its search index anew, so its copy stays. If this lasts, run document_index reindex in Paperless.',
						'The saved view {name} no longer shows %n documents that the search of Paperless does not find at all, as while Paperless builds its search index anew, so their copies stay. If this lasts, run document_index reindex in Paperless.',
						count,
						{ name: values.name },
					)
				}
				return translatePlural(
					'The list of the saved view {name} came back incomplete or changed while the run read it, so %n copy that it does not name stays until the next run.',
					'The list of the saved view {name} came back incomplete or changed while the run read it, so %n copies that it does not name stay until the next run.',
					count,
					{ name: values.name },
				)
			}
			case 'excluded-tags-missing':
				return translatePlural(
					'Paperless has no tag named {names}, which "Additional excluded Paperless tags" names, so it keeps no document out of the archive. Correct the name, or create the tag in Paperless.',
					'Paperless has no tags named {names}, which "Additional excluded Paperless tags" names, so they keep no document out of the archive. Correct the names, or create the tags in Paperless.',
					Number(values.count) || 0,
					{ names: values.names },
				)
			case 'tags-taken':
				return translatePlural(
					'Nextcloud has a tag named {names} that Paperless Sync did not make, so the copies go without it. Rename the tag in Nextcloud or in Paperless.',
					'Nextcloud has tags named {names} that Paperless Sync did not make, so the copies go without them. Rename the tags in Nextcloud or in Paperless.',
					Number(values.count) || 0,
					{ names: values.names },
				)
			case 'tags-not-created':
				return translatePlural(
					'Nextcloud lets only users and the command line create tags, so the copies get the tag {names} with the next run of the background jobs by cron or of occ paperless_sync:run.',
					'Nextcloud lets only users and the command line create tags, so the copies get the tags {names} with the next run of the background jobs by cron or of occ paperless_sync:run.',
					Number(values.count) || 0,
					{ names: values.names },
				)
			case 'import-success':
				// The parts of a split upload stay with the account of the app; 0 while Paperless lists none of them.
				if (values.parts !== undefined) {
					return Number(values.parts) > 0
						? translatePlural(
							'Paperless split it by its barcodes into %n document, which stays with the account of the app until someone in Paperless gives it its owner.',
							'Paperless split it by its barcodes into %n documents, which stay with the account of the app until someone in Paperless gives them their owner.',
							Number(values.parts),
						)
						: translate('Paperless split it by its barcodes into documents, which stay with the account of the app until someone in Paperless gives them their owner.')
				}
				return [
					entry.document
						? translate('Paperless imported it as document {document}.', { document: 'P' + entry.document })
						: translate('Paperless imported it.'),
					withoutOwner(values),
				].filter(Boolean).join(' ')
			case 'import-error':
				return translate('Paperless could not import it, so it moves to the error folder: {reason}', { reason: entry.detail || '' })
			case 'import-rejected':
				return translate('Paperless refused it, so it stays in the inbox until it changes: {reason}', { reason: entry.detail || '' })
			case 'import-set-aside':
				return {
					video: translate('A video, which Paperless can\'t use as a document: it stays in the inbox.'),
					program: translate('A program, which Paperless can\'t use as a document: it stays in the inbox.'),
					archive: translate('An archive, which Paperless can\'t use as a document: it stays in the inbox.'),
				}[values.kind] || ''
			case 'inbox-set-aside':
				return translatePlural(
					'%n file of the inbox is a video, a program or an archive, which Paperless can\'t use as a document, so it stays in the inbox and doesn\'t go to Paperless: {names}. Move it out of the inbox or delete it.',
					'%n files of the inbox are videos, programs or archives, which Paperless can\'t use as documents, so they stay in the inbox and don\'t go to Paperless: {names}. Move them out of the inbox or delete them.',
					Number(values.count) || 0,
					{ names: values.names },
				)
			case 'scan-incomplete':
				return values.list === 'trashed documents'
					? translate('The trash of Paperless came back incomplete or changed while the run read it ({received} of {listed} received), so no document counts as missing in this run.', values)
					: translate('The list of documents of Paperless came back incomplete or changed while the run read it ({received} of {listed} received), so no document counts as missing in this run.', values)
			case 'export-stopped':
				return translate('Nextcloud cannot store files in the archive, so the run stopped its exports and moves; the other documents wait for the next run.')
			case 'storage-paths-unsupported':
				return unsupportedStoragePaths(Number(values.count) || 0, values.names)
			case 'uploads-waiting':
				return translatePlural(
					'The documents of the account of the app stay where they are while an upload of {uploads} may still create its document.',
					'The documents of the account of the app stay where they are while uploads of {uploads} may still create their documents.',
					Number(values.count) || 0,
					{ uploads: values.uploads },
				)
			case 'documents-waiting':
				return translatePlural(
					'No archive gets the document {documents} of the account of the app, which may come from an upload of {user}, until someone in Paperless gives it its owner.',
					'No archive gets the documents {documents} of the account of the app, which may come from uploads of {user}, until someone in Paperless gives them their owner.',
					Number(values.count) || 0,
					{ documents: values.documents, user: values.user },
				)
			case 'import-hidden':
				return translate('The account of the app may not view these imported documents, which belong to their user in Paperless now, so no archive gets a copy: {documents}. Give the account the permission View on new documents, such as with a workflow of Paperless.', { documents: values.documents })
			case 'tags-unknown':
				return translatePlural(
					'Paperless shows the account no tag named {names}, so the files of the inbox go to Paperless without it. Create the tag in Paperless or share it with the account, or turn on "Create missing tags".',
					'Paperless shows the account no tags named {names}, so the files of the inbox go to Paperless without them. Create the tags in Paperless or share them with the account, or turn on "Create missing tags".',
					Number(values.count) || 0,
					{ names: values.names },
				)
			case 'fields-unknown':
				return translatePlural(
					'Paperless shows the account no document type, correspondent or value of a custom field for the folder {names}, so its files go to Paperless without it. Correct the folder, create it in Paperless, or share it with the account.',
					'Paperless shows the account no document type, correspondent or value of a custom field for the folders {names}, so their files go to Paperless without it. Correct the folders, create them in Paperless, or share them with the account.',
					Number(values.count) || 0,
					{ names: values.names },
				)
			case 'trash-empty':
				return Number(values.deletes) === 1
					? translatePlural(
						'%n document of the archive is gone from Paperless, and its trash lists none. Paperless shows in its trash only the documents that the account of the app owns and those without an owner, so documents in the trash of other owners count as missing: their copies are deleted after {scans} missing scans in a row, although the documents can still be restored in Paperless. Optional: make the account of the app their owner, and deletions arrive with the next run. This does not go together with per-user ownership.',
						'%n documents of the archive are gone from Paperless, and its trash lists none. Paperless shows in its trash only the documents that the account of the app owns and those without an owner, so documents in the trash of other owners count as missing: their copies are deleted after {scans} missing scans in a row, although the documents can still be restored in Paperless. Optional: make the account of the app their owner, and deletions arrive with the next run. This does not go together with per-user ownership.',
						Number(values.missing) || 0,
						{ scans: values.scans },
					)
					: translatePlural(
						'%n document of the archive is gone from Paperless, and its trash lists none. Paperless shows in its trash only the documents that the account of the app owns and those without an owner, so documents in the trash of other owners count as missing: their copies move to the deleted folder only after {scans} missing scans in a row. Optional: make the account of the app their owner, and deletions arrive with the next run. This does not go together with per-user ownership.',
						'%n documents of the archive are gone from Paperless, and its trash lists none. Paperless shows in its trash only the documents that the account of the app owns and those without an owner, so documents in the trash of other owners count as missing: their copies move to the deleted folder only after {scans} missing scans in a row. Optional: make the account of the app their owner, and deletions arrive with the next run. This does not go together with per-user ownership.',
						Number(values.missing) || 0,
						{ scans: values.scans },
					)
			default:
				return entry.detail || ''
			}
		}

		// The file that an entry shows: where an import that failed went, and otherwise the file
		// that the change concerns. A dry-run moves nothing, so its failed import is still in the
		// inbox.
		function entryFile(entry, dryRun) {
			return String((entry.type === 'import-error' && !dryRun ? entry.target : entry.path) || '')
		}

		// Whether the file of an entry is there after the report: what a run wrote, moved or left
		// in place, and what a dry-run leaves where it is. A dry-run writes and moves nothing, and
		// a deletion leaves nothing to open.
		function fileIsThere(entry, dryRun) {
			if (['import', 'import-rejected', 'import-set-aside', 'import-error', 'wait'].includes(entry.type)) {
				return true
			}
			return !dryRun && ['export', 'move', 'trash', 'missing', 'tags'].includes(entry.type)
		}

		// The administrator who reads the page, as Nextcloud names the user.
		function viewer() {
			const user = window.OC && typeof window.OC.getCurrentUser === 'function' ? window.OC.getCurrentUser() : null
			return (user && user.uid) || document.head.dataset.user || ''
		}

		// The path of a file, relative to the home of the target user, and a link that opens its
		// folder in the Files app, in a tab of its own.
		function fileElement(path, open) {
			const file = document.createElement(open ? 'a' : 'span')
			file.className = 'paperless-sync-entry-file'
			file.textContent = path
			if (open) {
				const slash = path.lastIndexOf('/')
				file.href = root.dataset.filesUrl + '?' + new URLSearchParams({ dir: '/' + path.slice(0, Math.max(slash, 0)) })
				file.target = '_blank'
				file.rel = 'noreferrer noopener'
				file.title = translate('Open the folder in Files')
			}
			return file
		}

		// The user of an entry of per-user ownership, whose files the entry names, or else the target
		// user, owns its file: the report opens the folder of the file for that user alone.
		function entryItem(entry, dryRun, reader) {
			const owner = reader !== '' && reader === (typeof entry.user === 'string' ? entry.user : savedTargetUser)
			const kind = entryKinds[entry.type]
			const item = document.createElement('li')
			item.className = 'paperless-sync-entry'
			item.dataset.filter = kind.filter || entry.type
			const head = document.createElement('div')
			head.className = 'paperless-sync-entry-head'
			const badge = document.createElement('span')
			badge.className = 'paperless-sync-badge paperless-sync-badge--' + kind.tone
			badge.textContent = kind.label
			head.append(badge)
			// An error names its file in its message, a notice concerns the run. The ID of a document
			// leads to what "Look up a document" says of it: why it moves, goes or fails.
			if ((kind.rank === 2 || entry.type === 'error') && entry.document && entry.type !== 'import-success') {
				const id = document.createElement('button')
				id.type = 'button'
				id.className = 'paperless-sync-text-button paperless-sync-entry-document'
				id.textContent = 'P' + entry.document
				id.title = translate('Look up {document}', { document: id.textContent })
				id.setAttribute('aria-label', id.title)
				id.addEventListener('click', function() {
					lookUp(id.textContent)
				})
				head.append(id)
			}
			const path = entryFile(entry, dryRun)
			if (path !== '' && entry.type !== 'error') {
				head.append(fileElement(path, owner && fileIsThere(entry, dryRun)))
			}
			if (typeof entry.user === 'string') {
				const user = document.createElement('span')
				user.className = 'paperless-sync-entry-user'
				user.title = translate('User of Nextcloud')
				user.textContent = entry.user
				head.append(user)
			}
			item.append(head)
			const text = entryText(entry)
			if (text !== '') {
				// A div, not a paragraph, which the CSS of Nextcloud gives a margin.
				const detail = document.createElement('div')
				detail.className = 'paperless-sync-entry-text'
				detail.textContent = text
				item.append(detail)
			}
			return item
		}

		// A line of a report that has no entries, as one of an older version of the app keeps.
		function lineItem(line) {
			const item = document.createElement('li')
			item.className = 'paperless-sync-entry paperless-sync-entry--line'
			item.textContent = line
			return item
		}

		// The entries of a report, the errors first, then the notices, then the changes in the
		// order of the run; null when the report has none for its lines, such as one of an older
		// version of the app, or one of a type that this page doesn't know.
		function sortedEntries(result) {
			const lines = Array.isArray(result.actions) ? result.actions : []
			const entries = Array.isArray(result.entries) ? result.entries : null
			if (entries === null || entries.length !== lines.length || !entries.every(function(entry) {
				return entry && typeof entry === 'object' && Object.prototype.hasOwnProperty.call(entryKinds, entry.type)
			})) {
				return null
			}
			return entries.map(function(entry, index) {
				return { entry, index }
			}).sort(function(left, right) {
				return entryKinds[left.entry.type].rank - entryKinds[right.entry.type].rank || left.index - right.index
			}).map(function(sorted) {
				return sorted.entry
			})
		}

		// The buttons that show the changes of one kind, with their counts, when the list has
		// more than one kind.
		function showFilters(items) {
			const counts = new Map()
			items.forEach(function(item) {
				counts.set(item.dataset.filter, (counts.get(item.dataset.filter) || 0) + 1)
			})
			reportFilters.hidden = counts.size < 2
			if (!counts.has(reportFilter)) {
				reportFilter = ''
			}
			if (reportFilters.hidden) {
				reportFilters.replaceChildren()
				return
			}
			const labels = new Map(items.map(function(item) {
				return [item.dataset.filter, item.querySelector('.paperless-sync-badge').textContent]
			}))
			reportFilters.replaceChildren(filterButton('', translate('All'), items.length), ...Array.from(counts, function([filter, count]) {
				return filterButton(filter, labels.get(filter), count)
			}))
		}

		function filterButton(filter, label, count) {
			const button = document.createElement('button')
			button.type = 'button'
			button.className = 'paperless-sync-filter'
			button.dataset.filter = filter
			button.setAttribute('aria-pressed', String(filter === reportFilter))
			const name = document.createElement('span')
			name.textContent = label
			const number = document.createElement('span')
			number.className = 'paperless-sync-filter-count'
			number.textContent = String(count)
			button.append(name, number)
			button.addEventListener('click', function() {
				reportFilter = filter
				applyFilter()
			})
			return button
		}

		function applyFilter() {
			reportFilters.querySelectorAll('button').forEach(function(button) {
				button.setAttribute('aria-pressed', String(button.dataset.filter === reportFilter))
			})
			reportEntries.querySelectorAll('li').forEach(function(item) {
				item.hidden = reportFilter !== '' && item.dataset.filter !== reportFilter
			})
		}

		// Opens the report that an action of the page brought, and scrolls to it.
		function revealReport() {
			report.open = true
			report.scrollIntoView({ behavior: 'smooth', block: 'start' })
		}

		function showReport(result, isNew) {
			shownReport = result
			const drawn = JSON.stringify([savedTargetUser, result])
			if (drawn === drawnReport && !report.hidden) {
				if (isNew) {
					revealReport()
				}
				return
			}
			drawnReport = drawn
			setText(reportTitle, result.dryRun ? translate('Dry-run — nothing was changed') : translate('Run report'))
			reportSummary.replaceChildren(...reportCounts.filter(function([key]) {
				return Number(result[key]) > 0
			}).map(function([key, label, tone]) {
				const item = document.createElement('div')
				item.className = 'paperless-sync-count paperless-sync-count--' + tone
				const value = document.createElement('strong')
				const name = document.createElement('span')
				value.textContent = String(Number(result[key]))
				name.textContent = label
				item.append(value, name)
				return item
			}))
			reportSummary.hidden = reportSummary.children.length === 0
			setText(reportRest, restOf(result))
			// What the report says while it is folded: its first counts, or that nothing had to change.
			setText(reportBrief, [...countsOf(result).slice(0, 3), restOf(result)].filter(Boolean).join(' · '))
			reportRest.hidden = reportRest.textContent === ''
			showUsers(result)
			const ended = result.completedAt ? formatTime(result.completedAt) : ''
			if (result.dryRun && result.unsavedSettings === true) {
				setText(reportMeta, ended ? translate('Dry-run of unsaved settings, finished {time}', { time: ended }) : translate('Dry-run of unsaved settings, stopped before its end'))
			} else if (result.dryRun) {
				setText(reportMeta, ended ? translate('Dry-run, finished {time}', { time: ended }) : translate('Dry-run, stopped before its end'))
			} else {
				setText(reportMeta, ended ? translate('Run, finished {time}', { time: ended }) : translate('Run, stopped before its end'))
			}
			const lines = Array.isArray(result.actions) ? result.actions : []
			const entries = sortedEntries(result)
			const reader = savedTargetUser !== '' ? viewer() : ''
			const items = entries === null
				? lines.map(lineItem)
				: entries.map(function(entry) {
					return entryItem(entry, result.dryRun === true, reader)
				})
			if (items.length === 0) {
				const empty = document.createElement('li')
				empty.className = 'paperless-sync-entry paperless-sync-entry--line'
				empty.textContent = ended ? translate('No file changes were required.') : translate('The run stopped before it changed a file.')
				items.push(empty)
			}
			showFilters(entries === null || lines.length === 0 ? [] : items)
			reportEntries.replaceChildren(...items)
			applyFilter()
			const omitted = result.omittedActions || 0
			reportOmitted.hidden = omitted === 0
			setText(reportOmitted, omitted > 0 ? translatePlural('… and %n more change, which the list leaves out', '… and %n more changes, which the list leaves out', omitted) : '')
			report.hidden = false
			if (isNew) {
				revealReport()
			}
		}

		// The counts of the changes that are not 0, each with its label.
		function countsOf(counts) {
			return reportCounts.filter(function([key]) {
				return Number(counts[key]) > 0
			}).map(function([key, label]) {
				return label + ' ' + Number(counts[key])
			})
		}

		// The counts of each user of per-user ownership: a line for each user with the counts of the
		// changes that are not 0, and the documents that stayed as they were.
		function showUsers(result) {
			const users = result.users && typeof result.users === 'object' && !Array.isArray(result.users) ? Object.entries(result.users) : []
			reportUsersList.replaceChildren(...users.map(function([user, counts]) {
				const item = document.createElement('li')
				const name = document.createElement('strong')
				name.textContent = user
				const text = document.createElement('span')
				text.textContent = [...countsOf(counts), restOf(counts)].filter(Boolean).join(' · ') || translate('No file changes were required.')
				item.append(name, text)
				return item
			}))
			reportUsers.hidden = users.length === 0
		}

		// The documents that a run left as they were, and those that it skipped, in a sentence below
		// the counts of the changes: for good, as a document with an excluded tag or without a tag to
		// mirror, or until the next runs, as when the batch is full.
		function restOf(result) {
			const parts = []
			if (Number(result.unchanged) > 0) {
				parts.push(translatePlural('%n unchanged', '%n unchanged', Number(result.unchanged)))
			}
			// Of the skipped ones, those that wait only because the batch was full.
			const waiting = Number(result.postponed) || 0
			if (Number(result.skipped) > waiting) {
				parts.push(translatePlural('%n skipped', '%n skipped', Number(result.skipped) - waiting))
			}
			if (waiting > 0) {
				parts.push(translatePlural('%n waits for the next runs', '%n wait for the next runs', waiting))
			}
			return parts.join(', ')
		}

		// The report as text for a bug report: its heading, its counts in the language of the
		// reader and its lines in English, as the log and the command line show them.
		function reportText(result) {
			const lines = [reportTitle.textContent, reportMeta.textContent]
			const counts = Array.from(reportSummary.children, function(item) {
				return item.lastChild.textContent + ': ' + item.firstChild.textContent
			})
			if (counts.length > 0) {
				lines.push(counts.join(', '))
			}
			if (!reportRest.hidden) {
				lines.push(reportRest.textContent)
			}
			Array.from(reportUsersList.children, function(item) {
				lines.push(item.firstChild.textContent + ': ' + item.lastChild.textContent)
			})
			lines.push('', ...(Array.isArray(result.actions) ? result.actions : []))
			if (!reportOmitted.hidden) {
				lines.push(reportOmitted.textContent)
			}
			return lines.join('\n') + '\n'
		}

		// Copies a text to the clipboard: through the Clipboard API on HTTPS, and through a
		// selected text area where the browser has no Clipboard API, such as on plain HTTP, or
		// refuses it, such as in a frame.
		async function copyText(text) {
			if (navigator.clipboard && window.isSecureContext) {
				try {
					await navigator.clipboard.writeText(text)
					return
				} catch {
					// The text area below.
				}
			}
			const area = document.createElement('textarea')
			area.value = text
			area.setAttribute('readonly', '')
			area.className = 'paperless-sync-copy-area'
			document.body.append(area)
			area.select()
			const copied = document.execCommand('copy')
			area.remove()
			if (!copied) {
				throw new Error('The browser refused to copy.')
			}
		}

		reportCopy.addEventListener('click', async function() {
			if (shownReport === null) {
				return
			}
			try {
				await copyText(reportText(shownReport))
				showMessage(translate('The report is copied to the clipboard.'), 'success')
			} catch {
				showMessage(translate('The browser did not allow copying the report. Select its lines and copy them yourself.'), 'error')
			}
			reportCopy.focus()
		})

		// How a run by hand ended, with the count of the errors that its report lists.
		function showResult(result, isDryRun) {
			const failures = Number(result.errors) || 0
			if (failures === 0 && result.unsavedSettings === true) {
				showMessage(translate('Dry-run of the unsaved settings completed. They are not saved yet, and no files were changed.'), 'success')
			} else if (failures === 0) {
				showMessage(isDryRun ? translate('Dry-run completed. No files were changed.') : translate('Synchronization completed.'), 'success')
			} else if (isDryRun) {
				showMessage(translatePlural('Dry-run completed with %n error. No files were changed; see the report.', 'Dry-run completed with %n errors. No files were changed; see the report.', failures), 'error')
			} else {
				showMessage(translatePlural('Synchronization completed with %n error. See the report.', 'Synchronization completed with %n errors. See the report.', failures), 'error')
			}
		}

		// A dry-run answers with its report. A run waits in a background job of Nextcloud, because it
		// may take longer than the web server waits for an answer; the status follows it.
		async function runSync(isDryRun) {
			setBusy(true)
			showState(isDryRun ? 'dry-run-running' : 'queued')
			showMessage(isDryRun ? translate('Calculating synchronization changes…') : translate('Queuing the synchronization…'), 'progress')
			let gateway = 0
			// A dry-run tries the changes of the form without saving them (SyncController::run()).
			const body = { dryRun: isDryRun }
			if (isDryRun && JSON.stringify(settings()) !== savedSettings) {
				body.settings = settings()
			}
			// The status that the answer of a queued run brings along.
			let status = null
			try {
				const result = await request(root.dataset.runUrl, 'POST', body)
				if (result.queued === true) {
					awaitedRun = true
					showMessage(translate('The synchronization starts with the next background jobs of Nextcloud, within a few minutes. The status above follows it, and this message says how it ends.'), 'progress')
					status = result.status && typeof result.status === 'object' ? result.status : null
				} else {
					statusShown = ++statusAsked
					showReport(result, true)
					showResult(result, isDryRun)
				}
			} catch (error) {
				if (error.status === 502 || error.status === 504) {
					gateway = error.status
				} else {
					showError(error, translate('Synchronization failed.'))
				}
			} finally {
				setBusy(false)
			}
			if (gateway !== 0) {
				await explainGateway(gateway)
				return
			}
			// The status shows how the run ended, also when it failed, or follows it while it waits
			// and continues. Without an answer, it shows the last state that the server sent.
			if (status !== null) {
				statusShown = ++statusAsked
				updateStatus(status)
			} else if (!(await refreshQuietly())) {
				showState(serverState)
			}
		}

		// A proxy or the web server answered for the app: it stopped waiting for a long run, while
		// PHP carries on with it, or PHP ended without an answer, such as when the web server
		// stopped it. The status tells which, and follows a run that continues.
		async function explainGateway(status) {
			let state
			try {
				state = await refreshStatus()
			} catch {
				// Neither the run nor the status answered, so how the run ended is unknown: the
				// status shows the last state that the server sent, and Refresh asks again.
				showState(serverState)
				showError(requestError(translate('The web server answered with status {status}, and the state of the run could not be read. Choose "Refresh" to see how the run ended.', { status }), status), '')
				return
			}
			if (active(state)) {
				showMessage(translate('The run takes longer than the web server waits for an answer. It continues in the background, and the status above shows when it ends.'), 'progress')
			} else {
				showError(requestError(translate('The web server answered with status {status}. The status above shows how the run ended.', { status }), status), '')
			}
		}

		// Shows the status of the last run, and answers its state. An answer that a newer status or
		// report overtook shows nothing; the page goes on following the state that it shows.
		async function refreshStatus() {
			const asked = ++statusAsked
			const status = await request(root.dataset.statusUrl, 'GET')
			if (asked < statusShown) {
				watch(serverState)
				return serverState
			}
			statusShown = asked
			updateStatus(status)
			return status.state || 'never-run'
		}

		// After an action, the status follows it; when that fails, the message of the action stays,
		// and Refresh asks again. Answers whether the status was refreshed.
		async function refreshQuietly() {
			try {
				await refreshStatus()
				return true
			} catch {
				return false
			}
		}

		// The storage paths of Paperless whose templates the archive can't follow, in the report of a
		// run and under the paths of the preview: their documents follow the path template.
		function unsupportedStoragePaths(count, names) {
			return translatePlural(
				'The archive can\'t follow the storage path {names} of Paperless, which uses logic of Jinja, a filter or a variable that the path template doesn\'t know, or a custom field that Paperless doesn\'t have, or which the account of the app can\'t see, so its documents go where the archive path template puts them.',
				'The archive can\'t follow the storage paths {names} of Paperless, which use logic of Jinja, a filter or a variable that the path template doesn\'t know, or a custom field that Paperless doesn\'t have, or which the account of the app can\'t see, so their documents go where the archive path template puts them.',
				count,
				{ names },
			)
		}

		// Shows the paths of the newest documents of Paperless as the server rendered them with the
		// template of the form, or why there are none, and the storage paths of those documents
		// that the archive can't follow.
		function showPreview(answer) {
			pathTemplate.removeAttribute('aria-invalid')
			includedTagsInput.removeAttribute('aria-invalid')
			savedView.removeAttribute('aria-invalid')
			previewStatus.classList.remove('paperless-sync-path-preview-status--error')
			const paths = Array.isArray(answer.paths) ? answer.paths : []
			if (answer.connected !== true) {
				setText(previewStatus, translate('Save the connection to Paperless, and the paths of its newest documents appear here.'))
			} else if (paths.length === 0) {
				setText(previewStatus, translate('Paperless has no documents yet, so there is no path to show.'))
			} else {
				setText(previewStatus, translatePlural('Where the newest document goes, in the archive folder:', 'Where the %n newest documents go, in the archive folder:', paths.length))
			}
			previewList.replaceChildren(...paths.map(function(entry) {
				const item = document.createElement('li')
				item.textContent = String(entry.path || '')
				if (entry.skipped === true) {
					const note = document.createElement('span')
					note.className = 'paperless-sync-path-preview-skipped'
					note.textContent = ' — ' + translate('a run skips it: in the inbox, with an excluded tag, without a tag to mirror or outside the saved view')
					item.append(note)
				}
				return item
			}))
			previewList.hidden = paths.length === 0
			const storagePaths = Array.isArray(answer.unsupportedStoragePaths) ? answer.unsupportedStoragePaths : []
			setText(previewStoragePaths, storagePaths.length > 0 ? unsupportedStoragePaths(storagePaths.length, storagePaths.join(', ')) : '')
			previewStoragePaths.hidden = storagePaths.length === 0 || paths.length === 0
		}

		// Says why there is no preview: an invalid template, a tag to mirror that Paperless lacks or a
		// saved view that a run can't follow, which a run would refuse too, or a Paperless that can't be read. Only the field
		// that the answer names is marked as invalid.
		function showPreviewError(error) {
			const invalid = error.status !== 400
				? null
				: { included_tags: includedTagsInput, saved_view: savedView, path_template: pathTemplate }[error.setting || 'path_template'] || null
			for (const field of [pathTemplate, includedTagsInput, savedView]) {
				if (field === invalid) {
					field.setAttribute('aria-invalid', 'true')
				} else {
					field.removeAttribute('aria-invalid')
				}
			}
			previewStatus.classList.add('paperless-sync-path-preview-status--error')
			setText(previewStatus, error.message || translate('The preview could not be loaded.'))
			previewList.hidden = true
			previewStoragePaths.hidden = true
		}

		// Asks the server for the paths with the settings of the form, without saving them; only
		// the answer to the last request is shown.
		async function updatePreview() {
			window.clearTimeout(previewTimer)
			const current = ++previewRequest
			preview.setAttribute('aria-busy', 'true')
			try {
				const answer = await request(root.dataset.previewUrl, 'POST', { settings: settings() })
				if (current === previewRequest) {
					showPreview(answer)
				}
			} catch (error) {
				if (current === previewRequest) {
					showPreviewError(error)
				}
			} finally {
				if (current === previewRequest) {
					preview.removeAttribute('aria-busy')
				}
			}
		}

		function schedulePreview() {
			window.clearTimeout(previewTimer)
			previewTimer = window.setTimeout(updatePreview, previewDelay)
		}

		// Puts {{ variable }} into the path template where its cursor was, or in place of the text
		// that was selected, and selects the part to type over, such as the name of a custom field,
		// which follows the dot of custom_fields.Name or the bar of custom_fields|get_cf_value("Name").
		function insertVariable(variable, placeholder) {
			const text = '{{ ' + variable + ' }}'
			const focused = document.activeElement === pathTemplate
			const end = pathTemplate.value.length
			const [start, stop] = focused ? [pathTemplate.selectionStart ?? end, pathTemplate.selectionEnd ?? end] : templateSelection || [end, end]
			pathTemplate.focus()
			pathTemplate.setRangeText(text, Math.min(start, end), Math.min(stop, end), 'end')
			if (placeholder) {
				const from = Math.min(start, end) + text.indexOf(placeholder, text.search(/[.|]/))
				pathTemplate.setSelectionRange(from, from + placeholder.length)
			}
			pathTemplate.dispatchEvent(new Event('input', { bubbles: true }))
		}

		pathTemplate.addEventListener('blur', function() {
			templateSelection = [pathTemplate.selectionStart, pathTemplate.selectionEnd]
		})
		root.querySelectorAll('[data-variable]').forEach(function(button) {
			button.addEventListener('click', function() {
				insertVariable(button.dataset.variable, button.dataset.select)
			})
		})
		form.addEventListener('input', function(event) {
			if (previewSettings.includes(event.target.dataset.setting)) {
				schedulePreview()
			}
		})

		// What came of the last call of the webhook, by the result that WebhookService::result()
		// names; translate() takes each text literally, so that scripts/check-l10n.mjs finds it.
		function lastCallText(call) {
			const parameters = { time: formatTime(call.at), document: call.document, error: call.message }
			switch (call.result) {
			case 'exported':
				return translate('Last call, {time}: P{document} exported.', parameters)
			case 'moved':
				return translate('Last call, {time}: P{document} moved.', parameters)
			case 'removed':
				return translate('Last call, {time}: the copy of P{document} removed, as the settings exclude the document.', parameters)
			case 'reassigned':
				return translate('Last call, {time}: the copy of P{document} removed, as the document goes to another user now.', parameters)
			case 'tagged':
				return translate('Last call, {time}: the tags of P{document} changed.', parameters)
			case 'unchanged':
				return translate('Last call, {time}: the copy of P{document} was current already.', parameters)
			case 'excluded':
				return translate('Last call, {time}: the settings exclude P{document}, such as a document in the inbox of Paperless.', parameters)
			case 'waiting':
				return translate('Last call, {time}: P{document} waits until its owner in Paperless is clear, such as that of an upload. A scheduled run handles it then.', parameters)
			case 'missing':
				return translate('Last call, {time}: Paperless shows no active document P{document}. A scheduled run handles a document in the trash or deleted.', parameters)
			case 'queued':
				return translate('Last call, {time}: P{document} waits for the next background jobs.', parameters)
			case 'off':
				return translate('Last call, {time}: nothing changed for P{document}, as scheduled synchronization or the export is off.', parameters)
			case 'failed':
				return translate('Last call, {time}: P{document} failed: {error}', parameters)
			default:
				return ''
			}
		}

		// The webhook as the server sent it, without its secret: whether it has one, and its last call.
		function showWebhook(webhook) {
			setText(webhookCreate, webhook.configured ? translate('Create a new secret') : translate('Create secret'))
			webhookRemove.hidden = !webhook.configured
			setText(webhookState, webhook.configured
				? translate('The webhook accepts calls with its secret.')
				: translate('The webhook is off: it refuses every call until you create its secret.'))
			const text = webhook.lastCall ? lastCallText(webhook.lastCall) : ''
			webhookLastCall.hidden = text === ''
			setText(webhookLastCall, text)
			showGroups()
		}

		async function refreshWebhook() {
			showWebhook(await request(root.dataset.webhookUrl, 'GET'))
		}

		// A new secret replaces the one before at once; the page shows it this once, selected for copying.
		webhookCreate.addEventListener('click', async function() {
			if (!webhookRemove.hidden && !window.confirm(translate('Create a new secret? The secret before stops working at once, so the workflow of Paperless needs the new one.'))) {
				return
			}
			setBusy(true)
			try {
				const answer = await request(root.dataset.webhookUrl, 'POST')
				showWebhook(answer)
				webhookSecret.value = answer.secret
				webhookSecretField.hidden = false
				webhookSecret.focus()
				webhookSecret.select()
				showMessage(translate('Secret created. Copy it now: it is shown only this once.'), 'success')
			} catch (error) {
				showError(error, translate('Could not create the secret.'))
			} finally {
				setBusy(false)
			}
		})

		webhookRemove.addEventListener('click', async function() {
			if (!window.confirm(translate('Turn the webhook off? Its secret stops working, and the calls of Paperless are refused until you create a new one. The scheduled runs go on.'))) {
				return
			}
			setBusy(true)
			try {
				showWebhook(await request(root.dataset.webhookUrl, 'DELETE'))
				webhookSecret.value = ''
				webhookSecretField.hidden = true
				showMessage(translate('The webhook is off.'), 'success')
			} catch (error) {
				showError(error, translate('Could not turn the webhook off.'))
			} finally {
				setBusy(false)
			}
		})

		// The health check as the server sent it, without its token: whether it has one.
		function showHealthToken(state) {
			setText(healthCreate, state.configured ? translate('Create a new token') : translate('Create token'))
			healthRemove.hidden = !state.configured
			setText(healthState, state.configured
				? translate('The health check answers calls with its token.')
				: translate('The health check is off: it refuses every call until you create its token.'))
			showGroups()
		}

		async function refreshHealthToken() {
			showHealthToken(await request(root.dataset.healthTokenUrl, 'GET'))
		}

		// A new token replaces the one before at once; the page shows it this once, selected for copying.
		healthCreate.addEventListener('click', async function() {
			if (!healthRemove.hidden && !window.confirm(translate('Create a new token? The token before stops working at once, so the monitor needs the new one.'))) {
				return
			}
			setBusy(true)
			try {
				const answer = await request(root.dataset.healthTokenUrl, 'POST')
				showHealthToken(answer)
				healthToken.value = answer.token
				healthTokenField.hidden = false
				healthToken.focus()
				healthToken.select()
				showMessage(translate('Token created. Copy it now: it is shown only this once.'), 'success')
			} catch (error) {
				showError(error, translate('Could not create the token.'))
			} finally {
				setBusy(false)
			}
		})

		healthRemove.addEventListener('click', async function() {
			if (!window.confirm(translate('Revoke the token? The health check refuses the calls of the monitor until you create a new one. The runs go on.'))) {
				return
			}
			setBusy(true)
			try {
				showHealthToken(await request(root.dataset.healthTokenUrl, 'DELETE'))
				healthToken.value = ''
				healthTokenField.hidden = true
				showMessage(translate('The token is revoked.'), 'success')
			} catch (error) {
				showError(error, translate('Could not revoke the token.'))
			} finally {
				setBusy(false)
			}
		})

		// Copies the webhook URL, the secret, the address of the health check or its token, and
		// leaves it selected: when the browser refuses, it can be copied by hand.
		root.querySelectorAll('[data-copy]').forEach(function(button) {
			button.addEventListener('click', async function() {
				const input = document.getElementById(button.dataset.copy)
				const copied = await copyText(input.value).then(function() {
					return true
				}, function() {
					return false
				})
				input.focus()
				input.select()
				if (copied) {
					showMessage(translate('Copied.'), 'success')
				} else {
					showMessage(translate('Selected: copy it with Ctrl+C, or ⌘+C on a Mac.'), 'progress')
				}
			})
		})

		// A field for a user of Nextcloud, with its list and its hint: the target user, and the user
		// of each row of the tags that a user may see. The list offers the users whose ID, name or
		// e-mail address holds what is typed, from a route of the app, which answers whoever may open
		// this page, also a member of a group that it is delegated to. A user ID that Nextcloud
		// doesn't know is marked at once, so that a typo doesn't wait for the save or the next run.
		// check() asks Nextcloud for the user of the field; pick() runs once one was picked.
		function userField(input, listbox, hint, pick) {
			// The user ID that the hint of the field speaks of, null before the first check.
			let checked = null
			// Whether the hint speaks of the last search, that it failed or found nobody, which says
			// nothing about the user of the field yet and so doesn't mark it as invalid.
			let searchSpeaks = false

			function showProblem(text) {
				searchSpeaks = false
				setText(hint, text)
				if (text === '') {
					input.removeAttribute('aria-invalid')
				} else {
					input.setAttribute('aria-invalid', 'true')
					reveal(input)
				}
			}

			function showSearch(text) {
				if (input.getAttribute('aria-invalid') !== 'true' && (searchSpeaks || text !== '')) {
					searchSpeaks = text !== ''
					setText(hint, text)
				}
			}

			async function search(text) {
				try {
					const query = new URLSearchParams({ search: text })
					const answer = await request(root.dataset.usersUrl + '?' + query, 'GET')
					showSearch(answer.users.length === 0 && text !== '' ? translate('No user of Nextcloud has "{text}" in their ID, name or e-mail address.', { text }) : '')
					return answer.users.map(function(user) {
						const name = user.displayname.trim() !== '' ? user.displayname : user.id
						const notes = name === user.id ? [] : [user.id]
						// A disabled user can't own an archive: a run fails until the account is enabled.
						if (user.enabled === false) {
							notes.push(translate('disabled'))
						}
						return { value: user.id, label: name, note: notes.join(' · ') }
					})
				} catch (error) {
					showSearch(translate('Could not search the users of Nextcloud: {error}', { error: error.message }))
					return []
				}
			}

			// Asks Nextcloud for the user of the field, unless that was the last one it asked for.
			// Only an answer that the user doesn't exist marks the field; when Nextcloud can't answer,
			// the save still tests the user.
			async function check() {
				const id = input.value.trim()
				if (id === checked) {
					return
				}
				checked = id
				showProblem('')
				if (id === '') {
					return
				}
				let known = true
				try {
					await request(root.dataset.usersUrl + '/' + encodeURIComponent(id), 'GET')
				} catch (error) {
					known = error.status !== 404
				}
				if (checked === id && !known) {
					showProblem(translate('Nextcloud has no user with the ID {user}. Pick one from the list.', { user: id }))
				}
			}

			combobox(input, listbox, search, function(option) {
				input.value = option.value
				checked = option.value
				showProblem('')
				pick()
			})
			input.addEventListener('change', check)
			return { check }
		}

		const targetUserField = userField(targetUser, element('target-user-options'), element('target-user-hint'), function() {
			// A change, as when the field loses the focus: an input event would open the list again.
			targetUser.dispatchEvent(new Event('change', { bubbles: true }))
		})

		// The group that may send files from Files, and the one whose members alone get their documents
		// in per-user ownership: the groups of Nextcloud whose ID or name holds what is typed, from
		// another route of the app, with the problem of a search below its field. The save checks that
		// the group exists.
		const sendGroup = element('send-group')
		const sendGroupProblem = element('send-group-problem')
		const userGroup = element('user-group')
		const userGroupProblem = element('user-group-problem')

		async function searchGroups(text, problem = sendGroupProblem) {
			try {
				const query = new URLSearchParams({ search: text })
				const answer = await request(root.dataset.groupsUrl + '?' + query, 'GET')
				setText(problem, answer.groups.length === 0 && text !== '' ? translate('No group of Nextcloud has "{text}" in its ID or name.', { text }) : '')
				return answer.groups.map(function(group) {
					const name = group.displayname.trim() !== '' ? group.displayname : group.id
					return { value: group.id, label: name, note: name === group.id ? '' : group.id }
				})
			} catch (error) {
				setText(problem, translate('Could not search the groups of Nextcloud: {error}', { error: error.message }))
				return []
			}
		}

		combobox(sendGroup, element('send-group-options'), searchGroups, function(option) {
			sendGroup.value = option.value
			setText(sendGroupProblem, '')
			sendGroup.dispatchEvent(new Event('change', { bubbles: true }))
		})
		combobox(userGroup, element('user-group-options'), function(text) {
			return searchGroups(text, userGroupProblem)
		}, function(option) {
			userGroup.value = option.value
			setText(userGroupProblem, '')
			userGroup.dispatchEvent(new Event('change', { bubbles: true }))
		})
		ownership.addEventListener('change', showOwnership)

		// The tags of Paperless, which every tag picker offers: their names, or null while the page
		// doesn't know them. The page reads them with the saved connection, as a run does, and anew
		// after a save or a disconnect, which may change it, and after a failure, such as while
		// Paperless was down. A search waits for the request; each request counts up, so that the
		// answer for a connection that changed since then changes nothing.
		let paperlessTags = null
		let tagsLoading = null
		let tagsRequest = 0
		let tagsFailed = false
		const tagPickers = []

		// A run compares the names of tags in small letters, and so does the page.
		function tagKey(name) {
			return name.toLowerCase()
		}

		function splitTags(text) {
			return text.split(/[,\r\n]+/).map(function(name) {
				return name.trim()
			}).filter(function(name) {
				return name !== ''
			})
		}

		// The name of Paperless for a name, which may differ in its case, or undefined when Paperless
		// has no such tag; the name itself while the page doesn't know the tags.
		function paperlessName(name) {
			if (paperlessTags === null) {
				return name
			}
			return paperlessTags.find(function(tag) {
				return tagKey(tag) === tagKey(name)
			})
		}

		function loadTags() {
			if (tagsLoading === null) {
				reloadTags()
			}
			return tagsLoading
		}

		// Asks for the tags anew; the names known so far stay until the answer arrives.
		function reloadTags() {
			tagsLoading = fetchTags()
			return tagsLoading
		}

		async function fetchTags() {
			const current = ++tagsRequest
			let tags = null
			let status = ''
			try {
				const answer = await request(root.dataset.tagsUrl, 'GET')
				tags = Array.isArray(answer.tags) ? answer.tags.filter(function(tag) {
					return typeof tag === 'string'
				}) : []
				status = tags.length === 0 ? translate('Paperless has no tags yet.') : ''
			} catch (error) {
				status = error.message
			}
			if (current !== tagsRequest) {
				return
			}
			paperlessTags = tags
			tagsFailed = tags === null
			tagPickers.forEach(function(picker) {
				picker.showStatus(status)
				picker.show()
			})
		}

		function forgetTags() {
			tagsRequest++
			tagsLoading = null
			tagsFailed = false
			paperlessTags = null
			tagPickers.forEach(function(picker) {
				picker.showStatus('')
			})
		}

		// The saved views of Paperless, which the page asks for once something needs them, and again
		// after a save, which may have changed the connection, or after a failure: their IDs and names,
		// or null while the page doesn't know them. Until then, the names of those that users may see
		// are the ones that the last run or save saw.
		const lastViewNames = initialState('userViews') || {}
		let paperlessViews = null
		let viewsLoading = null
		let viewsRequest = 0
		// Why Paperless didn't list its saved views, for the rows of the users who have one.
		let viewsProblem = ''

		function fetchViews() {
			if (viewsLoading === null) {
				const current = ++viewsRequest
				viewsLoading = request(root.dataset.viewsUrl, 'GET').then(function(answer) {
					const views = Array.isArray(answer.views) ? answer.views : []
					if (current === viewsRequest) {
						paperlessViews = views
						viewsProblem = ''
					}
					return views
				}, function(error) {
					if (current === viewsRequest) {
						viewsLoading = null
						viewsProblem = error.message
					}
					throw error
				})
			}
			return viewsLoading
		}

		function forgetViews() {
			viewsRequest++
			viewsLoading = null
			paperlessViews = null
			viewsProblem = ''
		}

		// The name of a view for a list, with its ID when another view has the name.
		function viewName(view, views) {
			const repeated = views.filter(function(other) { return other.name === view.name }).length > 1
			return repeated ? view.name + ' (' + view.id + ')' : view.name
		}

		// The ID of the saved view that a name between the tags of a user stands for, as view:3, or null
		// for a tag.
		function viewOf(name) {
			const match = /^view:([1-9]\d*)$/i.exec(name)
			return match === null ? null : match[1]
		}

		// A list of tags of a setting, as templates/settings.php draws it: a chip for each name, with
		// a button that removes it, and a field that adds the tags of Paperless or any name that is
		// typed, also of a tag that Paperless doesn't have yet, which is marked, so that a typo shows.
		// The setting itself is the hidden input, with the names separated by commas, as the server
		// stores them; a change of it is an input event of the form, as a change of any other setting.
		// The list of a user who may see some tags holds saved views of Paperless as well, as view:3.
		function tagPicker(container) {
			// The hidden setting, or the hidden tags of a row of the tags that a user may see.
			const setting = container.querySelector('[data-setting], [data-tags]')
			const withViews = setting.dataset.tags !== undefined
			const input = container.querySelector('[role="combobox"]')
			const prefix = input.id.replace(/-input$/, '')
			const part = function(name) {
				return container.querySelector('#' + prefix + '-' + name)
			}
			const list = part('list')
			const status = part('status')
			const announcement = part('announcement')
			let tagsStatus = ''

			function chosen() {
				return splitTags(setting.value)
			}

			function viewIdOf(name) {
				return withViews ? viewOf(name) : null
			}

			// The name of Paperless for a name of the list, as paperlessName() gives that of a tag.
			function nameOf(name) {
				const id = viewIdOf(name)
				if (id === null) {
					return paperlessName(name)
				}
				return paperlessViews === null || paperlessViews.some(function(view) { return String(view.id) === id }) ? 'view:' + id : undefined
			}

			// What a chip and the announcements call a name of the list: a view by its name.
			function labelOf(name) {
				const id = viewIdOf(name)
				if (id === null) {
					return name
				}
				const view = (paperlessViews || []).find(function(listed) { return String(listed.id) === id })
				const known = view !== undefined ? viewName(view, paperlessViews) : lastViewNames[id]
				return known ? translate('Saved view: {name}', { name: known }) : translate('Saved view {id}', { id })
			}

			function showProblems() {
				const views = chosen().some(function(name) { return viewIdOf(name) !== null })
				setText(status, [tagsStatus, views ? viewsProblem : ''].filter(Boolean).join(' '))
			}

			function show() {
				const names = chosen()
				showProblems()
				list.hidden = names.length === 0
				list.replaceChildren(...names.map(function(name) {
					const item = document.createElement('li')
					item.className = 'paperless-sync-chip'
					const label = document.createElement('span')
					label.textContent = labelOf(name)
					item.append(label)
					if (nameOf(name) === undefined) {
						item.classList.add('paperless-sync-chip--new')
						const note = document.createElement('span')
						note.className = 'paperless-sync-chip-note'
						note.textContent = translate('not in Paperless')
						item.append(' ', note)
					}
					const remove = document.createElement('button')
					remove.type = 'button'
					remove.className = 'paperless-sync-chip-remove'
					remove.title = translate('Remove {tag}', { tag: labelOf(name) })
					remove.setAttribute('aria-label', remove.title)
					remove.textContent = '×'
					remove.addEventListener('click', function() {
						removeTag(name)
						input.focus()
					})
					item.append(remove)
					return item
				}))
			}

			function set(names) {
				setting.value = names.join(', ')
				show()
				setting.dispatchEvent(new Event('input', { bubbles: true }))
			}

			// Adds names, as Paperless writes them when it has them, each once; a screen reader hears
			// what changed.
			function add(names) {
				const before = chosen()
				const added = []
				let repeated = ''
				names.forEach(function(typed) {
					const name = nameOf(typed) || typed
					if (before.concat(added).some(function(tag) { return tagKey(tag) === tagKey(name) })) {
						repeated = name
					} else {
						added.push(name)
					}
				})
				if (added.length > 0) {
					set(before.concat(added))
					setText(announcement, translate('Added: {tags}', { tags: added.map(labelOf).join(', ') }))
				} else if (repeated !== '') {
					setText(announcement, translate('{tag} is already in the list.', { tag: labelOf(repeated) }))
				}
			}

			function removeTag(name) {
				set(chosen().filter(function(tag) {
					return tag !== name
				}))
				setText(announcement, translate('Removed: {tag}', { tag: labelOf(name) }))
			}

			// Adds what is typed in the field, which a save or a dry-run sends too, and closes the
			// list, which would otherwise open again for the empty field.
			function addTyped() {
				if (input.value.trim() === '') {
					return
				}
				const names = splitTags(input.value)
				input.value = ''
				picker.close()
				add(names)
				// The field is empty again: without a change of the setting, which updates the form
				// by its input event, the note of unsaved changes would stay for what was typed.
				updateForm()
			}

			async function search(text) {
				await loadTags()
				if (withViews && tokenConfigured) {
					// An account that may not list the views offers the tags alone.
					await fetchViews().catch(showProblems)
				}
				const taken = chosen().map(tagKey)
				const wanted = tagKey(text)
				const names = (paperlessTags || []).filter(function(tag) {
					return !taken.includes(tagKey(tag)) && tagKey(tag).includes(wanted) && viewIdOf(tag) === null
				})
				// The tags whose names start with the text first, each group in the order of the server.
				names.sort(function(first, second) {
					return Number(!tagKey(first).startsWith(wanted)) - Number(!tagKey(second).startsWith(wanted))
				})
				const found = names.map(function(tag) {
					return { value: tag, label: tag, note: '' }
				})
				if (withViews) {
					(paperlessViews || []).forEach(function(view) {
						if (!taken.includes('view:' + view.id) && tagKey(view.name).includes(wanted)) {
							found.push({ value: 'view:' + view.id, label: viewName(view, paperlessViews), note: translate('Saved view') })
						}
					})
				}
				if (text !== '' && !taken.includes(wanted) && paperlessTags !== null && nameOf(text) === undefined) {
					found.push({ value: text, label: translate('Add "{tag}"', { tag: text }), note: translate('not in Paperless') })
				}
				return found
			}

			const picker = combobox(input, part('options'), search, function(option) {
				input.value = ''
				add([option.value])
			})
			input.addEventListener('keydown', function(event) {
				if (event.defaultPrevented || event.isComposing) {
					// The list took the key, to pick an option, or an input method.
					return
				}
				if (event.key === 'Enter' && input.value.trim() !== '') {
					// Adds the name instead of submitting the form.
					event.preventDefault()
					addTyped()
				} else if (event.key === 'Backspace' && input.value === '') {
					const names = chosen()
					if (names.length > 0) {
						event.preventDefault()
						removeTag(names[names.length - 1])
					}
				}
			})
			// A comma or a line break, also in a pasted list, ends a name.
			input.addEventListener('input', function() {
				const parts = input.value.split(/[,\r\n]/)
				if (parts.length > 1) {
					const rest = parts.pop()
					add(splitTags(parts.join(',')))
					input.value = rest.trimStart()
				}
			})
			// Leaving the field adds what is typed, unless the focus goes to a button that removes a tag.
			input.addEventListener('blur', function(event) {
				if (!list.contains(event.relatedTarget)) {
					addTyped()
				}
			})
			// After a failure, such as while Paperless was down, the tags are asked for again.
			input.addEventListener('focus', function() {
				if (tagsFailed) {
					reloadTags()
				}
			})

			return {
				input,
				show,
				addTyped,
				typed: function() {
					return input.value.trim() !== ''
				},
				showStatus: function(text) {
					tagsStatus = text
					showProblems()
				},
			}
		}

		root.querySelectorAll('[data-tag-picker]').forEach(function(container) {
			tagPickers.push(tagPicker(container))
		})

		// Adds the option of a view that the page doesn't know, such as the chosen one before Paperless
		// answers, so that the list can show it.
		function offerView(list, id) {
			if (!Array.from(list.options).some(function(option) { return option.value === id })) {
				list.append(new window.Option(translate('Saved view {id}', { id }), id))
			}
		}

		// Shows the views in the list, those of one name with their IDs, and keeps the choice, also of
		// a view that Paperless no longer shows, which it marks.
		function showViews(views) {
			const chosen = savedView.selectedOptions[0]
			const options = views.map(function(view) {
				return new window.Option(viewName(view, views), String(view.id))
			})
			if (chosen.value !== '0' && !options.some(function(option) { return option.value === chosen.value })) {
				if (chosen.dataset.gone === undefined) {
					chosen.dataset.gone = ''
					chosen.textContent += ' — ' + translate('not in Paperless')
				}
				options.push(chosen)
			}
			const value = chosen.value
			savedView.replaceChildren(savedView.options[0], ...options)
			savedView.value = value
			setText(savedViewStatus, views.length === 0 ? translate('Paperless shows the account of the app no saved view yet. The guide says how to share one with it.') : '')
			showGroups()
		}

		// Asks for the views once their fold is open.
		async function loadViews() {
			if (!savedViewFold.open || !tokenConfigured) {
				return
			}
			const asked = fetchViews()
			const current = viewsRequest
			try {
				const views = await asked
				if (current === viewsRequest) {
					showViews(views)
				}
			} catch (error) {
				if (current === viewsRequest) {
					setText(savedViewStatus, error.message)
				}
			}
		}
		savedViewFold.addEventListener('toggle', loadViews)

		// Asks for the views once a user has one, and shows their names in the rows.
		async function loadUserViews() {
			const pickers = userTagRows.filter(function(row) {
				return splitTags(row.tags.value).some(function(name) { return viewOf(name) !== null })
			}).map(function(row) { return row.picker })
			if (pickers.length === 0 || !tokenConfigured) {
				return
			}
			// A failure stands in viewsProblem, which the rows show.
			await fetchViews().catch(function() {})
			pickers.forEach(function(picker) {
				picker.show()
			})
		}

		// The pages of Paperless, whose addresses people copy from the browser: a request of the app
		// goes to the address before them.
		const paperlessPages = /\/(?:dashboard|documents|view|asn|attributes|documentproperties|tags|correspondents|documenttypes|storagepaths|customfields|workflows|ocr-templates|share-links|savedviews|usersgroups|mail|tasks|trash|logs|config|settings|admin|api|accounts\/login)(?:\/.*)?$/
		// The addresses that people entered again after the page took a part of them away: Paperless
		// may run under a path of such a name.
		const keptAddresses = []

		// Takes the page of Paperless off an address, such as /dashboard, with a word about it.
		function takePageOff(input) {
			const note = element(input.id.replace('paperless-sync-', '') + '-note')
			const typed = input.value.trim()
			setText(note, '')
			if (!/^https?:\/\//i.test(typed) || !URL.canParse(typed) || keptAddresses.includes(typed) || typed === input.defaultValue || normalizeUrl(typed) === savedUrl) {
				return
			}
			const url = new URL(typed)
			const base = url.pathname.replace(paperlessPages, '')
			if (base === url.pathname || url.username !== '') {
				return
			}
			keptAddresses.push(typed)
			input.value = url.origin + base
			setText(note, translate('{page} is a page of Paperless, so the address is {address} without it. If Paperless runs under that path, enter it again.', { page: url.pathname.slice(base.length), address: input.value }))
			input.dispatchEvent(new Event('input', { bubbles: true }))
		}
		for (const input of [paperlessUrl, element('paperless-public-url')]) {
			input.addEventListener('change', function() {
				takePageOff(input)
			})
		}

		// The tags that a user may see, as a table: a row for each user, with a field that offers the
		// users of Nextcloud and a tag picker of the tags of Paperless. The setting itself is the
		// hidden field, with a line for each row, user = Tag, Tag, as the server stores it and
		// Paperless Unified Search reads it, with view:3 for a saved view; a change of a row is a change
		// of the setting.
		const userTagsSetting = root.querySelector('[data-setting="user_tags"]')
		const userTagsTable = element('user-tags-table')
		const userTagsBody = element('user-tags-rows')
		const userTagsRow = element('user-tags-row')
		const addUserTags = element('user-tags-add')
		let userTagRows = []
		let userTagRowCount = 0

		// The rows as the lines of the setting, without those that are still empty.
		function userTagLines() {
			return userTagRows.map(function(row) {
				return { user: row.user.value.trim(), tags: splitTags(row.tags.value) }
			}).filter(function(line) {
				return line.user !== '' || line.tags.length > 0
			}).map(function(line) {
				return line.user + ' = ' + line.tags.join(', ')
			}).join('\n')
		}

		function writeUserTags() {
			userTagsSetting.value = userTagLines()
			userTagsSetting.dispatchEvent(new Event('input', { bubbles: true }))
		}

		// The user of the first row that the server refuses, or of the first row: a user whom Nextcloud
		// doesn't know, tags without a user, a second row of a user, or the target user, who gets every
		// document.
		function refusedRowUser() {
			const taken = [targetUser.value.trim().toLowerCase()]
			const refused = userTagRows.find(function(row) {
				const user = row.user.value.trim().toLowerCase()
				if (row.user.getAttribute('aria-invalid') === 'true' || (user === '' ? row.tags.value !== '' : taken.includes(user))) {
					return true
				}
				taken.push(user)
				return false
			})
			return (refused || userTagRows[0]).user
		}

		function addUserTagsRow(user, tags) {
			const id = 'paperless-sync-user-tags-' + (++userTagRowCount)
			const row = userTagsRow.content.firstElementChild.cloneNode(true)
			const userInput = row.querySelector('[data-row-user]')
			const userOptions = row.querySelector('[data-row-user-options]')
			const problem = row.querySelector('[data-row-user-problem]')
			userInput.id = id + '-user'
			userOptions.id = id + '-user-options'
			problem.id = id + '-user-problem'
			userInput.setAttribute('aria-controls', userOptions.id)
			userInput.setAttribute('aria-describedby', problem.id)
			userInput.value = user
			const tagsContainer = row.querySelector('[data-row-tags]')
			const tagsInput = tagsContainer.querySelector('[role="combobox"]')
			tagsInput.id = id + '-tags-input'
			tagsContainer.querySelectorAll('[data-part]').forEach(function(part) {
				part.id = id + '-tags-' + part.dataset.part
			})
			tagsInput.setAttribute('aria-controls', id + '-tags-options')
			tagsInput.setAttribute('aria-describedby', id + '-tags-status')
			const tagsSetting = tagsContainer.querySelector('[data-tags]')
			tagsSetting.value = tags
			userTagsBody.append(row)
			const picker = tagPicker(tagsContainer)
			tagPickers.push(picker)
			picker.show()
			userField(userInput, userOptions, problem, writeUserTags).check()
			const entry = { user: userInput, tags: tagsSetting, picker }
			row.querySelector('[data-row-remove]').addEventListener('click', function() {
				tagPickers.splice(tagPickers.indexOf(picker), 1)
				userTagRows = userTagRows.filter(function(other) {
					return other !== entry
				})
				row.remove()
				userTagsTable.hidden = userTagRows.length === 0
				writeUserTags()
				addUserTags.focus()
			})
			// A change of the user, or of the tags, which the tag picker reports as an input event of
			// its hidden field; the typing in its own field adds no tag yet.
			row.addEventListener('input', function(event) {
				if (event.target !== tagsInput) {
					writeUserTags()
				}
			})
			userTagRows.push(entry)
			userTagsTable.hidden = false
			return entry
		}

		// Draws the rows of the setting anew, as after a save, unless they show it already: the field
		// with the focus, such as after Enter in it, then keeps it.
		function showUserTags() {
			const lines = userTagsSetting.value
			if (lines === userTagLines()) {
				return
			}
			userTagRows.forEach(function(row) {
				tagPickers.splice(tagPickers.indexOf(row.picker), 1)
			})
			userTagRows = []
			// Chromium takes the focus from a field that leaves the page, which adds what is typed in
			// it and writes the setting from the rows, of which there are none now: so the lines are
			// those from before.
			userTagsBody.replaceChildren()
			userTagsSetting.value = lines
			lines.split(/\r?\n/).forEach(function(text) {
				const at = text.indexOf('=')
				if (text.trim() !== '') {
					addUserTagsRow(at < 0 ? text.trim() : text.slice(0, at).trim(), at < 0 ? '' : splitTags(text.slice(at + 1)).join(', '))
				}
			})
			userTagsTable.hidden = userTagRows.length === 0
		}

		addUserTags.addEventListener('click', function() {
			addUserTagsRow('', '').user.focus()
		})

		// The shares of the target user that show a user with tags more than their tags, or may, for
		// the saved settings, which only a click removes, with the password confirmed.
		const sharesPanel = element('user-tags-shares')
		const sharesList = element('user-tags-share-list')
		const removeShares = element('user-tags-remove-shares')
		const sharesStatus = element('user-tags-shares-status')
		let shownShares = []

		// A share with a Team names the users with tags in it; one with a conversation of Talk or a
		// board of Deck, and a Team whose members Nextcloud didn't list, says that it may reach one.
		function shareText(share) {
			const parameters = { path: share.path, name: share.with, users: share.users.join(', ') }
			switch (share.type) {
			case 'group':
				return translate('{path}, shared with the group {group}: {users}', { ...parameters, group: share.with })
			case 'team':
				return share.known
					? translate('{path}, shared with the Team {name}: {users}', parameters)
					: translate('{path}, shared with the Team {name}, whose members Nextcloud does not name', parameters)
			case 'conversation':
				return translate('{path}, shared with the Talk conversation {name}, whose members Nextcloud does not name', parameters)
			case 'board':
				return translate('{path}, shared with the Deck board {name}, whose members Nextcloud does not name', parameters)
			default:
				return translate('{path}, shared with {users}', parameters)
			}
		}

		function showShares(shares) {
			shownShares = shares
			sharesPanel.hidden = shares.length === 0
			if (shares.length > 0) {
				// They show someone more than their tags, which must not wait behind a folded group.
				reveal(sharesPanel)
			}
			sharesList.replaceChildren(...shares.map(function(share) {
				const item = document.createElement('li')
				item.textContent = shareText(share)
				return item
			}))
		}

		async function refreshShares() {
			try {
				showShares((await request(root.dataset.tagSharesUrl, 'GET')).shares)
				setText(sharesStatus, '')
			} catch (error) {
				setText(sharesStatus, error.message)
			}
		}

		// A share that is removed is gone for everyone whom it reaches, such as the rest of a group,
		// so the page asks first.
		removeShares.addEventListener('click', async function() {
			if (!window.confirm(translatePlural(
				'Remove %n share? Everyone whom it reaches loses it, not only the users with tags. The files stay.',
				'Remove %n shares? Everyone whom they reach loses them, not only the users with tags. The files stay.',
				shownShares.length,
			))) {
				return
			}
			removeShares.disabled = true
			try {
				const answer = await request(root.dataset.tagSharesUrl, 'DELETE', {
					ids: shownShares.map(function(share) {
						return share.id
					}),
				})
				showShares(answer.shares)
				setText(sharesStatus, translatePlural('Removed %n share.', 'Removed %n shares.', answer.removed))
			} catch (error) {
				setText(sharesStatus, error.message)
			} finally {
				removeShares.disabled = false
			}
			// The focus stays with the button, or goes to the one before it, once it is gone with its list.
			(sharesPanel.hidden ? addUserTags : removeShares).focus()
		})

		// Adds the names that are typed in a tag picker but not yet added, before the settings of the
		// form are sent.
		function addTypedTags() {
			tagPickers.forEach(function(picker) {
				picker.addTyped()
			})
		}

		form.addEventListener('submit', async function(event) {
			event.preventDefault()
			// A name that is typed but not yet added is saved as well.
			addTypedTags()
			setBusy(true)
			const testing = willTest()
			showMessage(testing ? translate('Testing Paperless and Nextcloud access…') : translate('Saving the settings…'), 'progress')
			let saved = false
			const sent = snapshot()
			try {
				const config = await request(root.dataset.saveUrl, 'POST', sent)
				applyConfig(config, sent)
				const counts = revealChecks(config.checks)
				if (!config.connectionTested) {
					showMessage(translate('Saved. Scheduled synchronization is off; the connection was not tested.'), 'success')
				} else if (counts.failed > 0) {
					// A check of one module failed, such as a missing permission for the tags: the
					// settings are saved, and the runs fail until it passes.
					showMessage(translatePlural('Configuration saved, but %n check failed, and runs fail until it passes. The connection checklist says what to do.', 'Configuration saved, but %n checks failed, and runs fail until they pass. The connection checklist says what to do.', counts.failed), 'error')
				} else if (counts.warning > 0) {
					showMessage(translate('Connection successful. Configuration saved. Read the notes of the connection checklist.'), 'success')
				} else {
					showMessage(translate('Connection successful. Configuration saved.'), 'success')
				}
				saved = true
			} catch (error) {
				revealChecks(error.checks)
				showError(error, translate('Could not save the configuration.'))
			} finally {
				setBusy(false)
			}
			if (saved) {
				// The schedule may have changed, and with it the next scheduled run, and the
				// preview may now reach Paperless.
				await refreshQuietly()
				updatePreview()
			}
		})

		// The checklist of the settings in the form, without saving them.
		test.addEventListener('click', async function() {
			addTypedTags()
			setBusy(true)
			showMessage(translate('Testing Paperless and Nextcloud access…'), 'progress')
			try {
				const result = await request(root.dataset.testUrl, 'POST', snapshot())
				const counts = revealChecks(result.checks)
				if (counts.failed > 0) {
					showMessage(translatePlural('%n check failed. The connection checklist says what to do.', '%n checks failed. The connection checklist says what to do.', counts.failed), 'error')
					// A failure that a setting of the form fixes, such as "Paperless runs in my local
					// network", moves the focus to that setting, as a refused save does.
					const fixable = result.checks.find(function(line) {
						return line.status === 'failed' && line.setting
					})
					const setting = settingNamed(fixable?.setting)
					if (setting !== null) {
						focusSetting(setting)
					}
				} else if (counts.warning > 0) {
					showMessage(translate('Every check passed. Read the notes of the connection checklist.'), 'success')
				} else {
					showMessage(translate('Every check passed.'), 'success')
				}
			} catch (error) {
				showError(error, translate('Could not test the connection.'))
			} finally {
				setBusy(false)
			}
		})

		// The setup of the account asks for the settings of the form and the token of a superuser of
		// Paperless, which the page sends for this request alone; the token of the app stays out.
		function accountRequest(sent, update) {
			return { settings: sent.settings, superuserToken: accountToken.value, username: accountUsername.value, update }
		}

		// The fields of the setup, by the setting that an answer names as the way out.
		const accountFields = { account_token: accountToken, account_username: accountUsername }

		// Creates the account of the app in Paperless, saves the settings of the form with its token
		// and shows the checklist, as a save does. A user that exists already changes only when the
		// administrator agrees, because it gets new permissions and a new password.
		accountCreate.addEventListener('click', async function() {
			addTypedTags()
			setBusy(true)
			showMessage(translate('Creating the account in Paperless…'), 'progress')
			const sent = snapshot()
			let saved = false
			try {
				let answer
				try {
					answer = await request(root.dataset.accountUrl, 'POST', accountRequest(sent, false))
				} catch (error) {
					if (error.status !== 409 || !window.confirm(error.message)) {
						throw error
					}
					showMessage(translate('Updating the account in Paperless…'), 'progress')
					answer = await request(root.dataset.accountUrl, 'POST', accountRequest(sent, true))
				}
				accountToken.value = ''
				applyConfig(answer, sent)
				const counts = revealChecks(answer.checks)
				const username = answer.account.username
				const done = answer.account.created
					? translate('Paperless Sync created the account {username} in Paperless and saved the settings with its token.', { username })
					: translate('Paperless Sync updated the account {username} in Paperless and saved the settings with its token.', { username })
				if (counts.failed > 0) {
					showMessage(done + ' ' + translatePlural('%n check failed. The connection checklist says what to do.', '%n checks failed. The connection checklist says what to do.', counts.failed), 'error')
				} else if (counts.warning > 0) {
					showMessage(done + ' ' + translate('Read the notes of the connection checklist.'), 'success')
				} else {
					showMessage(done, 'success')
				}
				saved = true
			} catch (error) {
				revealChecks(error.checks)
				const field = accountFields[error.setting]
				if (error.status === 409) {
					// The administrator kept the user as it is.
					showMessage(translate('The user exists in Paperless already and stays as it is. Choose another username, or update it.'), 'progress')
					focusSetting(accountUsername)
				} else if (field) {
					showMessage(error.message, 'error')
					focusSetting(field)
				} else {
					showError(error, translate('Could not set up the account in Paperless.'))
				}
			} finally {
				setBusy(false)
			}
			if (saved) {
				await refreshQuietly()
				updatePreview()
			}
		})
		// Enter in a field of the setup sets up the account, instead of saving the form without it.
		for (const field of [accountToken, accountUsername]) {
			field.addEventListener('keydown', function(event) {
				if (event.key === 'Enter') {
					event.preventDefault()
					if (!accountCreate.disabled) {
						accountCreate.click()
					}
				}
			})
		}

		dryRun.addEventListener('click', function() {
			addTypedTags()
			runSync(true)
		})
		run.addEventListener('click', function() {
			if (window.confirm(translate('Run synchronization now and apply the configured file moves and deletion policy?'))) {
				runSync(false)
			}
		})
		refresh.addEventListener('click', async function() {
			setBusy(true)
			try {
				await Promise.all([refreshStatus(), refreshWebhook(), refreshHealthToken()])
				showMessage(translate('Status refreshed.'), 'success')
			} catch (error) {
				showError(error, translate('Could not refresh status.'))
			} finally {
				setBusy(false)
			}
		})
		// Where the copies of a document are, and why there is none (DocumentLookup), below its field.
		const lookupId = element('lookup-id')
		const lookupResult = element('lookup-result')

		// Looks up a document that the report names, and moves to the field with its result below it.
		function lookUp(id) {
			reveal(lookupId)
			lookupId.value = id
			element('lookup-form').requestSubmit()
			lookupId.focus({ preventScroll: true })
			lookupId.scrollIntoView({ block: 'center' })
		}

		element('lookup-form').addEventListener('submit', async function(event) {
			event.preventDefault()
			const start = element('lookup-start')
			start.disabled = true
			lookupResult.hidden = false
			lookupResult.replaceChildren(paragraph('paperless-sync-field-hint', translate('Reading Paperless …')))
			try {
				const answer = await request(root.dataset.documentUrl + '?' + new URLSearchParams({ id: lookupId.value.trim() }), 'GET')
				const list = document.createElement('ul')
				list.append(...answer.lines.map(function(line) {
					const item = checkItem(line, line.status, line.status === 'passed' ? '' : checkStates[line.status].label)
					// The setting that decides it, such as the excluded tags, is one click away.
					const setting = settingNamed(line.setting)
					if (setting !== null) {
						const lead = document.createElement('button')
						lead.type = 'button'
						lead.className = 'paperless-sync-text-button'
						lead.textContent = translate('Go to the setting')
						lead.addEventListener('click', function() {
							focusSetting(setting)
						})
						item.lastElementChild.append(lead)
					}
					return item
				}))
				const footer = paragraph('paperless-sync-errors-help', '')
				const link = document.createElement('a')
				link.href = answer.url
				link.target = '_blank'
				link.rel = 'noreferrer noopener'
				link.textContent = translate('Open in Paperless')
				footer.append(link)
				lookupResult.replaceChildren(list, footer)
			} catch (error) {
				const list = document.createElement('ul')
				list.append(checkItem({ message: error.message }, 'failed'))
				lookupResult.replaceChildren(list)
			} finally {
				start.disabled = false
			}
		})
		// Writes every copy again from Paperless, as occ paperless_sync:forget --all does
		// (SyncController::forget()), such as after copies were edited or damaged in Nextcloud:
		// the next runs do the work, batch by batch, and the answer says how many copies they write.
		rewrite.addEventListener('click', async function() {
			if (!window.confirm(translate('Write every copy again from Paperless? The next runs download each document again, batch by batch, and write it in place of its copy. A copy that someone edited in Nextcloud gets the content of Paperless again, and the edit stays as an earlier version under Versions.'))) {
				return
			}
			setBusy(true)
			try {
				const result = await request(root.dataset.forgetUrl, 'POST', { all: true })
				showMessage(result.message, 'success')
			} catch (error) {
				showError(error, translate('Could not write the copies again.'))
			} finally {
				setBusy(false)
			}
		})
		reset.addEventListener('click', async function() {
			let question = translate('Disconnect Paperless? This deletes the stored API token and turns off scheduled synchronization and the access to the local network. The other settings, the synchronized files and their state stay as they are.')
			if (isDirty()) {
				question += ' ' + translate('Your unsaved changes will be discarded.')
			}
			if (!window.confirm(question)) {
				return
			}
			setBusy(true)
			let disconnected = false
			const before = snapshot()
			try {
				applyConfig(await request(root.dataset.resetUrl, 'DELETE'), before)
				showMessage(translate('Paperless disconnected: the API token is deleted and scheduled synchronization is off. The other settings and the files are unchanged.'), 'success')
				disconnected = true
			} catch (error) {
				showError(error, translate('Could not disconnect Paperless.'))
			} finally {
				setBusy(false)
			}
			if (disconnected) {
				// Without the schedule, there is no next scheduled run, and without the token no preview.
				await refreshQuietly()
				updatePreview()
			}
		})

		gettingStartedShow.addEventListener('click', function() {
			showGettingStarted(true)
		})
		gettingStartedHide.addEventListener('click', function() {
			showGettingStarted(false)
		})
		gettingStarted.querySelectorAll('[data-step-target]').forEach(function(button) {
			button.addEventListener('click', function() {
				focusSetting(stepTarget(button.dataset.stepTarget))
			})
		})

		errorsSetting.addEventListener('click', function() {
			focusSetting(settingNamed(errorsSetting.dataset.target))
		})

		// Every group and fold at once, for those who read or search them all, and folded again.
		openAll.addEventListener('click', function() {
			const open = openAll.dataset.open !== 'true'
			openAll.dataset.open = String(open)
			setText(openAll, open ? translate('Fold the settings') : translate('Show every setting'))
			form.querySelectorAll('details').forEach(function(fold) {
				fold.open = open
			})
		})

		// The browser names a field that is empty or wrong only when it can move the focus there, and
		// saves nothing otherwise without a word: the fold around it opens first.
		form.addEventListener('invalid', function(event) {
			reveal(event.target)
		}, true)

		// A link to a setting, such as #included_tags of a notification, or to a part of the page by
		// its ID, such as #paperless-sync-webhook, opens its group and leads there.
		function followLink() {
			const name = window.location.hash.slice(1)
			const target = settingNamed(name) || (name === '' ? null : root.querySelector('#' + window.CSS.escape(name)))
			if (target !== null) {
				focusSetting(target)
			}
		}
		window.addEventListener('hashchange', followLink)

		form.addEventListener('input', updateForm)
		form.addEventListener('change', updateForm)
		form.addEventListener('input', outdateChecks)
		form.addEventListener('change', outdateChecks)
		// Leaving the page with unsaved changes asks first, in a dialog of the browser.
		window.addEventListener('beforeunload', function(event) {
			if (isDirty()) {
				event.preventDefault()
				event.returnValue = true
			}
		})

		const config = initialState('config')
		if (config !== null) {
			applyConfig(config)
		} else {
			// Without the initial state, the form as the server rendered it is the saved state.
			tokenConfigured = !token.required
			savedUrl = normalizeUrl(paperlessUrl.defaultValue)
			savedTargetUser = root.querySelector('[data-setting="target_user"]').defaultValue
			showUserTags()
			savedValues = settings()
			savedSettings = JSON.stringify(savedValues)
			if (tokenConfigured) {
				loadTags()
			}
			tagPickers.forEach(function(picker) {
				picker.show()
			})
			targetUserField.check()
			updateForm()
		}
		const status = initialState('status')
		if (status !== null) {
			updateStatus(status)
		}
		const webhook = initialState('webhook')
		if (webhook !== null) {
			showWebhook(webhook)
		}
		const healthTokenState = initialState('healthToken')
		if (healthTokenState !== null) {
			showHealthToken(healthTokenState)
		}
		updatePreview()
		followLink()
	})
})()
