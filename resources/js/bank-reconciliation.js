/**
 * Shared bank statement reconciliation panel (Xero-style suggestions + bulk accept).
 */
import { withSanitizedFileName } from './attachment-filename-sanitize.js';
import {
    apiFetch,
    parseJson,
    notifyFormFailure,
    notifyFormSuccess,
} from './workspace-panel.js';
import { scheduleForceActivateTomSelectsIn, refreshTomSelect, setSelectValue } from './tomselect-init.js';
import { showWorkspaceConfirm } from './workspace-dialog.js';

function bindUnmatchedLinesViewControls(importPanel, signal) {
    const section = importPanel.querySelector('[data-bank-import-unmatched-section]');
    if (!section || section.dataset.unmatchedFocus === '1') {
        return;
    }

    const body = section.querySelector('[data-bank-import-unmatched-body]');
    const minimizeBtn = section.querySelector('[data-bank-import-unmatched-minimize]');
    const maximizeBtn = section.querySelector('[data-bank-import-unmatched-maximize]');

    const setCollapsed = (collapsed) => {
        section.dataset.collapsed = collapsed ? '1' : '0';
        if (body) {
            body.classList.toggle('hidden', collapsed);
        }
        if (minimizeBtn) {
            minimizeBtn.textContent = collapsed ? 'Expand' : 'Minimize';
            minimizeBtn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        }
        if (collapsed && section.dataset.maximized === '1') {
            setMaximized(false);
        }
    };

    const setMaximized = (on) => {
        section.dataset.maximized = on ? '1' : '0';
        document.documentElement.classList.toggle('bank-import-unmatched-maximized-open', on);
        if (maximizeBtn) {
            maximizeBtn.textContent = on ? 'Restore' : 'Maximize';
        }
        if (!on) {
            setCollapsed(false);
        }
    };

    minimizeBtn?.addEventListener('click', () => {
        if (section.dataset.maximized === '1') {
            setMaximized(false);

            return;
        }

        setCollapsed(section.dataset.collapsed !== '1');
    }, { signal });

    maximizeBtn?.addEventListener('click', () => {
        if (section.dataset.collapsed === '1') {
            setCollapsed(false);
        }
        setMaximized(section.dataset.maximized !== '1');
    }, { signal });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && section.dataset.maximized === '1') {
            setMaximized(false);
        }
    }, { signal });
}

function bindUnmatchedLinesSearch(importPanel, signal) {
    const searchInput = importPanel.querySelector('[data-bank-import-unmatched-search]');
    if (!searchInput) {
        return;
    }

    const emptyInline = importPanel.querySelector('[data-bank-import-unmatched-search-empty]');
    const emptyInList = importPanel.querySelector('[data-bank-import-unmatched-search-empty-list]');
    const dateFromInput = importPanel.querySelector('[data-bank-import-unmatched-date-from]');
    const dateToInput = importPanel.querySelector('[data-bank-import-unmatched-date-to]');
    const amountInput = importPanel.querySelector('[data-bank-import-unmatched-amount]');
    const directionInput = importPanel.querySelector('[data-bank-import-unmatched-direction]');
    const clearBtn = importPanel.querySelector('[data-bank-import-unmatched-filter-clear]');

    const applyUnmatchedSearch = () => {
        const query = searchInput.value.trim().toLowerCase();
        const dateFrom = dateFromInput?.value || '';
        const dateTo = dateToInput?.value || '';
        const amountFilter = amountInput?.value !== '' && amountInput?.value != null
            ? Math.abs(Number(amountInput.value))
            : null;
        const direction = directionInput?.value || '';
        let visibleCount = 0;
        const filtersActive = query !== '' || dateFrom !== '' || dateTo !== '' || amountFilter !== null || direction !== '';

        importPanel.querySelectorAll('[data-bank-import-entry]').forEach((entryEl) => {
            const haystack = (entryEl.dataset.entrySearch || '').toLowerCase();
            const entryDate = entryEl.dataset.entryDate || '';
            const entryAmount = Number(entryEl.dataset.entryAmount || 0);
            const matchesQuery = query === '' || haystack.includes(query);
            const matchesFrom = dateFrom === '' || (entryDate !== '' && entryDate >= dateFrom);
            const matchesTo = dateTo === '' || (entryDate !== '' && entryDate <= dateTo);
            const matchesAmount = amountFilter === null || Math.abs(Math.abs(entryAmount) - amountFilter) < 0.005;
            const matchesDirection = direction === ''
                || (direction === 'in' && entryAmount > 0)
                || (direction === 'out' && entryAmount < 0);
            const matches = matchesQuery && matchesFrom && matchesTo && matchesAmount && matchesDirection;
            entryEl.classList.toggle('hidden', !matches);
            if (matches) {
                visibleCount += 1;
            }
        });

        const showEmpty = filtersActive && visibleCount === 0;
        emptyInline?.classList.toggle('hidden', !showEmpty);
        emptyInList?.classList.toggle('hidden', !showEmpty);
    };

    searchInput.addEventListener('input', applyUnmatchedSearch, { signal });
    searchInput.addEventListener('search', applyUnmatchedSearch, { signal });
    dateFromInput?.addEventListener('change', applyUnmatchedSearch, { signal });
    dateToInput?.addEventListener('change', applyUnmatchedSearch, { signal });
    amountInput?.addEventListener('input', applyUnmatchedSearch, { signal });
    directionInput?.addEventListener('change', applyUnmatchedSearch, { signal });
    clearBtn?.addEventListener('click', () => {
        searchInput.value = '';
        if (dateFromInput) {
            dateFromInput.value = '';
        }
        if (dateToInput) {
            dateToInput.value = '';
        }
        if (amountInput) {
            amountInput.value = '';
        }
        if (directionInput) {
            directionInput.value = '';
        }
        applyUnmatchedSearch();
    }, { signal });
}

function bindCashCodingSpreadsheet(importPanel, signal) {
    const grid = importPanel.querySelector('[data-cash-coding-grid]');
    if (!grid) {
        return;
    }

    const rowsHost = grid.querySelector('[data-cash-coding-rows]');
    const sortSelect = grid.querySelector('[data-cash-coding-sort]');
    const bulkAccount = grid.querySelector('[data-cash-coding-bulk-account]');
    const bulkApply = grid.querySelector('[data-cash-coding-bulk-apply]');

    const sortRows = () => {
        if (!rowsHost || !sortSelect) {
            return;
        }

        const rows = Array.from(rowsHost.querySelectorAll('[data-cash-coding-row]'));
        const key = sortSelect.value;
        rows.sort((a, b) => {
            if (key === 'description') {
                return (a.dataset.entryDescription || '').localeCompare(b.dataset.entryDescription || '');
            }
            if (key === 'amount') {
                return Math.abs(Number(a.dataset.entryAmount || 0)) - Math.abs(Number(b.dataset.entryAmount || 0));
            }

            return (a.dataset.entryDate || '').localeCompare(b.dataset.entryDate || '');
        });
        rows.forEach((row) => rowsHost.appendChild(row));
    };

    sortSelect?.addEventListener('change', sortRows, { signal });
    bulkApply?.addEventListener('click', () => {
        const accountId = bulkAccount?.value || '';
        if (!accountId) {
            return;
        }

        grid.querySelectorAll('[data-cash-coding-row]').forEach((entryEl) => {
            if (entryEl.classList.contains('hidden')) {
                return;
            }
            const checkbox = entryEl.querySelector('[data-bank-import-select]');
            if (!checkbox?.checked) {
                return;
            }
            const select = entryEl.querySelector('[data-bank-import-chart-account]');
            if (!select) {
                return;
            }
            select.value = accountId;
            select.dispatchEvent(new Event('change', { bubbles: true }));
            if (select.tomselect) {
                select.tomselect.setValue(accountId, true);
            }
        });
    }, { signal });
}

function bindStatementLineNotes(panel, importPanel, signal) {
    const template = panel.dataset.bankImportNoteUrlTemplate;
    if (!template) {
        return;
    }

    const entityInput = importPanel.querySelector('[data-bank-import-entity]');

    const saveNote = async (entryEl) => {
        const entryId = entryEl.dataset.entryId;
        const businessEntityId = entityInput?.value || '';
        if (!entryId || !businessEntityId) {
            return;
        }

        const url = template.replace('ENTRY_ID', entryId);
        try {
            await apiFetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({
                    business_entity_id: Number(businessEntityId),
                    notes: entryEl.querySelector('[data-bank-import-note]')?.value || null,
                    discuss_with_accountant: Boolean(entryEl.querySelector('[data-bank-import-discuss]')?.checked),
                }),
            });
        } catch (error) {
            // Keep the typed note; the next refresh will retry from the saved value.
        }
    };

    const saveNoteFromEvent = (event) => {
        const field = event.target.closest('[data-bank-import-note], [data-bank-import-discuss]');
        if (!field || !importPanel.contains(field)) {
            return;
        }
        const entryEl = field.closest('[data-bank-import-entry]');
        if (entryEl) {
            saveNote(entryEl);
        }
    };

    importPanel.addEventListener('change', saveNoteFromEvent, { signal });
    importPanel.addEventListener('focusout', saveNoteFromEvent, { signal });
}

function renderStatementLineAttachments(entryEl, attachments) {
    const list = entryEl.querySelector('[data-bank-import-attach-list]');
    const count = entryEl.querySelector('[data-bank-import-attach-count]');
    const files = Array.isArray(attachments) ? attachments : [];
    if (count) {
        count.textContent = String(files.length);
    }
    if (!list) {
        return;
    }

    list.innerHTML = files.map((file) => {
        const name = String(file.name || 'Attachment');
        const url = file.url ? String(file.url) : '';
        const link = url
            ? `<a href="${url.replace(/"/g, '&quot;')}" target="_blank" rel="noopener" class="truncate text-indigo-600 hover:underline">${name.replace(/</g, '&lt;')}</a>`
            : `<span class="truncate text-gray-700 dark:text-gray-200">${name.replace(/</g, '&lt;')}</span>`;

        return `<div class="flex items-center justify-between gap-2 text-xs" data-bank-import-attach-item data-document-id="${Number(file.id)}">${link}<button type="button" class="shrink-0 text-rose-600 hover:underline" data-bank-import-attach-remove>Remove</button></div>`;
    }).join('');
}

function bindStatementLineAttachments(panel, importPanel, signal) {
    const attachTemplate = panel.dataset.bankImportAttachUrlTemplate;
    const removeTemplate = panel.dataset.bankImportAttachRemoveUrlTemplate;
    if (!attachTemplate || !removeTemplate) {
        return;
    }

    const entityInput = importPanel.querySelector('[data-bank-import-entity]');

    importPanel.addEventListener('change', async (event) => {
        const input = event.target.closest('[data-bank-import-attach-input]');
        if (!input || !importPanel.contains(input)) {
            return;
        }

        const entryEl = input.closest('[data-bank-import-entry]');
        const entryId = entryEl?.dataset.entryId;
        const businessEntityId = entityInput?.value || '';
        const files = Array.from(input.files || []);
        input.value = '';
        if (!entryEl || !entryId || files.length === 0) {
            return;
        }
        if (!businessEntityId) {
            notifyFormFailure(null, { message: 'Choose the booking entity before attaching a file.' }, { title: 'Attach failed' });
            return;
        }

        const formData = new FormData();
        formData.append('business_entity_id', businessEntityId);
        files.forEach((file) => formData.append('attachments[]', withSanitizedFileName(file)));

        try {
            const response = await apiFetch(attachTemplate.replace('ENTRY_ID', entryId), {
                method: 'POST',
                body: formData,
            });
            const payload = parseJson(await response.text());
            if (!response.ok || !payload?.success) {
                notifyFormFailure(null, payload ?? { message: 'Could not attach the file.' }, { title: 'Attach failed' });
                return;
            }
            renderStatementLineAttachments(entryEl, payload.attachments || []);
        } catch (error) {
            notifyFormFailure(null, { message: 'Could not attach the file.' }, { title: 'Attach failed' });
        }
    }, { signal });

    importPanel.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-bank-import-attach-remove]');
        if (!button || !importPanel.contains(button)) {
            return;
        }

        const entryEl = button.closest('[data-bank-import-entry]');
        const item = button.closest('[data-bank-import-attach-item]');
        const entryId = entryEl?.dataset.entryId;
        const documentId = item?.dataset.documentId;
        const businessEntityId = entityInput?.value || '';
        if (!entryEl || !entryId || !documentId || !businessEntityId) {
            return;
        }

        try {
            const response = await apiFetch(removeTemplate.replace('ENTRY_ID', entryId), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({
                    business_entity_id: Number(businessEntityId),
                    document_id: Number(documentId),
                }),
            });
            const payload = parseJson(await response.text());
            if (!response.ok || !payload?.success) {
                notifyFormFailure(null, payload ?? { message: 'Could not remove the file.' }, { title: 'Remove failed' });
                return;
            }
            renderStatementLineAttachments(entryEl, payload.attachments || []);
        } catch (error) {
            notifyFormFailure(null, { message: 'Could not remove the file.' }, { title: 'Remove failed' });
        }
    }, { signal });
}

