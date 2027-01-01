/**
 * Document workspace — all behaviour for .documents-workspace elements.
 * Imported via app.js (Vite). No inline script in Blade needed.
 */
import { showWorkspaceAlert, showWorkspaceConfirm, showWorkspacePrompt, showWorkspaceSelect } from './workspace-dialog.js';
import { sanitizeDisplayFileBase, withSanitizedFileName } from './attachment-filename-sanitize.js';
import { setRowUploading } from './workspace-upload-ui.js';

(function () {
    'use strict';

    // ─── Utilities ────────────────────────────────────────────────────────────

    function api(path, options = {}) {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
        const headers = Object.assign({
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrf,
            'Accept': 'application/json',
        }, options.headers || {});
        return fetch(path, Object.assign({}, options, { headers }));
    }

    function escHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function escAttr(str) {
        return String(str ?? '').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function capitalize(str) {
        return str ? str.charAt(0).toUpperCase() + str.slice(1) : '';
    }

    function usedOnLinksHtml(usedOn) {
        if (!Array.isArray(usedOn) || usedOn.length === 0) {
            return '';
        }

        const links = usedOn
            .filter((item) => item && item.url && item.label)
            .map((item) => `<a href="${escAttr(item.url)}" class="doc-used-on-link">${escHtml(item.label)}</a>`)
            .join('');

        if (!links) {
            return '';
        }

        return `<div class="doc-used-on"><span class="doc-used-on-label">Used on</span>${links}</div>`;
    }

    function parseJson(text) {
        try { return JSON.parse(text); } catch (_) { return null; }
    }

    function alertHttpError(status) {
        if (status === 419) {
            showWorkspaceAlert({ title: 'Session expired', message: 'Your session has expired. Refresh the page and try again.' });
            return;
        }
        if (status === 413) {
            showWorkspaceAlert({ message: 'This file is too large for the server upload limit.' });
            return;
        }
        if (status === 403) {
            showWorkspaceAlert({ message: 'You are not allowed to perform this action.' });
            return;
        }
        showWorkspaceAlert({ message: 'Request failed. Please try again.' });
    }

    function alertValidationErrors(j) {
        if (j?.errors) {
            showWorkspaceAlert({
                title: 'Validation failed',
                message: Object.values(j.errors).flat().join('\n') || j.message || 'Validation failed.',
            });
            return true;
        }
        return false;
    }

    function showError(message, title) {
        showWorkspaceAlert({ title, message: message || 'Something went wrong.' });
    }

    function showSuccess(message, title = 'Success') {
        showWorkspaceAlert({ title, message, variant: 'success' });
    }

    // ─── Row HTML builder ─────────────────────────────────────────────────────

    function buildSlotRow(doc, fileAccept) {
        const hasFile = doc.has_file !== undefined ? doc.has_file : !!doc.path;
        const docId   = doc.id;
        const label   = doc.checklist_label || '—';
        const type    = capitalize(doc.type || 'other');
        const assetScope = doc.asset_id ?? doc.assetScope ?? '';
        const fileName   = doc.file_name ?? '';
        const rawLabel   = doc.checklist_label || '';

        const usedOnHtml = usedOnLinksHtml(doc.used_on);
        const fileCell = hasFile
            ? `<button type="button"
                    class="doc-preview doc-file-name"
                    data-doc-id="${docId}"
                    data-asset-scope="${escAttr(String(assetScope))}"
                    data-name="${escAttr(fileName)}"
                    title="${escAttr(fileName)}">${escHtml(fileName)}</button>${usedOnHtml}`
            : `<span class="doc-file-empty">No file</span>`;

        return `<tr class="border-t border-gray-200 dark:border-gray-700"
            data-slot-row="${docId}"
            data-has-file="${hasFile ? '1' : '0'}"
            data-label="${escAttr(rawLabel)}"
            title="Right-click for actions">
            <td class="doc-col-checklist">
                <span class="font-medium text-gray-900 dark:text-gray-100">${escHtml(label)}</span>
                <div class="text-xs text-gray-500">${escHtml(type)}</div>
            </td>
            <td class="doc-col-file">${fileCell}</td>
        </tr>`;
    }

    // ─── Workspace initialiser ────────────────────────────────────────────────

    function initWorkspace(root) {
        if (!root || root.dataset.initialized) return;
        root.dataset.initialized = '1';

        const entityId    = root.dataset.entityId;
        const assetId     = root.dataset.assetId || '';
        const uploadAction = root.dataset.uploadAction;
        const bulkUrl     = root.dataset.bulkUrl;
        const autoMatchUrl = root.dataset.autoMatchUrl;
        const fileAccept  = root.dataset.fileAccept || '';
        const maxFileBytes = parseInt(root.dataset.maxFileBytes || '0', 10) || 0;
        const prefix      = root.id.replace('-workspace', '');
        const base        = `/business-entities/${entityId}`;
        const SESSION_KEY = `doc-ws-${entityId}-${assetId || 'entity'}`;

        const csrfToken = () =>
            document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
            ?? root.dataset.csrf ?? '';

        // Load workspace JSON embedded by Blade for bulk-map data
        let workspaceCategories = null;
        try {
            const el = document.getElementById(prefix + '-workspace-data');
            if (el) workspaceCategories = JSON.parse(el.textContent);
        } catch (_) {}

        // ─── Session ───────────────────────────────────────────────────────────

        function saveSession(extra = {}) {
            try {
                const panel = getActivePanel();
                sessionStorage.setItem(SESSION_KEY, JSON.stringify({
                    activeCategoryId,
                    previewDocId: panel?.dataset.previewDocId ?? null,
                    ...extra,
                }));
            } catch (_) {}
        }

        function loadSession() {
            try { return JSON.parse(sessionStorage.getItem(SESSION_KEY) || '{}'); }
            catch (_) { return {}; }
        }

        // ─── Tabs ──────────────────────────────────────────────────────────────

        let activeCategoryId = null;

        function getActivePanel() {
            return activeCategoryId
                ? root.querySelector(`.doc-cat-panel[data-category-panel="${activeCategoryId}"]`)
                : null;
        }

        function setActiveTab(categoryId) {
            activeCategoryId = String(categoryId);
            root.querySelectorAll('.doc-cat-tab').forEach(t => {
                const active = String(t.dataset.categoryId) === activeCategoryId;
                if (active) {
                    t.classList.add('bg-indigo-600', 'text-white');
                    t.classList.remove('bg-gray-200', 'dark:bg-gray-700', 'text-gray-800', 'dark:text-gray-200');
                } else {
                    t.classList.remove('bg-indigo-600', 'text-white');
                    t.classList.add('bg-gray-200', 'dark:bg-gray-700', 'text-gray-800', 'dark:text-gray-200');
                }
            });
            root.querySelectorAll('.doc-cat-panel').forEach(p => {
                p.classList.toggle('hidden', p.dataset.categoryPanel !== activeCategoryId);
            });
            saveSession();
        }

        function bindTabs() {
            root.querySelectorAll('.doc-cat-tab').forEach(tab => {
                tab.addEventListener('click', () => setActiveTab(tab.dataset.categoryId));
            });
        }

        bindTabs();

        // Restore or default tab
        const session = loadSession();
        const firstTab = root.querySelector('.doc-cat-tab');
        if (firstTab) {
            const restore = session.activeCategoryId
                && root.querySelector(`.doc-cat-tab[data-category-id="${session.activeCategoryId}"]`)
                    ? session.activeCategoryId
                    : firstTab.dataset.categoryId;
            setActiveTab(restore);

            // Restore preview
            if (session.previewDocId) {
                const btn = root.querySelector(`.doc-preview[data-doc-id="${session.previewDocId}"]`);
                if (btn) {
                    const panel = btn.closest('.doc-cat-panel');
                    if (panel) setCategoryPanelPreview(panel, session.previewDocId, btn.dataset.assetScope);
                }
            }
        }

        // ─── Preview ───────────────────────────────────────────────────────────

        function documentContentUrl(docId, download, assetScope) {
            const params = new URLSearchParams();
            const scope = assetScope !== undefined && assetScope !== null
                ? String(assetScope).trim()
                : '';
            if (scope !== '') {
                params.set('asset_id', scope);
            }
            if (download) params.set('download', '1');
            const q = params.toString();
            return `${base}/documents/${docId}/content${q ? '?' + q : ''}`;
        }

        function resolveAssetScope(explicitScope, docId) {
            if (explicitScope !== undefined && explicitScope !== null && String(explicitScope).trim() !== '') {
                return String(explicitScope).trim();
            }

            const rowBtn = root.querySelector(`tr[data-slot-row="${docId}"] .doc-preview`);
            const rowScope = rowBtn?.dataset?.assetScope;
            if (rowScope !== undefined && String(rowScope).trim() !== '') {
                return String(rowScope).trim();
            }

            return '';
        }

        function setPreviewRowActive(docId) {
            root.querySelectorAll('tr[data-slot-row]').forEach((tr) => {
                tr.classList.toggle('doc-row-preview-active', tr.dataset.slotRow === String(docId));
            });
        }

        function clearPreviewRowActive() {
            root.querySelectorAll('tr.doc-row-preview-active').forEach((tr) => {
                tr.classList.remove('doc-row-preview-active');
            });
        }

        function togglePreviewEmptyState(panel, showEmpty) {
            const empty = panel.querySelector('.doc-preview-empty');
            const loading = panel.querySelector('.doc-preview-loading');
            const frame = panel.querySelector('.doc-cat-preview-frame');
            const img = panel.querySelector('.doc-cat-preview-image');
            empty?.classList.toggle('hidden', !showEmpty);
            loading?.classList.add('hidden');
            frame?.classList.toggle('hidden', showEmpty);
            img?.classList.toggle('hidden', showEmpty);
        }

        function clearPreviewLoadTimer(panel) {
            if (!panel?._previewLoadTimer) {
                return;
            }
            clearTimeout(panel._previewLoadTimer);
            panel._previewLoadTimer = null;
        }

        function ensurePreviewLoadingEl(panel) {
            let loading = panel.querySelector('.doc-preview-loading');
            if (loading) {
                return loading;
            }

            const body = panel.querySelector('.doc-preview-body');
            if (!body) {
                return null;
            }

            loading = document.createElement('div');
            loading.className = 'doc-preview-loading hidden';
            loading.setAttribute('aria-live', 'polite');
            loading.setAttribute('aria-busy', 'true');
            loading.innerHTML = `
                <div class="doc-preview-spinner" aria-hidden="true"></div>
                <p class="text-sm text-gray-600 dark:text-gray-300">Loading preview…</p>
            `;
            body.appendChild(loading);
            return loading;
        }

        function showPreviewLoading(panel) {
            const empty = panel.querySelector('.doc-preview-empty');
            const loading = ensurePreviewLoadingEl(panel);
            const frame = panel.querySelector('.doc-cat-preview-frame');

            empty?.classList.add('hidden');
            loading?.classList.remove('hidden');
            frame?.classList.add('hidden');
        }

        function hidePreviewLoading(panel, { showFrame = true, showImage = false } = {}) {
            const loading = panel.querySelector('.doc-preview-loading');
            const frame = panel.querySelector('.doc-cat-preview-frame');
            const img = panel.querySelector('.doc-cat-preview-image');

            loading?.classList.add('hidden');
            frame?.classList.toggle('hidden', !showFrame);
            img?.classList.toggle('hidden', !showImage);
        }

        function previewFileNameForDoc(docId) {
            const btn = root.querySelector(`tr[data-slot-row="${docId}"] .doc-preview`);

            return btn?.dataset?.name || btn?.title || btn?.textContent?.trim() || '';
        }

        function isImagePreviewFile(name) {
            return /\.(jpe?g|png|gif|webp|bmp|svg|heic|heif)$/i.test(name || '');
        }

        function ensurePreviewImageEl(panel) {
            const body = panel.querySelector('.doc-preview-body');
            let img = panel.querySelector('.doc-cat-preview-image');
            if (!img && body) {
                img = document.createElement('img');
                img.className = 'doc-cat-preview-image hidden';
                img.alt = 'Document preview';
                body.appendChild(img);
            }

            return img;
        }

        function hidePreviewMedia(panel) {
            panel.querySelector('.doc-cat-preview-frame')?.classList.add('hidden');
            panel.querySelector('.doc-cat-preview-image')?.classList.add('hidden');
        }

        function emailFileUrl(docId, assetScope) {
            const base = root.dataset.emailFileUrl;
            if (!base || !docId) {
                return '#';
            }

            const params = new URLSearchParams();
            params.set('document', String(docId));
            const scope = assetScope || root.dataset.assetId || '';
            if (scope) {
                params.set('asset', String(scope));
            }

            return `${base}?${params.toString()}`;
        }

        function setEmailFileLink(link, docId, assetScope, enabled) {
            if (!link) {
                return;
            }

            if (!enabled) {
                link.href = '#';
                link.classList.add('opacity-50', 'pointer-events-none');
                return;
            }

            link.href = emailFileUrl(docId, assetScope);
            link.classList.remove('opacity-50', 'pointer-events-none');
        }

        function setCategoryPanelPreview(panel, docId, assetScope) {
            const frame  = panel.querySelector('.doc-cat-preview-frame');
            const dl     = panel.querySelector('.doc-cat-preview-dl');
            const emailBtn = panel.querySelector('.doc-cat-preview-email');
            const openBtn = panel.querySelector('.doc-cat-preview-open');
            const delBtn = panel.querySelector('.doc-cat-preview-del');
            const hint   = panel.querySelector('.doc-preview-hint');
            if (!docId || !frame || !dl) return;

            const scope = resolveAssetScope(assetScope, docId);
            const viewUrl = documentContentUrl(docId, false, scope);
            const fileName = previewFileNameForDoc(docId);
            const loadToken = (panel._previewLoadToken ?? 0) + 1;
            panel._previewLoadToken = loadToken;
            const loadStarted = performance.now();
            const minLoaderMs = 300;

            clearPreviewLoadTimer(panel);
            frame.onload = null;
            frame.onerror = null;
            showPreviewLoading(panel);

            const finishLoading = ({ showFrame = false, showImage = false } = {}) => {
                if (loadToken !== panel._previewLoadToken) {
                    return;
                }

                const wait = Math.max(0, minLoaderMs - (performance.now() - loadStarted));
                clearPreviewLoadTimer(panel);
                panel._previewLoadTimer = window.setTimeout(() => {
                    panel._previewLoadTimer = null;
                    if (loadToken !== panel._previewLoadToken) {
                        return;
                    }
                    hidePreviewLoading(panel, { showFrame, showImage });
                }, wait);
            };

            dl.href = documentContentUrl(docId, true, scope);
            dl.classList.remove('opacity-50', 'pointer-events-none');
            setEmailFileLink(emailBtn, docId, scope, true);
            openBtn?.classList.remove('opacity-50', 'pointer-events-none');
            delBtn?.classList.remove('opacity-50', 'pointer-events-none');
            panel.dataset.previewDocId = String(docId);
            panel.dataset.previewViewUrl = viewUrl;
            panel.dataset.previewAssetScope = scope;
            hint?.classList.add('hidden');
            setPreviewRowActive(docId);
            saveSession();

            if (isImagePreviewFile(fileName)) {
                const img = ensurePreviewImageEl(panel);
                if (!img) {
                    return;
                }

                img.onload = () => {
                    if (loadToken !== panel._previewLoadToken) {
                        return;
                    }
                    finishLoading({ showImage: true });
                };
                img.onerror = () => {
                    if (loadToken !== panel._previewLoadToken) {
                        return;
                    }
                    hidePreviewMedia(panel);
                    togglePreviewEmptyState(panel, true);
                    showError('This image could not be previewed. Try downloading it instead.');
                };
                img.src = viewUrl;

                panel._previewLoadTimer = window.setTimeout(() => {
                    if (loadToken !== panel._previewLoadToken) {
                        return;
                    }
                    finishLoading({ showImage: true });
                }, 15000);

                return;
            }

            frame.onload = () => {
                if (loadToken !== panel._previewLoadToken) {
                    return;
                }

                const currentSrc = frame.getAttribute('src') || frame.src || '';
                if (!currentSrc || currentSrc === 'about:blank') {
                    return;
                }

                finishLoading({ showFrame: true });
                try {
                    const title = frame.contentDocument?.title ?? '';
                    const bodyText = frame.contentDocument?.body?.innerText ?? '';
                    const looksMissing = /not found|404/i.test(title) || /file not found in storage|could not load this file/i.test(bodyText);
                    if (looksMissing) {
                        showError('This file could not be previewed. It may be missing from cloud storage (S3) — try re-uploading it.');
                    }
                } catch (_) {
                    // Cross-origin or unloaded frame — ignore.
                }
            };

            frame.onerror = () => {
                if (loadToken !== panel._previewLoadToken) {
                    return;
                }

                finishLoading({ showFrame: false });
                togglePreviewEmptyState(panel, true);
                showError('This file could not be previewed. Try downloading it instead.');
            };

            frame.src = 'about:blank';
            window.requestAnimationFrame(() => {
                window.requestAnimationFrame(() => {
                    if (loadToken !== panel._previewLoadToken) {
                        return;
                    }
                    frame.src = viewUrl;
                });
            });

            panel._previewLoadTimer = window.setTimeout(() => {
                if (loadToken !== panel._previewLoadToken) {
                    return;
                }
                finishLoading({ showFrame: true });
            }, 15000);
        }

        function clearCategoryPanelPreview(panel) {
            if (!panel) return;
            panel._previewLoadToken = (panel._previewLoadToken ?? 0) + 1;
            clearPreviewLoadTimer(panel);
            const frame  = panel.querySelector('.doc-cat-preview-frame');
            const dl     = panel.querySelector('.doc-cat-preview-dl');
            const emailBtn = panel.querySelector('.doc-cat-preview-email');
            const openBtn = panel.querySelector('.doc-cat-preview-open');
            const delBtn = panel.querySelector('.doc-cat-preview-del');
            const hint   = panel.querySelector('.doc-preview-hint');
            const loading = panel.querySelector('.doc-preview-loading');
            if (frame) {
                frame.onload = null;
                frame.onerror = null;
                frame.removeAttribute('src');
                frame.classList.add('hidden');
            }
            const img = panel.querySelector('.doc-cat-preview-image');
            if (img) {
                img.onload = null;
                img.onerror = null;
                img.removeAttribute('src');
                img.classList.add('hidden');
            }
            loading?.classList.add('hidden');
            if (dl)    { dl.href = '#'; dl.classList.add('opacity-50', 'pointer-events-none'); }
            setEmailFileLink(emailBtn, null, null, false);
            openBtn?.classList.add('opacity-50', 'pointer-events-none');
            delBtn?.classList.add('opacity-50', 'pointer-events-none');
            togglePreviewEmptyState(panel, true);
            hint?.classList.remove('hidden');
            delete panel.dataset.previewDocId;
            delete panel.dataset.previewViewUrl;
            delete panel.dataset.previewAssetScope;
            clearPreviewRowActive();
            saveSession();
        }

        // ─── DOM patchers ──────────────────────────────────────────────────────

        function fileExceedsLimit(file) {
            return maxFileBytes > 0 && !!file && file.size > maxFileBytes;
        }

        function alertFileTooLarge() {
            showError(`This file is too large. Maximum is ${(maxFileBytes / 1048576).toFixed(1)} MB per file.`);
        }

        function patchRowAfterUpload(docId, doc) {
            const tr = root.querySelector(`tr[data-slot-row="${docId}"]`);
            if (!tr) {
                return false;
            }

            const assetScope = doc.asset_id ?? doc.assetScope ?? '';
            const fileName   = doc.file_name ?? '';
            const fileCell   = tr.querySelector('td.doc-col-file');

            tr.dataset.hasFile = '1';
            if (fileCell) {
                fileCell.innerHTML = `<button type="button"
                    class="doc-preview doc-file-name"
                    data-doc-id="${docId}"
                    data-asset-scope="${escAttr(String(assetScope))}"
                    data-name="${escAttr(fileName)}"
                    title="${escAttr(fileName)}">${escHtml(fileName)}</button>${usedOnLinksHtml(doc.used_on)}`;
            }

            // Update workspace JSON state so bulk map stays accurate
            if (workspaceCategories) {
                workspaceCategories.forEach(cat => {
                    const slot = cat.documents?.find(d => String(d.id) === String(docId));
                    if (slot) { slot.has_file = true; slot.file_name = fileName; slot.used_on = doc.used_on || []; }
                });
            }

            // Auto-preview
            const panel = tr.closest('.doc-cat-panel');
            if (panel) {
                const btn = tr.querySelector('.doc-preview');
                if (btn) setCategoryPanelPreview(panel, docId, assetScope);
            }

            return true;
        }

        function applyBulkUploadDocument(doc, categoryId) {
            const docId = doc?.id;
            if (!docId) return;

            if (patchRowAfterUpload(docId, doc)) {
                return;
            }

            const catId = categoryId || activeCategoryId;
            const panel = root.querySelector(`.doc-cat-panel[data-category-panel="${catId}"]`);
            const tbody = panel?.querySelector('tbody');
            if (!tbody) {
                return;
            }

            tbody.insertAdjacentHTML('beforeend', buildSlotRow(doc, fileAccept));

            if (workspaceCategories) {
                const cat = workspaceCategories.find(c => String(c.id) === String(catId));
                if (cat) {
                    cat.documents = [...(cat.documents || []), doc];
                }
            }
        }

        function patchRowAfterClear(docId) {
            const tr = root.querySelector(`tr[data-slot-row="${docId}"]`);
            if (!tr) {
                showError('Could not update the row. Switch tabs and try again.');
                return;
            }

            const fileCell = tr.querySelector('td.doc-col-file');

            tr.dataset.hasFile = '0';
            if (fileCell) fileCell.innerHTML = `<span class="doc-file-empty">No file</span>`;

            // Update workspace JSON state
            if (workspaceCategories) {
                workspaceCategories.forEach(cat => {
                    const slot = cat.documents?.find(d => String(d.id) === String(docId));
                    if (slot) { slot.has_file = false; slot.file_name = null; slot.used_on = []; }
                });
            }

            const panel = tr.closest('.doc-cat-panel');
            if (panel && panel.dataset.previewDocId === String(docId)) {
                clearCategoryPanelPreview(panel);
            }
        }

        // ─── Row context menu ──────────────────────────────────────────────────

        const contextMenu = root.querySelector('.doc-context-menu');
        const sharedFileInput = root.querySelector('input.doc-slot-file');
        const menuListenerAbort = new AbortController();
        const menuListenerOpts = { signal: menuListenerAbort.signal };

        function hideRowContextMenu() {
            if (!contextMenu) {
                return;
            }
            contextMenu.classList.add('hidden');
            contextMenu.hidden = true;
            contextMenu.setAttribute('aria-hidden', 'true');
        }

        function showRowContextMenu(ev, tr) {
            if (!contextMenu) {
                return;
            }

            const docId = tr.dataset.slotRow;
            const hasFile = tr.dataset.hasFile === '1';
            const label = tr.dataset.label || '';

            const uploadBtn = contextMenu.querySelector('.doc-ctx-upload');
            const emailBtn = contextMenu.querySelector('.doc-ctx-email');
            const clearBtn = contextMenu.querySelector('.doc-clear');
            const renameBtn = contextMenu.querySelector('.doc-rename-slot');
            const moveBtn = contextMenu.querySelector('.doc-move-slot');
            const delBtn = contextMenu.querySelector('.doc-del');

            if (uploadBtn) {
                uploadBtn.textContent = hasFile ? 'Reupload' : 'Upload';
                uploadBtn.dataset.docId = docId;
                uploadBtn.dataset.replace = hasFile ? '1' : '0';
            }
            if (emailBtn) {
                const scope = tr.querySelector('.doc-preview')?.dataset.assetScope || root.dataset.assetId || '';
                setEmailFileLink(emailBtn, docId, scope, hasFile);
                emailBtn.classList.toggle('hidden', !hasFile);
                emailBtn.hidden = !hasFile;
            }
            if (clearBtn) {
                clearBtn.dataset.docId = docId;
                clearBtn.classList.toggle('doc-action-disabled', !hasFile);
            }
            if (renameBtn) {
                renameBtn.dataset.docId = docId;
                renameBtn.dataset.label = label;
            }
            if (moveBtn) {
                moveBtn.dataset.docId = docId;
            }
            if (delBtn) {
                delBtn.dataset.docId = docId;
            }

            // Measure off-cursor first so the initial paint is already positioned.
            contextMenu.classList.remove('hidden');
            contextMenu.hidden = false;
            contextMenu.style.left = '0px';
            contextMenu.style.top = '0px';
            contextMenu.setAttribute('aria-hidden', 'false');

            const menuWidth = contextMenu.offsetWidth || 168;
            const menuHeight = contextMenu.offsetHeight || 160;
            const maxLeft = window.innerWidth - menuWidth - 8;
            const maxTop = window.innerHeight - menuHeight - 8;
            const left = Math.max(8, Math.min(ev.clientX, maxLeft));
            const top = Math.max(8, Math.min(ev.clientY, maxTop));

            contextMenu.style.left = `${left}px`;
            contextMenu.style.top = `${top}px`;
        }

        root.addEventListener('contextmenu', function (ev) {
            if (root.getAttribute('data-entity-closed') === '1') {
                return;
            }
            const tr = ev.target.closest('tr[data-slot-row]');
            if (!tr || !root.contains(tr)) {
                return;
            }
            if (ev.target.closest('a, input, textarea, select, .doc-context-menu')) {
                return;
            }
            ev.preventDefault();
            ev.stopPropagation();
            showRowContextMenu(ev, tr);
        });

        document.addEventListener('click', function (ev) {
            if (!contextMenu || contextMenu.classList.contains('hidden')) {
                return;
            }
            if (contextMenu.contains(ev.target)) {
                return;
            }
            hideRowContextMenu();
        }, menuListenerOpts);

        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape') {
                hideRowContextMenu();
            }
        }, menuListenerOpts);

        window.addEventListener('scroll', hideRowContextMenu, { capture: true, signal: menuListenerAbort.signal });
        window.addEventListener('resize', hideRowContextMenu, menuListenerOpts);

        // ─── Delegated file-input change ───────────────────────────────────────

        root.addEventListener('change', async function (ev) {
            const input = ev.target.closest('input.doc-slot-file');
            if (!input || !root.contains(input)) return;
            if (input.dataset.uploading === '1') return;

            const replace = input.dataset.replace === '1';
            if (replace && !await showWorkspaceConfirm({
                title: 'Replace file?',
                message: 'The existing file on this checklist row will be replaced.',
                confirmText: 'Replace',
            })) { input.value = ''; return; }

            const docId = input.dataset.documentId;
            const file  = withSanitizedFileName(input.files?.[0]);
            if (!docId || !file) { input.value = ''; return; }
            if (fileExceedsLimit(file)) { alertFileTooLarge(); input.value = ''; return; }

            setRowUploading(input, true);
            input.dataset.uploading = '1';

            const fd = new FormData();
            fd.append('_token', csrfToken());
            fd.append('document_id', docId);
            fd.append('document', file);

            try {
                const r = await fetch(uploadAction, {
                    method: 'POST',
                    body: fd,
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': csrfToken(),
                    },
                });
                const text = await r.text();
                const j    = parseJson(text);
                input.value = '';

                if (!j)                               { alertHttpError(r.status); return; }
                if (!r.ok)                            { alertValidationErrors(j) || showError(j.message || 'Upload failed.'); return; }
                if (j.status && j.document)           {
                    if (!patchRowAfterUpload(docId, j.document)) {
                        showError('Could not update the row. Switch tabs and try again.');
                    }
                    return;
                }
                if (j.status)                         { showSuccess(j.message || 'Document uploaded.'); return; }
                alertValidationErrors(j) || showError(j.message || 'Upload failed.');
            } catch (_) {
                input.value = '';
                showError('Upload failed. Check your connection and try again.');
            } finally {
                setRowUploading(input, false);
                delete input.dataset.uploading;
            }
        });

        // ─── Delegated click handler ───────────────────────────────────────────

        root.addEventListener('click', async function (ev) {

            // ── Context menu upload / reupload ────────────────────────────────
            const ctxUpload = ev.target.closest('.doc-ctx-upload');
            if (ctxUpload && root.contains(ctxUpload)) {
                if (!sharedFileInput) {
                    hideRowContextMenu();
                    return;
                }
                sharedFileInput.dataset.documentId = ctxUpload.dataset.docId || '';
                sharedFileInput.dataset.replace = ctxUpload.dataset.replace === '1' ? '1' : '0';
                sharedFileInput.value = '';
                // Open the picker while user activation is still valid, then close the menu.
                sharedFileInput.click();
                hideRowContextMenu();
                return;
            }

            const ctxEmail = ev.target.closest('.doc-ctx-email');
            if (ctxEmail && root.contains(ctxEmail)) {
                ev.preventDefault();
                const href = ctxEmail.href;
                hideRowContextMenu();
                if (href && !href.endsWith('#')) {
                    window.location.assign(href);
                }
                return;
            }

            if (ev.target.closest('.doc-context-menu .doc-ctx-item')) {
                // Let action handlers below run, then close the menu.
                hideRowContextMenu();
            }

            // ── Preview ──────────────────────────────────────────────────────
            const previewBtn = ev.target.closest('.doc-preview');
            if (previewBtn && root.contains(previewBtn)) {
                const panel = previewBtn.closest('.doc-cat-panel');
                if (panel) setCategoryPanelPreview(panel, previewBtn.dataset.docId, previewBtn.dataset.assetScope);
                return;
            }

            // ── Open preview in new tab ─────────────────────────────────────
            const panelOpenBtn = ev.target.closest('.doc-cat-preview-open:not(.pointer-events-none)');
            if (panelOpenBtn && root.contains(panelOpenBtn)) {
                const panel = panelOpenBtn.closest('.doc-cat-panel');
                const viewUrl = panel?.dataset.previewViewUrl;
                if (viewUrl) {
                    window.open(viewUrl, '_blank', 'noopener,noreferrer');
                }
                return;
            }

            // ── Clear file (preview panel button) ────────────────────────────
            const panelDelBtn = ev.target.closest('.doc-cat-preview-del');
            if (panelDelBtn && root.contains(panelDelBtn)) {
                const panel    = panelDelBtn.closest('.doc-cat-panel');
                const docId    = panel?.dataset.previewDocId;
                if (!docId || !await showWorkspaceConfirm({
                    title: 'Remove file?',
                    message: 'The checklist row will be kept, but the attached file will be removed.',
                    confirmText: 'Remove file',
                    variant: 'danger',
                })) return;
                const r = await api(`/business-entities/${entityId}/document-slots/${docId}/clear-file`, { method: 'POST', body: '{}' });
                const j = await r.json();
                if (j.status) patchRowAfterClear(docId);
                else showError(j.message || 'Failed');
                return;
            }

            // ── Clear file (row inline button) ────────────────────────────────
            const clearBtn = ev.target.closest('.doc-clear:not(.doc-action-disabled)');
            if (clearBtn && root.contains(clearBtn)) {
                const docId = clearBtn.dataset.docId;
                if (!docId || !await showWorkspaceConfirm({
                    title: 'Remove file?',
                    message: 'The attached file will be removed from this checklist row.',
                    confirmText: 'Remove file',
                    variant: 'danger',
                })) return;
                const r = await api(`${base}/document-slots/${docId}/clear-file`, { method: 'POST', body: '{}' });
                const j = await r.json();
                if (j.status) patchRowAfterClear(docId);
                else showError(j.message || 'Failed');
                return;
            }

            // ── Delete row ────────────────────────────────────────────────────
            const delBtn = ev.target.closest('.doc-del');
            if (delBtn && root.contains(delBtn)) {
                if (!await showWorkspaceConfirm({
                    title: 'Delete checklist row?',
                    message: 'This checklist row and any linked file will be deleted permanently.',
                    confirmText: 'Delete row',
                    variant: 'danger',
                })) return;
                const docId = delBtn.dataset.docId;
                const tr    = root.querySelector(`tr[data-slot-row="${docId}"]`);
                const panel = tr?.closest('.doc-cat-panel');
                const r = await api(`${base}/document-slots/${docId}`, { method: 'DELETE' });
                const j = await r.json();
                if (j.status) {
                    if (panel && panel.dataset.previewDocId === String(docId)) clearCategoryPanelPreview(panel);
                    tr?.remove();
                    // Update workspace JSON state
                    if (workspaceCategories) {
                        workspaceCategories.forEach(cat => {
                            cat.documents = (cat.documents || []).filter(d => String(d.id) !== String(docId));
                        });
                    }
                } else showError(j.message || 'Failed');
                return;
            }

            // ── Add category ──────────────────────────────────────────────────
            const addCatEl = ev.target.closest(`#${prefix}-add-category`);
            if (addCatEl && root.contains(addCatEl)) {
                const title = await showWorkspacePrompt({
                    title: 'Add category',
                    label: 'Category name',
                    placeholder: 'e.g. Insurance, Registration',
                    confirmText: 'Create category',
                });
                if (!title) return;
                const r = await api(`${base}/document-categories`, {
                    method: 'POST',
                    body: JSON.stringify({ title: title.trim(), asset_id: assetId ? parseInt(assetId, 10) : null }),
                });
                const j = await r.json();
                if (j.status) { saveSession(); location.reload(); }
                else alertValidationErrors(j) || showError(j.message || 'Failed');
                return;
            }

            // ── Rename category ───────────────────────────────────────────────
            const renameCatBtn = ev.target.closest('.doc-rename-cat');
            if (renameCatBtn && root.contains(renameCatBtn)) {
                const catId = renameCatBtn.dataset.categoryId;
                const title = await showWorkspacePrompt({
                    title: 'Rename category',
                    label: 'Category name',
                    defaultValue: renameCatBtn.dataset.title,
                    confirmText: 'Save changes',
                });
                if (!title) return;
                const r = await api(`${base}/document-categories/${catId}`, {
                    method: 'PATCH',
                    body: JSON.stringify({ title: title.trim() }),
                });
                const j = await r.json();
                if (j.status) {
                    const newTitle = j.category?.title ?? title.trim();
                    const tab  = root.querySelector(`.doc-cat-tab[data-category-id="${catId}"]`);
                    const panel = root.querySelector(`.doc-cat-panel[data-category-panel="${catId}"]`);
                    if (tab)   tab.textContent = newTitle;
                    if (panel) {
                        const h4 = panel.querySelector('h4');
                        if (h4) h4.textContent = newTitle + ' — checklist';
                        renameCatBtn.dataset.title = newTitle;
                    }
                } else alertValidationErrors(j) || showError(j.message || 'Failed');
                return;
            }

            // ── Delete category ───────────────────────────────────────────────
            const deleteCatBtn = ev.target.closest('.doc-delete-cat');
            if (deleteCatBtn && root.contains(deleteCatBtn)) {
                if (!await showWorkspaceConfirm({
                    title: 'Delete category?',
                    message: 'All checklist rows must be removed before this category can be deleted.',
                    confirmText: 'Delete category',
                    variant: 'danger',
                })) return;
                const catId = deleteCatBtn.dataset.categoryId;
                const r = await api(`${base}/document-categories/${catId}`, { method: 'DELETE' });
                const j = await r.json();
                if (j.status) { saveSession(); location.reload(); }
                else showError(j.message || 'Failed');
                return;
            }

            // ── Add checklist row ─────────────────────────────────────────────
            const addSlotBtn = ev.target.closest('.doc-add-slot');
            if (addSlotBtn && root.contains(addSlotBtn)) {
                const label = await showWorkspacePrompt({
                    title: 'Add checklist item',
                    label: 'Checklist item name',
                    placeholder: 'e.g. Passport, Registration certificate',
                    confirmText: 'Add item',
                });
                if (!label) return;
                const catId = addSlotBtn.dataset.categoryId;
                const r = await api(`${base}/document-categories/${catId}/slots`, {
                    method: 'POST',
                    body: JSON.stringify({ checklist_label: label.trim(), document_type: 'other' }),
                });
                const j = await r.json();
                if (j.status && j.document) {
                    const panel = root.querySelector(`.doc-cat-panel[data-category-panel="${catId}"]`);
                    const tbody = panel?.querySelector('tbody');
                    if (tbody) {
                        tbody.insertAdjacentHTML('beforeend', buildSlotRow(j.document, fileAccept));
                        if (workspaceCategories) {
                            const cat = workspaceCategories.find(c => String(c.id) === String(catId));
                            if (cat) cat.documents = [...(cat.documents || []), j.document];
                        }
                    } else { saveSession(); location.reload(); }
                } else alertValidationErrors(j) || showError(j.message || 'Failed');
                return;
            }

            // ── Rename checklist row ──────────────────────────────────────────
            const renameSlotBtn = ev.target.closest('.doc-rename-slot');
            if (renameSlotBtn && root.contains(renameSlotBtn)) {
                const docId = renameSlotBtn.dataset.docId;
                const current = renameSlotBtn.dataset.label || '';
                const label = await showWorkspacePrompt({
                    title: 'Rename checklist item',
                    label: 'Checklist item name',
                    defaultValue: current,
                    confirmText: 'Save changes',
                });
                if (!label || label === current) return;
                const r = await api(`${base}/document-slots/${docId}`, {
                    method: 'PATCH',
                    body: JSON.stringify({ checklist_label: label.trim() }),
                });
                const j = await r.json();
                if (j.status && j.document) {
                    const tr = root.querySelector(`tr[data-slot-row="${docId}"]`);
                    if (tr) {
                        const span = tr.querySelector('td:first-child span.font-medium');
                        if (span) span.textContent = j.document.checklist_label;
                        tr.dataset.label = j.document.checklist_label ?? '';
                        renameSlotBtn.dataset.label = j.document.checklist_label;
                    }
                    if (workspaceCategories) {
                        workspaceCategories.forEach(cat => {
                            const slot = cat.documents?.find(d => String(d.id) === String(docId));
                            if (slot) slot.checklist_label = j.document.checklist_label;
                        });
                    }
                } else alertValidationErrors(j) || showError(j.message || 'Failed');
                return;
            }

            // ── Move checklist row ────────────────────────────────────────────
            const moveSlotBtn = ev.target.closest('.doc-move-slot');
            if (moveSlotBtn && root.contains(moveSlotBtn)) {
                const docId      = moveSlotBtn.dataset.docId;
                const tr         = root.querySelector(`tr[data-slot-row="${docId}"]`);
                const srcPanel   = tr?.closest('.doc-cat-panel');
                const srcCatId   = srcPanel?.dataset.categoryPanel;
                const otherCats  = Array.from(root.querySelectorAll('.doc-cat-tab'))
                    .filter(t => t.dataset.categoryId !== srcCatId)
                    .map(t => ({ id: t.dataset.categoryId, title: t.textContent.trim() }));

                if (!otherCats.length) { showError('No other categories to move to.'); return; }

                const targetId = await showWorkspaceSelect({
                    title: 'Move checklist item',
                    message: 'Choose a category in this workspace to move this item to.',
                    label: 'Destination category',
                    options: otherCats.map(c => ({ value: c.id, label: c.title })),
                    confirmText: 'Move item',
                });
                if (!targetId) return;
                const target = otherCats.find(c => String(c.id) === String(targetId));
                if (!target) { showError('Invalid selection.'); return; }

                const r = await api(`${base}/document-slots/${docId}/move`, {
                    method: 'PATCH',
                    body: JSON.stringify({ document_category_id: parseInt(target.id, 10) }),
                });
                const j = await r.json();
                if (j.status) {
                    const destPanel = root.querySelector(`.doc-cat-panel[data-category-panel="${target.id}"]`);
                    if (tr && destPanel) {
                        if (srcPanel && srcPanel.dataset.previewDocId === String(docId)) {
                            clearCategoryPanelPreview(srcPanel);
                        }
                        destPanel.querySelector('tbody')?.appendChild(tr);
                        if (workspaceCategories) {
                            let movedDoc = null;
                            workspaceCategories.forEach(cat => {
                                const idx = (cat.documents || []).findIndex(d => String(d.id) === String(docId));
                                if (idx > -1) { movedDoc = cat.documents.splice(idx, 1)[0]; }
                            });
                            const destCat = workspaceCategories.find(c => String(c.id) === String(target.id));
                            if (destCat && movedDoc) destCat.documents = [...(destCat.documents || []), movedDoc];
                        }
                    } else { saveSession(); location.reload(); }
                } else alertValidationErrors(j) || showError(j.message || 'Failed');
                return;
            }
        });

        // ─── Bulk upload ───────────────────────────────────────────────────────

        const modal      = document.getElementById(prefix + '-bulk-modal');
        const bulkBtn    = document.getElementById(prefix + '-bulk-btn');
        const bulkFiles  = document.getElementById(prefix + '-bulk-files');
        const bulkMap    = document.getElementById(prefix + '-bulk-map');
        let   bulkCategoryId = null;

        bulkBtn?.addEventListener('click', () => {
            bulkCategoryId = activeCategoryId;
            if (!bulkCategoryId) { showError('Select a category tab first.'); return; }
            if (bulkFiles) bulkFiles.value = '';
            if (bulkMap)   bulkMap.innerHTML = '';
            modal?.classList.remove('hidden');
        });

        document.getElementById(prefix + '-bulk-cancel')?.addEventListener('click', () => {
            modal?.classList.add('hidden');
        });

        async function refreshBulkMap(files) {
            if (!bulkMap || !files.length) return;
            bulkMap.innerHTML = '';

            // Prefer workspace JSON state; fall back to DOM
            let emptyLabels  = [];
            let filledLabels = [];
            const catData = workspaceCategories?.find(c => String(c.id) === String(bulkCategoryId));
            if (catData) {
                emptyLabels  = (catData.documents || []).filter(d => !d.has_file).map(d => d.checklist_label).filter(Boolean);
                filledLabels = (catData.documents || []).filter(d => d.has_file).map(d => d.checklist_label).filter(Boolean);
            } else {
                root.querySelector(`[data-category-panel="${bulkCategoryId}"]`)?.querySelectorAll('tbody tr').forEach(tr => {
                    const label    = tr.querySelector('td.doc-col-checklist span.font-medium')?.textContent?.trim();
                    const hasNoFile = tr.querySelector('td.doc-col-file .doc-file-empty');
                    if (label) (hasNoFile ? emptyLabels : filledLabels).push(label);
                });
            }

            let matches = {};
            try {
                const payload = { category_id: bulkCategoryId, files: Array.from(files).map(f => ({ name: f.name })) };
                const r = await api(autoMatchUrl, { method: 'POST', body: JSON.stringify(payload) });
                const j = await r.json();
                if (!r.ok) {
                    alertValidationErrors(j) || showError(j.message || 'Could not match filenames to checklist rows.');
                } else {
                    matches = j.matches || {};
                }
            } catch (_) {
                showError('Could not match filenames to checklist rows. You can still map files manually.');
            }

            Array.from(files).forEach((file, i) => {
                const m          = matches[file.name];
                const matchLabel = m?.checklist ?? null;
                const isFilled   = matchLabel && filledLabels.includes(matchLabel);

                const row = document.createElement('div');
                row.className = 'flex flex-col gap-1 border-b border-gray-100 dark:border-gray-700 pb-2';
                row.innerHTML = `<span class="text-xs text-gray-600 dark:text-gray-400 truncate">${escHtml(file.name)}</span>`;

                const sel = document.createElement('select');
                sel.className       = 'w-full border border-gray-300 dark:border-gray-600 rounded-sm dark:bg-gray-800 dark:text-white text-xs';
                sel.dataset.fileIndex = String(i);

                const blank = document.createElement('option');
                blank.value = ''; blank.textContent = '— Select —';
                sel.appendChild(blank);

                emptyLabels.forEach(c => {
                    const o = document.createElement('option');
                    o.value = c; o.textContent = c;
                    if (matchLabel === c) o.selected = true;
                    sel.appendChild(o);
                });
                filledLabels.forEach(c => {
                    const o = document.createElement('option');
                    o.value = c; o.textContent = `${c} (has file)`;
                    if (matchLabel === c) o.selected = true;
                    sel.appendChild(o);
                });

                const neo = document.createElement('option');
                neo.value = '__NEW__'; neo.textContent = '+ New from filename';
                sel.appendChild(neo);

                row.appendChild(sel);

                // Per-file replace toggle — visible when a filled slot is chosen
                const replaceWrap = document.createElement('label');
                replaceWrap.className = `flex items-center gap-2 text-xs mt-1 ${isFilled ? '' : 'hidden'}`;
                replaceWrap.innerHTML = `<input type="checkbox" class="bulk-replace-toggle" data-file-index="${i}"> Replace existing file`;
                row.appendChild(replaceWrap);

                sel.addEventListener('change', () => {
                    replaceWrap.classList.toggle('hidden', !filledLabels.includes(sel.value));
                });

                bulkMap.appendChild(row);
            });
        }

        bulkFiles?.addEventListener('change', () => {
            if (!bulkFiles?.files?.length) {
                return;
            }
            const dt = new DataTransfer();
            Array.from(bulkFiles.files).forEach((file) => {
                dt.items.add(withSanitizedFileName(file));
            });
            bulkFiles.files = dt.files;
            refreshBulkMap(bulkFiles.files);
        });

        document.getElementById(prefix + '-bulk-go')?.addEventListener('click', async () => {
            const files = bulkFiles?.files;
            if (!files?.length) { showError('Choose files first.'); return; }

            for (const f of Array.from(files)) {
                if (fileExceedsLimit(f)) { alertFileTooLarge(); return; }
            }

            const autoCreate = document.getElementById(prefix + '-bulk-autocreate')?.checked ?? false;
            const formData   = new FormData();
            formData.append('_token', csrfToken());
            formData.append('category_id', bulkCategoryId);
            if (assetId) formData.append('asset_id', assetId);

            let mapOk = true;
            Array.from(files).forEach((file, i) => {
                formData.append('files[]', file);
                const sel     = bulkMap?.querySelector(`select[data-file-index="${i}"]`);
                const toggle  = bulkMap?.querySelector(`input.bulk-replace-toggle[data-file-index="${i}"]`);
                let type      = 'existing';
                let name      = sel?.value || '';
                const replace = toggle?.checked ?? false;

                if (name === '__NEW__' || (!name && autoCreate)) {
                    type = 'new';
                    const dot = file.name.lastIndexOf('.');
                    const basePart = dot > 0 ? file.name.slice(0, dot) : file.name;
                    name = sanitizeDisplayFileBase(basePart);
                }
                if (!name) { mapOk = false; return; }
                formData.append('mappings[]', JSON.stringify({ type, name, replace }));
            });

            if (!mapOk) { showError('Map all files to a checklist row, or enable auto-create.'); return; }

            const pw = document.getElementById(prefix + '-bulk-progress-wrap');
            const pb = document.getElementById(prefix + '-bulk-progress');
            pw?.classList.remove('hidden');
            if (pb) pb.style.width = '0%';

            const xhr = new XMLHttpRequest();
            xhr.open('POST', bulkUrl);
            xhr.setRequestHeader('X-CSRF-TOKEN', csrfToken());
            xhr.upload.addEventListener('progress', e => {
                if (e.lengthComputable && pb) pb.style.width = (e.loaded / e.total * 100) + '%';
            });
            xhr.onload = () => {
                pw?.classList.add('hidden');
                if (xhr.status === 419) { showError('Session expired. Refresh and try again.'); return; }
                if (xhr.status === 413) { showError('File is too large for the server upload limit.'); return; }
                const res = parseJson(xhr.responseText);
                if (!res) { showError('Upload failed.'); return; }
                if (xhr.status >= 400) {
                    alertValidationErrors(res) || showError(res.message || 'Upload failed.');
                    return;
                }

                modal?.classList.add('hidden');

                if (res.documents?.length) {
                    res.documents.forEach(doc => applyBulkUploadDocument(doc, bulkCategoryId));
                    if (res.errors?.length) {
                        showWorkspaceAlert({
                            title: 'Partial upload',
                            message: [res.message, 'Errors:', ...res.errors].filter(Boolean).join('\n'),
                        });
                    } else if (res.message) {
                        showSuccess(res.message);
                    }
                } else if (res.uploaded > 0) {
                    if (res.message) showSuccess(res.message);
                    saveSession();
                    location.reload();
                } else {
                    const parts = [res.message, ...(res.errors?.length ? ['Errors:\n' + res.errors.join('\n')] : [])];
                    showError(parts.filter(Boolean).join('\n\n') || 'Upload failed.');
                }
            };
            xhr.onerror = () => showError('Upload failed. Check your connection.');
            xhr.send(formData);
        });
    }

    // ─── Boot ─────────────────────────────────────────────────────────────────

    function boot() {
        document.querySelectorAll('.documents-workspace').forEach(initWorkspace);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
