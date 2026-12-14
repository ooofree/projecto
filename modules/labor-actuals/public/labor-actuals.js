(() => {
    const form = document.querySelector('[data-labor-batch-form]');
    if (!form) {
        return;
    }

    const tbody = form.querySelector('[data-labor-entries]');
    const template = form.querySelector('[data-labor-entry-template]');
    const status = form.querySelector('[data-labor-paste-status]');
    const pasteInput = form.querySelector('[data-labor-paste-input]');
    const maxRows = 100;
    let nextIndex = tbody.querySelectorAll('[data-labor-entry-row]').length;

    function currentDate() {
        const date = new Date();
        const month = String(date.getMonth() + 1).padStart(2, '0');
        const day = String(date.getDate()).padStart(2, '0');
        return `${date.getFullYear()}-${month}-${day}`;
    }

    function newRequestToken() {
        if (!window.crypto || !window.crypto.getRandomValues) {
            throw new Error('浏览器无法安全生成请求标识，请刷新页面或更换浏览器。');
        }
        const bytes = new Uint8Array(16);
        window.crypto.getRandomValues(bytes);
        return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
    }

    function addRow() {
        if (tbody.querySelectorAll('[data-labor-entry-row]').length >= maxRows) {
            return null;
        }
        const fragment = template.content.cloneNode(true);
        const row = fragment.querySelector('[data-labor-entry-row]');
        row.querySelectorAll('[name]').forEach((input) => {
            input.name = input.name.replace('__INDEX__', String(nextIndex));
        });
        row.querySelector('input[type="hidden"]').value = newRequestToken();
        const dateInput = row.querySelector('input[type="date"]');
        dateInput.value = tbody.querySelector('input[type="date"]')?.value || currentDate();
        nextIndex += 1;
        tbody.append(fragment);
        return row;
    }

    function isBlankRow(row) {
        return Array.from(row.querySelectorAll('select, input:not([type="hidden"]):not([type="date"])'))
            .every((field) => field.value.trim() === '');
    }

    function normalizedDate(value) {
        const dateMatch = value.trim().match(/^(\d{4})[./-](\d{1,2})[./-](\d{1,2})$/);
        if (dateMatch) {
            return `${dateMatch[1]}-${dateMatch[2].padStart(2, '0')}-${dateMatch[3].padStart(2, '0')}`;
        }
        if (/^\d{1,5}(?:\.\d+)?$/.test(value.trim())) {
            const serial = Number(value.trim());
            if (serial >= 1 && serial <= 2958465) {
                return new Date(Date.UTC(1899, 11, 30) + Math.floor(serial) * 86400000).toISOString().slice(0, 10);
            }
        }
        return '';
    }

    function selectOption(select, value, label) {
        if (value === '') {
            select.value = '';
            return null;
        }
        const matches = Array.from(select.options).filter((option) => (
            option.value !== ''
            && (option.dataset.match === value || option.textContent.trim() === value)
        ));
        if (matches.length === 1) {
            select.value = matches[0].value;
            return null;
        }
        return matches.length > 1
            ? `${label}“${value}”有重名，请粘贴完整名称`
            : `${label}“${value}”未匹配到现有选项`;
    }

    function fillPastedRows() {
        const lines = pasteInput.value.replace(/\r/g, '').split('\n').filter((line) => line.trim() !== '');
        if (lines.length === 0) {
            status.textContent = '请先粘贴数据。';
            return;
        }
        const rows = Array.from(tbody.querySelectorAll('[data-labor-entry-row]'));
        const available = rows.filter(isBlankRow).length + (maxRows - rows.length);
        if (lines.length > available) {
            status.textContent = `当前表格最多还能填入 ${available} 行，请分批粘贴。`;
            return;
        }

        const errors = [];
        let filled = 0;
        lines.forEach((line, lineIndex) => {
            const columns = line.split('\t');
            const rowNumber = lineIndex + 1;
            if (columns.length > 6) {
                errors.push(`粘贴第 ${rowNumber} 行超过 6 列`);
                return;
            }
            const row = rows.find(isBlankRow) || addRow();
            if (!row) {
                errors.push(`粘贴第 ${rowNumber} 行无法加入，已达到 100 行上限`);
                return;
            }
            if (!rows.includes(row)) {
                rows.push(row);
            }
            const [date, laborName, count, buildingName, crewName, description] = columns.map((value) => value.trim());
            const dateInput = row.querySelector('input[type="date"]');
            dateInput.value = normalizedDate(date || '');
            if (date && !dateInput.value) {
                errors.push(`粘贴第 ${rowNumber} 行日期格式无效`);
            }

            const laborError = selectOption(row.querySelector('select[name$="[catalog_id]"]'), laborName || '', '人工工种');
            const buildingError = selectOption(row.querySelector('select[name$="[building_id]"]'), buildingName || '', '楼栋');
            const crewError = selectOption(row.querySelector('select[name$="[crew_id]"]'), crewName || '', '班组');
            [laborError, buildingError, crewError].filter(Boolean).forEach((error) => {
                errors.push(`粘贴第 ${rowNumber} 行：${error}`);
            });
            row.querySelector('input[name$="[worker_count]"]').value = count || '';
            row.querySelector('input[name$="[description]"]').value = description || '';
            filled += 1;
        });

        status.textContent = errors.length === 0
            ? `已填入 ${filled} 行，请核对后提交。`
            : `已填入 ${filled} 行；请检查：${errors.slice(0, 6).join('；')}${errors.length > 6 ? '；还有其他匹配错误' : ''}`;
    }

    form.querySelector('[data-labor-add-row]').addEventListener('click', () => {
        try {
            if (!addRow()) {
                status.textContent = '最多只能录入 100 行。';
            }
        } catch (error) {
            status.textContent = error.message;
        }
    });

    tbody.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const removeButton = target?.closest('[data-labor-remove-row]');
        if (removeButton) {
            removeButton.closest('[data-labor-entry-row]').remove();
        }
    });

    form.querySelector('[data-labor-paste]').addEventListener('click', () => {
        try {
            fillPastedRows();
        } catch (error) {
            status.textContent = error.message;
        }
    });
})();
