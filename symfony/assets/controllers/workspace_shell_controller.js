import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = [
        'sidebar',
        'menuButton',
        'mobileMenuButton',
        'palette',
        'paletteInput',
        'searchFrame',
        'resultItem',
        'activityPanel',
        'activityFrame',
        'activityButton',
        'notificationButton',
        'activityCounter',
        'notificationCounter',
        'aiPanel',
        'aiFrame',
        'aiButton',
        'recoveryBanner',
        'recoveryMessage',
    ];

    static values = {
        searchUrl: String,
        activityUrl: String,
        aiUrl: String,
    };

    connect() {
        this.boundKeydown = this.onKeydown.bind(this);
        this.searchTimer = null;
        this.activeResultIndex = -1;
        document.addEventListener('keydown', this.boundKeydown);
        this.desktopViewport = window.matchMedia('(min-width: 651px)');
        this.boundViewportChange = this.syncSidebarViewport.bind(this);
        this.desktopViewport.addEventListener('change', this.boundViewportChange);
        this.syncSidebarViewport();
        this.installRecovery();
    }

    disconnect() {
        document.removeEventListener('keydown', this.boundKeydown);
        this.removeRecovery();
        this.desktopViewport?.removeEventListener('change', this.boundViewportChange);

        if (this.searchTimer !== null) {
            window.clearTimeout(this.searchTimer);
        }
    }

    installRecovery() {
        this.recoveryUncertain = false;
        this.pendingMutation = false;
        this.recoveryHandlers = {
            offline: () => {
                this.recoveryUncertain ||= this.pendingMutation;
                this.showRecovery(this.recoveryUncertain ? 'uncertain' : 'offline');
            },
            online: () => this.showRecovery(this.recoveryUncertain ? 'uncertain' : 'reconnected'),
            submit: event => {
                const form = event.target;
                if (!(form instanceof HTMLFormElement) || form.method.toLowerCase() === 'get') return;
                if (!navigator.onLine) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    this.showRecovery(this.recoveryUncertain ? 'uncertain' : 'offline');
                    return;
                }
                // A previous response was lost. Do not automatically replay; keep the
                // original values and require a fresh read before another mutation.
                if (this.recoveryUncertain) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    this.showRecovery('uncertain');
                    return;
                }
                this.pendingMutation = true;
            },
            request: event => {
                const method = String(event.detail?.fetchOptions?.method || 'GET').toUpperCase();
                if (method !== 'GET' && method !== 'HEAD') this.pendingMutation = true;
            },
            failure: () => {
                this.recoveryUncertain ||= this.pendingMutation;
                this.pendingMutation = false;
                this.showRecovery(this.recoveryUncertain ? 'uncertain' : 'unavailable');
            },
            response: event => {
                const status = event.detail?.fetchResponse?.statusCode;
                if (status >= 500) {
                    this.recoveryUncertain ||= this.pendingMutation;
                    this.showRecovery(this.recoveryUncertain ? 'uncertain' : 'unavailable');
                }
                this.pendingMutation = false;
            },
            bfcache: event => {
                // Session/tenant may have changed in a second tab. Never present a
                // restored workspace snapshot as current authorization.
                if (event.persisted) {
                    if (navigator.onLine) window.location.reload();
                    else this.showRecovery('offline');
                }
            },
        };
        window.addEventListener('offline', this.recoveryHandlers.offline);
        window.addEventListener('online', this.recoveryHandlers.online);
        window.addEventListener('pageshow', this.recoveryHandlers.bfcache);
        document.addEventListener('submit', this.recoveryHandlers.submit, true);
        document.addEventListener('turbo:before-fetch-request', this.recoveryHandlers.request);
        document.addEventListener('turbo:fetch-request-error', this.recoveryHandlers.failure);
        document.addEventListener('turbo:before-fetch-response', this.recoveryHandlers.response);
        if (!navigator.onLine) this.recoveryHandlers.offline();
    }

    removeRecovery() {
        const handlers = this.recoveryHandlers;
        if (!handlers) return;
        window.removeEventListener('offline', handlers.offline);
        window.removeEventListener('online', handlers.online);
        window.removeEventListener('pageshow', handlers.bfcache);
        document.removeEventListener('submit', handlers.submit, true);
        document.removeEventListener('turbo:before-fetch-request', handlers.request);
        document.removeEventListener('turbo:fetch-request-error', handlers.failure);
        document.removeEventListener('turbo:before-fetch-response', handlers.response);
        this.recoveryHandlers = null;
    }

    showRecovery(state) {
        if (!this.hasRecoveryBannerTarget || !this.hasRecoveryMessageTarget) return;
        const messages = this.recoveryBannerTarget.dataset;
        this.recoveryBannerTarget.dataset.state = state;
        this.recoveryMessageTarget.textContent = messages[state] || messages.unavailable;
        this.recoveryBannerTarget.hidden = false;
    }

    reloadRecovery() {
        if (!navigator.onLine) {
            this.showRecovery('offline');
            return;
        }
        // A reload is an explicit read rather than a replay of a mutation.
        const dirty = this.element.querySelector('[data-form-dirty="true"]');
        if (dirty && !window.confirm(this.recoveryBannerTarget.dataset.leave)) return;
        window.location.assign(window.location.href);
    }

    submitLocale(event) {
        if (event.target?.name === 'locale') {
            event.currentTarget.requestSubmit();
        }
    }

    syncSidebarViewport() {
        this.sidebarTarget.classList.remove('is-mobile-open');
        this.sidebarReturnFocus = null;
        if (this.hasMenuButtonTarget) {
            const expanded = this.desktopViewport.matches && !this.element.classList.contains('is-desktop-collapsed');
            this.menuButtonTarget.setAttribute('aria-expanded', String(expanded));
        }
        if (this.hasMobileMenuButtonTarget) this.mobileMenuButtonTarget.setAttribute('aria-expanded', 'false');
    }

    toggleSidebar() {
        if (this.desktopViewport.matches) {
            const collapsed = this.element.classList.toggle('is-desktop-collapsed');
            if (this.hasMenuButtonTarget) this.menuButtonTarget.setAttribute('aria-expanded', String(!collapsed));
            return;
        }
        const open = !this.sidebarTarget.classList.contains('is-mobile-open');
        this.setSidebarOpen(open);
    }

    openSidebar() {
        this.setSidebarOpen(true);
    }

    closeSidebar() {
        this.setSidebarOpen(false);
    }

    setSidebarOpen(open) {
        if (this.desktopViewport?.matches) return;
        const wasOpen = this.sidebarTarget.classList.contains('is-mobile-open');
        if (open && !wasOpen) this.sidebarReturnFocus = document.activeElement;
        this.sidebarTarget.classList.toggle('is-mobile-open', open);
        if (open && !wasOpen) this.sidebarTarget.querySelector('.cos-shell__nav-close')?.focus();
        if (!open && wasOpen) {
            const previous = this.sidebarReturnFocus;
            this.sidebarReturnFocus = null;
            if (previous?.isConnected && previous.getClientRects().length) previous.focus();
            else if (this.hasMenuButtonTarget) this.menuButtonTarget.focus();
        }

        if (this.hasMenuButtonTarget) {
            this.menuButtonTarget.setAttribute('aria-expanded', String(open));
        }
        if (this.hasMobileMenuButtonTarget) {
            this.mobileMenuButtonTarget.setAttribute('aria-expanded', String(open));
        }
    }


    openAI() {
        if (!this.hasAiPanelTarget || !this.hasAiFrameTarget || !this.hasAiUrlValue) {
            return;
        }

        const url = new URL(this.aiUrlValue, window.location.origin);
        const workspace = this.element.querySelector('[data-workspace-id]');
        if (workspace) {
            const workspaceId = workspace.dataset.workspaceId || '';
            const entityKey = workspace.dataset.workspacePlatformEntityKeyValue || '';
            if (workspaceId !== '') {
                url.searchParams.set('workspace', workspaceId);
            }
            if (entityKey !== '') {
                url.searchParams.set('entity', entityKey);
            }
        }

        this.aiPanelTarget.hidden = false;
        document.body.dataset.cosAiOpen = 'true';
        this.aiFrameTarget.setAttribute('src', url.toString());

        if (this.hasAiButtonTarget) {
            this.aiButtonTarget.setAttribute('aria-expanded', 'true');
        }
    }

    closeAI() {
        if (!this.hasAiPanelTarget) {
            return;
        }

        this.aiPanelTarget.hidden = true;
        delete document.body.dataset.cosAiOpen;

        if (this.hasAiButtonTarget) {
            this.aiButtonTarget.setAttribute('aria-expanded', 'false');
        }
    }

    aiLoaded() {
        if (!this.hasAiFrameTarget) {
            return;
        }

        this.aiFrameTarget.removeAttribute('aria-busy');
    }

    openActivityCenter() {
        this.openActivitySurface('activity');
    }

    openNotifications() {
        this.openActivitySurface('notifications');
    }

    openActivitySurface(tab) {
        if (!this.hasActivityPanelTarget || !this.hasActivityFrameTarget || !this.hasActivityUrlValue) {
            return;
        }

        const url = new URL(this.activityUrlValue, window.location.origin);
        url.searchParams.set('tab', tab);

        this.activityPanelTarget.hidden = false;
        document.body.dataset.cosActivityCenterOpen = 'true';
        this.activityFrameTarget.setAttribute('src', url.toString());

        if (this.hasActivityButtonTarget) {
            this.activityButtonTarget.setAttribute('aria-expanded', String(tab === 'activity'));
        }
        if (this.hasNotificationButtonTarget) {
            this.notificationButtonTarget.setAttribute('aria-expanded', String(tab === 'notifications'));
        }
    }

    closeActivityCenter() {
        if (!this.hasActivityPanelTarget) {
            return;
        }

        this.activityPanelTarget.hidden = true;
        delete document.body.dataset.cosActivityCenterOpen;

        if (this.hasActivityButtonTarget) {
            this.activityButtonTarget.setAttribute('aria-expanded', 'false');
        }
        if (this.hasNotificationButtonTarget) {
            this.notificationButtonTarget.setAttribute('aria-expanded', 'false');
        }
    }

    activityCenterLoaded() {
        if (!this.hasActivityFrameTarget) {
            return;
        }

        const meta = this.activityFrameTarget.querySelector('[data-activity-center-meta]');
        if (!meta) {
            return;
        }

        this.updateCounter(
            this.hasActivityCounterTarget ? this.activityCounterTarget : null,
            Number.parseInt(meta.dataset.activityCount || '0', 10),
        );
        this.updateCounter(
            this.hasNotificationCounterTarget ? this.notificationCounterTarget : null,
            Number.parseInt(meta.dataset.notificationCount || '0', 10),
        );
    }

    refreshActivityCenter() {
        if (!this.hasActivityFrameTarget) {
            return;
        }

        const src = this.activityFrameTarget.getAttribute('src');
        if (src) {
            this.activityFrameTarget.setAttribute('src', src);
        }
    }

    updateCounter(target, count) {
        if (!target) {
            return;
        }

        const normalized = Number.isFinite(count) && count > 0 ? count : 0;
        target.hidden = normalized === 0;
        target.textContent = normalized > 99 ? '99+' : String(normalized);
    }

    openPalette() {
        if (!this.paletteTarget.hidden) return;
        this.paletteReturnFocus = document.activeElement;
        this.paletteTarget.hidden = false;
        document.body.dataset.cosCommandOpen = 'true';
        this.paletteInputTarget.value = '';
        this.activeResultIndex = -1;
        this.loadSearch('');

        window.requestAnimationFrame(() => this.paletteInputTarget.focus());
    }

    closePalette() {
        if (this.paletteTarget.hidden) return;
        this.paletteTarget.hidden = true;
        delete document.body.dataset.cosCommandOpen;
        this.activeResultIndex = -1;
        this.clearResultSelection();
        const previous = this.paletteReturnFocus;
        this.paletteReturnFocus = null;
        if (previous && previous.isConnected && typeof previous.focus === 'function') {
            previous.focus();
        }
    }

    searchPalette() {
        if (this.searchTimer !== null) {
            window.clearTimeout(this.searchTimer);
        }

        const query = this.paletteInputTarget.value.trim();
        this.searchTimer = window.setTimeout(() => {
            this.loadSearch(query);
        }, 160);
    }

    loadSearch(query) {
        if (!this.hasSearchFrameTarget || !this.hasSearchUrlValue) {
            return;
        }

        const url = new URL(this.searchUrlValue, window.location.origin);
        if (query !== '') {
            url.searchParams.set('q', query);
        }

        this.searchFrameTarget.setAttribute('aria-busy', 'true');
        this.searchFrameTarget.setAttribute('src', url.toString());
    }

    searchLoaded() {
        if (this.hasSearchFrameTarget) {
            this.searchFrameTarget.setAttribute('aria-busy', 'false');
        }

        this.activeResultIndex = -1;
        this.clearResultSelection();
    }

    moveSelection(delta) {
        const items = this.resultItemTargets;
        if (items.length === 0) {
            return;
        }

        this.activeResultIndex += delta;
        if (this.activeResultIndex < 0) {
            this.activeResultIndex = items.length - 1;
        }
        if (this.activeResultIndex >= items.length) {
            this.activeResultIndex = 0;
        }

        items.forEach((item, index) => {
            const active = index === this.activeResultIndex;
            item.classList.toggle('is-selected', active);
            item.setAttribute('aria-selected', String(active));

            if (active) {
                item.scrollIntoView({ block: 'nearest' });
            }
        });
    }

    activateSelection() {
        const item = this.resultItemTargets[this.activeResultIndex];
        if (!item) {
            return false;
        }

        item.click();
        return true;
    }

    clearResultSelection() {
        this.resultItemTargets.forEach((item) => {
            item.classList.remove('is-selected');
            item.setAttribute('aria-selected', 'false');
        });
    }

    onKeydown(event) {
        const tagName = document.activeElement?.tagName;
        const editing = ['INPUT', 'TEXTAREA', 'SELECT'].includes(tagName);
        const paletteOpen = !this.paletteTarget.hidden;

        if (this.sidebarTarget.classList.contains('is-mobile-open') && !paletteOpen && event.key === 'Tab') {
            const focusable = [...this.sidebarTarget.querySelectorAll('button:not([disabled]),a[href],summary,select:not([disabled])')]
                .filter(node => node.getClientRects().length > 0 && getComputedStyle(node).visibility === 'visible');
            if (focusable.length > 0) {
                const first = focusable[0], last = focusable.at(-1);
                if (!this.sidebarTarget.contains(document.activeElement) || (event.shiftKey && document.activeElement === first) || (!event.shiftKey && document.activeElement === last)) {
                    event.preventDefault();
                    (event.shiftKey ? last : first).focus();
                }
            }
            return;
        }

        if (
            (event.key === '/' && !editing && !event.metaKey && !event.ctrlKey && !event.altKey)
            || ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k')
        ) {
            event.preventDefault();
            this.openPalette();
            return;
        }

        if (paletteOpen && event.key === 'Tab') {
            // Keep keyboard focus inside the actual dialog while it is open.
            const focusable = [...this.paletteTarget.querySelectorAll(
                'input:not([disabled]),button:not([disabled]),a[href]:not([aria-disabled="true"])',
            )].filter(node => node.getClientRects().length > 0);
            if (focusable.length > 0) {
                const first = focusable[0];
                const last = focusable[focusable.length - 1];
                if (event.shiftKey && document.activeElement === first) {
                    event.preventDefault();
                    last.focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                    event.preventDefault();
                    first.focus();
                }
            }
            return;
        }

        if (paletteOpen && event.key === 'ArrowDown') {
            event.preventDefault();
            this.moveSelection(1);
            return;
        }

        if (paletteOpen && event.key === 'ArrowUp') {
            event.preventDefault();
            this.moveSelection(-1);
            return;
        }

        if (paletteOpen && event.key === 'Enter' && this.activeResultIndex >= 0) {
            event.preventDefault();
            this.activateSelection();
            return;
        }

        if (event.key === 'Escape') {
            if (paletteOpen) {
                this.closePalette();
            }

            if (this.hasActivityPanelTarget && !this.activityPanelTarget.hidden) {
                this.closeActivityCenter();
            }

            if (this.hasAiPanelTarget && !this.aiPanelTarget.hidden) {
                this.closeAI();
            }

            if (this.sidebarTarget.classList.contains('is-mobile-open')) {
                this.closeSidebar();
            }
        }
    }
}
