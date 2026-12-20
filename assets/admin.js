(function () {
	'use strict';

	if (typeof window.pixalchemyConfig === 'undefined') {
		return;
	}

	const cfg = window.pixalchemyConfig;
	const i18n = cfg.i18n || {};
	const wrap = document.querySelector('.pixalchemy-wrap');
	if (!wrap) {
		return;
	}

	const activeTab = wrap.getAttribute('data-active-tab') || 'settings';

	function el(tag, className, text) {
		const node = document.createElement(tag);
		if (className) {
			node.className = className;
		}
		if (typeof text === 'string') {
			node.textContent = text;
		}
		return node;
	}

	function clearNode(node) {
		while (node && node.firstChild) {
			node.removeChild(node.firstChild);
		}
	}

	function showNotice(box, type, message) {
		if (!box) {
			return;
		}
		box.className = 'notice notice-' + type;
		const p = box.querySelector('p');
		if (p) {
			p.textContent = message;
		}
		box.hidden = false;
	}

	function hideNotice(box) {
		if (box) {
			box.hidden = true;
		}
	}

	async function postAjax(action, fields) {
		const body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', cfg.nonce);

		Object.keys(fields || {}).forEach(function (key) {
			const val = fields[key];
			if (Array.isArray(val)) {
				val.forEach(function (v) {
					body.append(key + '[]', String(v));
				});
			} else if (val !== undefined && val !== null) {
				body.append(key, String(val));
			}
		});

		const response = await fetch(cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString(),
		});

		return response.json();
	}

	function renderPagination(container, page, totalPages, onPage) {
		clearNode(container);
		if (!container || totalPages <= 1) {
			return;
		}

		const prevBtn = el('button', 'button', i18n.prevLabel || 'Previous');
		prevBtn.type = 'button';
		prevBtn.disabled = page <= 1;
		prevBtn.addEventListener('click', function () {
			if (page > 1) {
				onPage(page - 1);
			}
		});

		const label = el(
			'span',
			'pixalchemy-page-info',
			' ' + (i18n.pageLabel || 'Page') + ' ' + page + ' ' + (i18n.ofLabel || 'of') + ' ' + totalPages + ' '
		);

		const nextBtn = el('button', 'button', i18n.nextLabel || 'Next');
		nextBtn.type = 'button';
		nextBtn.disabled = page >= totalPages;
		nextBtn.addEventListener('click', function () {
			if (page < totalPages) {
				onPage(page + 1);
			}
		});

		container.appendChild(prevBtn);
		container.appendChild(label);
		container.appendChild(nextBtn);
	}

	function initOptimizationTab() {
		const modeEl = document.getElementById('pixalchemy-mode');
		const qualityEl = document.getElementById('pixalchemy-quality');
		const maxWEl = document.getElementById('pixalchemy-max-w');
		const maxHEl = document.getElementById('pixalchemy-max-h');
		const resizeFields = document.querySelectorAll('.pixalchemy-resize-only');
		const searchEl = document.getElementById('pixalchemy-search');
		const searchBtn = document.getElementById('pixalchemy-search-btn');
		const countEl = document.getElementById('pixalchemy-selected-count');
		const clearBtn = document.getElementById('pixalchemy-clear-sel');
		const previewBtn = document.getElementById('pixalchemy-preview-btn');
		const noticeBox = document.getElementById('pixalchemy-notice');
		const progressBox = document.getElementById('pixalchemy-progress');
		const progressFill = document.getElementById('pixalchemy-progress-fill');
		const progressText = document.getElementById('pixalchemy-progress-text');
		const reviewSection = document.getElementById('pixalchemy-review-section');
		const reviewAll = document.getElementById('pixalchemy-review-all');
		const reviewBody = document.getElementById('pixalchemy-review-body');
		const discardBtn = document.getElementById('pixalchemy-discard-btn');
		const commitBtn = document.getElementById('pixalchemy-commit-btn');
		const mediaBody = document.getElementById('pixalchemy-media-body');
		const paginationEl = document.getElementById('pixalchemy-pagination');

		const modal = document.getElementById('pixalchemy-compare-modal');
		const modalClose = document.getElementById('pixalchemy-modal-close');
		const modalTitle = document.getElementById('pixalchemy-modal-title');
		const modalDiff = document.getElementById('pixalchemy-modal-diff');
		const modalBeforeMeta = document.getElementById('pixalchemy-modal-before-meta');
		const modalAfterMeta = document.getElementById('pixalchemy-modal-after-meta');
		const modalBeforeImg = document.getElementById('pixalchemy-modal-before-img');
		const modalAfterImg = document.getElementById('pixalchemy-modal-after-img');

		const state = {
			page: 1,
			search: '',
			selected: new Set(),
			stagedMap: new Map(),
			busy: false,
		};

		function toggleResizeFields() {
			const show = modeEl && modeEl.value !== 'compress';
			resizeFields.forEach(function (field) {
				field.hidden = !show;
			});
		}

		function updateSelectionUI() {
			const n = state.selected.size;
			countEl.textContent = n + ' / ' + cfg.maxBatch + ' ' + (i18n.selected || 'selected');
			clearBtn.disabled = state.busy || n === 0;
			previewBtn.disabled = state.busy || n === 0;

			mediaBody.querySelectorAll('input[type="checkbox"]').forEach(function (cb) {
				const id = parseInt(cb.value, 10);
				cb.checked = state.selected.has(id);
				cb.disabled = state.busy || (!cb.checked && n >= cfg.maxBatch);
			});
		}

		function updateCommitUI() {
			const checked = reviewBody.querySelectorAll('input.pixalchemy-review-cb:checked').length;
			commitBtn.disabled = state.busy || checked === 0;
			commitBtn.textContent = (i18n.saveBtn || 'Save as Optimized Copies') + (checked > 0 ? ' (' + checked + ')' : '');
		}

		function setProgress(pct, text) {
			progressBox.hidden = false;
			progressFill.style.width = Math.max(0, Math.min(100, pct)) + '%';
			progressText.textContent = text;
		}

		function hideProgress() {
			progressBox.hidden = true;
			progressFill.style.width = '0%';
			progressText.textContent = '';
		}

		function openCompareModal(item) {
			modalTitle.textContent = item.filename;
			const isSaved = item.diff_bytes >= 0;
			const sign = isSaved ? '-' : '+';
			const suffix = isSaved ? (i18n.savedSuffix || 'saved') : (i18n.largerSuffix || 'larger');
			modalDiff.textContent = sign + item.diff_str + ' (' + Math.abs(item.diff_pct) + '% ' + suffix + ')';
			modalDiff.className = 'pixalchemy-modal-diff ' + (isSaved ? 'pixalchemy-diff-saved' : 'pixalchemy-diff-larger');
			modalBeforeMeta.textContent = item.orig_w + ' x ' + item.orig_h + ' — ' + item.orig_str;
			modalAfterMeta.textContent = item.new_w + ' x ' + item.new_h + ' — ' + item.new_str;
			modalBeforeImg.src = item.orig_url || '';
			modalAfterImg.src = item.staged_url || '';
			modal.hidden = false;
			modalClose.focus();
		}

		function closeCompareModal() {
			modal.hidden = true;
			modalBeforeImg.src = '';
			modalAfterImg.src = '';
		}

		function appendReviewRow(item) {
			const tr = el('tr');

			const tdCheck = el('th', 'check-column');
			const cb = el('input', 'pixalchemy-review-cb');
			cb.type = 'checkbox';
			cb.value = String(item.id);
			cb.checked = true;
			cb.addEventListener('change', updateCommitUI);
			tdCheck.appendChild(cb);
			tr.appendChild(tdCheck);

			const tdThumb = el('td', 'pixalchemy-col-thumb');
			if (item.thumb) {
				const img = el('img', 'pixalchemy-thumb');
				img.src = item.thumb;
				img.alt = '';
				tdThumb.appendChild(img);
			}
			tr.appendChild(tdThumb);

			const tdFile = el('td');
			tdFile.appendChild(el('strong', '', item.filename));
			if (item.note) {
				tdFile.appendChild(el('div', 'pixalchemy-item-note', item.note));
			}
			tr.appendChild(tdFile);

			const tdBefore = el('td');
			tdBefore.appendChild(el('div', '', item.orig_str));
			tdBefore.appendChild(el('small', 'pixalchemy-muted', item.orig_w + ' x ' + item.orig_h));
			tr.appendChild(tdBefore);

			const tdAfter = el('td');
			tdAfter.appendChild(el('div', '', item.new_str));
			tdAfter.appendChild(el('small', 'pixalchemy-muted', item.new_w + ' x ' + item.new_h));
			tr.appendChild(tdAfter);

			const isSaved = item.diff_bytes >= 0;
			const sign = isSaved ? '-' : '+';
			const suffix = isSaved ? (i18n.savedSuffix || 'saved') : (i18n.largerSuffix || 'larger');
			const tdDiff = el('td');
			tdDiff.appendChild(
				el(
					'span',
					isSaved ? 'pixalchemy-diff-saved' : 'pixalchemy-diff-larger',
					sign + item.diff_str + ' (' + Math.abs(item.diff_pct) + '% ' + suffix + ')'
				)
			);
			tr.appendChild(tdDiff);

			const tdCompare = el('td', 'pixalchemy-col-compare');
			const cmpBtn = el('button', 'button button-small', i18n.compareBtn || 'Compare');
			cmpBtn.type = 'button';
			cmpBtn.addEventListener('click', function () {
				openCompareModal(item);
			});
			tdCompare.appendChild(cmpBtn);
			tr.appendChild(tdCompare);

			reviewBody.appendChild(tr);
		}

		function renderMediaRows(items) {
			clearNode(mediaBody);
			if (!items || items.length === 0) {
				const tr = el('tr');
				const td = el('td', '', i18n.noImages || 'No JPEG/PNG images found.');
				td.colSpan = 6;
				tr.appendChild(td);
				mediaBody.appendChild(tr);
				return;
			}

			items.forEach(function (item) {
				const tr = el('tr');

				const tdCheck = el('th', 'check-column');
				const cb = el('input');
				cb.type = 'checkbox';
				cb.value = String(item.id);
				cb.checked = state.selected.has(item.id);
				cb.addEventListener('change', function () {
					if (cb.checked) {
						if (state.selected.size < cfg.maxBatch) {
							state.selected.add(item.id);
						} else {
							cb.checked = false;
						}
					} else {
						state.selected.delete(item.id);
					}
					updateSelectionUI();
				});
				tdCheck.appendChild(cb);
				tr.appendChild(tdCheck);

				const tdThumb = el('td', 'pixalchemy-col-thumb');
				if (item.thumb) {
					const img = el('img', 'pixalchemy-thumb');
					img.src = item.thumb;
					img.alt = '';
					tdThumb.appendChild(img);
				}
				tr.appendChild(tdThumb);

				const tdName = el('td');
				tdName.appendChild(el('span', 'pixalchemy-filename', item.filename));
				if (item.is_optimized_copy) {
					tdName.appendChild(el('span', 'pixalchemy-pill pixalchemy-pill-opt', i18n.badgeOptimizedCopy || 'Optimized copy'));
				} else if (item.has_optimized) {
					tdName.appendChild(el('span', 'pixalchemy-pill pixalchemy-pill-orig', i18n.badgeHasOptimized || 'Has optimized copy'));
				}
				tr.appendChild(tdName);

				tr.appendChild(el('td', '', item.dims));
				tr.appendChild(el('td', '', item.size_str));
				tr.appendChild(el('td', '', item.mime));

				mediaBody.appendChild(tr);
			});

			updateSelectionUI();
		}

		async function loadMedia(page) {
			state.page = page || 1;
			clearNode(mediaBody);
			const loadingTr = el('tr');
			const loadingTd = el('td', '', i18n.loading || 'Loading...');
			loadingTd.colSpan = 6;
			loadingTr.appendChild(loadingTd);
			mediaBody.appendChild(loadingTr);

			try {
				const res = await postAjax('pixalchemy_fetch_media', {
					paged: state.page,
					search: state.search,
				});
				if (!res || !res.success) {
					showNotice(noticeBox, 'error', i18n.loadFailed || 'Failed to load images.');
					return;
				}
				renderMediaRows(res.data.items);
				renderPagination(paginationEl, res.data.page, res.data.total_pages, loadMedia);
			} catch (err) {
				showNotice(noticeBox, 'error', i18n.networkError || 'Network error loading images.');
			}
		}

		async function runPreviewBatch() {
			const ids = Array.from(state.selected);
			if (ids.length === 0 || state.busy) {
				return;
			}

			const mode = modeEl.value;
			const quality = parseInt(qualityEl.value, 10) || 80;
			const maxW = parseInt(maxWEl.value, 10) || 0;
			const maxH = parseInt(maxHEl.value, 10) || 0;

			if (mode === 'resize_crop' && (maxW <= 0 || maxH <= 0)) {
				showNotice(noticeBox, 'error', i18n.cropDimsRequired || 'Cropped resize requires both Max Width and Max Height greater than 0.');
				return;
			}

			hideNotice(noticeBox);
			state.busy = true;
			state.stagedMap.clear();
			clearNode(reviewBody);
			reviewSection.hidden = true;
			updateSelectionUI();

			const errors = [];
			for (let idx = 0; idx < ids.length; idx++) {
				const id = ids[idx];
				setProgress(
					Math.round(((idx + 1) / ids.length) * 100),
					(i18n.processingPrefix || 'Processing') + ' ' + (idx + 1) + ' / ' + ids.length + '...'
				);

				try {
					const res = await postAjax('pixalchemy_stage_item', {
						id: id,
						mode: mode,
						quality: quality,
						max_w: maxW,
						max_h: maxH,
						reset: idx === 0 ? 1 : 0,
					});
					if (res && res.success && res.data) {
						state.stagedMap.set(id, res.data);
						appendReviewRow(res.data);
					} else {
						const msg = res && res.data && res.data.message ? res.data.message : 'Failed';
						errors.push('#' + id + ': ' + msg);
					}
				} catch (err) {
					errors.push('#' + id + ': ' + (i18n.networkError || 'Network error'));
				}
			}

			state.busy = false;
			hideProgress();
			updateSelectionUI();

			if (state.stagedMap.size > 0) {
				reviewAll.checked = true;
				reviewSection.hidden = false;
				updateCommitUI();
			}

			if (errors.length > 0) {
				showNotice(noticeBox, 'warning', errors.join(' | '));
			}
		}

		async function commitApproved() {
			if (state.busy) {
				return;
			}
			const ids = [];
			reviewBody.querySelectorAll('input.pixalchemy-review-cb:checked').forEach(function (cb) {
				ids.push(parseInt(cb.value, 10));
			});
			if (ids.length === 0) {
				return;
			}

			state.busy = true;
			hideNotice(noticeBox);
			setProgress(50, i18n.savingProgress || 'Creating optimized Media Library copies...');
			updateSelectionUI();
			updateCommitUI();

			try {
				const res = await postAjax('pixalchemy_commit_batch', { ids: ids });
				if (!res || !res.success) {
					const msg = res && res.data && res.data.message ? res.data.message : (i18n.commitError || 'Error saving');
					showNotice(noticeBox, 'error', msg);
				} else {
					const saved = res.data.saved || 0;
					const errs = res.data.errors || [];
					let msg = (i18n.savedCountPrefix || 'Created optimized copies:') + ' ' + saved + '. ' + (i18n.originalsSafeNote || '');
					if (errs.length > 0) {
						msg += ' (' + errs.join('; ') + ')';
					}
					showNotice(noticeBox, errs.length > 0 ? 'warning' : 'success', msg);
					state.selected.clear();
					state.stagedMap.clear();
					clearNode(reviewBody);
					reviewSection.hidden = true;
					await loadMedia(state.page);
				}
			} catch (err) {
				showNotice(noticeBox, 'error', i18n.commitError || 'Network error while saving.');
			} finally {
				state.busy = false;
				hideProgress();
				updateSelectionUI();
				updateCommitUI();
			}
		}

		async function discardAll() {
			if (state.busy) {
				return;
			}
			state.busy = true;
			try {
				await postAjax('pixalchemy_discard_staging', {});
			} finally {
				state.busy = false;
				state.stagedMap.clear();
				clearNode(reviewBody);
				reviewSection.hidden = true;
				updateSelectionUI();
				showNotice(noticeBox, 'info', i18n.discardedMsg || 'Staged previews discarded.');
			}
		}

		modeEl.addEventListener('change', toggleResizeFields);
		searchBtn.addEventListener('click', function () {
			state.search = searchEl.value.trim();
			loadMedia(1);
		});
		searchEl.addEventListener('keydown', function (ev) {
			if (ev.key === 'Enter') {
				ev.preventDefault();
				state.search = searchEl.value.trim();
				loadMedia(1);
			}
		});
		clearBtn.addEventListener('click', function () {
			state.selected.clear();
			updateSelectionUI();
		});
		previewBtn.addEventListener('click', runPreviewBatch);
		commitBtn.addEventListener('click', commitApproved);
		discardBtn.addEventListener('click', discardAll);
		reviewAll.addEventListener('change', function () {
			reviewBody.querySelectorAll('input.pixalchemy-review-cb').forEach(function (cb) {
				cb.checked = reviewAll.checked;
			});
			updateCommitUI();
		});

		modalClose.addEventListener('click', closeCompareModal);
		modal.addEventListener('click', function (ev) {
			if (ev.target && ev.target.getAttribute('data-close') === '1') {
				closeCompareModal();
			}
		});
		document.addEventListener('keydown', function (ev) {
			if (ev.key === 'Escape' && !modal.hidden) {
				closeCompareModal();
			}
		});

		toggleResizeFields();
		loadMedia(1);
	}

	function initCleanupTab() {
		const bodyEl = document.getElementById('pixalchemy-cleanup-body');
		const paginationEl = document.getElementById('pixalchemy-cleanup-pagination');
		const noticeBox = document.getElementById('pixalchemy-cleanup-notice');
		const selectAllCb = document.getElementById('pixalchemy-cleanup-all');
		const countEl = document.getElementById('pixalchemy-cleanup-count');
		const refreshBtn = document.getElementById('pixalchemy-cleanup-refresh');
		const deleteBtn = document.getElementById('pixalchemy-cleanup-delete');

		const state = {
			page: 1,
			selected: new Set(),
			busy: false,
		};

		function updateCleanupSelectionUI() {
			const n = state.selected.size;
			countEl.textContent = n + ' ' + (i18n.selected || 'selected');
			deleteBtn.disabled = state.busy || n === 0;
			refreshBtn.disabled = state.busy;

			const cbs = bodyEl.querySelectorAll('input.pixalchemy-cleanup-cb');
			let checkedOnPage = 0;
			cbs.forEach(function (cb) {
				const id = parseInt(cb.value, 10);
				cb.checked = state.selected.has(id);
				cb.disabled = state.busy;
				if (cb.checked) {
					checkedOnPage++;
				}
			});
			selectAllCb.checked = cbs.length > 0 && checkedOnPage === cbs.length;
			selectAllCb.disabled = state.busy || cbs.length === 0;
		}

		function renderCleanupRows(items) {
			clearNode(bodyEl);
			if (!items || items.length === 0) {
				const tr = el('tr');
				const td = el('td', '', i18n.cleanupEmpty || 'No original images are queued for cleanup.');
				td.colSpan = 6;
				tr.appendChild(td);
				bodyEl.appendChild(tr);
				updateCleanupSelectionUI();
				return;
			}

			items.forEach(function (item) {
				const tr = el('tr');

				const tdCheck = el('th', 'check-column');
				const cb = el('input', 'pixalchemy-cleanup-cb');
				cb.type = 'checkbox';
				cb.value = String(item.original_id);
				cb.addEventListener('change', function () {
					if (cb.checked) {
						state.selected.add(item.original_id);
					} else {
						state.selected.delete(item.original_id);
					}
					updateCleanupSelectionUI();
				});
				tdCheck.appendChild(cb);
				tr.appendChild(tdCheck);

				const tdThumb = el('td', 'pixalchemy-col-thumb');
				if (item.thumb) {
					const img = el('img', 'pixalchemy-thumb');
					img.src = item.thumb;
					img.alt = '';
					tdThumb.appendChild(img);
				}
				tr.appendChild(tdThumb);

				const tdOrig = el('td');
				tdOrig.appendChild(el('strong', '', item.orig_filename));
				tdOrig.appendChild(el('div', 'pixalchemy-muted', 'ID #' + item.original_id));
				tr.appendChild(tdOrig);

				const tdOpt = el('td');
				tdOpt.appendChild(el('div', '', item.opt_filename));
				tdOpt.appendChild(el('div', 'pixalchemy-muted', 'ID #' + item.optimized_id));
				tr.appendChild(tdOpt);

				const tdSize = el('td');
				tdSize.appendChild(el('span', '', item.orig_str + ' → ' + item.opt_str));
				tr.appendChild(tdSize);

				const tdUsage = el('td');
				if (item.attached_to_id > 0) {
					const title = item.attached_title ? item.attached_title : '#' + item.attached_to_id;
					tdUsage.appendChild(
						el('span', 'pixalchemy-pill pixalchemy-pill-warn', (i18n.attachedToPrefix || 'Attached to:') + ' ' + title)
					);
				} else {
					tdUsage.appendChild(el('span', 'pixalchemy-muted', i18n.unattachedLabel || 'Unattached'));
				}
				tr.appendChild(tdUsage);

				bodyEl.appendChild(tr);
			});

			updateCleanupSelectionUI();
		}

		async function loadCleanup(page) {
			state.page = page || 1;
			clearNode(bodyEl);
			const loadingTr = el('tr');
			const loadingTd = el('td', '', i18n.loading || 'Loading...');
			loadingTd.colSpan = 6;
			loadingTr.appendChild(loadingTd);
			bodyEl.appendChild(loadingTr);

			try {
				const res = await postAjax('pixalchemy_fetch_cleanup', { paged: state.page });
				if (!res || !res.success) {
					showNotice(noticeBox, 'error', i18n.loadFailed || 'Failed to load images.');
					return;
				}
				renderCleanupRows(res.data.items);
				renderPagination(paginationEl, res.data.page, res.data.total_pages, loadCleanup);
			} catch (err) {
				showNotice(noticeBox, 'error', i18n.networkError || 'Network error loading images.');
			}
		}

		async function deleteSelectedOriginals() {
			const ids = Array.from(state.selected);
			if (ids.length === 0 || state.busy) {
				return;
			}

			if (!window.confirm(i18n.cleanupConfirm || 'Permanently delete the selected original images?')) {
				return;
			}

			state.busy = true;
			showNotice(noticeBox, 'info', i18n.cleanupDeleting || 'Deleting selected original images...');
			updateCleanupSelectionUI();

			try {
				const res = await postAjax('pixalchemy_delete_originals', { ids: ids });
				if (!res || !res.success) {
					const msg = res && res.data && res.data.message ? res.data.message : (i18n.cleanupError || 'Delete failed.');
					showNotice(noticeBox, 'error', msg);
				} else {
					const deleted = res.data.deleted || 0;
					const skipped = res.data.skipped || [];
					let msg = (i18n.cleanupDeletedLabel || 'Permanently deleted originals:') + ' ' + deleted + '.';
					if (skipped.length > 0) {
						msg += ' ' + (i18n.cleanupSkippedLabel || 'Skipped:') + ' ' + skipped.join(' | ');
					}
					showNotice(noticeBox, skipped.length > 0 ? 'warning' : 'success', msg);
					state.selected.clear();
					await loadCleanup(1);
				}
			} catch (err) {
				showNotice(noticeBox, 'error', i18n.cleanupError || 'Network error while deleting originals.');
			} finally {
				state.busy = false;
				updateCleanupSelectionUI();
			}
		}

		selectAllCb.addEventListener('change', function () {
			bodyEl.querySelectorAll('input.pixalchemy-cleanup-cb').forEach(function (cb) {
				const id = parseInt(cb.value, 10);
				if (selectAllCb.checked) {
					state.selected.add(id);
				} else {
					state.selected.delete(id);
				}
			});
			updateCleanupSelectionUI();
		});

		refreshBtn.addEventListener('click', function () {
			hideNotice(noticeBox);
			loadCleanup(state.page);
		});

		deleteBtn.addEventListener('click', deleteSelectedOriginals);

		loadCleanup(1);
	}

	if (activeTab === 'optimization') {
		initOptimizationTab();
	} else if (activeTab === 'cleanup') {
		initCleanupTab();
	}
})();
