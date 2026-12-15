/*
 * V2.2 供应商材料目录交互。
 *
 * 搜索与供应商筛选在本地隐藏行，不请求服务端。新增与行内编辑共用页面里那份
 * 唯一的表单模板（避免每条记录重复整套下拉选项），提交仍走原有
 * material.supplier_material.save。
 */
(() => {
    'use strict';

    const panel = document.querySelector('.sm-panel');
    try {
        if (!panel) return;
        init(panel);
    } catch (error) {
        // 模板或脚本出错时把页面恢复成可用的静态列表，不留下打不开的空壳。
        if (panel) panel.classList.add('sm-panel--plain');
    }

    function init(panel) {
        const rows = Array.from(panel.querySelectorAll('[data-sm-row]'));
        const search = panel.querySelector('[data-sm-search]');
        const supplierFilter = panel.querySelector('[data-sm-supplier]');
        const summary = panel.querySelector('[data-sm-summary]');
        const emptyHint = panel.querySelector('[data-sm-empty]');
        const template = panel.querySelector('[data-sm-form-template]');
        const createSlot = panel.querySelector('[data-sm-create-slot]');
        const createButton = panel.querySelector('[data-sm-create]');
        const defaultCurrency = panel.dataset.smDefaultCurrency || '';
        const total = rows.length;
        const summaryText = summary ? summary.textContent.trim() : '';

        const apply = () => {
            const keyword = (search?.value || '').trim().toLowerCase();
            const supplierId = supplierFilter?.value || '';
            let visible = 0;

            rows.forEach(row => {
                const matchesKeyword = keyword === '' || (row.dataset.search || '').includes(keyword);
                const matchesSupplier = supplierId === '' || row.dataset.supplierId === supplierId;
                const show = matchesKeyword && matchesSupplier;
                row.hidden = !show;
                if (show) visible++;
            });

            if (summary) {
                const filtered = keyword !== '' || supplierId !== '';
                summary.textContent = filtered ? `${visible} / ${total} 条匹配` : summaryText;
            }
            if (emptyHint) emptyHint.hidden = visible !== 0 || total === 0;
        };

        search?.addEventListener('input', apply);
        supplierFilter?.addEventListener('change', apply);

        /* ---- 表单：模板复制 + 回填 ---- */

        const buildFields = () => {
            const fragment = template.content.cloneNode(true);
            return fragment;
        };

        const applyValues = (form, values) => {
            Object.entries(values).forEach(([name, raw]) => {
                const field = form.elements.namedItem(name);
                if (!field) return;
                field.value = raw == null ? '' : String(raw);
            });
        };

        const wireSubmit = form => {
            form.addEventListener('submit', () => {
                const button = form.querySelector('[type="submit"]');
                if (button) {
                    button.disabled = true;
                    button.textContent = '保存中…';
                }
            });
            // 回车即保存：多行文本框里回车仍是换行，输入法组字期间不抢回车。
            form.addEventListener('keydown', event => {
                if (event.key !== 'Enter' || event.isComposing || event.shiftKey) return;
                if (event.target instanceof HTMLTextAreaElement) return;
                event.preventDefault();
                form.requestSubmit();
            });
        };

        const makeButton = (text, className, dataAttr) => {
            const button = document.createElement('button');
            button.type = dataAttr ? 'button' : 'submit';
            button.className = className;
            button.textContent = text;
            if (dataAttr) button.setAttribute(dataAttr, '');
            return button;
        };

        const createForm = () => {
            const form = document.createElement('form');
            form.method = 'post';
            form.className = 'sm-create';
            form.dataset.smCreateForm = '';

            const title = document.createElement('p');
            title.className = 'sm-create__title';
            title.textContent = '新增供应商材料';
            form.append(title);

            const grid = document.createElement('div');
            grid.className = 'sm-form-grid';
            grid.append(buildFields());
            form.append(grid);

            // 服务端靠 action + csrf 认领提交，模板里没有这两个隐藏域，这里补上。
            const meta = panel.querySelector('[data-sm-form-meta]');
            if (meta) form.append(meta.content.cloneNode(true));

            const actions = document.createElement('div');
            actions.className = 'sm-create__actions';
            actions.append(
                makeButton('保存', 'button button-primary'),
                makeButton('取消', 'button button-quiet', 'data-sm-create-cancel')
            );
            form.append(actions);
            wireSubmit(form);

            if (defaultCurrency) {
                const currency = form.elements.namedItem('currency_code');
                if (currency) currency.value = defaultCurrency;
            }

            return form;
        };

        const editForm = values => {
            const form = document.createElement('form');
            form.method = 'post';
            form.className = 'sm-form-grid sm-edit__form';

            const meta = panel.querySelector('[data-sm-form-meta]');
            if (meta) form.append(meta.content.cloneNode(true));

            const idField = document.createElement('input');
            idField.type = 'hidden';
            idField.name = 'supplier_material_id';
            idField.value = values.supplier_material_id || '';
            form.append(idField);

            form.append(buildFields());
            applyValues(form, values);

            const actions = document.createElement('div');
            actions.className = 'sm-edit__actions';
            actions.append(
                makeButton('保存', 'button button-primary'),
                makeButton('取消', 'button button-quiet', 'data-sm-edit-cancel')
            );
            form.append(actions);
            wireSubmit(form);

            return form;
        };

        const lastSupplierId = () => {
            const first = rows[0];
            const anyFilled = rows.find(row => row.dataset.supplierId);
            return (first || anyFilled)?.dataset.supplierId || '';
        };

        const closeCreate = () => {
            if (!createSlot) return;
            createSlot.hidden = true;
            createSlot.replaceChildren();
            if (createButton) {
                createButton.hidden = false;
                createButton.focus({ preventScroll: true });
            }
        };

        const openCreate = () => {
            if (!createSlot) return;
            createSlot.replaceChildren(createForm());
            createSlot.hidden = false;
            if (createButton) createButton.hidden = true;

            const form = createSlot.querySelector('form');
            // 连续录入同一家供应商时不用每次重选。
            const supplier = form?.elements.namedItem('supplier_id');
            if (supplier && lastSupplierId()) supplier.value = lastSupplierId();
            form?.querySelector('input[name="supplier_material_name"]')?.focus({ preventScroll: true });
        };

        createButton?.addEventListener('click', openCreate);

        panel.addEventListener('click', event => {
            if (event.target.closest('[data-sm-create-cancel]')) closeCreate();
        });

        const closeEdit = row => {
            const details = row.querySelector('.sm-edit');
            const slot = row.querySelector('[data-sm-edit-slot]');
            if (details) details.open = false;
            if (slot) {
                slot.hidden = true;
                slot.replaceChildren();
            }
        };

        const openEdit = row => {
            const slot = row.querySelector('[data-sm-edit-slot]');
            if (!slot) return;
            if (!slot.firstElementChild) {
                const values = JSON.parse(row.dataset.smItem || '{}');
                slot.append(editForm(values));
            }
            slot.hidden = false;
            slot.querySelector('input[name="supplier_material_name"]')?.focus({ preventScroll: true });
        };

        rows.forEach(row => {
            const details = row.querySelector('.sm-edit');
            details?.addEventListener('toggle', () => {
                if (details.open) {
                    rows.forEach(other => {
                        if (other !== row) closeEdit(other);
                    });
                    openEdit(row);
                } else {
                    const slot = row.querySelector('[data-sm-edit-slot]');
                    if (slot) {
                        slot.hidden = true;
                        slot.replaceChildren();
                    }
                }
            });
        });

        panel.addEventListener('click', event => {
            const cancel = event.target.closest('[data-sm-edit-cancel]');
            if (!cancel) return;
            const row = cancel.closest('[data-sm-row]');
            if (row) closeEdit(row);
        });

        panel.addEventListener('keydown', event => {
            if (event.key !== 'Escape') return;
            const editing = rows.find(row => row.querySelector('.sm-edit[open]'));
            if (editing) {
                event.preventDefault();
                closeEdit(editing);
                return;
            }
            if (createSlot && !createSlot.hidden) {
                event.preventDefault();
                closeCreate();
            }
        });

        apply();
    }
})();