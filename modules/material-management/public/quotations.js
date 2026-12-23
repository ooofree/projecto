/*
 * V2.2 材料报价交互。
 *
 * 按材料分组比价：搜索可以命中材料名（整组显示）或供应商/材料名（只显示命中行）；
 * 新增可带入当前材料，编辑在该行下方原地展开，提交仍走 material.quotation.save。
 */
(() => {
    'use strict';

    const panel = document.querySelector('.quote-panel');
    if (!panel) return;

    const groups = Array.from(panel.querySelectorAll('[data-quote-group]'));
    const rows = Array.from(panel.querySelectorAll('[data-quote-row]'));
    const search = panel.querySelector('[data-quote-search]');
    const summary = panel.querySelector('[data-quote-summary]');
    const emptyHint = panel.querySelector('[data-quote-empty]');
    const template = panel.querySelector('[data-quote-form-template]');
    const createSlot = panel.querySelector('[data-quote-create-slot]');
    const createButton = panel.querySelector('[data-quote-create]');
    const total = rows.length;
    const summaryText = summary ? summary.textContent.trim() : '';

    const apply = () => {
        const keyword = (search?.value || '').trim().toLowerCase();
        let visibleRows = 0;
        let visibleGroups = 0;

        groups.forEach(group => {
            const groupMatches = keyword === '' || (group.dataset.search || '').includes(keyword);
            let groupVisibleRows = 0;

            group.querySelectorAll('[data-quote-row]').forEach(row => {
                const show = groupMatches || (row.dataset.search || '').includes(keyword);
                row.hidden = !show;
                if (show) groupVisibleRows++;
            });

            group.hidden = groupVisibleRows === 0;
            if (groupVisibleRows > 0) {
                visibleGroups++;
                visibleRows += groupVisibleRows;
            }
        });

        if (summary) {
            summary.textContent = keyword === ''
                ? summaryText
                : `${visibleRows} 条匹配 · ${visibleGroups} 个材料`;
        }
        if (emptyHint) emptyHint.hidden = visibleRows !== 0 || total === 0;
    };

    search?.addEventListener('input', apply);

    /* ---- 含税价实时预览 ----
     * 录入的一律是不含税单价；含税价 = 不含税单价 × (1+税率)，只在税率输入框右侧实时显示，不入库。 */
    const money = value => value.toLocaleString('zh-CN', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

    const updatePricePreview = form => {
        const hint = form.querySelector('[data-quote-tax-preview]');
        if (!hint) return;
        const rawPrice = form.elements.namedItem('purchase_unit_price')?.value ?? '';
        const rawRate = form.elements.namedItem('confirmed_tax_rate')?.value ?? '';
        const price = Number.parseFloat(rawPrice);
        const rate = Number.parseFloat(rawRate);
        const currency = form.elements.namedItem('currency_code')?.value ?? '';
        // 没填税率、填 0、或单价还没填时，无含税价可算：整块隐藏，避免出现 0.00 的误导。
        if (!rawPrice || !Number.isFinite(price) || !rawRate || !Number.isFinite(rate) || rate <= 0) {
            hint.textContent = '';
            hint.hidden = true;
            return;
        }
        hint.textContent = `含税 ${money(price * (1 + rate / 100))}${currency ? ' ' + currency : ''}`;
        hint.hidden = false;
    };

    panel.addEventListener('input', event => {
        if (!event.target.closest('[name="purchase_unit_price"], [name="confirmed_tax_rate"], [name="currency_code"]')) return;
        const form = event.target.closest('form');
        if (form) updatePricePreview(form);
    });

    panel.addEventListener('change', event => {
        if (!event.target.closest('[name="currency_code"]')) return;
        const form = event.target.closest('form');
        if (form) updatePricePreview(form);
    });

    /* ---- 表单 ---- */

    const makeButton = (text, className, attr) => {
        const button = document.createElement('button');
        button.type = attr ? 'button' : 'submit';
        button.className = className;
        button.textContent = text;
        if (attr) button.setAttribute(attr, '');
        return button;
    };

    const makeForm = className => {
        const form = document.createElement('form');
        form.method = 'post';
        form.className = className;

        const meta = panel.querySelector('[data-sm-form-meta]');
        if (meta) form.append(meta.content.cloneNode(true));

        return form;
    };

    const applyValues = (form, values) => {
        Object.entries(values).forEach(([name, raw]) => {
            const field = form.elements.namedItem(name);
            if (!field) return;
            if (field instanceof HTMLSelectElement && ![...field.options].some(o => o.value === String(raw))) return;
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
        form.addEventListener('keydown', event => {
            if (event.key !== 'Enter' || event.isComposing || event.shiftKey) return;
            if (event.target instanceof HTMLTextAreaElement) return;
            event.preventDefault();
            form.requestSubmit();
        });
    };

    const buildCreate = materialId => {
        const form = makeForm('quote-create');
        const title = document.createElement('p');
        title.className = 'quote-create__title';
        title.textContent = '新增报价';

        const grid = document.createElement('div');
        grid.className = 'quote-form-grid';
        grid.append(template.content.cloneNode(true));
        form.append(title, grid);

        const actions = document.createElement('div');
        actions.className = 'quote-create__actions';
        actions.append(
            makeButton('保存报价', 'button button-primary'),
            makeButton('取消', 'button button-quiet', 'data-quote-create-cancel')
        );
        form.append(actions);
        wireSubmit(form);

        if (materialId) {
            const materialSelect = form.elements.namedItem('material_id');
            if (materialSelect) materialSelect.value = materialId;
        }

        return form;
    };

    const buildEdit = values => {
        const form = makeForm('quote-form-grid quote-edit__form');

        ['quotation_id', 'version'].forEach(name => {
            const field = document.createElement('input');
            field.type = 'hidden';
            field.name = name;
            field.value = values[name] ?? '';
            form.append(field);
        });

        form.append(template.content.cloneNode(true));
        applyValues(form, values);

        // 后端不允许改报价所属材料：锁定选择器，用隐藏域把材料带过去。
        const materialSelect = form.elements.namedItem('material_id');
        if (materialSelect) {
            materialSelect.disabled = true;
            const hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = 'material_id';
            hidden.value = materialSelect.value;
            form.append(hidden);
        }

        const actions = document.createElement('div');
        actions.className = 'quote-edit__actions';
        actions.append(
            makeButton('保存并递增版本', 'button button-primary'),
            makeButton('取消', 'button button-quiet', 'data-quote-edit-cancel')
        );

        if (values.quotation_id) {
            // 删除放在展开区，避免行内动作太多；服务端会拦掉已关联样品的报价。
            const remove = makeButton('删除该报价', 'button button-quiet', 'data-quote-delete');
            actions.append(remove);
        }

        form.append(actions);
        wireSubmit(form);

        return form;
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

    const openCreate = materialId => {
        if (!createSlot) return;
        createSlot.replaceChildren(buildCreate(materialId));
        createSlot.hidden = false;
        if (createButton) createButton.hidden = true;
        const focusTarget = createSlot.querySelector('select[name="supplier_material_id"]')
            ?? createSlot.querySelector('input[name="purchase_unit_price"]');
        focusTarget?.focus({ preventScroll: true });
    };

    createButton?.addEventListener('click', () => openCreate());

    const closeEdit = row => {
        const details = row.querySelector('.quote-edit');
        if (details) details.open = false;
        const slot = row.closest('[data-quote-group]')?.querySelector('[data-quote-edit-slot]');
        if (slot) {
            slot.hidden = true;
            slot.replaceChildren();
        }
    };

    const openEdit = row => {
        const slot = row.closest('[data-quote-group]')?.querySelector('[data-quote-edit-slot]');
        if (!slot) return;
        const form = buildEdit(JSON.parse(row.dataset.quoteItem || '{}'));
        // 表单上方点明正在改哪一条，避免同组多行时认错。
        const heading = document.createElement('p');
        heading.className = 'quote-edit__title';
        const label = row.querySelector('.quote-row__supplier')?.textContent?.trim() ?? '';
        heading.textContent = `编辑报价 · ${label}`;
        slot.replaceChildren(heading, form);
        slot.hidden = false;
        updatePricePreview(form);
        form.querySelector('input[name="purchase_unit_price"]')?.focus({ preventScroll: true });
    };

    rows.forEach(row => {
        const details = row.querySelector('.quote-edit');
        details?.addEventListener('toggle', () => {
            if (details.open) {
                rows.forEach(other => {
                    if (other === row) return;
                    const otherDetails = other.querySelector('.quote-edit');
                    if (otherDetails?.open) otherDetails.open = false;
                    else closeEdit(other);
                });
                openEdit(row);
            } else {
                closeEdit(row);
            }
        });

        // 窄屏把「操作」列收起来后，点整行即展开编辑面板。
        row.addEventListener('click', event => {
            if (!details) return;
            if (event.target.closest('button, a, input, select, summary, details, form')) return;
            if (details.open) return;
            details.open = true;
        });
    });

    // 组头的「为该材料加报价」：直接带到新增表单，省一次选材料。
    panel.addEventListener('click', event => {
        const addFor = event.target.closest('[data-quote-add-for]');
        if (addFor) {
            openCreate(addFor.dataset.quoteAddFor);
            createSlot?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            return;
        }
        if (event.target.closest('[data-quote-create-cancel]')) {
            closeCreate();
            return;
        }
        const remove = event.target.closest('[data-quote-delete]');
        if (remove) {
            const form = remove.closest('form');
            if (form && window.confirm('确定删除这条报价？已关联样品的报价无法删除。')) {
                const quotationId = form.elements.namedItem('quotation_id')?.value ?? '';
                const deleteForm = document.createElement('form');
                deleteForm.method = 'post';
                deleteForm.hidden = true;
                deleteForm.innerHTML = form.querySelector('input[name="csrf_token"]').outerHTML
                    + '<input type="hidden" name="action" value="material.quotation.delete">'
                    + `<input type="hidden" name="quotation_id" value="${quotationId}">`;
                document.body.append(deleteForm);
                deleteForm.submit();
            }
            return;
        }
        const cancel = event.target.closest('[data-quote-edit-cancel]');
        if (cancel) {
            const row = cancel.closest('[data-quote-row]');
            if (row) closeEdit(row);
        }
    });

    panel.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        const editing = rows.find(row => row.querySelector('.quote-edit[open]'));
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
})();