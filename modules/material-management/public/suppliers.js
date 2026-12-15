/*
 * V2.2 供应商目录交互。
 *
 * 搜索与国家筛选只读 data-* 属性并在本地隐藏卡片，不请求服务端、不改路由；
 * 「新增供应商」是同一页面内的表单展开，提交仍是原有 POST 动作。
 */
(() => {
    'use strict';

    const panel = document.querySelector('.supplier-panel');
    if (!panel) return;

    const grid = panel.querySelector('[data-supplier-grid]');
    const cards = grid ? Array.from(grid.querySelectorAll('[data-supplier-card]')) : [];
    const search = panel.querySelector('[data-supplier-search]');
    const country = panel.querySelector('[data-supplier-country]');
    const countLabel = panel.querySelector('[data-supplier-count]');
    const emptyHint = panel.querySelector('[data-supplier-empty]');

    const apply = () => {
        const keyword = (search?.value || '').trim().toLowerCase();
        const code = (country?.value || '').trim().toUpperCase();
        let visible = 0;

        cards.forEach(card => {
            const text = (card.dataset.search || '').toLowerCase();
            const matchText = keyword === '' || text.includes(keyword);
            const matchCountry = code === '' || (card.dataset.country || '') === code;
            const show = matchText && matchCountry;
            card.hidden = !show;
            if (show) visible++;
        });

        if (countLabel) {
            countLabel.textContent = keyword === '' && code === ''
                ? `${cards.length} 家`
                : `${visible} / ${cards.length} 家`;
        }
        if (emptyHint) emptyHint.hidden = visible !== 0 || cards.length === 0;
    };

    search?.addEventListener('input', apply);
    country?.addEventListener('change', apply);

    // 国家下拉：目录只在页面存一份 JSON，编辑卡片里的 select 按需展开，
    // 避免每张卡片重复几十个 option。脚本不可用时仍保留当前国家这一项。
    let catalog = null;
    try {
        catalog = JSON.parse(panel.dataset.countryCatalog || '{}');
    } catch (error) {
        catalog = null;
    }

    if (catalog && Object.keys(catalog).length > 0) {
        panel.querySelectorAll('[data-country-select]').forEach(select => {
            if (select.options.length > 1) return;
            const selected = select.dataset.selected || '';
            select.textContent = '';
            Object.entries(catalog).forEach(([code, name]) => {
                const option = document.createElement('option');
                option.value = code;
                option.textContent = name;
                if (code === selected) option.selected = true;
                select.appendChild(option);
            });
            if (selected === '') select.selectedIndex = 0;
        });
    }

    // 新增表单：按钮展开，取消收起，保持单页、无弹窗。
    const createForm = panel.querySelector('[data-supplier-create-form]');
    const createButton = panel.querySelector('[data-supplier-create]');
    const createCancel = panel.querySelector('[data-supplier-create-cancel]');

    createButton?.addEventListener('click', () => {
        createForm.hidden = false;
        createButton.hidden = true;
        createForm.querySelector('input[name="supplier_name"]')?.focus({ preventScroll: true });
        createForm.scrollIntoView({ block: 'nearest' });
    });

    createCancel?.addEventListener('click', () => {
        createForm.hidden = true;
        createForm.reset();
        createButton.hidden = false;
        createButton.focus({ preventScroll: true });
    });

    // 编辑档案：同一时间只展开一张卡片，避免多张长表单同时撑开页面。
    const editBlocks = Array.from(panel.querySelectorAll('.supplier-edit'));
    editBlocks.forEach(block => {
        block.addEventListener('toggle', () => {
            if (!block.open) return;
            editBlocks.forEach(other => {
                if (other !== block) other.open = false;
            });
        });
    });

    apply();
})();