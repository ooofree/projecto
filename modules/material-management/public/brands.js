/*
 * V2.2 品牌目录交互。
 *
 * 搜索只读 data-search 在本地隐藏行，不请求服务端；新增与编辑都是同页展开，
 * 提交仍是原有 material.brand.save / material.brand.delete 动作。
 * 点击品牌名另外打开只读详情抽屉（片段由 GET brand-detail 提供）。
 */
(() => {
    'use strict';

    const panel = document.querySelector('.brand-panel');
    if (!panel) return;

    const rows = Array.from(panel.querySelectorAll('[data-brand-row]'));
    const search = panel.querySelector('[data-brand-search]');
    const summary = panel.querySelector('[data-brand-summary]');
    const emptyHint = panel.querySelector('[data-brand-empty]');
    const total = rows.length;
    const summaryText = summary ? summary.textContent.trim() : '';

    const apply = () => {
        const keyword = (search?.value || '').trim().toLowerCase();
        let visible = 0;

        rows.forEach(row => {
            const show = keyword === '' || (row.dataset.search || '').toLowerCase().includes(keyword);
            row.hidden = !show;
            if (show) visible++;
        });

        if (summary) {
            summary.textContent = keyword === '' ? summaryText : `${visible} / ${total} 个品牌匹配`;
        }
        if (emptyHint) emptyHint.hidden = visible !== 0 || total === 0;
    };

    search?.addEventListener('input', apply);

    // 新增：按钮展开，取消收起并清空，保持单页无弹窗。
    const createForm = panel.querySelector('[data-brand-create-form]');
    const createButton = panel.querySelector('[data-brand-create]');
    const createCancel = panel.querySelector('[data-brand-create-cancel]');

    createButton?.addEventListener('click', () => {
        createForm.hidden = false;
        createButton.hidden = true;
        createForm.querySelector('input[name="brand_name"]')?.focus({ preventScroll: true });
    });

    createCancel?.addEventListener('click', () => {
        createForm.hidden = true;
        createForm.reset();
        createButton.hidden = false;
        createButton.focus({ preventScroll: true });
    });

    // 编辑：同一时间只展开一行，避免长表单把列表撑开。
    const editBlocks = Array.from(panel.querySelectorAll('.brand-edit'));
    editBlocks.forEach(block => {
        block.addEventListener('toggle', () => {
            if (!block.open) return;
            editBlocks.forEach(other => {
                if (other !== block) other.open = false;
            });
        });
    });

    apply();

    /* ---- 品牌详情抽屉 ---- */

    const drawer = document.getElementById('brand-drawer');
    if (!drawer) return;

    const drawerPanel = drawer.querySelector('.material-drawer__panel');
    const drawerBody = drawer.querySelector('[data-brand-drawer-body]');
    const cache = new Map();
    const drawerState = { trigger: null, previousOverflow: '', brandId: '' };

    const endpoint = id => `?page=brand-detail&id=${encodeURIComponent(id)}`;

    const setBusy = busy => {
        drawer.toggleAttribute('aria-busy', busy);
        drawerBody.classList.toggle('is-loading', busy);
    };

    const openDrawer = () => {
        if (!drawer.hidden) return;
        drawerState.previousOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        drawer.hidden = false;
        drawer.setAttribute('data-open', 'true');
        requestAnimationFrame(() => drawerPanel.focus({ preventScroll: true }));
    };

    const closeDrawer = () => {
        if (drawer.hidden) return;
        drawer.hidden = true;
        drawer.removeAttribute('data-open');
        document.body.style.overflow = drawerState.previousOverflow;
        if (drawerState.trigger) drawerState.trigger.focus({ preventScroll: true });
        drawerState.trigger = null;
    };

    const render = html => {
        drawerBody.innerHTML = html;
        const heading = drawerBody.querySelector('.drawer-title');
        if (heading) drawer.setAttribute('aria-label', heading.textContent.trim());
    };

    const fail = message => {
        render(`<p class="drawer-empty">${message}</p>`);
    };

    const fetchFragment = async url => {
        const response = await fetch(url, {
            headers: { 'X-Requested-With': 'fetch' },
            credentials: 'same-origin',
        });
        if (!response.ok) throw new Error(`HTTP ${response.status}`);
        const html = await response.text();
        // 会话过期时服务端会跳登录页并返回 200，这里用片段标记兜底，避免把登录页塞进抽屉。
        if (!html.includes('class="drawer-head"')) throw new Error('unexpected payload');
        return html;
    };

    const load = async trigger => {
        const id = trigger.dataset.brandDetail;
        drawerState.trigger = trigger;
        drawerState.brandId = id;
        openDrawer();
        if (cache.has(id)) {
            render(cache.get(id));
            return;
        }

        setBusy(true);
        fail('加载中…');
        try {
            render(await fetchFragment(endpoint(id)));
        } catch (error) {
            fail('加载失败，请关闭抽屉后重试。');
        } finally {
            setBusy(false);
        }
    };

    /* ---- 抽屉内：编辑供应商材料（二级视图，仍在同一抽屉里） ---- */

    const showBrand = async (brandId, notice) => {
        const html = cache.has(brandId) ? cache.get(brandId) : await fetchFragment(endpoint(brandId));
        cache.set(brandId, html);
        render(html);
        if (notice) {
            const note = document.createElement('p');
            note.className = 'drawer-note';
            note.setAttribute('data-drawer-notice', '');
            note.textContent = notice;
            drawerBody.prepend(note);
        }
    };

    const openEdit = async id => {
        setBusy(true);
        fail('加载中…');
        try {
            const url = `?page=supplier-material-edit&id=${encodeURIComponent(id)}&brand=${encodeURIComponent(drawerState.brandId || '')}`;
            render(await fetchFragment(url));
        } catch (error) {
            fail('编辑表单加载失败，请关闭抽屉后重试。');
        } finally {
            setBusy(false);
        }
    };

    const submitEdit = async form => {
        const submit = form.querySelector('[type="submit"]');
        submit?.setAttribute('disabled', 'disabled');
        setBusy(true);
        try {
            const response = await fetch(window.location.pathname + window.location.search, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'fetch' },
            });
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const html = await response.text();
            if (!html.includes('class="drawer-head"')) throw new Error('unexpected payload');

            if (html.includes('data-supplier-material-form')) {
                // 校验没过：表单原样回来，错误提示就在顶部。
                render(html);
                return;
            }

            // 保存成功：服务端回写刷新后的品牌详情，品牌可能已被改成别的。
            cache.clear();
            render(html);
        } catch (error) {
            fail('保存失败，请关闭抽屉后重试。');
        } finally {
            setBusy(false);
            submit?.removeAttribute('disabled');
        }
    };

    drawerBody.addEventListener('click', event => {
        const edit = event.target.closest('[data-supplier-material-edit]');
        if (edit) {
            openEdit(edit.dataset.supplierMaterialEdit);
            return;
        }
        if (event.target.closest('[data-supplier-material-cancel]')) {
            showBrand(drawerState.brandId).catch(() => fail('返回失败，请关闭抽屉后重试。'));
        }
    });

    drawerBody.addEventListener('submit', event => {
        const form = event.target.closest('[data-supplier-material-form]');
        if (!form) return;
        event.preventDefault();
        submitEdit(form);
    });

    panel.querySelectorAll('[data-brand-detail]').forEach(trigger => {
        trigger.addEventListener('click', () => load(trigger));
    });

    drawer.querySelectorAll('[data-brand-drawer-close]').forEach(button => {
        button.addEventListener('click', closeDrawer);
    });

    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !drawer.hidden) {
            event.preventDefault();
            closeDrawer();
        }
    });
})();