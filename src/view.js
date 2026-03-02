/**
 * MeTransfer block – front-end UI (dropzone, upload, send/receive).
 *
 * @package MeTransfer
 */

(function () {
	function init() {
		const blocks = document.querySelectorAll('.wp-block-metransfer-transfer');
		blocks.forEach(function (block) {
			if (block.dataset.initialized) return;
			block.dataset.initialized = '1';
			const notificationEditor = block.querySelector('.metransfer-notification-editor');
			if (notificationEditor) notificationEditor.style.display = 'none';
			const canSend = block.dataset.canSend === '1';
			const restPath = block.dataset.restPath || '';
			const restUrl = restPath ? (window.location.origin + restPath) : (block.dataset.restUrl || '');
			const nonce = block.dataset.nonce || '';
			const notificationEmails = (block.dataset.notificationEmails || '').trim();
			const opts = { canSend, restUrl, nonce, notificationEmails: notificationEmails || '' };
			// Inner-blocks mode: heading, dropzone (group or paragraph), and button.
			if (block.querySelector('.metransfer-dropzone') || block.querySelector('.metransfer-dropzone-label')) {
				renderUIFromInnerBlocks(block, opts);
			} else {
				renderUI(block, opts);
			}
		});
	}

	function parseStrings(dataAttr) {
		try {
			return dataAttr ? JSON.parse(dataAttr) : {};
		} catch (e) {
			return {};
		}
	}

	function renderUI(container, opts) {
		const canSend = opts.canSend;
		const restUrl = opts.restUrl;
		const nonce = opts.nonce;
		const uploadToken = opts.uploadToken || (canSend ? null : getStoredUploadToken(container));
		const strings = parseStrings(container.dataset.strings) || {};
		const t = function (key) { return strings[key] || ''; };

		if (!canSend && !uploadToken) {
			renderAnonymousGate(container, { restUrl, nonce, t, notificationEmails: opts.notificationEmails || '' });
			return;
		}

		renderUploadArea(container, { canSend, restUrl, nonce, uploadToken, t, notificationEmails: opts.notificationEmails || '' });
	}

	/**
	 * Render upload area when block uses InnerBlocks (core Heading, Paragraph, Button).
	 * Replaces the dropzone-label paragraph with the dropzone div and wires the core button.
	 */
	function renderUIFromInnerBlocks(container, opts) {
		const canSend = opts.canSend;
		const restUrl = opts.restUrl;
		const nonce = opts.nonce;
		const uploadToken = opts.uploadToken || (canSend ? null : getStoredUploadToken(container));
		const strings = parseStrings(container.dataset.strings) || {};
		const t = function (key) { return strings[key] || ''; };

		// Admin (send) flow: hide the verification gate; it's only for visitors.
		if (canSend) {
			const gateBlock = container.querySelector('.metransfer-gate-block');
			if (gateBlock) gateBlock.style.display = 'none';
		}

		if (!canSend && !uploadToken) {
			const layoutEl = container.querySelector('.metransfer-layout');
			const headingEl = layoutEl && (layoutEl.querySelector('.metransfer-title') || layoutEl.querySelector('.wp-block-heading') || layoutEl.firstElementChild);

			if (layoutEl && headingEl) {
				// Hide everything after heading; re-show gate if it's in the block, else inject dynamic gate.
				const contentToHide = document.createElement('div');
				contentToHide.className = 'metransfer-block-content';
				contentToHide.style.display = 'none';
				let next = headingEl.nextElementSibling;
				while (next) {
					const sibling = next.nextElementSibling;
					contentToHide.appendChild(next);
					next = sibling;
				}
				layoutEl.appendChild(contentToHide);
				const gateBlockEl = contentToHide.querySelector('.metransfer-gate-block');
				if (gateBlockEl) {
					// Gate is in the block: re-insert it below heading, then activate it.
					layoutEl.insertBefore(gateBlockEl, contentToHide);
					activateGateFromBlock(container, gateBlockEl, {
						restUrl,
						nonce,
						t,
						notificationEmails: opts.notificationEmails || '',
						onVerify: function (cont, verifyOpts) {
							const gate = cont.querySelector('.metransfer-gate-block');
							if (gate) gate.remove();
							const contentToShow = cont.querySelector('.metransfer-block-content');
							if (contentToShow) contentToShow.style.display = '';
							renderUploadAreaFromInnerBlocks(cont, verifyOpts);
						},
					});
				} else {
					renderAnonymousGate(container, {
						restUrl,
						nonce,
						t,
						notificationEmails: opts.notificationEmails || '',
						insertTarget: { parent: layoutEl, before: contentToHide },
						onVerify: function (cont, verifyOpts) {
							const contentToShow = cont.querySelector('.metransfer-block-content');
							if (contentToShow) contentToShow.style.display = '';
							cont.querySelector('.metransfer-gate') && cont.querySelector('.metransfer-gate').remove();
							renderUploadAreaFromInnerBlocks(cont, verifyOpts);
						},
					});
				}
				return;
			}

			// Fallback: no layout/heading — hide all block content until code is verified.
			const blockContentWrapper = document.createElement('div');
			blockContentWrapper.className = 'metransfer-block-content';
			blockContentWrapper.style.display = 'none';
			while (container.firstChild) {
				blockContentWrapper.appendChild(container.firstChild);
			}
			container.appendChild(blockContentWrapper);
			renderAnonymousGate(container, {
				restUrl,
				nonce,
				t,
				notificationEmails: opts.notificationEmails || '',
				onVerify: function (cont, verifyOpts) {
					blockContentWrapper.style.display = '';
					renderUploadAreaFromInnerBlocks(cont, verifyOpts);
				},
			});
			return;
		}

		renderUploadAreaFromInnerBlocks(container, { canSend, restUrl, nonce, uploadToken, t, notificationEmails: opts.notificationEmails || '' });
	}

	function getStoredUploadToken(container) {
		try {
			return window.sessionStorage && sessionStorage.getItem('metransfer_upload_token') || null;
		} catch (e) {
			return null;
		}
	}

	function setStoredUploadToken(token) {
		try {
			if (window.sessionStorage) sessionStorage.setItem('metransfer_upload_token', token);
		} catch (e) {}
	}

	function clearStoredUploadToken() {
		try {
			if (window.sessionStorage) sessionStorage.removeItem('metransfer_upload_token');
		} catch (e) {}
	}

	/**
	 * Activate the verification gate when it comes from the block template (editable paragraphs → inputs, wire buttons).
	 */
	function activateGateFromBlock(container, gateBlock, opts) {
		const restUrl = opts.restUrl;
		const nonce = opts.nonce;
		const t = opts.t;
		const idPrefix = (container.id || 'metransfer-0') + '-gate';

		const msgEl = document.createElement('div');
		msgEl.className = 'metransfer-message';
		msgEl.setAttribute('aria-live', 'polite');
		msgEl.style.display = 'none';
		const sendCodeWrapper = gateBlock.querySelector('.metransfer-gate-send-code');
		if (sendCodeWrapper) {
			sendCodeWrapper.parentNode.insertBefore(msgEl, sendCodeWrapper);
		} else {
			gateBlock.insertBefore(msgEl, gateBlock.firstChild);
		}

		function showMsg(text, type) {
			msgEl.textContent = text || '';
			msgEl.className = 'metransfer-message ' + (type || '');
			msgEl.style.display = text ? 'block' : 'none';
		}

		const emailField = gateBlock.querySelector('.metransfer-field-gate-email');
		if (emailField) {
			replaceFieldWithInput(emailField, 'email', 'metransfer-gate-email-input', idPrefix + '-email');
		}
		const codeField = gateBlock.querySelector('.metransfer-field-gate-code');
		if (codeField) {
			replaceFieldWithInput(codeField, 'text', 'metransfer-gate-code-input', idPrefix + '-code');
			const codeInput = codeField.querySelector('.metransfer-gate-code-input');
			if (codeInput) {
				codeInput.inputMode = 'numeric';
				codeInput.autocomplete = 'one-time-code';
				codeInput.maxLength = 6;
			}
		}
		const codeStep = gateBlock.querySelector('.metransfer-gate-code-step');
		if (codeStep) codeStep.style.display = 'none';

		const editorNote = gateBlock.querySelector('.metransfer-gate-editor-note');
		if (editorNote) editorNote.style.display = 'none';

		const sendBtn = gateBlock.querySelector('.metransfer-gate-send-code .wp-block-button__link');
		const verifyBtn = gateBlock.querySelector('.metransfer-gate-verify .wp-block-button__link');
		const emailInput = gateBlock.querySelector('.metransfer-gate-email-input');
		const codeInputEl = gateBlock.querySelector('.metransfer-gate-code-input');
		if (!sendBtn || !verifyBtn || !emailInput) return;

		sendBtn.addEventListener('click', function (e) {
			e.preventDefault();
			var email = emailInput.value ? emailInput.value.trim() : '';
			if (!email) {
				showMsg(t('errorNoEmail') || 'Please enter your email address.', 'error');
				return;
			}
			showMsg('');
			sendBtn.disabled = true;
			var originalSendText = sendBtn.textContent;
			sendBtn.textContent = t('sending') || 'Sending…';
			apiPost(restUrl + '/request-code', { email: email }, nonce, t)
				.then(function () {
					if (codeStep) codeStep.style.display = '';
					const verifyWrapper = gateBlock.querySelector('.metransfer-gate-verify');
					if (verifyWrapper && msgEl.parentNode) {
						verifyWrapper.parentNode.insertBefore(msgEl, verifyWrapper);
					}
					if (codeInputEl) codeInputEl.focus();
				})
				.catch(function (err) {
					showMsg(err.message || t('errorGeneric') || 'Something went wrong. Please try again.', 'error');
				})
				.finally(function () {
					sendBtn.disabled = false;
					sendBtn.textContent = originalSendText;
				});
		});

		verifyBtn.addEventListener('click', function (e) {
			e.preventDefault();
			var email = emailInput.value ? emailInput.value.trim() : '';
			var code = codeInputEl && codeInputEl.value ? codeInputEl.value.trim().replace(/\s/g, '') : '';
			if (!code) {
				showMsg(t('errorNoCode') || 'Please enter the code from your email.', 'error');
				return;
			}
			showMsg('');
			verifyBtn.disabled = true;
			var originalVerifyText = verifyBtn.textContent;
			verifyBtn.textContent = t('verifying') || 'Verifying…';
			apiPost(restUrl + '/verify-code', { email: email, code: code }, nonce, t)
				.then(function (data) {
					var token = data && data.upload_token;
					if (token) {
						setStoredUploadToken(token);
						var verifyOpts = { canSend: false, restUrl: restUrl, nonce: nonce, uploadToken: token, t: t, notificationEmails: opts.notificationEmails || '' };
						if (opts.onVerify) opts.onVerify(container, verifyOpts);
					} else {
						showMsg(t('errorGeneric') || 'Something went wrong. Please try again.', 'error');
						verifyBtn.disabled = false;
						verifyBtn.textContent = originalVerifyText;
					}
				})
				.catch(function (err) {
					showMsg(err.message || t('errorGeneric') || 'Something went wrong. Please try again.', 'error');
					verifyBtn.disabled = false;
					verifyBtn.textContent = originalVerifyText;
				});
		});
	}

	/**
	 * Anonymous gate: email step -> code step -> then switch to upload UI.
	 */
	function renderAnonymousGate(container, opts) {
		const restUrl = opts.restUrl;
		const nonce = opts.nonce;
		const t = opts.t;
		const gateDiv = document.createElement('div');
		gateDiv.className = 'metransfer-gate';

		const msgEl = document.createElement('div');
		msgEl.className = 'metransfer-message';
		msgEl.setAttribute('aria-live', 'polite');
		msgEl.style.display = 'none';

		function showStep(content) {
			var existing = gateDiv.querySelector('.metransfer-gate-step');
			if (existing) existing.remove();
			var step = document.createElement('div');
			step.className = 'metransfer-gate-step';
			step.appendChild(content);
			gateDiv.appendChild(step);
		}

		function showMessageGate(text, type) {
			msgEl.textContent = text;
			msgEl.className = 'metransfer-message ' + (type || '');
			msgEl.style.display = text ? 'block' : 'none';
		}

		// Step 1: email
		const emailWrap = document.createElement('div');
		emailWrap.className = 'metransfer-gate-email';
		const emailLabel = document.createElement('label');
		emailLabel.textContent = t('gateEmailLabel') || 'Enter your email address to send files to the site owner.';
		const emailInput = document.createElement('input');
		emailInput.type = 'email';
		emailInput.placeholder = 'email@example.com';
		emailInput.className = 'metransfer-gate-email-input';
		const sendCodeBtn = document.createElement('button');
		sendCodeBtn.type = 'button';
		sendCodeBtn.className = 'button button-primary metransfer-gate-send-code';
		sendCodeBtn.textContent = t('gateSendCode') || 'Send me a code';
		emailWrap.appendChild(emailLabel);
		emailWrap.appendChild(emailInput);
		emailWrap.insertBefore(msgEl, sendCodeBtn);
		emailWrap.appendChild(sendCodeBtn);

		sendCodeBtn.addEventListener('click', function () {
			var email = emailInput.value ? emailInput.value.trim() : '';
			if (!email) {
				showMessageGate(t('errorNoEmail') || 'Please enter your email address.', 'error');
				return;
			}
			showMessageGate('');
			sendCodeBtn.disabled = true;
			sendCodeBtn.textContent = t('sending') || 'Sending…';
			apiPost(restUrl + '/request-code', { email: email }, nonce, t)
				.then(function () {
					// Step 2: code
					const codeWrap = document.createElement('div');
					codeWrap.className = 'metransfer-gate-code';
					const codeLabel = document.createElement('label');
					codeLabel.textContent = t('gateCodeLabel') || 'We sent a code to your email. Enter it below.';
					const codeInput = document.createElement('input');
					codeInput.type = 'text';
					codeInput.inputMode = 'numeric';
					codeInput.autocomplete = 'one-time-code';
					codeInput.placeholder = '000000';
					codeInput.className = 'metransfer-gate-code-input';
					codeInput.maxLength = 6;
					const verifyBtn = document.createElement('button');
					verifyBtn.type = 'button';
					verifyBtn.className = 'button button-primary metransfer-gate-verify';
					verifyBtn.textContent = t('gateVerify') || 'Verify';
					codeWrap.appendChild(codeLabel);
					codeWrap.appendChild(codeInput);
					codeWrap.insertBefore(msgEl, verifyBtn);
					codeWrap.appendChild(verifyBtn);

					verifyBtn.addEventListener('click', function () {
						var code = codeInput.value ? codeInput.value.trim().replace(/\s/g, '') : '';
						if (!code) {
							showMessageGate(t('errorNoCode') || 'Please enter the code from your email.', 'error');
							return;
						}
						showMessageGate('');
						verifyBtn.disabled = true;
						verifyBtn.textContent = t('verifying') || 'Verifying…';
						apiPost(restUrl + '/verify-code', { email: email, code: code }, nonce, t)
							.then(function (data) {
								var token = data && data.upload_token;
								if (token) {
									setStoredUploadToken(token);
									gateDiv.remove();
									var verifyOpts = { canSend: false, restUrl: restUrl, nonce: nonce, uploadToken: token, t: t, notificationEmails: opts.notificationEmails || '' };
									if (opts.onVerify) {
										opts.onVerify(container, verifyOpts);
									} else {
										renderUploadArea(container, verifyOpts);
									}
								} else {
									showMessageGate(t('errorGeneric') || 'Something went wrong. Please try again.', 'error');
									verifyBtn.disabled = false;
									verifyBtn.textContent = t('gateVerify') || 'Verify';
								}
							})
							.catch(function (err) {
								showMessageGate(err.message || t('errorGeneric') || 'Something went wrong. Please try again.', 'error');
								verifyBtn.disabled = false;
								verifyBtn.textContent = t('gateVerify') || 'Verify';
							});
					});
					showStep(codeWrap);
					codeInput.focus();
				})
				.catch(function (err) {
					showMessageGate(err.message || t('errorGeneric') || 'Something went wrong. Please try again.', 'error');
					sendCodeBtn.disabled = false;
					sendCodeBtn.textContent = t('gateSendCode') || 'Send me a code';
				});
				});
			showStep(emailWrap);
		if (opts.insertTarget && opts.insertTarget.parent && opts.insertTarget.before) {
			opts.insertTarget.parent.insertBefore(gateDiv, opts.insertTarget.before);
		} else {
			container.appendChild(gateDiv);
		}
	}

	function apiPost(url, body, nonce, t) {
		url = (url || '').replace(/\/?$/, '');
		return fetch(url, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': nonce,
			},
			body: JSON.stringify(body),
			credentials: 'same-origin',
		}).then(function (res) {
			return res.text().then(function (text) {
				var data;
				var contentType = res.headers.get('content-type') || '';
				if (contentType.indexOf('application/json') !== -1) {
					try {
						data = text ? JSON.parse(text) : {};
					} catch (e) {
						throw new Error(t('errorInvalidResponse') || 'Invalid response from server. Please try again.');
					}
				} else {
					throw new Error(t('errorInvalidResponse') || 'The server did not respond correctly. Please try again.');
				}
				if (!res.ok) throw new Error(data.message || data.code || 'Request failed');
				return data;
			});
		});
	}

	/**
	 * Main upload area: dropzone, file list, recipient (if canSend), send button.
	 */
	function renderUploadArea(container, opts) {
		const canSend = opts.canSend;
		const restUrl = opts.restUrl;
		const nonce = opts.nonce;
		const uploadToken = opts.uploadToken || null;
		const strings = parseStrings(container.dataset.strings) || {};
		const t = function (key) { return strings[key] || ''; };

		const dropzone = document.createElement('div');
		dropzone.className = 'metransfer-dropzone';
		dropzone.setAttribute('role', 'button');
		dropzone.tabIndex = 0;

		const fileInput = document.createElement('input');
		fileInput.type = 'file';
		fileInput.name = 'file';
		fileInput.multiple = true;
		fileInput.className = 'metransfer-file-input';
		fileInput.style.display = 'none';

		const label = document.createElement('p');
		var dropzoneText = (t('dropzoneLabel') || '').trim();
		if (!dropzoneText) dropzoneText = canSend ? (t('labelSend') || 'Drop files here or click to choose files to send.') : (t('labelReceive') || 'Drop files here or click to send files to the site owner.');
		label.textContent = dropzoneText;
		dropzone.appendChild(label);
		dropzone.appendChild(fileInput);

		const fileList = document.createElement('ul');
		fileList.className = 'metransfer-file-list';
		fileList.style.listStyle = 'none';
		fileList.style.paddingLeft = '0';
		fileList.style.margin = '0.5em 0 0';

		let selectedFiles = [];

		function updateFileList() {
			fileList.innerHTML = '';
			selectedFiles.forEach(function (file, i) {
				const li = document.createElement('li');
				const name = document.createElement('span');
				name.className = 'name';
				name.textContent = file.name;
				const remove = document.createElement('span');
				remove.className = 'remove';
				remove.textContent = 'x';
				remove.style.cssText = 'display:inline-block;cursor:pointer;border:2px solid currentColor;padding:0 0.35em;line-height:1;margin-right:1.4em;';
				remove.setAttribute('aria-label', t('remove') || 'Remove');
				remove.setAttribute('role', 'button');
				remove.setAttribute('tabindex', '0');
				remove.addEventListener('click', function () {
					selectedFiles = selectedFiles.filter(function (_, j) { return j !== i; });
					updateFileList();
				});
				remove.addEventListener('keydown', function (e) {
					if (e.key === 'Enter' || e.key === ' ') {
						e.preventDefault();
						selectedFiles = selectedFiles.filter(function (_, j) { return j !== i; });
						updateFileList();
					}
				});
				li.appendChild(remove);
				li.appendChild(name);
				fileList.appendChild(li);
			});
		}

		function addFiles(files) {
			selectedFiles = selectedFiles.concat(Array.from(files || []));
			updateFileList();
		}

		dropzone.addEventListener('click', function () { fileInput.click(); });
		dropzone.addEventListener('keydown', function (e) {
			if (e.key === 'Enter' || e.key === ' ') {
				e.preventDefault();
				fileInput.click();
			}
		});
		dropzone.addEventListener('dragover', function (e) {
			e.preventDefault();
			dropzone.classList.add('dragover');
		});
		dropzone.addEventListener('dragleave', function () {
			dropzone.classList.remove('dragover');
		});
		dropzone.addEventListener('drop', function (e) {
			e.preventDefault();
			dropzone.classList.remove('dragover');
			addFiles(e.dataTransfer && e.dataTransfer.files);
		});
		fileInput.addEventListener('change', function () {
			addFiles(fileInput.files);
			fileInput.value = '';
		});

		container.appendChild(dropzone);

		const detailsWrap = document.createElement('div');
		detailsWrap.className = 'metransfer-details';
		const nameLabel = document.createElement('label');
		nameLabel.htmlFor = 'metransfer-name-' + (container.id || '0');
		nameLabel.textContent = t('senderNameLabel') || 'Your name';
		const nameInput = document.createElement('input');
		nameInput.type = 'text';
		nameInput.id = nameLabel.htmlFor;
		nameInput.className = 'metransfer-sender-name';
		nameInput.placeholder = t('senderNameLabel') || 'Your name';
		const titleLabel = document.createElement('label');
		titleLabel.htmlFor = 'metransfer-title-' + (container.id || '0');
		titleLabel.textContent = t('transferTitleLabel') || 'Transfer title';
		const titleInput = document.createElement('input');
		titleInput.type = 'text';
		titleInput.id = titleLabel.htmlFor;
		titleInput.className = 'metransfer-transfer-title';
		titleInput.placeholder = t('transferTitleLabel') || 'Transfer title';
		const descLabel = document.createElement('label');
		descLabel.htmlFor = 'metransfer-desc-' + (container.id || '0');
		descLabel.textContent = t('descriptionLabel') || 'Description';
		const descInput = document.createElement('textarea');
		descInput.id = descLabel.htmlFor;
		descInput.className = 'metransfer-description';
		descInput.rows = 2;
		descInput.placeholder = t('descriptionLabel') || 'Description';
		detailsWrap.appendChild(nameLabel);
		detailsWrap.appendChild(nameInput);
		detailsWrap.appendChild(titleLabel);
		detailsWrap.appendChild(titleInput);
		detailsWrap.appendChild(descLabel);
		detailsWrap.appendChild(descInput);
		if (canSend) {
			const recipientLabel = document.createElement('label');
			recipientLabel.className = 'metransfer-recipient-label';
			recipientLabel.htmlFor = 'metransfer-email-' + (container.id || '0');
			recipientLabel.textContent = t('recipientLabel') || 'Recipient email';
			const recipientInput = document.createElement('input');
			recipientInput.type = 'email';
			recipientInput.id = recipientLabel.htmlFor;
			recipientInput.placeholder = 'email@example.com';
			recipientInput.className = 'metransfer-recipient-email';
			detailsWrap.appendChild(recipientLabel);
			detailsWrap.appendChild(recipientInput);
		}
		container.appendChild(detailsWrap);

		container.appendChild(fileList);

		const actions = document.createElement('div');
		actions.className = 'metransfer-actions';
		const submitBtn = document.createElement('button');
		submitBtn.type = 'button';
		submitBtn.className = 'button button-primary metransfer-submit';
		var defaultButtonText = canSend ? (t('buttonSend') || 'Send') : (t('buttonSendToSite') || 'Send to site');
		var buttonText = (t('buttonLabel') || '').trim() || defaultButtonText;
		submitBtn.textContent = buttonText;
		submitBtn.setAttribute('data-original-text', buttonText);
		function resetFiles() {
			selectedFiles = [];
			updateFileList();
		}

		submitBtn.addEventListener('click', function () {
			if (submitBtn.disabled) return;
			if (selectedFiles.length === 0) {
				showMessage(container, t('errorNoFiles') || 'Please add at least one file.', 'error');
				return;
			}
			if (canSend) {
				const emailEl = container.querySelector('.metransfer-recipient-email');
				const email = emailEl && emailEl.value ? emailEl.value.trim() : '';
				if (!email) {
					showMessage(container, t('errorNoEmail') || 'Please enter recipient email.', 'error');
					return;
				}
			}
			submitBtn.disabled = true;
			submitBtn.textContent = t('sending') || 'Sending…';
			submitTransfer(container, selectedFiles, { canSend, restUrl, nonce, uploadToken, t, notificationEmails: opts.notificationEmails || '' }, resetFiles);
		});
		actions.appendChild(submitBtn);
		container.appendChild(actions);

		const msgEl = document.createElement('div');
		msgEl.className = 'metransfer-message';
		msgEl.setAttribute('aria-live', 'polite');
		msgEl.style.display = 'none';
		container.insertBefore(msgEl, actions);
	}

	/**
	 * Replace a field Group (two Paragraphs: label + placeholder) with label + input/textarea.
	 * Copies className and style from each paragraph so block styling from wp-admin flows through.
	 */
	function replaceFieldWithInput(fieldEl, inputType, inputClass, inputId) {
		const labelP = fieldEl.querySelector('.metransfer-label');
		const placeholderP = fieldEl.querySelector('.metransfer-placeholder');
		const labelText = (labelP && labelP.textContent) ? labelP.textContent.trim() : '';
		const placeholderText = (placeholderP && placeholderP.textContent) ? placeholderP.textContent.trim() : '';
		const id = inputId || ('metransfer-field-' + Math.random().toString(36).slice(2, 9));

		const label = document.createElement('label');
		label.htmlFor = id;
		label.textContent = labelText || '';
		if (labelP) {
			if (labelP.className && typeof labelP.className === 'string') label.className = labelP.className;
			if (labelP.getAttribute('style')) label.setAttribute('style', labelP.getAttribute('style'));
		}

		const input = inputType === 'textarea'
			? document.createElement('textarea')
			: document.createElement('input');
		if (inputType === 'textarea') {
			input.rows = 2;
		} else {
			input.type = inputType || 'text';
		}
		input.id = id;
		input.className = inputClass;
		input.placeholder = placeholderText || '';

		if (!labelP || !placeholderP) {
			fieldEl.innerHTML = '';
			fieldEl.appendChild(label);
			fieldEl.appendChild(input);
			return;
		}

		const inputWrapper = document.createElement('div');
		inputWrapper.appendChild(input);
		if (placeholderP.className && typeof placeholderP.className === 'string') inputWrapper.className = placeholderP.className;
		if (placeholderP.getAttribute('style')) inputWrapper.setAttribute('style', placeholderP.getAttribute('style'));

		labelP.parentNode.replaceChild(label, labelP);
		placeholderP.parentNode.replaceChild(inputWrapper, placeholderP);
	}

	/**
	 * Upload area when content comes from InnerBlocks.
	 * New layout: .metransfer-layout with two rows of columns; drop zone left, file list right; details left, recipient + send right.
	 * Fallback (old layout): inject details and file list before button.
	 */
	function renderUploadAreaFromInnerBlocks(container, opts) {
		const canSend = opts.canSend;
		const restUrl = opts.restUrl;
		const nonce = opts.nonce;
		const uploadToken = opts.uploadToken || (canSend ? null : getStoredUploadToken(container));
		const t = opts.t || function () { return ''; };

		const buttonsContainer = container.querySelector('.metransfer-submit-buttons') || container.querySelector('.metransfer-submit-button');
		if (!buttonsContainer) return;

		const layoutEl = container.querySelector('.metransfer-layout');
		const fileListContainerEl = container.querySelector('.metransfer-file-list-container');
		const useNewLayout = layoutEl && fileListContainerEl;

		const fileList = document.createElement('ul');
		fileList.className = 'metransfer-file-list';
		fileList.style.listStyle = 'none';
		fileList.style.paddingLeft = '0';
		fileList.style.margin = '0.5em 0 0';

		let selectedFiles = [];

		function updateFileList() {
			fileList.innerHTML = '';
			selectedFiles.forEach(function (file, i) {
				const li = document.createElement('li');
				const name = document.createElement('span');
				name.className = 'name';
				name.textContent = file.name;
				const remove = document.createElement('span');
				remove.className = 'remove';
				remove.textContent = 'x';
				remove.style.cssText = 'display:inline-block;cursor:pointer;border:2px solid currentColor;padding:0 0.35em;line-height:1;margin-right:1.4em;';
				remove.setAttribute('aria-label', t('remove') || 'Remove');
				remove.setAttribute('role', 'button');
				remove.setAttribute('tabindex', '0');
				remove.addEventListener('click', function () {
					selectedFiles = selectedFiles.filter(function (_, j) { return j !== i; });
					updateFileList();
				});
				remove.addEventListener('keydown', function (e) {
					if (e.key === 'Enter' || e.key === ' ') {
						e.preventDefault();
						selectedFiles = selectedFiles.filter(function (_, j) { return j !== i; });
						updateFileList();
					}
				});
				li.appendChild(remove);
				li.appendChild(name);
				fileList.appendChild(li);
			});
		}

		function addFiles(files) {
			selectedFiles = selectedFiles.concat(Array.from(files || []));
			updateFileList();
		}

		const fileInput = document.createElement('input');
		fileInput.type = 'file';
		fileInput.name = 'file';
		fileInput.multiple = true;
		fileInput.className = 'metransfer-file-input';
		fileInput.style.display = 'none';

		const dropzoneEl = container.querySelector('.metransfer-dropzone');
		const labelEl = container.querySelector('.metransfer-dropzone-label');

		if (dropzoneEl) {
			dropzoneEl.setAttribute('role', 'button');
			dropzoneEl.tabIndex = 0;
			dropzoneEl.classList.add('metransfer-dropzone-interactive');
			dropzoneEl.appendChild(fileInput);

			dropzoneEl.addEventListener('click', function (e) {
				if (e.target === fileInput || e.target.closest('.metransfer-file-input')) return;
				fileInput.click();
			});
			dropzoneEl.addEventListener('keydown', function (e) {
				if (e.key === 'Enter' || e.key === ' ') {
					e.preventDefault();
					fileInput.click();
				}
			});
			dropzoneEl.addEventListener('dragover', function (e) {
				e.preventDefault();
				dropzoneEl.classList.add('dragover');
			});
			dropzoneEl.addEventListener('dragleave', function () {
				dropzoneEl.classList.remove('dragover');
			});
			dropzoneEl.addEventListener('drop', function (e) {
				e.preventDefault();
				dropzoneEl.classList.remove('dragover');
				addFiles(e.dataTransfer && e.dataTransfer.files);
			});
			fileInput.addEventListener('change', function () {
				addFiles(fileInput.files);
				fileInput.value = '';
			});
		} else if (labelEl) {
			const dropzoneText = (labelEl.textContent || '').trim() || (canSend ? t('labelSend') : t('labelReceive'));
			const dropzone = document.createElement('div');
			dropzone.className = 'metransfer-dropzone';
			dropzone.setAttribute('role', 'button');
			dropzone.tabIndex = 0;
			const label = document.createElement('p');
			label.textContent = dropzoneText;
			dropzone.appendChild(label);
			dropzone.appendChild(fileInput);

			dropzone.addEventListener('click', function () { fileInput.click(); });
			dropzone.addEventListener('keydown', function (e) {
				if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); fileInput.click(); }
			});
			dropzone.addEventListener('dragover', function (e) {
				e.preventDefault();
				dropzone.classList.add('dragover');
			});
			dropzone.addEventListener('dragleave', function () { dropzone.classList.remove('dragover'); });
			dropzone.addEventListener('drop', function (e) {
				e.preventDefault();
				dropzone.classList.remove('dragover');
				addFiles(e.dataTransfer && e.dataTransfer.files);
			});
			fileInput.addEventListener('change', function () {
				addFiles(fileInput.files);
				fileInput.value = '';
			});
			labelEl.parentNode.replaceChild(dropzone, labelEl);
		} else {
			return;
		}

		if (useNewLayout) {
			// New layout: file list goes inside .metransfer-file-list-container
			fileListContainerEl.appendChild(fileList);

			// Replace field groups (Sender Name, Email Title, Note To Recipient) with label + input
			const idPrefix = container.id || 'metransfer-0';
			const senderNameField = container.querySelector('.metransfer-field-sender-name');
			if (senderNameField) {
				replaceFieldWithInput(senderNameField, 'text', 'metransfer-sender-name', idPrefix + '-name');
			}
			const transferTitleField = container.querySelector('.metransfer-field-transfer-title');
			if (transferTitleField) {
				replaceFieldWithInput(transferTitleField, 'text', 'metransfer-transfer-title', idPrefix + '-title');
			}
			const descriptionField = container.querySelector('.metransfer-field-description');
			if (descriptionField) {
				replaceFieldWithInput(descriptionField, 'textarea', 'metransfer-description', idPrefix + '-desc');
			}

			// Recipient Email: replace with input if canSend; if !canSend hide only the recipient field (Send button stays visible)
			const recipientField = container.querySelector('.metransfer-field-recipient');
			const recipientNote = container.querySelector('.metransfer-recipient-note');
			if (canSend && recipientField) {
				replaceFieldWithInput(recipientField, 'email', 'metransfer-recipient-email', idPrefix + '-email');
			}
			if (!canSend && recipientField) {
				recipientField.style.display = 'none';
			}
			// Annotation is for wp-admin only; never show on the front-end
			if (recipientNote) recipientNote.style.display = 'none';

			// Message area: immediately above the submit button
			const msgEl = document.createElement('div');
			msgEl.className = 'metransfer-message';
			msgEl.setAttribute('aria-live', 'polite');
			msgEl.style.display = 'none';
			const submitButtons = container.querySelector('.metransfer-submit-buttons');
			if (submitButtons) {
				submitButtons.parentNode.insertBefore(msgEl, submitButtons);
			} else {
				layoutEl.appendChild(msgEl);
			}
		} else {
			// Old layout: create details wrap and insert file list + details before button
			const detailsWrap = document.createElement('div');
			detailsWrap.className = 'metransfer-details';
			const nameLabel = document.createElement('label');
			nameLabel.htmlFor = 'metransfer-name-' + (container.id || '0');
			nameLabel.textContent = t('senderNameLabel') || 'Your name';
			const nameInput = document.createElement('input');
			nameInput.type = 'text';
			nameInput.id = nameLabel.htmlFor;
			nameInput.className = 'metransfer-sender-name';
			nameInput.placeholder = t('senderNameLabel') || 'Your name';
			const titleLabel = document.createElement('label');
			titleLabel.htmlFor = 'metransfer-title-' + (container.id || '0');
			titleLabel.textContent = t('transferTitleLabel') || 'Transfer title';
			const titleInput = document.createElement('input');
			titleInput.type = 'text';
			titleInput.id = titleLabel.htmlFor;
			titleInput.className = 'metransfer-transfer-title';
			titleInput.placeholder = t('transferTitleLabel') || 'Transfer title';
			const descLabel = document.createElement('label');
			descLabel.htmlFor = 'metransfer-desc-' + (container.id || '0');
			descLabel.textContent = t('descriptionLabel') || 'Description';
			const descInput = document.createElement('textarea');
			descInput.id = descLabel.htmlFor;
			descInput.className = 'metransfer-description';
			descInput.rows = 2;
			descInput.placeholder = t('descriptionLabel') || 'Description';
			detailsWrap.appendChild(nameLabel);
			detailsWrap.appendChild(nameInput);
			detailsWrap.appendChild(titleLabel);
			detailsWrap.appendChild(titleInput);
			detailsWrap.appendChild(descLabel);
			detailsWrap.appendChild(descInput);
			if (canSend) {
				const recipientLabel = document.createElement('label');
				recipientLabel.className = 'metransfer-recipient-label';
				recipientLabel.htmlFor = 'metransfer-email-' + (container.id || '0');
				recipientLabel.textContent = t('recipientLabel') || 'Recipient email';
				const recipientInput = document.createElement('input');
				recipientInput.type = 'email';
				recipientInput.id = recipientLabel.htmlFor;
				recipientInput.placeholder = 'email@example.com';
				recipientInput.className = 'metransfer-recipient-email';
				detailsWrap.appendChild(recipientLabel);
				detailsWrap.appendChild(recipientInput);
			}
			const insertParent = buttonsContainer.parentNode;
			insertParent.insertBefore(detailsWrap, buttonsContainer);
			insertParent.insertBefore(fileList, buttonsContainer);
			const msgEl = document.createElement('div');
			msgEl.className = 'metransfer-message';
			msgEl.setAttribute('aria-live', 'polite');
			msgEl.style.display = 'none';
			insertParent.insertBefore(msgEl, buttonsContainer);
		}

		const submitBtn = container.querySelector('.metransfer-submit-button .wp-block-button__link');
		if (submitBtn) {
			submitBtn.setAttribute('data-original-text', submitBtn.textContent || '');
			submitBtn.addEventListener('click', function (e) {
				e.preventDefault();
				if (submitBtn.disabled) return;
				if (selectedFiles.length === 0) {
					showMessage(container, t('errorNoFiles') || 'Please add at least one file.', 'error');
					return;
				}
				if (canSend) {
					const emailEl = container.querySelector('.metransfer-recipient-email');
					const email = emailEl && emailEl.value ? emailEl.value.trim() : '';
					if (!email) {
						showMessage(container, t('errorNoEmail') || 'Please enter recipient email.', 'error');
						return;
					}
				}
				submitBtn.disabled = true;
				submitBtn.textContent = t('sending') || 'Sending…';
				function resetFiles() {
					selectedFiles = [];
					updateFileList();
				}
				submitTransfer(container, selectedFiles, { canSend, restUrl, nonce, uploadToken, t, notificationEmails: opts.notificationEmails || '' }, resetFiles);
			});
		}
	}

	function showMessage(container, text, type) {
		const el = container.querySelector('.metransfer-message');
		if (!el) return;
		el.textContent = text;
		el.className = 'metransfer-message ' + (type || '');
		el.style.display = text ? 'block' : 'none';
	}

	/**
	 * After submit: hide the form and show the notification.
	 * Prefer reusing the saved .metransfer-notification-editor block so its styles flow through;
	 * fallback to a dynamic h2 when the block is not present (e.g. old content).
	 */
	function showMessageAfterSubmit(container, text, type) {
		const msgEl = container.querySelector('.metransfer-message');
		if (!msgEl) return;
		const layout = container.querySelector('.metransfer-layout');
		const notificationBlock = container.querySelector('.metransfer-notification-editor');
		const typeClass = type || '';

		if (notificationBlock) {
			/* Reuse the notification block so author styling flows through. */
			const editorNote = notificationBlock.querySelector('.metransfer-notification-editor-note');
			const heading = notificationBlock.querySelector('.metransfer-notification-placeholder') || notificationBlock.querySelector('h2') || notificationBlock.querySelector('h1');
			if (editorNote) editorNote.style.display = 'none';
			if (heading) {
				heading.textContent = text;
				heading.setAttribute('aria-live', 'polite');
				heading.className = (heading.className && heading.className.trim ? heading.className.trim() : '') + ' metransfer-message metransfer-message-heading ' + typeClass;
			}
			notificationBlock.style.display = '';
			/* Move to top so message is visible first. */
			container.insertBefore(notificationBlock, container.firstChild);
		} else {
			/* Fallback: no notification block (e.g. old content). */
			const h2 = document.createElement('h2');
			h2.className = 'metransfer-message metransfer-message-heading ' + typeClass;
			h2.setAttribute('aria-live', 'polite');
			h2.textContent = text;
			container.insertBefore(h2, container.firstChild);
		}

		msgEl.parentNode.removeChild(msgEl);
		if (layout) {
			layout.style.display = 'none';
		} else {
			['.metransfer-dropzone', '.metransfer-file-list-container', '.metransfer-file-list', '.metransfer-details', '.metransfer-actions'].forEach(function (sel) {
				const el = container.querySelector(sel);
				if (el) el.style.display = 'none';
			});
			const btn = container.querySelector('.metransfer-submit-buttons');
			if (btn) btn.style.display = 'none';
		}
	}

	function submitTransfer(container, files, opts, onSuccess) {
		const restUrl = opts.restUrl;
		const nonce = opts.nonce;
		const canSend = opts.canSend;
		const emailEl = container.querySelector('.metransfer-recipient-email');
		const recipient = canSend && emailEl ? emailEl.value.trim() : '';
		const nameEl = container.querySelector('.metransfer-sender-name');
		const titleEl = container.querySelector('.metransfer-transfer-title');
		const descEl = container.querySelector('.metransfer-description');
		const senderName = nameEl ? nameEl.value.trim() : '';
		const transferTitle = titleEl ? titleEl.value.trim() : '';
		const description = descEl ? descEl.value.trim() : '';

		const formData = new FormData();
		if (files.length === 1) {
			formData.append('file', files[0]);
		} else {
			files.forEach(function (f) { formData.append('files[]', f); });
		}
		if (recipient) formData.append('recipient_email', recipient);
		if (opts.uploadToken) formData.append('upload_token', opts.uploadToken);
		if (!opts.canSend && opts.notificationEmails) formData.append('notification_emails', opts.notificationEmails);
		if (senderName) formData.append('sender_name', senderName);
		if (transferTitle) formData.append('transfer_title', transferTitle);
		if (description) formData.append('description', description);

		const submitBtn = container.querySelector('.metransfer-submit') || container.querySelector('.metransfer-submit-button .wp-block-button__link');
		if (submitBtn) {
			submitBtn.disabled = true;
			submitBtn.textContent = (opts.t && opts.t('sending')) || 'Sending…';
		}
		showMessage(container, '', '');

		const url = (restUrl || '').replace(/\/?$/, '') + '/upload';
		const t = opts.t || function (k) { return ''; };

		fetch(url, {
			method: 'POST',
			headers: {
				'X-WP-Nonce': nonce,
			},
			body: formData,
			credentials: 'same-origin',
		})
			.then(function (res) {
				return res.text().then(function (text) {
					var data;
					var contentType = res.headers.get('content-type') || '';
					if (contentType.indexOf('application/json') !== -1) {
						try {
							data = text ? JSON.parse(text) : {};
						} catch (e) {
							throw new Error(t('errorInvalidResponse') || 'Invalid response from server. Please try again.');
						}
					} else {
						// Server returned HTML (e.g. redirect, 404, or error page)
						throw new Error(t('errorInvalidResponse') || 'The server did not respond correctly. Please check you are logged in (for sending) or try again.');
					}
					if (!res.ok) throw new Error(data.message || data.code || 'Upload failed');
					return data;
				});
			})
			.then(function (data) {
				if (data.sent_to) {
					showMessageAfterSubmit(container, t('successSent') || 'Files sent! The recipient will receive an email with a download link.', 'success');
				} else {
					showMessageAfterSubmit(container, t('successReceived') || 'Files received! The site owner has been notified.', 'success');
					/* Clear token so on refresh the visitor sees the verification gate again. */
					clearStoredUploadToken();
				}
				if (typeof onSuccess === 'function') onSuccess();
			})
			.catch(function (err) {
				showMessageAfterSubmit(container, err.message || t('errorGeneric') || 'Something went wrong. Please try again.', 'error');
			})
			.finally(function () {
				if (submitBtn) {
					submitBtn.disabled = false;
					var original = submitBtn.getAttribute && submitBtn.getAttribute('data-original-text');
					submitBtn.textContent = original || (t('buttonLabel') || '').trim() || (canSend ? (t('buttonSend') || 'Send') : (t('buttonSendToSite') || 'Send to site'));
				}
			});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
