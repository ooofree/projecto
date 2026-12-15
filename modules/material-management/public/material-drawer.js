/*
 * V2.2 material detail drawer.
 *
 * The catalogue stays exactly as it is: this script only fetches a read-only
 * fragment for one material and paints it into a fixed overlay. It never
 * filters, sorts, scrolls or re-renders the table, so closing the drawer returns
 * the user to the same row, filter and scroll position.
 */
(() => {
    'use strict';

    const drawer = document.getElementById('material-drawer');
    if (!drawer) return;

    const panel = drawer.querySelector('.material-drawer__panel');
    const body = drawer.querySelector('[data-material-drawer-body]');
    const cache = new Map();
    const pageState = { trigger: null, materialId: 0, previousOverflow: '' };

    const endpoint = id => `?page=material-detail&id=${encodeURIComponent(id)}`;

    const setBusy = busy => {
        drawer.toggleAttribute('aria-busy', busy);
        body.classList.toggle('is-loading', busy);
    };

    const open = () => {
        if (!drawer.hidden) return;
        pageState.previousOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        drawer.hidden = false;
        drawer.setAttribute('data-open', 'true');
        requestAnimationFrame(() => panel.focus({ preventScroll: true }));
    };

    const close = () => {
        if (drawer.hidden) return;
        drawer.hidden = true;
        drawer.removeAttribute('data-open');
        document.body.style.overflow = pageState.previousOverflow;
        if (pageState.trigger instanceof HTMLElement) {
            pageState.trigger.focus({ preventScroll: true });
        }
    };

    const render = html => {
        body.innerHTML = html;
    };

    const showError = message => {
        render(`<p class="drawer-empty">${message}</p>`);
    };

    const load = async (materialId) => {
        if (cache.has(materialId)) {
            render(cache.get(materialId));
            return;
        }
        setBusy(true);
        showError('加载中…');
        try {
            const response = await fetch(endpoint(materialId), {
                headers: { 'X-Requested-With': 'fetch' },
                credentials: 'same-origin'
            });
            if (!response.ok) {
                throw new Error(response.status === 403
                    ? '没有查看材料详情的权限。'
                    : '材料详情加载失败，请刷新页面后重试。');
            }
            const html = await response.text();
            cache.set(materialId, html);
            render(html);
        } catch (error) {
            showError(error instanceof Error ? error.message : '材料详情加载失败。');
        } finally {
            setBusy(false);
        }
    };

    document.addEventListener('click', event => {
        const trigger = event.target.closest('[data-material-detail]');
        if (trigger) {
            event.preventDefault();
            const materialId = Number(trigger.dataset.materialDetail || 0);
            if (materialId < 1) return;
            pageState.trigger = trigger;
            pageState.materialId = materialId;
            open();
            load(materialId);
            return;
        }
        if (event.target.closest('[data-material-drawer-close]')) {
            event.preventDefault();
            close();
        }
    });

    drawer.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        event.stopPropagation();
        close();
    });

    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !drawer.hidden) {
            close();
        }
    });
})();