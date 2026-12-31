function topicSlugFromLink(link, indexUrl) {
    const url = new URL(link.href, window.location.href);
    const index = new URL(indexUrl, window.location.href);

    return url.origin === index.origin && url.pathname === index.pathname && url.hash
        ? decodeURIComponent(url.hash.slice(1))
        : null;
}

function isPlainClick(event) {
    return event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey;
}

function applySearch(root, query) {
    const results = root.querySelector('[data-help-results]');
    const browse = root.querySelector('[data-help-browse]');
    if (!results || !browse) {
        return;
    }

    const terms = query.toLowerCase().split(/\s+/).filter(Boolean);
    results.hidden = terms.length === 0;
    browse.hidden = terms.length > 0;
    if (terms.length === 0) {
        return;
    }

    const list = results.querySelector('ul');
    const items = Array.from(list.children);
    items.forEach((item, position) => {
        item.dataset.helpOrder ??= String(position);
    });

    let count = 0;
    const ranked = items.map((item) => {
        const matches = terms.every((term) => item.dataset.helpText.includes(term));
        item.hidden = !matches;
        count += matches ? 1 : 0;
        const rank = terms.reduce((total, term) => total
            + (item.dataset.helpTitle.includes(term) ? 3 : 0)
            + (item.dataset.helpKeywords.includes(term) ? 1 : 0), 0);

        return { item, rank, order: Number(item.dataset.helpOrder) };
    });
    ranked.sort((a, b) => b.rank - a.rank || a.order - b.order).forEach(({ item }) => list.appendChild(item));

    results.querySelector('[data-help-results-count]').textContent = count === 0
        ? 'No help topics match your search. Try a different word.'
        : `${count} ${count === 1 ? 'topic' : 'topics'} found`;
}

function bindSearch(root, input, onChange = () => {}) {
    input.addEventListener('input', () => {
        applySearch(root, input.value);
        onChange();
    });

    input.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && input.value.trim()) {
            event.preventDefault();
            root.querySelector('[data-help-result]:not([hidden]) a')?.click();
        } else if (event.key === 'Escape' && input.value) {
            event.preventDefault();
            event.stopPropagation();
            clearSearch(root, input);
        }
    });
}

function clearSearch(root, input) {
    input.value = '';
    applySearch(root, '');
}

function initHelpPage(page) {
    const topics = Array.from(page.querySelectorAll('[data-help-topic]'));
    if (!topics.length) {
        return;
    }

    const input = page.querySelector('[data-help-search]');
    const picker = page.querySelector('[data-help-picker]');
    const navLinks = page.querySelectorAll('[data-help-nav]');

    const show = (slug, scroll = true) => {
        const active = topics.find((topic) => topic.dataset.helpTopic === slug) ?? topics[0];
        const activeSlug = active.dataset.helpTopic;

        clearSearch(page, input);
        topics.forEach((topic) => {
            topic.hidden = topic !== active;
        });
        navLinks.forEach((link) => {
            if (link.dataset.helpNav === activeSlug) {
                link.setAttribute('aria-current', 'page');
            } else {
                link.removeAttribute('aria-current');
            }
        });
        picker.value = activeSlug;

        if (scroll) {
            window.scrollTo({ top: 0 });
        }
    };

    const currentSlug = () => decodeURIComponent(window.location.hash.slice(1));

    bindSearch(page, input);
    window.addEventListener('hashchange', () => show(currentSlug()));
    window.addEventListener('popstate', () => show(currentSlug()));

    page.addEventListener('click', (event) => {
        const link = event.target.closest('a[href]');
        const slug = link && isPlainClick(event) ? topicSlugFromLink(link, window.location.href) : null;
        if (slug) {
            event.preventDefault();
            if (slug !== currentSlug()) {
                window.history.pushState(null, '', `#${slug}`);
            }
            show(slug);
        }
    });

    picker.addEventListener('change', () => {
        window.history.pushState(null, '', `#${picker.value}`);
        show(picker.value);
    });

    show(currentSlug(), false);
    requestAnimationFrame(() => window.scrollTo({ top: 0 }));
}