function unmatchedEntryIsVisible(entryEl) {
    return !entryEl.classList.contains('hidden');
}

export function bindReconciliationPanel(panel, signal, refreshTransactionsPanel) {
    const importPanel = panel.querySelector('[data-bank-import-panel]');
    if (!importPanel) {
        return;
    }

    bindUnmatchedLinesViewControls(importPanel, signal);
    bindUnmatchedLinesSearch(importPanel, signal);
    bindCashCodingSpreadsheet(importPanel, signal);
    bindStatementLineNotes(panel, importPanel, signal);
    bindStatementLineAttachments(panel, importPanel, signal);

    const uploadForm = importPanel.querySelector('[data-bank-import-upload-form]');
    const acceptBtn = importPanel.querySelector('[data-bank-import-accept-selected]');
    const removeSelectedBtn = importPanel.querySelector('[data-bank-import-remove-selected]');
    const clearUnmatchedBtn = importPanel.querySelector('[data-bank-import-clear-unmatched]');
    const clearMatchedBtn = importPanel.querySelector('[data-bank-import-clear-matched]');
    const errorBox = importPanel.querySelector('[data-bank-import-errors]');
    const mappingPreview = importPanel.querySelector('[data-bank-import-mapping-preview]');
    const sourceColumnsEl = importPanel.querySelector('[data-bank-import-source-columns]');
    const previewThead = importPanel.querySelector('[data-bank-import-preview-thead]');
    const previewTbody = importPanel.querySelector('[data-bank-import-preview-tbody]');
    const previewMeta = importPanel.querySelector('[data-bank-import-preview-meta]');
    const pickHint = importPanel.querySelector('[data-bank-import-pick-hint]');
    const mappingReadyHint = importPanel.querySelector('[data-bank-import-mapping-ready-hint]');
    const confirmMappingBtn = importPanel.querySelector('[data-bank-import-confirm-mapping]');
    const cancelPreviewBtn = importPanel.querySelector('[data-bank-import-cancel-preview]');
    const automapBanner = importPanel.querySelector('[data-bank-import-automap-banner]');

    let importPreviewToken = null;
    let importPreviewHeaders = [];
    let importPreviewRows = [];
    let selectedSourceColumn = null;

    const MAPPING_FIELDS = ['date', 'description', 'amount', 'debit', 'credit', 'payee', 'reference', 'balance'];
    const PRIMARY_FIELDS = ['date', 'description', 'amount'];
    const FIELD_LABELS = {
        date: 'Date',
        description: 'Description',
        amount: 'Amount',
        debit: 'Debit',
        credit: 'Credit',
        payee: 'Payee',
        reference: 'Reference',
        balance: 'Balance',
    };

    function showImportError(message) {
        if (!errorBox) {
            return;
        }
        errorBox.textContent = message;
        errorBox.classList.remove('hidden');
    }

    function clearImportError() {
        if (!errorBox) {
            return;
        }
        errorBox.textContent = '';
        errorBox.classList.add('hidden');
    }

    function getImportEntityId() {
        const entityField = importPanel.querySelector('[data-bank-import-entity]');
        return (entityField?.value || '').trim();
    }

    function selectedUnmatchedEntryIds() {
        return Array.from(importPanel.querySelectorAll('[data-bank-import-entry]'))
            .filter((entryEl) => entryEl.querySelector('[data-bank-import-select]')?.checked)
            .map((entryEl) => Number(entryEl.dataset.entryId))
            .filter((id) => Number.isInteger(id) && id > 0);
    }

    async function clearStatementEntries({ matchStatus, scope, entryIds = [] }) {
        clearImportError();

        const clearUrl = panel.dataset.bankImportClearEntriesUrl;
        if (!clearUrl) {
            return;
        }

        const entityId = getImportEntityId();
        if (!entityId) {
            showImportError('Select a booking entity before removing statement lines.');
            return;
        }

        const confirmMessage = matchStatus === 'matched'
            ? 'Remove all matched statement lines for this entity? Booked transactions stay; they become unmatched.'
            : (scope === 'all'
                ? 'Remove all unmatched statement lines on this account? Booked transactions are not deleted.'
                : `Remove ${entryIds.length} selected unmatched statement line(s)? Booked transactions are not deleted.`);

        const ok = await showWorkspaceConfirm({
            title: matchStatus === 'matched' ? 'Remove matched lines?' : 'Remove unmatched lines?',
            message: confirmMessage,
            confirmText: 'Remove',
            cancelText: 'Cancel',
            variant: 'danger',
        });
        if (!ok) {
            return;
        }

        const response = await apiFetch(clearUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            body: JSON.stringify({
                business_entity_id: Number(entityId),
                match_status: matchStatus,
                scope,
                entry_ids: entryIds,
            }),
        });
        const payload = parseJson(await response.text());

        if (!response.ok || !payload?.success) {
            const message = payload?.message || 'Could not remove statement lines.';
            showImportError(message);
            notifyFormFailure(null, payload, { title: 'Remove failed' });
            return;
        }

        notifyFormSuccess(payload.message || 'Statement lines removed.', 'Bank entries cleared');
        await refreshTransactionsPanel();
    }

    function populateCandidateSelects(candidates) {
        importPanel.querySelectorAll('[data-bank-import-transaction]').forEach((select) => {
            select._findMatchSnapshot = null;
            const keep = select.value;
            select.innerHTML = '';
            const empty = document.createElement('option');
            empty.value = '';
            empty.textContent = '— None —';
            select.appendChild(empty);

            candidates.forEach((candidate) => {
                const option = document.createElement('option');
                option.value = String(candidate.id);
                option.dataset.amount = String(candidate.amount ?? '');
                option.dataset.date = String(candidate.date ?? '');
                const dateLabel = candidate.date
                    ? candidate.date.split('-').reverse().join('/')
                    : '—';
                const amountLabel = Number(candidate.amount || 0).toFixed(2);
                const desc = String(candidate.description || 'No description').slice(0, 40);
                const entity = candidate.entity_name ? ` (${candidate.entity_name})` : '';
                option.textContent = `${dateLabel} · $${amountLabel} · ${desc}${entity}`;
                select.appendChild(option);
            });

            if (keep && candidates.some((candidate) => String(candidate.id) === String(keep))) {
                select.value = String(keep);
            }

            refreshTomSelect(select);
        });
    }

    let invoiceCandidateCache = [];

    function money(value) {
        return Number(value || 0).toFixed(2);
    }

    function parseSuggestedAllocations(entryEl) {
        const raw = entryEl.querySelector('[data-bank-import-suggested-allocations]')?.value || '[]';
        try {
            const parsed = JSON.parse(raw);
            return Array.isArray(parsed) ? parsed : [];
        } catch {
            return [];
        }
    }

    function invoicePoolKey(invoice) {
        if (invoice?.lease_id) {
            return `lease:${invoice.lease_id}`;
        }
        const name = String(invoice?.customer_name || '').trim().toLowerCase();
        return `name:${name}`;
    }

    function selectedInvoiceIds(select) {
        if (!select) {
            return [];
        }

        if (select.tomselect) {
            const raw = select.tomselect.getValue();
            const values = Array.isArray(raw) ? raw : (raw ? [raw] : []);

            return values.map(String).filter((value) => value !== '');
        }

        return Array.from(select.selectedOptions || [])
            .map((opt) => opt.value)
            .filter((value) => value !== '');
    }

    function setInvoiceSelection(select, ids) {
        if (!select) {
            return;
        }

        const values = (ids || []).map(String).filter((value) => value !== '');
        setSelectValue(select, values.length ? values : '');
    }

    function waterfillAmounts(credit, invoices) {
        const ordered = [...invoices].sort((a, b) => {
            const dueA = a.due_date || '9999-12-31';
            const dueB = b.due_date || '9999-12-31';
            if (dueA !== dueB) {
                return dueA.localeCompare(dueB);
            }
            const issueA = a.issue_date || '9999-12-31';
            const issueB = b.issue_date || '9999-12-31';
            if (issueA !== issueB) {
                return issueA.localeCompare(issueB);
            }
            return Number(a.id) - Number(b.id);
        });

        let remainingCredit = Math.round(Number(credit) * 100) / 100;
        const allocations = [];
        ordered.forEach((invoice) => {
            if (remainingCredit <= 0.01) {
                return;
            }
            const remaining = Math.round(Number(invoice.amount_due || invoice.remaining || 0) * 100) / 100;
            if (remaining <= 0.01) {
                return;
            }
            const apply = Math.round(Math.min(remaining, remainingCredit) * 100) / 100;
            if (apply <= 0) {
                return;
            }
            allocations.push({ invoice_id: Number(invoice.id), amount: apply });
            remainingCredit = Math.round((remainingCredit - apply) * 100) / 100;
        });

        return { allocations, leftover: Math.max(0, remainingCredit) };
    }

    function invoiceMetaFromOption(option) {
        return {
            id: Number(option.value),
            invoice_number: String(option.textContent || '').split('·')[0].trim() || (`#${option.value}`),
            amount_due: Number(option.dataset.amountDue || option.dataset.amount || 0),
            issue_date: option.dataset.date || '',
            due_date: option.dataset.dueDate || '',
            lease_id: option.dataset.leaseId ? Number(option.dataset.leaseId) : null,
            customer_name: option.dataset.customerName || '',
        };
    }

    function renderInvoiceSplit(entryEl, preferredAmounts = null) {
        const split = entryEl.querySelector('[data-bank-import-invoice-split]');
        const rowsEl = entryEl.querySelector('[data-bank-import-invoice-split-rows]');
        const footer = entryEl.querySelector('[data-bank-import-invoice-split-footer]');
        const errorEl = entryEl.querySelector('[data-bank-import-invoice-split-error]');
        const invoiceSelect = entryEl.querySelector('[data-bank-import-invoice]');
        if (!split || !rowsEl || !invoiceSelect) {
            return;
        }

        const credit = Math.abs(Number(entryEl.dataset.entryAmount || 0));
        const selectedIds = selectedInvoiceIds(invoiceSelect);
        if (!selectedIds.length) {
            split.classList.add('hidden');
            rowsEl.innerHTML = '';
            if (footer) {
                footer.textContent = `Allocated $0.00 / credit $${money(credit)}`;
            }
            if (errorEl) {
                errorEl.textContent = '';
                errorEl.classList.add('hidden');
            }
            return;
        }

        const invoices = selectedIds
            .map((id) => Array.from(invoiceSelect.options).find((opt) => opt.value === String(id)))
            .filter(Boolean)
            .map((opt) => invoiceMetaFromOption(opt));

        const amountById = new Map();
        if (preferredAmounts && typeof preferredAmounts === 'object') {
            Object.entries(preferredAmounts).forEach(([id, amount]) => {
                amountById.set(String(id), Number(amount));
            });
        } else {
            rowsEl.querySelectorAll('[data-bank-import-invoice-split-amount]').forEach((input) => {
                amountById.set(String(input.dataset.invoiceId), Number(input.value || 0));
            });
        }

        const needsWaterfill = preferredAmounts === true
            || selectedIds.some((id) => !amountById.has(String(id)));
        if (needsWaterfill || preferredAmounts === true) {
            const proposal = waterfillAmounts(credit, invoices);
            proposal.allocations.forEach((row) => {
                amountById.set(String(row.invoice_id), row.amount);
            });
            selectedIds.forEach((id) => {
                if (!amountById.has(String(id))) {
                    amountById.set(String(id), 0);
                }
            });
        }

        rowsEl.innerHTML = '';
        invoices.forEach((invoice) => {
            const row = document.createElement('div');
            row.className = 'grid grid-cols-[1fr_auto_auto] items-center gap-2 text-xs';
            const label = document.createElement('div');
            label.className = 'min-w-0 truncate text-gray-700 dark:text-gray-300';
            label.textContent = `${invoice.invoice_number} · rem $${money(invoice.amount_due)}`;
            const amountInput = document.createElement('input');
            amountInput.type = 'number';
            amountInput.step = '0.01';
            amountInput.min = '0.01';
            amountInput.className = 'w-24 rounded-md border-gray-300 text-xs shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100';
            amountInput.dataset.bankImportInvoiceSplitAmount = '';
            amountInput.dataset.invoiceId = String(invoice.id);
            amountInput.dataset.remaining = String(invoice.amount_due);
            amountInput.value = money(amountById.get(String(invoice.id)) ?? 0);
            amountInput.addEventListener('input', () => updateInvoiceSplitFooter(entryEl));
            const rem = document.createElement('div');
            rem.className = 'tabular-nums text-[11px] text-gray-500 dark:text-gray-400';
            rem.textContent = `≤ $${money(invoice.amount_due)}`;
            row.appendChild(label);
            row.appendChild(amountInput);
            row.appendChild(rem);
            rowsEl.appendChild(row);
        });

        split.classList.remove('hidden');
        updateInvoiceSplitFooter(entryEl);
    }

    function collectSplitAllocations(entryEl) {
        const rows = entryEl.querySelectorAll('[data-bank-import-invoice-split-amount]');
        return Array.from(rows).map((input) => ({
            invoice_id: Number(input.dataset.invoiceId),
            amount: Math.round(Number(input.value || 0) * 100) / 100,
        })).filter((row) => row.invoice_id > 0 && row.amount > 0);
    }

    function updateInvoiceSplitFooter(entryEl) {
        const credit = Math.abs(Number(entryEl.dataset.entryAmount || 0));
        const allocations = collectSplitAllocations(entryEl);
        const allocated = Math.round(allocations.reduce((sum, row) => sum + row.amount, 0) * 100) / 100;
        const footer = entryEl.querySelector('[data-bank-import-invoice-split-footer]');
        const errorEl = entryEl.querySelector('[data-bank-import-invoice-split-error]');
        if (footer) {
            footer.textContent = `Allocated $${money(allocated)} / credit $${money(credit)}`;
        }

        let error = '';
        if (allocations.length === 0) {
            error = 'Select invoices and amounts';
        } else if (Math.abs(allocated - credit) > 0.01) {
            error = 'Must equal credit';
        } else {
            for (const input of entryEl.querySelectorAll('[data-bank-import-invoice-split-amount]')) {
                const amount = Number(input.value || 0);
                const remaining = Number(input.dataset.remaining || 0);
                if (amount <= 0) {
                    error = 'Each amount must be > 0';
                    break;
                }
                if (amount - remaining > 0.01) {
                    error = 'Amount exceeds remaining';
                    break;
                }
            }
        }

        if (errorEl) {
            errorEl.textContent = error;
            errorEl.classList.toggle('hidden', !error);
        }
        return !error;
    }

    function filterInvoiceSelectToPool(select, selectedIds) {
        if (!select) {
            return;
        }

        if (!invoiceCandidateCache.length) {
            seedInvoiceCandidateCacheFromDom();
        }

        if (!invoiceCandidateCache.length) {
            return;
        }

        const keep = selectedIds.map(String);
        let poolKey = null;
        if (keep.length > 0) {
            const anchor = invoiceCandidateCache.find((invoice) => String(invoice.id) === keep[0]);
            poolKey = anchor ? invoicePoolKey(anchor) : null;
        }

        const previous = keep.slice();
        const findMatchQuery = select.closest('[data-bank-import-entry]')
            ?.querySelector('[data-bank-import-find-match]')?.value || '';
        select.innerHTML = '';
        invoiceCandidateCache.forEach((invoice) => {
            const isSelected = previous.includes(String(invoice.id));
            if (poolKey && invoicePoolKey(invoice) !== poolKey && !isSelected) {
                return;
            }
            if (!isSelected && !findMatchQueryMatches([
                invoice.invoice_number,
                invoice.customer_name,
                money(invoice.amount_due ?? invoice.total_amount ?? 0),
                invoice.issue_date ? String(invoice.issue_date).split('-').reverse().join('/') : '',
            ].filter(Boolean).join(' '), findMatchQuery)) {
                return;
            }
            const option = document.createElement('option');
            option.value = String(invoice.id);
            option.dataset.amount = String(invoice.amount_due ?? invoice.total_amount ?? '');
            option.dataset.amountDue = String(invoice.amount_due ?? invoice.total_amount ?? '');
            option.dataset.total = String(invoice.total_amount ?? '');
            option.dataset.date = String(invoice.issue_date ?? '');
            option.dataset.dueDate = String(invoice.due_date ?? '');
            option.dataset.leaseId = invoice.lease_id ? String(invoice.lease_id) : '';
            option.dataset.customerName = String(invoice.customer_name || '');
            const dateLabel = invoice.issue_date
                ? String(invoice.issue_date).split('-').reverse().join('/')
                : '—';
            const amountLabel = money(invoice.amount_due ?? invoice.total_amount ?? 0);
            const customer = String(invoice.customer_name || 'No customer').slice(0, 30);
            option.textContent = `${invoice.invoice_number || (`#${invoice.id}`)} · due $${amountLabel} · ${customer} · ${dateLabel}`;
            if (previous.includes(String(invoice.id))) {
                option.selected = true;
            }
            select.appendChild(option);
        });
        setInvoiceSelection(select, previous);
        refreshTomSelect(select);
    }

    function populateInvoiceSelects(invoices) {
        invoiceCandidateCache = Array.isArray(invoices) ? invoices : [];

        importPanel.querySelectorAll('[data-bank-import-invoice]').forEach((select) => {
            const keep = selectedInvoiceIds(select);
            select.innerHTML = '';

            invoiceCandidateCache.forEach((invoice) => {
                const option = document.createElement('option');
                option.value = String(invoice.id);
                option.dataset.amount = String(invoice.amount_due ?? invoice.total_amount ?? '');
                option.dataset.amountDue = String(invoice.amount_due ?? invoice.total_amount ?? '');
                option.dataset.total = String(invoice.total_amount ?? '');
                option.dataset.date = String(invoice.issue_date ?? '');
                option.dataset.dueDate = String(invoice.due_date ?? '');
                option.dataset.leaseId = invoice.lease_id ? String(invoice.lease_id) : '';
                option.dataset.customerName = String(invoice.customer_name || '');
                const dateLabel = invoice.issue_date
                    ? String(invoice.issue_date).split('-').reverse().join('/')
                    : '—';
                const amountLabel = money(invoice.amount_due ?? invoice.total_amount ?? 0);
                const customer = String(invoice.customer_name || 'No customer').slice(0, 30);
                option.textContent = `${invoice.invoice_number || (`#${invoice.id}`)} · due $${amountLabel} · ${customer} · ${dateLabel}`;
                select.appendChild(option);
            });

            if (keep.length) {
                setInvoiceSelection(select, keep);
                filterInvoiceSelectToPool(select, keep);
            } else {
                setInvoiceSelection(select, []);
                refreshTomSelect(select);
            }

            const entryEl = select.closest('[data-bank-import-entry]');
            if (entryEl) {
                renderInvoiceSplit(entryEl);
            }
        });
    }

    function populateCreateTypeSelects(groups) {
        if (!groups || typeof groups !== 'object') {
            return;
        }

        importPanel.querySelectorAll('[data-bank-import-create-type]').forEach((select) => {
            const keep = select.value;
            select.innerHTML = '';
            const empty = document.createElement('option');
            empty.value = '';
            empty.textContent = '— None —';
            select.appendChild(empty);

            Object.entries(groups).forEach(([groupLabel, types]) => {
                const optgroup = document.createElement('optgroup');
                optgroup.label = groupLabel;
                Object.entries(types || {}).forEach(([key, label]) => {
                    const option = document.createElement('option');
                    option.value = key;
                    option.textContent = label;
                    optgroup.appendChild(option);
                });
                select.appendChild(optgroup);
            });

            if (keep) {
                select.value = keep;
            }

            refreshTomSelect(select);
        });
    }

    function applySuggestionDefaults(entries) {
        if (!Array.isArray(entries)) {
            return;
        }

        const byId = new Map(entries.map((entry) => [String(entry.id), entry]));

        importPanel.querySelectorAll('[data-bank-import-entry]').forEach((entryEl) => {
            const entry = byId.get(String(entryEl.dataset.entryId || ''));
            if (!entry?.suggestion) {
                return;
            }

            const suggestion = entry.suggestion;
            const confidence = suggestion.confidence || 'low';
            const action = suggestion.action || 'none';
            const hasSuggestion = ['high', 'medium'].includes(confidence) && action !== 'none';

            entryEl.dataset.hasSuggestion = hasSuggestion ? '1' : '0';
            const checkbox = entryEl.querySelector('[data-bank-import-select]');
            if (checkbox) {
                checkbox.checked = hasSuggestion;
            }
            const okBtn = entryEl.querySelector('[data-bank-import-ok]');
            if (okBtn) {
                okBtn.classList.toggle('hidden', !hasSuggestion);
            }
            renderAlternateChips(entryEl, Array.isArray(suggestion.alternates) ? suggestion.alternates : []);

            const actionInput = entryEl.querySelector('[data-bank-import-suggested-action]');
            const txInput = entryEl.querySelector('[data-bank-import-suggested-transaction]');
            const invoiceInput = entryEl.querySelector('[data-bank-import-suggested-invoice]');
            const allocationsInput = entryEl.querySelector('[data-bank-import-suggested-allocations]');
            const typeInput = entryEl.querySelector('[data-bank-import-suggested-type]');
            const chartInput = entryEl.querySelector('[data-bank-import-suggested-chart-account]');
            const assetInput = entryEl.querySelector('[data-bank-import-suggested-asset]');
            if (actionInput) actionInput.value = action;
            if (txInput) txInput.value = suggestion.transaction_id ? String(suggestion.transaction_id) : '';
            if (invoiceInput) invoiceInput.value = suggestion.invoice_id ? String(suggestion.invoice_id) : '';
            if (allocationsInput) {
                allocationsInput.value = JSON.stringify(Array.isArray(suggestion.allocations) ? suggestion.allocations : []);
            }
            const alternatesInput = entryEl.querySelector('[data-bank-import-suggested-alternates]');
            if (alternatesInput) {
                alternatesInput.value = JSON.stringify(Array.isArray(suggestion.alternates) ? suggestion.alternates : []);
            }
            if (typeInput) typeInput.value = suggestion.transaction_type || '';
            if (chartInput) chartInput.value = suggestion.chart_account_id ? String(suggestion.chart_account_id) : '';
            if (assetInput) assetInput.value = suggestion.asset_id ? String(suggestion.asset_id) : '';

            const label = entryEl.querySelector('[data-bank-import-suggestion-label]');
            if (label && hasSuggestion && action === 'match_invoice') {
                const allocCount = Array.isArray(suggestion.allocations) ? suggestion.allocations.length : 0;
                label.textContent = allocCount > 1
                    ? `Match · ${allocCount} invoices`
                    : `Match · Invoice · ${suggestion.invoice_number || (`#${suggestion.invoice_id}`)}`;
            }

            const txSelect = entryEl.querySelector('[data-bank-import-transaction]');
            const invoiceSelect = entryEl.querySelector('[data-bank-import-invoice]');
            const typeSelect = entryEl.querySelector('[data-bank-import-create-type]');
            const chartSelect = entryEl.querySelector('[data-bank-import-chart-account]');
            if (txSelect) {
                txSelect.value = suggestion.transaction_id ? String(suggestion.transaction_id) : '';
            }
            if (chartSelect) {
                chartSelect.value = suggestion.chart_account_id ? String(suggestion.chart_account_id) : '';
            }
            if (invoiceSelect) {
                const allocationIds = Array.isArray(suggestion.allocations) && suggestion.allocations.length
                    ? suggestion.allocations.map((row) => String(row.invoice_id))
                    : (suggestion.invoice_id ? [String(suggestion.invoice_id)] : []);
                if (allocationIds.length) {
                    filterInvoiceSelectToPool(invoiceSelect, allocationIds);
                    setInvoiceSelection(invoiceSelect, allocationIds);
                } else {
                    setInvoiceSelection(invoiceSelect, []);
                    refreshTomSelect(invoiceSelect);
                }
                const preferred = {};
                (suggestion.allocations || []).forEach((row) => {
                    preferred[String(row.invoice_id)] = row.amount;
                });
                renderInvoiceSplit(entryEl, Object.keys(preferred).length ? preferred : true);
            }
            if (typeSelect) {
                typeSelect.value = (action === 'create_transaction' && suggestion.transaction_type)
                    ? suggestion.transaction_type
                    : '';
            }
            [txSelect, typeSelect, chartSelect].forEach((select) => {
                if (select) {
                    refreshTomSelect(select);
                }
            });
            updateChartTypePreview(entryEl);
        });
    }

    async function reloadCandidatesForEntity() {
        const unmatchedUrl = panel.dataset.bankImportUnmatchedUrl;
        if (!unmatchedUrl) {
            return;
        }

        try {
            const url = new URL(unmatchedUrl, window.location.origin);
            const entityId = getImportEntityId();
            if (entityId) {
                url.searchParams.set('business_entity_id', entityId);
            }

            const response = await apiFetch(`${url.pathname}${url.search}`);
            const payload = parseJson(await response.text());
            if (!response.ok || !payload?.success) {
                return;
            }

            populateCandidateSelects(Array.isArray(payload.candidates) ? payload.candidates : []);
            populateInvoiceSelects(Array.isArray(payload.invoice_candidates) ? payload.invoice_candidates : []);
            populateCreateTypeSelects(payload.transaction_types || null);
            populateChartAccountSelects(Array.isArray(payload.chart_accounts) ? payload.chart_accounts : []);
            applySuggestionDefaults(Array.isArray(payload.entries) ? payload.entries : []);

            const countEl = importPanel.querySelector('[data-bank-import-unmatched-count]');
            if (countEl && Array.isArray(payload.entries)) {
                const count = payload.entries.length;
                const suffix = importPanel.dataset.loanActivity === '1' ? 'to apply' : 'unmatched';
                countEl.textContent = `${count} ${suffix}`;
            }

            if (clearMatchedBtn) {
                clearMatchedBtn.disabled = Number(payload.matched_count || 0) === 0;
            }
        } catch {
            // Keep existing candidates if refresh fails.
        }
    }

    function bindEntrySelectGuards(scope = importPanel) {
        scope.querySelectorAll('[data-bank-import-entry]').forEach((entryEl) => {
            const txSelect = entryEl.querySelector('[data-bank-import-transaction]');
            const invoiceSelect = entryEl.querySelector('[data-bank-import-invoice]');
            const chartSelect = entryEl.querySelector('[data-bank-import-chart-account]');
            const subjectToBasCheckbox = entryEl.querySelector('[data-bank-import-subject-to-bas]');
            const isFlaggedCheckbox = entryEl.querySelector('[data-bank-import-is-flagged]');
            const commentsInput = entryEl.querySelector('[data-bank-import-comments]');
            const typeSelect = entryEl.querySelector('[data-bank-import-create-type]');

            txSelect?.addEventListener('change', () => {
                if (txSelect.value) {
                    if (chartSelect) chartSelect.value = '';
                    if (typeSelect) typeSelect.value = '';
                    if (invoiceSelect) {
                        setInvoiceSelection(invoiceSelect, []);
                        filterInvoiceSelectToPool(invoiceSelect, []);
                        renderInvoiceSplit(entryEl, true);
                    }
                    [chartSelect, typeSelect].forEach((select) => {
                        if (select) refreshTomSelect(select);
                    });
                    updateChartTypePreview(entryEl);
                }
            }, { signal });

            invoiceSelect?.addEventListener('change', () => {
                const ids = selectedInvoiceIds(invoiceSelect);
                if (ids.length) {
                    if (txSelect) txSelect.value = '';
                    if (chartSelect) chartSelect.value = '';
                    if (typeSelect) typeSelect.value = '';
                    [txSelect, chartSelect, typeSelect].forEach((select) => {
                        if (select) refreshTomSelect(select);
                    });
                    filterInvoiceSelectToPool(invoiceSelect, ids);
                    setInvoiceSelection(invoiceSelect, ids);
                    renderInvoiceSplit(entryEl, true);
                    updateChartTypePreview(entryEl);
                } else {
                    filterInvoiceSelectToPool(invoiceSelect, []);
                    renderInvoiceSplit(entryEl, true);
                }
            }, { signal });

            chartSelect?.addEventListener('change', () => {
                if (chartSelect.value) {
                    if (txSelect) txSelect.value = '';
                    if (typeSelect) typeSelect.value = '';
                    if (invoiceSelect) {
                        setInvoiceSelection(invoiceSelect, []);
                        filterInvoiceSelectToPool(invoiceSelect, []);
                        renderInvoiceSplit(entryEl, true);
                    }
                    [txSelect, typeSelect].forEach((select) => {
                        if (select) refreshTomSelect(select);
                    });
                    const checkbox = entryEl.querySelector('[data-bank-import-select]');
                    const okBtn = entryEl.querySelector('[data-bank-import-ok]');
                    if (checkbox) {
                        checkbox.checked = true;
                    }
                    if (okBtn) {
                        okBtn.classList.remove('hidden');
                    }
                    entryEl.dataset.hasSuggestion = '1';
                }
                updateChartTypePreview(entryEl);
            }, { signal });

            typeSelect?.addEventListener('change', () => {
                if (typeSelect.value) {
                    if (txSelect) txSelect.value = '';
                    if (chartSelect) chartSelect.value = '';
                    if (invoiceSelect) {
                        setInvoiceSelection(invoiceSelect, []);
                        filterInvoiceSelectToPool(invoiceSelect, []);
                        renderInvoiceSplit(entryEl, true);
                    }
                    [txSelect, chartSelect].forEach((select) => {
                        if (select) refreshTomSelect(select);
                    });
                    updateChartTypePreview(entryEl);
                }
            }, { signal });

            updateChartTypePreview(entryEl);
        });
    }

    const CHART_CREATE_TYPE_LABELS = {
        director_loan_in: 'Director Loan In',
        director_loan_out: 'Director Loan Out',
        sales_revenue: 'Sales Revenue',
        rental_income: 'Rental Income',
        reimbursement_of_expenses: 'Reimbursement of Expenses',
        interest_income: 'Interest Income',
        other_income: 'Other Income',
        water_service_expenses: 'Water Service Expenses',
        management_fees: 'Management Fees',
        legal_expenses: 'Legal Expenses',
        asic_payment: 'ASIC Payment',
        land_tax: 'Land Tax',
        valuation_and_rates: 'Valuation & Rates',
        oc_fees: 'OC Fees',
        repairs_maintenance: 'Repairs & Maintenance',
        wages_salaries: 'Wages & Salaries',
        superannuation: 'Superannuation',
        marketing_advertising: 'Marketing & Advertising',
        travel_expenses: 'Travel Expenses',
        rent_utilities: 'Rent & Utilities',
        cogs: 'Cost of Goods Sold',
        rent_to_related_party: 'Rent to Related Party',
        other_expenses: 'Other Expenses',
        loan_interest: 'Loan Interest',
        loan_fees: 'Loan Fees',
        capital_expenditure: 'Capital Expenditure',
        asset_purchase: 'Asset Purchase',
        loan_drawdown: 'Loan Drawdown',
        loan_repayments: 'Loan Repayment',
        bas_payments: 'BAS / Tax Payment',
        income_tax_payment: 'Income Tax Payment',
        income_tax_refund: 'Income Tax Refund',
        equity_contribution: 'Equity Contribution',
        directors_fees: 'Directors Fees',
    };

    const CHART_CODE_TYPE_MAP = {
        4100: 'rental_income',
        4150: 'reimbursement_of_expenses',
        4200: 'interest_income',
        4900: 'other_income',
        5100: 'water_service_expenses',
        5110: 'management_fees',
        5120: 'legal_expenses',
        5125: 'asic_payment',
        5130: 'land_tax',
        5140: 'valuation_and_rates',
        5150: 'oc_fees',
        5160: 'repairs_maintenance',
        5170: 'wages_salaries',
        5180: 'superannuation',
        5200: 'marketing_advertising',
        5210: 'travel_expenses',
        5220: 'rent_utilities',
        5230: 'cogs',
        5240: 'rent_to_related_party',
        5900: 'other_expenses',
    };

    /**
     * Mirrors BankStatementApplyService::mapTransactionType for Change-panel preview.
     * GST clearing detection matches ChartAccountTransactionTypeMapper::isGstClearingAccount.
     */
    function isGstClearingChartAccount(accountCode, accountType, accountName) {
        if (String(accountType || '') !== 'liability') {
            return false;
        }

        if (String(accountCode) === '2100') {
            return true;
        }

        const name = String(accountName || '').trim().toLowerCase().replace(/\s+/g, ' ');

        return name === 'gst' || name === 'gst clearing' || name === 'gst payable';
    }

    function mapChartAccountToTransactionType(accountCode, accountType, amount, accountName) {
        const isIncome = Number(amount) >= 0;
        if (String(accountCode) === '2500') {
            return isIncome ? 'director_loan_in' : 'director_loan_out';
        }

        if (isGstClearingChartAccount(accountCode, accountType, accountName)) {
            return isIncome ? 'loan_drawdown' : 'bas_payments';
        }

        if (String(accountCode) === '0510') {
            return isIncome ? 'income_tax_refund' : 'income_tax_payment';
        }

        // Mirrors ChartAccountTransactionTypeMapper::statementDedicatedType.
        const mapped = CHART_CODE_TYPE_MAP[String(accountCode)];
        const mappedDirection = String(accountCode).startsWith('4') ? 'income' : 'expense';
        const direction = isIncome ? 'income' : 'expense';
        if (mapped && mappedDirection === direction && String(accountType || '') === direction) {
            return mapped;
        }

        switch (String(accountType || '')) {
            case 'income':
                return isIncome ? 'sales_revenue' : 'cogs';
            case 'expense':
                return isIncome ? 'sales_revenue' : 'cogs';
            case 'asset':
                return isIncome ? 'capital_expenditure' : 'asset_purchase';
            case 'liability':
                return isIncome ? 'loan_drawdown' : 'loan_repayments';
            case 'equity':
                return isIncome ? 'equity_contribution' : 'directors_fees';
            default:
                return isIncome ? 'sales_revenue' : 'cogs';
        }
    }

    function updateChartTypePreview(entryEl) {
        const preview = entryEl.querySelector('[data-bank-import-chart-type-preview]');
        const chartSelect = entryEl.querySelector('[data-bank-import-chart-account]');
        if (!preview || !chartSelect) {
            return;
        }

        const option = chartSelect.selectedOptions?.[0]
            || chartSelect.querySelector(`option[value="${CSS.escape(chartSelect.value)}"]`);
        const accountCode = option?.dataset?.accountCode || '';
        const accountType = option?.dataset?.accountType || '';
        const accountName = option?.dataset?.accountName || '';
        if (!chartSelect.value || !accountCode) {
            preview.classList.add('hidden');
            preview.textContent = '';
            return;
        }

        const amount = Number(entryEl.dataset.entryAmount || 0);
        const typeKey = mapChartAccountToTransactionType(accountCode, accountType, amount, accountName);
        const typeLabel = CHART_CREATE_TYPE_LABELS[typeKey] || typeKey;
        const direction = amount >= 0 ? 'credit (money in)' : 'debit (money out)';
        const loanSide = importPanel.dataset.loanActivity === '1'
            ? ' · other side is the loan (4000), not Bank/Cash'
            : '';
        preview.textContent = `Creates as ${typeLabel} · ${direction} from GL ${accountCode}${loanSide}`;
        preview.classList.remove('hidden');
    }

    function populateChartAccountSelects(accounts) {
        if (!Array.isArray(accounts) || accounts.length === 0) {
            return;
        }

        importPanel.querySelectorAll('[data-bank-import-chart-account]').forEach((select) => {
            const keep = select.value;
            select.innerHTML = '';
            const empty = document.createElement('option');
            empty.value = '';
            empty.textContent = '— None —';
            select.appendChild(empty);
            const excludedCodes = String(importPanel.dataset.loanChartExcludedCodes || '')
                .split(',')
                .map((code) => code.trim())
                .filter(Boolean);
            accounts.forEach((account) => {
                if (excludedCodes.includes(String(account.account_code ?? ''))) {
                    return;
                }
                const option = document.createElement('option');
                option.value = String(account.id);
                option.textContent = `${account.account_code} - ${account.account_name}`;
                option.dataset.accountCode = String(account.account_code ?? '');
                option.dataset.accountType = String(account.account_type ?? '');
                option.dataset.accountName = String(account.account_name ?? '');
                select.appendChild(option);
            });
            if (keep && accounts.some((account) => String(account.id) === String(keep))) {
                select.value = String(keep);
            }
            refreshTomSelect(select);
            const entryEl = select.closest('[data-bank-import-entry]');
            if (entryEl) {
                updateChartTypePreview(entryEl);
            }
        });
    }

    async function loadChartAccounts() {
        const url = panel.dataset.chartAccountsUrl;
        if (!url) {
            return;
        }

        try {
            const response = await apiFetch(url);
            const payload = parseJson(await response.text());
            const accounts = payload?.accounts || payload?.data || (Array.isArray(payload) ? payload : []);
            populateChartAccountSelects(accounts);
        } catch {
            // Server-rendered options remain if the API is unavailable.
        }
    }

    function findMatchQueryMatches(haystack, query) {
        const normalisedQuery = String(query || '').trim().toLowerCase();
        if (normalisedQuery === '') {
            return true;
        }

        const hay = String(haystack || '').toLowerCase();
        if (hay.includes(normalisedQuery)) {
            return true;
        }

        const compactQuery = normalisedQuery.replace(/[$,\s]/g, '');
        const compactHay = hay.replace(/[$,\s]/g, '');

        return compactQuery !== '' && compactHay.includes(compactQuery);
    }

    function snapshotSelectOptions(select) {
        if (!select) {
            return [];
        }

        return Array.from(select.options).map((option) => ({
            value: option.value,
            text: option.textContent,
            selected: option.selected,
            dataset: { ...option.dataset },
        }));
    }

    function restoreSelectOptions(select, snapshot, query, selectedValues) {
        if (!select || !Array.isArray(snapshot)) {
            return;
        }

        const selected = (selectedValues || []).map(String);
        select.innerHTML = '';
        snapshot.forEach((row) => {
            const keepSelected = selected.includes(String(row.value));
            const haystack = [
                row.text,
                row.dataset?.amount,
                row.dataset?.amountDue,
                row.dataset?.customerName,
                row.dataset?.date,
            ].filter(Boolean).join(' ');
            if (row.value && !keepSelected && !findMatchQueryMatches(haystack, query)) {
                return;
            }

            const option = document.createElement('option');
            option.value = row.value;
            option.textContent = row.text;
            Object.entries(row.dataset || {}).forEach(([key, value]) => {
                option.dataset[key] = value;
            });
            option.selected = keepSelected;
            select.appendChild(option);
        });
    }

    function applyFindMatchFilter(entryEl) {
        const query = entryEl.querySelector('[data-bank-import-find-match]')?.value || '';
        const txSelect = entryEl.querySelector('[data-bank-import-transaction]');
        const invoiceSelect = entryEl.querySelector('[data-bank-import-invoice]');

        if (txSelect) {
            if (!txSelect._findMatchSnapshot) {
                txSelect._findMatchSnapshot = snapshotSelectOptions(txSelect);
            }
            restoreSelectOptions(
                txSelect,
                txSelect._findMatchSnapshot,
                query,
                txSelect.value ? [txSelect.value] : []
            );
            refreshTomSelect(txSelect);
        }

        if (invoiceSelect) {
            // Rebuilds from the invoice cache, applying both the tenant pool and this search.
            filterInvoiceSelectToPool(invoiceSelect, selectedInvoiceIds(invoiceSelect));
        }
    }

    function renderAlternateChips(entryEl, alternates) {
        const wrap = entryEl.querySelector('[data-bank-import-alternates]');
        if (!wrap) {
            return;
        }

        wrap.innerHTML = '';
        const rows = Array.isArray(alternates) ? alternates : [];
        rows.forEach((alternate) => {
            const txId = Number(alternate?.transaction_id || 0);
            const invoiceId = Number(alternate?.invoice_id || 0);
            if (txId <= 0 && invoiceId <= 0) {
                return;
            }

            const invoice = invoiceCandidateCache.find((row) => Number(row.id) === invoiceId);
            const label = txId > 0
                ? `TXN-${txId}`
                : (invoice?.invoice_number || `Invoice #${invoiceId}`);
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'rounded-full border border-gray-300 bg-white px-2 py-0.5 text-[11px] font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200';
            button.dataset.bankImportAlternate = '';
            button.dataset.alternateTransaction = txId > 0 ? String(txId) : '';
            button.dataset.alternateInvoice = invoiceId > 0 ? String(invoiceId) : '';
            button.dataset.alternateInvoiceNumber = invoice?.invoice_number || '';
            button.textContent = label;
            wrap.appendChild(button);
        });

        wrap.classList.toggle('hidden', wrap.children.length === 0);
    }

    function applyAlternateSuggestion(entryEl, button) {
        const txId = button.dataset.alternateTransaction || '';
        const invoiceId = button.dataset.alternateInvoice || '';
        const invoiceNumber = button.dataset.alternateInvoiceNumber || '';
        const actionInput = entryEl.querySelector('[data-bank-import-suggested-action]');
        const txInput = entryEl.querySelector('[data-bank-import-suggested-transaction]');
        const invoiceInput = entryEl.querySelector('[data-bank-import-suggested-invoice]');
        const allocationsInput = entryEl.querySelector('[data-bank-import-suggested-allocations]');
        const typeInput = entryEl.querySelector('[data-bank-import-suggested-type]');
        const label = entryEl.querySelector('[data-bank-import-suggestion-label]');
        const okBtn = entryEl.querySelector('[data-bank-import-ok]');
        const checkbox = entryEl.querySelector('[data-bank-import-select]');
        const credit = Math.abs(Number(entryEl.dataset.entryAmount || 0));

        if (txId) {
            if (actionInput) actionInput.value = 'match_transaction';
            if (txInput) txInput.value = txId;
            if (invoiceInput) invoiceInput.value = '';
            if (allocationsInput) allocationsInput.value = '[]';
            if (typeInput) typeInput.value = '';
            if (label) label.textContent = `Match · Transaction · TXN-${txId}`;
        } else if (invoiceId) {
            if (actionInput) actionInput.value = 'match_invoice';
            if (txInput) txInput.value = '';
            if (invoiceInput) invoiceInput.value = invoiceId;
            if (allocationsInput) {
                allocationsInput.value = JSON.stringify([{ invoice_id: Number(invoiceId), amount: Math.round(credit * 100) / 100 }]);
            }
            if (typeInput) typeInput.value = '';
            if (label) label.textContent = `Match · Invoice · ${invoiceNumber || (`#${invoiceId}`)}`;
        } else {
            return;
        }

        // Keep the Change pickers in step, since an open Change panel is what gets posted.
        const txSelect = entryEl.querySelector('[data-bank-import-transaction]');
        const invoiceSelect = entryEl.querySelector('[data-bank-import-invoice]');
        const typeSelect = entryEl.querySelector('[data-bank-import-create-type]');
        const chartSelect = entryEl.querySelector('[data-bank-import-chart-account]');
        const assetInput = entryEl.querySelector('[data-bank-import-suggested-asset]');
        const findMatchInput = entryEl.querySelector('[data-bank-import-find-match]');
        if (assetInput) assetInput.value = '';
        if (findMatchInput && findMatchInput.value !== '') {
            findMatchInput.value = '';
            applyFindMatchFilter(entryEl);
        }
        if (txSelect) {
            txSelect.value = txId;
            refreshTomSelect(txSelect);
        }
        if (invoiceSelect) {
            const invoiceIds = invoiceId ? [invoiceId] : [];
            filterInvoiceSelectToPool(invoiceSelect, invoiceIds);
            setInvoiceSelection(invoiceSelect, invoiceIds);
            renderInvoiceSplit(entryEl, invoiceId ? { [invoiceId]: Math.round(credit * 100) / 100 } : true);
        }
        [typeSelect, chartSelect].forEach((select) => {
            if (select) {
                select.value = '';
                refreshTomSelect(select);
            }
        });
        updateChartTypePreview(entryEl);

        entryEl.dataset.hasSuggestion = '1';
        if (okBtn) {
            okBtn.classList.remove('hidden');
        }
        if (checkbox) {
            checkbox.checked = true;
        }
    }

    function collectMatches({ selectedOnly = true, entryEl: onlyEntry = null } = {}) {
        const matches = [];

        importPanel.querySelectorAll('[data-bank-import-entry]').forEach((entryEl) => {
            if (onlyEntry && entryEl !== onlyEntry) {
                return;
            }

            const checkbox = entryEl.querySelector('[data-bank-import-select]');
            if (!onlyEntry && selectedOnly && checkbox && !checkbox.checked) {
                return;
            }

            const entryId = entryEl.dataset.entryId;
            if (!entryId) {
                return;
            }

            const changePanel = entryEl.querySelector('[data-bank-import-change]');
            const changeOpen = Boolean(changePanel && !changePanel.classList.contains('hidden'));
            const txSelect = entryEl.querySelector('[data-bank-import-transaction]');
            const invoiceSelect = entryEl.querySelector('[data-bank-import-invoice]');
            const typeSelect = entryEl.querySelector('[data-bank-import-create-type]');
            const chartSelect = entryEl.querySelector('[data-bank-import-chart-account]');
            const subjectToBasCheckbox = entryEl.querySelector('[data-bank-import-subject-to-bas]');
            const isFlaggedCheckbox = entryEl.querySelector('[data-bank-import-is-flagged]');
            const commentsInput = entryEl.querySelector('[data-bank-import-comments]');

            let transactionId = '';
            let invoiceId = '';
            let allocations = [];
            let transactionType = '';
            let chartAccountId = '';
            let assetId = entryEl.querySelector('[data-bank-import-suggested-asset]')?.value || '';

            const suggestedTransactionId = entryEl.querySelector('[data-bank-import-suggested-transaction]')?.value || '';
            const suggestedInvoiceId = entryEl.querySelector('[data-bank-import-suggested-invoice]')?.value || '';
            const suggestedAllocations = parseSuggestedAllocations(entryEl);
            const suggestedType = entryEl.querySelector('[data-bank-import-suggested-type]')?.value || '';
            const suggestedChartAccountId = entryEl.querySelector('[data-bank-import-suggested-chart-account]')?.value || '';
            const saveAsRule = Boolean(entryEl.querySelector('[data-bank-import-save-as-rule]')?.checked);
            const suggestedCounterpartId = entryEl.querySelector('[data-bank-import-suggested-counterpart]')?.value || '';
            const noteValue = entryEl.querySelector('[data-bank-import-note]')?.value?.trim() || '';
            const discuss = Boolean(entryEl.querySelector('[data-bank-import-discuss]')?.checked);

            if (changeOpen) {
                transactionId = txSelect?.value || '';
                const selectedIds = selectedInvoiceIds(invoiceSelect);
                allocations = collectSplitAllocations(entryEl);

                // Ensure the split editor is populated when invoices are selected.
                if (selectedIds.length && allocations.length === 0) {
                    renderInvoiceSplit(entryEl, true);
                    allocations = collectSplitAllocations(entryEl);
                }

                if (selectedIds.length > 1) {
                    // Never collapse a multi selection to a single invoice_id.
                    invoiceId = allocations[0]?.invoice_id ? String(allocations[0].invoice_id) : '';
                    if (!allocations.length || allocations.length < 2) {
                        invoiceId = '';
                        allocations = [];
                    }
                } else if (selectedIds.length === 1) {
                    invoiceId = selectedIds[0];
                    if (!allocations.length) {
                        const credit = Math.abs(Number(entryEl.dataset.entryAmount || 0));
                        const option = Array.from(invoiceSelect?.options || [])
                            .find((opt) => opt.value === selectedIds[0]);
                        const remaining = Number(option?.dataset?.amountDue || option?.dataset?.amount || 0);
                        if (credit > 0 && remaining + 0.01 >= credit) {
                            allocations = [{ invoice_id: Number(selectedIds[0]), amount: Math.round(credit * 100) / 100 }];
                        }
                    }
                } else {
                    invoiceId = '';
                }

                transactionType = typeSelect?.value || '';
                chartAccountId = chartSelect?.value || '';

                // Opening Change with empty overrides should not discard a valid suggestion.
                if (!transactionId && !invoiceId && !allocations.length && !transactionType && !chartAccountId) {
                    transactionId = suggestedTransactionId;
                    invoiceId = suggestedInvoiceId;
                    allocations = suggestedAllocations;
                    transactionType = suggestedType;
                    chartAccountId = suggestedChartAccountId;
                } else if (transactionType || chartAccountId) {
                    // An explicit create choice overrides a preselected invoice/transaction.
                    transactionId = '';
                    invoiceId = '';
                    allocations = [];
                } else if (transactionId) {
                    invoiceId = '';
                    allocations = [];
                } else if (invoiceId || allocations.length) {
                    transactionId = '';
                }
            } else {
                transactionId = suggestedTransactionId;
                invoiceId = suggestedInvoiceId;
                allocations = suggestedAllocations;
                transactionType = suggestedType;
                // A cash coding line shows its account, so an emptied picker must not fall back.
                chartAccountId = entryEl.dataset.cashCodingRow === '1' && chartSelect
                    ? chartSelect.value
                    : (chartSelect?.value || suggestedChartAccountId);
                if (entryEl.dataset.cashCodingRow === '1' && chartSelect && !chartSelect.value && suggestedChartAccountId) {
                    // The suggested type came with that account. Clearing it must not still post the type.
                    transactionType = '';
                }
                if (chartAccountId && chartSelect) {
                    const option = chartSelect.selectedOptions?.[0]
                        || chartSelect.querySelector(`option[value="${CSS.escape(chartAccountId)}"]`);
                    const accountCode = option?.dataset?.accountCode || '';
                    const accountType = option?.dataset?.accountType || '';
                    const accountName = option?.dataset?.accountName || '';
                    if (accountCode) {
                        transactionType = mapChartAccountToTransactionType(
                            accountCode,
                            accountType,
                            Number(entryEl.dataset.entryAmount || 0),
                            accountName
                        );
                    }
                }
            }

            if (!transactionId && !invoiceId && !allocations.length && !transactionType && !chartAccountId) {
                return;
            }

            if (invoiceId || allocations.length) {
                const payload = {
                    bank_entry_id: Number(entryId),
                    action: 'match_invoice',
                    invoice_id: Number(invoiceId || allocations[0]?.invoice_id),
                    transaction_id: null,
                    transaction_type: null,
                    chart_account_id: null,
                    asset_id: null,
                    is_flagged: Boolean(isFlaggedCheckbox?.checked) || discuss,
                    comments: commentsInput?.value?.trim() || noteValue || null,
                };
                if (allocations.length) {
                    payload.allocations = allocations;
                }
                matches.push(payload);
                return;
            }

            // Match and create are mutually exclusive on the apply payload.
            if (transactionId) {
                matches.push({
                    bank_entry_id: Number(entryId),
                    action: 'match_transaction',
                    transaction_id: Number(transactionId),
                    transaction_type: null,
                    chart_account_id: null,
                    asset_id: null,
                    is_flagged: Boolean(isFlaggedCheckbox?.checked) || discuss,
                    comments: commentsInput?.value?.trim() || noteValue || null,
                });
                return;
            }

            matches.push({
                bank_entry_id: Number(entryId),
                action: 'create_transaction',
                transaction_id: null,
                transaction_type: transactionType || null,
                chart_account_id: chartAccountId ? Number(chartAccountId) : null,
                asset_id: assetId ? Number(assetId) : null,
                subject_to_bas: Boolean(subjectToBasCheckbox?.checked),
                is_flagged: Boolean(isFlaggedCheckbox?.checked) || discuss,
                comments: commentsInput?.value?.trim() || noteValue || null,
                save_as_rule: saveAsRule,
                counterpart_bank_account_id: suggestedCounterpartId ? Number(suggestedCounterpartId) : null,
            });
        });

        return matches;
    }

    function optionToInvoiceCandidate(option) {
        return {
            id: Number(option.value),
            invoice_number: String(option.textContent || '').split('·')[0].trim(),
            amount_due: Number(option.dataset.amountDue || option.dataset.amount || 0),
            total_amount: Number(option.dataset.total || option.dataset.amount || 0),
            issue_date: option.dataset.date || '',
            due_date: option.dataset.dueDate || '',
            lease_id: option.dataset.leaseId ? Number(option.dataset.leaseId) : null,
            customer_name: option.dataset.customerName || '',
        };
    }

    function seedInvoiceCandidateCacheFromDom() {
        const select = importPanel.querySelector('[data-bank-import-invoice]');
        if (!select || invoiceCandidateCache.length) {
            return;
        }
        invoiceCandidateCache = Array.from(select.options)
            .filter((option) => option.value)
            .map((option) => optionToInvoiceCandidate(option));
    }

    bindEntrySelectGuards();
    seedInvoiceCandidateCacheFromDom();
    importPanel.querySelectorAll('[data-bank-import-entry]').forEach((entryEl) => {
        const preferred = {};
        parseSuggestedAllocations(entryEl).forEach((row) => {
            preferred[String(row.invoice_id)] = row.amount;
        });
        if (Object.keys(preferred).length || selectedInvoiceIds(entryEl.querySelector('[data-bank-import-invoice]')).length) {
            renderInvoiceSplit(entryEl, Object.keys(preferred).length ? preferred : true);
        }
    });

    importPanel.querySelectorAll('[data-bank-import-toggle-change]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const entryEl = btn.closest('[data-bank-import-entry]');
            const change = entryEl?.querySelector('[data-bank-import-change]');
            if (!change) {
                return;
            }
            change.classList.toggle('hidden');
            const open = !change.classList.contains('hidden');
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            btn.textContent = open ? 'Change ▴' : 'Change ▾';

            if (!open) {
                return;
            }

            // Activate deferred Tom Selects after the panel is visible, then refresh
            // options (chart accounts may have been populated while still hidden).
            scheduleForceActivateTomSelectsIn(change);
            void (async () => {
                await loadChartAccounts();
                change.querySelectorAll('select[data-tomselect]').forEach((select) => {
                    refreshTomSelect(select);
                });
                const preferred = {};
                parseSuggestedAllocations(entryEl).forEach((row) => {
                    preferred[String(row.invoice_id)] = row.amount;
                });
                if (Object.keys(preferred).length || selectedInvoiceIds(entryEl.querySelector('[data-bank-import-invoice]')).length) {
                    renderInvoiceSplit(entryEl, Object.keys(preferred).length ? preferred : true);
                }
                applyFindMatchFilter(entryEl);
            })();
        }, { signal });
    });

    importPanel.querySelector('[data-bank-import-select-all]')?.addEventListener('click', () => {
        importPanel.querySelectorAll('[data-bank-import-entry]').forEach((entryEl) => {
            if (!unmatchedEntryIsVisible(entryEl)) {
                return;
            }
            const checkbox = entryEl.querySelector('[data-bank-import-select]');
            if (checkbox) {
                checkbox.checked = true;
            }
        });
    }, { signal });

    importPanel.querySelector('[data-bank-import-deselect-all]')?.addEventListener('click', () => {
        importPanel.querySelectorAll('[data-bank-import-select]').forEach((el) => {
            el.checked = false;
        });
    }, { signal });

    importPanel.querySelector('[data-bank-import-select-suggestions]')?.addEventListener('click', () => {
        importPanel.querySelectorAll('[data-bank-import-entry]').forEach((entryEl) => {
            if (!unmatchedEntryIsVisible(entryEl)) {
                return;
            }
            const checkbox = entryEl.querySelector('[data-bank-import-select]');
            if (checkbox) {
                checkbox.checked = entryEl.dataset.hasSuggestion === '1';
            }
        });
    }, { signal });

    const entityField = importPanel.querySelector('[data-bank-import-entity]');
    entityField?.addEventListener('change', () => {
        clearImportError();
        if (document.querySelector('[data-bank-unmatched-lines-page]')) {
            const url = new URL(window.location.href);
            const entityId = getImportEntityId();
            if (entityId) {
                url.searchParams.set('business_entity_id', entityId);
            } else {
                url.searchParams.delete('business_entity_id');
            }
            window.location.assign(url.toString());
            return;
        }
        reloadCandidatesForEntity();
    }, { signal });

    function hideMappingPreview() {
        importPreviewToken = null;
        importPreviewHeaders = [];
        importPreviewRows = [];
        selectedSourceColumn = null;
        mappingPreview?.classList.add('hidden');
        if (sourceColumnsEl) {
            sourceColumnsEl.innerHTML = '';
        }
        if (previewThead) {
            previewThead.innerHTML = '';
        }
        if (previewTbody) {
            previewTbody.innerHTML = '';
        }
        if (previewMeta) {
            previewMeta.textContent = '';
        }
        if (pickHint) {
            pickHint.textContent = 'Click a column, then click a target field';
        }
        if (automapBanner) {
            automapBanner.classList.add('hidden');
            automapBanner.textContent = '';
        }
        if (confirmMappingBtn) {
            confirmMappingBtn.textContent = 'Confirm import';
        }
        importPanel.querySelectorAll('[data-bank-import-map-field]').forEach((select) => {
            select.innerHTML = '<option value="">— Choose column —</option>';
            select.value = '';
        });
        refreshMappingUi();
    }

    function currentMapping() {
        const mapping = {};
        MAPPING_FIELDS.forEach((field) => {
            const select = importPanel.querySelector(`[data-bank-import-map-field="${field}"]`);
            const value = (select?.value || '').trim();
            mapping[field] = value || null;
        });
        return mapping;
    }

    function assignColumnToField(field, column) {
        const select = importPanel.querySelector(`[data-bank-import-map-field="${field}"]`);
        if (!select) {
            return;
        }

        if (column) {
            importPanel.querySelectorAll('[data-bank-import-map-field]').forEach((other) => {
                if (other !== select && other.value === column) {
                    other.value = '';
                }
            });
        }

        select.value = column || '';
        selectedSourceColumn = null;
        if (pickHint) {
            pickHint.textContent = 'Click a column, then click a target field';
        }
        refreshMappingUi();
    }

    function orderedPreviewColumns(mapping) {
        const used = new Set();
        const columns = [];

        PRIMARY_FIELDS.forEach((field) => {
            const header = mapping[field];
            if (header && !used.has(header)) {
                columns.push({ role: field, header, label: FIELD_LABELS[field] });
                used.add(header);
            }
        });

        ['debit', 'credit', 'payee', 'reference', 'balance'].forEach((field) => {
            const header = mapping[field];
            if (header && !used.has(header)) {
                columns.push({ role: field, header, label: FIELD_LABELS[field] });
                used.add(header);
            }
        });

        importPreviewHeaders.forEach((header) => {
            if (!used.has(header)) {
                columns.push({ role: null, header, label: header });
            }
        });

        return columns;
    }

    function sampleValuesForColumn(header, limit = 3) {
        if (!header) {
            return [];
        }

        return importPreviewRows
            .map((row) => String(row?.[header] ?? '').trim())
            .filter((value) => value !== '')
            .slice(0, limit);
    }

    function refreshMappingUi() {
        const mapping = currentMapping();
        const mappedHeaders = new Set(Object.values(mapping).filter(Boolean));

        importPanel.querySelectorAll('[data-bank-import-drop-target]').forEach((target) => {
            const field = target.dataset.bankImportDropTarget;
            const required = target.dataset.required === '1';
            const select = target.querySelector('[data-bank-import-map-field]');
            const status = target.querySelector('[data-bank-import-map-status]');
            const samplesEl = target.querySelector('[data-bank-import-sample-values]');
            const value = (select?.value || '').trim();
            const mapped = Boolean(value);

            target.classList.toggle('border-emerald-400', mapped);
            target.classList.toggle('bg-emerald-50/50', mapped);
            target.classList.toggle('dark:border-emerald-600', mapped);
            target.classList.toggle('dark:bg-emerald-950/20', mapped);
            target.classList.toggle('border-amber-400', required && !mapped);
            target.classList.toggle('bg-amber-50/40', required && !mapped);
            target.classList.toggle('ring-2', selectedSourceColumn !== null);
            target.classList.toggle('ring-indigo-300', selectedSourceColumn !== null);

            if (status) {
                if (mapped) {
                    status.textContent = 'Mapped';
                    status.className = 'rounded-full px-1.5 py-0.5 text-[10px] font-medium bg-emerald-100 text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-200';
                } else if (required) {
                    status.textContent = 'Needed';
                    status.className = 'rounded-full px-1.5 py-0.5 text-[10px] font-medium bg-amber-100 text-amber-800 dark:bg-amber-950/50 dark:text-amber-200';
                } else {
                    status.textContent = 'Optional';
                    status.className = 'rounded-full px-1.5 py-0.5 text-[10px] font-medium bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300';
                }
            }

            if (samplesEl) {
                const samples = sampleValuesForColumn(value);
                samplesEl.textContent = mapped
                    ? `From “${value}”: ${samples.join(' · ') || '—'}`
                    : (selectedSourceColumn
                        ? `Click to assign “${selectedSourceColumn}”`
                        : 'Sample values appear here');
            }
        });

        sourceColumnsEl?.querySelectorAll('[data-column-name]').forEach((chip) => {
            const header = chip.dataset.columnName;
            const isMapped = mappedHeaders.has(header);
            const isSelected = selectedSourceColumn === header;
            chip.classList.toggle('ring-2', isSelected);
            chip.classList.toggle('ring-indigo-500', isSelected);
            chip.classList.toggle('border-emerald-400', isMapped && !isSelected);
            chip.classList.toggle('bg-emerald-50', isMapped && !isSelected);
            chip.classList.toggle('text-emerald-900', isMapped && !isSelected);
            chip.classList.toggle('dark:bg-emerald-950/40', isMapped && !isSelected);
            chip.classList.toggle('dark:text-emerald-200', isMapped && !isSelected);
            chip.classList.toggle('opacity-70', isMapped && !isSelected);
        });

        renderAlignedPreviewTable(mapping);

        const mappingError = validateMappingClient(mapping);
        if (confirmMappingBtn) {
            confirmMappingBtn.disabled = Boolean(mappingError);
        }
        if (mappingReadyHint) {
            mappingReadyHint.textContent = mappingError
                || 'Ready — preview matches Date, Description, Amount. Confirm to import.';
            mappingReadyHint.classList.toggle('text-emerald-700', !mappingError);
            mappingReadyHint.classList.toggle('dark:text-emerald-300', !mappingError);
        }

        if (automapBanner && !mappingPreview?.classList.contains('hidden')) {
            updateAutomapBanner({ mapping_complete: !mappingError });
        }
    }

    function populateMappingSelects(headers, suggested = {}) {
        importPanel.querySelectorAll('[data-bank-import-map-field]').forEach((select) => {
            const field = select.dataset.bankImportMapField;
            select.innerHTML = '';
            const empty = document.createElement('option');
            empty.value = '';
            empty.textContent = '— Choose column —';
            select.appendChild(empty);

            headers.forEach((header) => {
                const option = document.createElement('option');
                option.value = header;
                option.textContent = header;
                select.appendChild(option);
            });

            const suggestedValue = suggested?.[field] || '';
            if (suggestedValue && headers.includes(suggestedValue)) {
                select.value = suggestedValue;
            }
        });
    }

    function renderSourceColumnChips(headers) {
        if (!sourceColumnsEl) {
            return;
        }
        sourceColumnsEl.innerHTML = '';
        headers.forEach((header) => {
            const chip = document.createElement('button');
            chip.type = 'button';
            chip.draggable = true;
            chip.dataset.columnName = header;
            chip.className = 'cursor-pointer rounded-full border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-xs font-medium text-indigo-800 transition hover:bg-indigo-100 active:cursor-grabbing dark:border-indigo-800 dark:bg-indigo-950/40 dark:text-indigo-200 dark:hover:bg-indigo-900/50';
            chip.textContent = header;
            chip.title = 'Click, then click Date / Description / Amount — or drag onto a field';

            chip.addEventListener('click', () => {
                selectedSourceColumn = selectedSourceColumn === header ? null : header;
                if (pickHint) {
                    pickHint.textContent = selectedSourceColumn
                        ? `Selected “${selectedSourceColumn}” — now click Date, Description, or Amount`
                        : 'Click a column, then click a target field';
                }
                refreshMappingUi();
            }, { signal });

            chip.addEventListener('dragstart', (event) => {
                selectedSourceColumn = header;
                event.dataTransfer?.setData('text/plain', header);
                event.dataTransfer.effectAllowed = 'copy';
                chip.classList.add('opacity-60');
            }, { signal });

            chip.addEventListener('dragend', () => {
                chip.classList.remove('opacity-60');
            }, { signal });

            sourceColumnsEl.appendChild(chip);
        });
    }

    function renderAlignedPreviewTable(mapping) {
        if (!previewThead || !previewTbody) {
            return;
        }

        const columns = orderedPreviewColumns(mapping);
        previewThead.innerHTML = '';
        previewTbody.innerHTML = '';

        const headRow = document.createElement('tr');
        columns.forEach((column) => {
            const th = document.createElement('th');
            th.scope = 'col';
            th.className = column.role
                ? 'px-2.5 py-2 text-left font-semibold text-indigo-900 dark:text-indigo-100 whitespace-nowrap bg-indigo-100/80 dark:bg-indigo-950/60'
                : 'px-2.5 py-2 text-left font-medium text-gray-500 dark:text-gray-400 whitespace-nowrap';
            th.innerHTML = column.role
                ? `<span class="block text-[10px] uppercase tracking-wide opacity-80">${column.label}</span><span class="font-normal text-[11px]">${column.header}</span>`
                : `<span class="block text-[10px] uppercase tracking-wide">Unused</span><span class="text-[11px]">${column.header}</span>`;
            headRow.appendChild(th);
        });
        previewThead.appendChild(headRow);

        importPreviewRows.slice(0, 6).forEach((row) => {
            const tr = document.createElement('tr');
            columns.forEach((column) => {
                const td = document.createElement('td');
                td.className = column.role
                    ? 'px-2.5 py-1.5 text-gray-900 dark:text-gray-100 whitespace-nowrap max-w-[14rem] truncate font-medium'
                    : 'px-2.5 py-1.5 text-gray-400 dark:text-gray-500 whitespace-nowrap max-w-[12rem] truncate';
                const value = row?.[column.header] ?? '';
                td.textContent = value;
                td.title = String(value);
                tr.appendChild(td);
            });
            previewTbody.appendChild(tr);
        });
    }

    function fieldLabel(field) {
        return ({
            date: 'Date',
            description: 'Description',
            amount: 'Amount',
            debit: 'Debit',
            credit: 'Credit',
            payee: 'Payee',
            reference: 'Reference',
            balance: 'Balance',
        })[field] || field;
    }

    function updateAutomapBanner(payload = {}) {
        if (!automapBanner) {
            return;
        }

        const mapping = currentMapping();
        const mappingError = validateMappingClient(mapping);
        const complete = payload.mapping_complete === true || !mappingError;
        const parts = PRIMARY_FIELDS
            .map((field) => {
                const column = mapping[field];
                return column ? `${fieldLabel(field)} → ${column}` : null;
            })
            .filter(Boolean);

        if (parts.length === 0 && mappingError) {
            automapBanner.classList.add('hidden');
            automapBanner.textContent = '';
            return;
        }

        automapBanner.classList.remove('hidden');
        if (complete) {
            automapBanner.className = 'rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-900 dark:border-emerald-900/50 dark:bg-emerald-950/40 dark:text-emerald-100';
            automapBanner.textContent = parts.length
                ? `Auto-matched: ${parts.join(' · ')}. Confirm import, or adjust a field below if wrong.`
                : 'Required columns are mapped. Confirm import, or adjust below if wrong.';
            return;
        }

        automapBanner.className = 'rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-950 dark:border-amber-900/50 dark:bg-amber-950/40 dark:text-amber-100';
        automapBanner.textContent = parts.length
            ? `Partial match: ${parts.join(' · ')}. Map the remaining required fields (Date, Description, Amount or Debit/Credit).`
            : 'Could not auto-match this file. Map Date, Description, and Amount (or Debit/Credit) below.';
    }

    function showMappingPreview(payload) {
        importPreviewToken = payload.preview_token || null;
        importPreviewHeaders = Array.isArray(payload.headers) ? payload.headers : [];
        importPreviewRows = Array.isArray(payload.sample_rows) ? payload.sample_rows : [];
        selectedSourceColumn = null;

        populateMappingSelects(importPreviewHeaders, payload.suggested_mapping || {});
        renderSourceColumnChips(importPreviewHeaders);
        refreshMappingUi();
        updateAutomapBanner(payload);

        if (previewMeta) {
            const name = payload.original_name || 'CSV';
            const count = payload.row_count ?? 0;
            const profile = payload.profile && payload.profile !== 'generic'
                ? ` · ${payload.profile} profile`
                : '';
            previewMeta.textContent = `${name} · ${count} data row(s)${profile}`;
        }

        if (pickHint) {
            pickHint.textContent = payload.mapping_complete
                ? 'Auto-matched — adjust only if a column looks wrong'
                : 'Click a column, then click a target field';
        }

        if (confirmMappingBtn && payload.mapping_complete) {
            confirmMappingBtn.textContent = 'Confirm auto-matched import';
        } else if (confirmMappingBtn) {
            confirmMappingBtn.textContent = 'Confirm import';
        }

        mappingPreview?.classList.remove('hidden');
        mappingPreview?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    function bindMappingDropTargets() {
        importPanel.querySelectorAll('[data-bank-import-drop-target]').forEach((target) => {
            const field = target.dataset.bankImportDropTarget;
            const select = target.querySelector('[data-bank-import-map-field]');

            target.addEventListener('click', (event) => {
                if (event.target === select || select?.contains(event.target)) {
                    return;
                }
                if (!selectedSourceColumn) {
                    if (pickHint) {
                        pickHint.textContent = 'First click a file column above, then click this field';
                    }
                    return;
                }
                assignColumnToField(field, selectedSourceColumn);
            }, { signal });

            target.addEventListener('dragover', (event) => {
                event.preventDefault();
                target.classList.add('border-indigo-500', 'bg-indigo-50');
            }, { signal });

            target.addEventListener('dragleave', () => {
                target.classList.remove('border-indigo-500', 'bg-indigo-50');
            }, { signal });

            target.addEventListener('drop', (event) => {
                event.preventDefault();
                target.classList.remove('border-indigo-500', 'bg-indigo-50');
                const column = event.dataTransfer?.getData('text/plain');
                if (!column) {
                    return;
                }
                assignColumnToField(field, column);
            }, { signal });

            select?.addEventListener('change', () => {
                assignColumnToField(field, select.value || null);
            }, { signal });
        });
    }

    function validateMappingClient(mapping) {
        if (!mapping.date) {
            return 'Date is required.';
        }
        if (!mapping.description) {
            return 'Description is required.';
        }
        if (!mapping.amount && !mapping.debit && !mapping.credit) {
            return 'Amount is required (or map Debit and/or Credit).';
        }
        return null;
    }

    bindMappingDropTargets();

    cancelPreviewBtn?.addEventListener('click', () => {
        hideMappingPreview();
        clearImportError();
    }, { signal });

    confirmMappingBtn?.addEventListener('click', async () => {
        clearImportError();

        const processUrl = panel.dataset.bankImportProcessUrl;
        if (!processUrl || !importPreviewToken) {
            showImportError('Upload a CSV first to create a preview.');
            return;
        }

        const entityId = getImportEntityId();
        if (!entityId) {
            showImportError('Select a booking entity before confirming.');
            return;
        }

        const mapping = currentMapping();
        const mappingError = validateMappingClient(mapping);
        if (mappingError) {
            showImportError(mappingError);
            return;
        }

        confirmMappingBtn.disabled = true;
        const originalLabel = confirmMappingBtn.textContent;
        confirmMappingBtn.textContent = 'Importing…';

        try {
            const response = await apiFetch(processUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                },
                body: JSON.stringify({
                    business_entity_id: Number(entityId),
                    preview_token: importPreviewToken,
                    column_mapping: mapping,
                }),
            });
            const payload = parseJson(await response.text());

            if (!response.ok || !payload?.success) {
                showImportError(payload?.message || 'Import failed.');
                notifyFormFailure(null, payload, { title: 'Import failed' });
                return;
            }

            const created = payload.entriesCount ?? 0;
            const skipped = payload.skippedDuplicates ?? 0;
            notifyFormSuccess(
                payload.message || (
                    skipped > 0
                        ? `Imported ${created} line(s); skipped ${skipped} duplicate(s).`
                        : `Imported ${created} lines.`
                ),
                'Statement imported'
            );
            hideMappingPreview();
            await refreshTransactionsPanel();
        } catch (error) {
            showImportError(error?.message || 'Import failed. Check your connection and try again.');
        } finally {
            confirmMappingBtn.disabled = false;
            if (originalLabel) {
                confirmMappingBtn.textContent = originalLabel;
            }
        }
    }, { signal });

    uploadForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        event.stopPropagation();
        clearImportError();

        const previewUrl = panel.dataset.bankImportPreviewUrl;
        if (!previewUrl) {
            showImportError('Preview endpoint is not configured.');
            return;
        }

        const entityId = getImportEntityId();
        if (!entityId) {
            showImportError('Select a booking entity before uploading.');
            return;
        }

        const submitBtn = uploadForm.querySelector('[data-bank-import-upload-submit]');
        const originalLabel = submitBtn?.textContent;
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.textContent = 'Reading…';
        }

        try {
            const formData = new FormData(uploadForm);
            formData.set('business_entity_id', entityId);
            const statementInput = uploadForm.querySelector('input[name="statement_file"]');
            const statementFile = statementInput?.files?.[0];
            if (statementFile) {
                formData.set('statement_file', withSanitizedFileName(statementFile));
            }

            const response = await apiFetch(previewUrl, {
                method: 'POST',
                body: formData,
            });
            const payload = parseJson(await response.text());

            if (!response.ok || !payload?.success) {
                showImportError(payload?.message || 'Upload failed.');
                notifyFormFailure(uploadForm, payload, { title: 'Preview failed' });
                return;
            }

            showMappingPreview(payload);
            notifyFormSuccess(
                payload.message || 'Review column mapping, then confirm import.',
                'CSV preview ready'
            );
        } catch (error) {
            showImportError(error?.message || 'Upload failed. Check your connection and try again.');
        } finally {
            if (submitBtn) {
                submitBtn.disabled = false;
                if (originalLabel) {
                    submitBtn.textContent = originalLabel;
                }
            }
        }
    }, { signal });

    // Legacy direct-process handler replaced by preview → confirm mapping above.

    async function applyMatches(matches, triggerBtn) {
        clearImportError();

        const applyUrl = panel.dataset.bankImportApplyUrl;
        if (!applyUrl) {
            return;
        }

        const entityId = getImportEntityId();
        if (!entityId) {
            showImportError('Select a booking entity before applying matches.');
            return;
        }

        if (!matches.length) {
            showImportError('Select at least one row with a match or create suggestion.');
            return;
        }

        const originalLabel = triggerBtn?.textContent;
        if (triggerBtn) {
            triggerBtn.disabled = true;
            triggerBtn.textContent = 'Saving…';
        }

        try {
            const response = await apiFetch(applyUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                },
                body: JSON.stringify({
                    business_entity_id: Number(entityId),
                    matches,
                }),
            });
            const payload = parseJson(await response.text());

            if (!response.ok || !payload?.success) {
                const message = payload?.message
                    || payload?.errors?.matches?.[0]
                    || 'Could not apply matches.';
                showImportError(message);
                notifyFormFailure(null, payload, { title: 'Match failed' });
                return;
            }

            const created = payload.transactionsCreated ?? 0;
            const matched = payload.matchedExisting ?? 0;
            const skipped = payload.skipped ?? 0;
            notifyFormSuccess(
                `${matched} matched, ${created} created${skipped ? `, ${skipped} skipped` : ''}.`,
                'Reconciliation applied'
            );
            await refreshTransactionsPanel();
        } catch (error) {
            showImportError(error?.message || 'Could not apply matches.');
        } finally {
            if (triggerBtn) {
                triggerBtn.disabled = false;
                triggerBtn.textContent = originalLabel;
            }
        }
    }

    function entryHasInvalidInvoiceSplit(entryEl) {
        const changePanel = entryEl.querySelector('[data-bank-import-change]');
        const changeOpen = Boolean(changePanel && !changePanel.classList.contains('hidden'));
        if (!changeOpen) {
            return false;
        }
        const selectedIds = selectedInvoiceIds(entryEl.querySelector('[data-bank-import-invoice]'));
        if (!selectedIds.length) {
            return false;
        }

        return !updateInvoiceSplitFooter(entryEl);
    }

    acceptBtn?.addEventListener('click', async () => {
        const matches = collectMatches({ selectedOnly: true });
        const invalidSplit = Array.from(importPanel.querySelectorAll('[data-bank-import-entry]'))
            .filter((entryEl) => {
                const checkbox = entryEl.querySelector('[data-bank-import-select]');
                if (checkbox && !checkbox.checked) {
                    return false;
                }

                return entryHasInvalidInvoiceSplit(entryEl);
            });

        if (invalidSplit.length) {
            showImportError('Fix invoice allocation amounts so they equal the statement credit before accepting.');
            return;
        }

        await applyMatches(matches, acceptBtn);
    }, { signal });

    importPanel.addEventListener('click', async (event) => {
        const alternateBtn = event.target.closest('[data-bank-import-alternate]');
        if (alternateBtn && importPanel.contains(alternateBtn)) {
            const entryEl = alternateBtn.closest('[data-bank-import-entry]');
            if (entryEl) {
                applyAlternateSuggestion(entryEl, alternateBtn);
            }
            return;
        }

        const okBtn = event.target.closest('[data-bank-import-ok]');
        if (!okBtn || !importPanel.contains(okBtn)) {
            return;
        }

        const entryEl = okBtn.closest('[data-bank-import-entry]');
        if (!entryEl) {
            return;
        }

        if (entryHasInvalidInvoiceSplit(entryEl)) {
            showImportError('Fix invoice allocation amounts so they equal the statement credit before accepting.');
            return;
        }

        await applyMatches(collectMatches({ selectedOnly: false, entryEl }), okBtn);
    }, { signal });

    importPanel.addEventListener('input', (event) => {
        const input = event.target.closest('[data-bank-import-find-match]');
        if (!input || !importPanel.contains(input)) {
            return;
        }
        const entryEl = input.closest('[data-bank-import-entry]');
        if (entryEl) {
            applyFindMatchFilter(entryEl);
        }
    }, { signal });

    clearUnmatchedBtn?.addEventListener('click', async () => {
        const unmatchedCount = importPanel.querySelectorAll('[data-bank-import-entry]').length;
        if (unmatchedCount === 0) {
            showImportError('There are no unmatched statement lines to remove.');
            return;
        }

        clearUnmatchedBtn.disabled = true;
        try {
            await clearStatementEntries({ matchStatus: 'unmatched', scope: 'all' });
        } catch (error) {
            showImportError(error?.message || 'Could not remove statement lines.');
        } finally {
            clearUnmatchedBtn.disabled = unmatchedCount === 0;
        }
    }, { signal });

    clearMatchedBtn?.addEventListener('click', async () => {
        if (clearMatchedBtn.disabled) {
            showImportError('There are no matched statement lines to remove.');
            return;
        }

        clearMatchedBtn.disabled = true;
        try {
            await clearStatementEntries({ matchStatus: 'matched', scope: 'all' });
        } catch (error) {
            showImportError(error?.message || 'Could not remove statement lines.');
        } finally {
            clearMatchedBtn.disabled = false;
        }
    }, { signal });

    removeSelectedBtn?.addEventListener('click', async () => {
        const entryIds = selectedUnmatchedEntryIds();
        if (!entryIds.length) {
            showImportError('Select at least one unmatched line to remove.');
            return;
        }

        removeSelectedBtn.disabled = true;
        try {
            await clearStatementEntries({ matchStatus: 'unmatched', scope: 'selected', entryIds });
        } catch (error) {
            showImportError(error?.message || 'Could not remove statement lines.');
        } finally {
            removeSelectedBtn.disabled = false;
        }
    }, { signal });

    loadChartAccounts();
}