function activePageTab() {
    const link = document.querySelector('a.tab-link.active[href^="#"]');

    return link ? link.getAttribute('href').slice(1) : window.location.hash.slice(1);
}

function initHelpPanel(panel) {
    const trigger = document.querySelector('[data-help-trigger]');
    if (!trigger) {
        return;
    }

    const body = panel.querySelector('[data-help-body]');
    const input = panel.querySelector('[data-help-search]');
    const fullGuide = panel.querySelector('[data-help-full-guide]');
    const { helpPanelUrl, helpIndexUrl, helpRoute } = panel.dataset;

    let loadedTab = null;
    let requestedTopic = null;
    let controller = null;

    const showTemplate = (name) => {
        body.replaceChildren(panel.querySelector(`template[data-help-${name}]`).content.cloneNode(true));
    };

    const load = async (topic = null) => {
        controller?.abort();
        controller = new AbortController();
        loadedTab = activePageTab();
        requestedTopic = topic;

        const url = new URL(helpPanelUrl, window.location.href);
        url.searchParams.set('route', helpRoute ?? '');
        url.searchParams.set('tab', loadedTab.slice(0, 80));
        if (topic) {
            url.searchParams.set('topic', topic);
        }

        input.value = '';
        showTemplate('loading');

        try {
            const response = await fetch(url, {
                headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' },
                credentials: 'same-origin',
                signal: controller.signal,
            });
            if (!response.ok || response.redirected) {
                throw new Error(`Help request failed (${response.status})`);
            }

            body.innerHTML = await response.text();
            body.scrollTop = 0;

            body.querySelectorAll('a[href]').forEach((link) => {
                if (!topicSlugFromLink(link, helpIndexUrl)) {
                    link.target = '_blank';
                    link.rel = 'noopener';
                }
            });

            const current = body.querySelector('[data-help-content]')?.dataset.helpCurrent;
            fullGuide.href = current ? `${helpIndexUrl}#${current}` : helpIndexUrl;
        } catch (error) {
            if (error.name !== 'AbortError') {
                loadedTab = null;
                showTemplate('error');
            }
        }
    };

    const open = () => {
        panel.hidden = false;
        trigger.setAttribute('aria-expanded', 'true');
        panel.focus({ preventScroll: true });
        if (loadedTab !== activePageTab()) {
            load();
        }
    };

    const close = () => {
        panel.hidden = true;
        trigger.setAttribute('aria-expanded', 'false');
        trigger.focus({ preventScroll: true });
    };

    bindSearch(body, input, () => {
        body.scrollTop = 0;
    });

    trigger.addEventListener('click', (event) => {
        if (!isPlainClick(event)) {
            return;
        }
        event.preventDefault();
        panel.hidden ? open() : close();
    });

    panel.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            event.stopPropagation();
            close();
        }
    });

    panel.addEventListener('click', (event) => {
        if (event.target.closest('[data-help-close]')) {
            close();
            return;
        }
        if (event.target.closest('[data-help-retry]')) {
            load(requestedTopic);
            return;
        }

        const link = event.target.closest('[data-help-body] a[href]');
        const slug = link && isPlainClick(event) ? topicSlugFromLink(link, helpIndexUrl) : null;
        if (slug) {
            event.preventDefault();
            panel.focus({ preventScroll: true });
            load(slug);
        }
    });

    // Follow tab changes on entity and asset pages while the panel is open.
    const followTab = () => {
        setTimeout(() => {
            if (!panel.hidden && !input.value && loadedTab !== null && loadedTab !== activePageTab()) {
                load();
            }
        }, 0);
    };
    document.addEventListener('click', (event) => {
        if (event.target.closest('a.tab-link, a[href^="#tab_"]')) {
            followTab();
        }
    });
    window.addEventListener('hashchange', followTab);
}

export function initHelpGuide() {
    const page = document.querySelector('[data-help-page]');
    if (page) {
        initHelpPage(page);
    }

    const panel = document.querySelector('[data-help-panel]');
    if (panel) {
        initHelpPanel(panel);
    }
}
