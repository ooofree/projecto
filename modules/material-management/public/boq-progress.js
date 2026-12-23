/**
 * 清单进度驱动器（boq-progress）
 *
 * 交互与参考页保持一致：**改完就存**，不需要再点保存按钮。
 * - 滑块：拖动时只更新本地数字，停手 350ms 自动提交；松开（change）立即提交。
 * - 数字框：输入中按暂停 600ms 提交，回车/失焦立即提交；取值夹在 0~100。
 * - 计划日期、备注：change / 失焦即提交。
 * - 同一条只允许一个请求在飞：期间的改动合并成一次「补发」，避免旧响应覆盖新值。
 * - 顶栏状态：改动自动保存 → 保存中… → 已保存 12:03:41；失败时显示并给出「立即保存」重试。
 *
 * 百分比一律以服务端回传为准（服务端会算双口径统计与状态），前端只负责展示，
 * 不在浏览器里另算一套口径。
 */
(() => {
    const configNode = document.getElementById('boq-progress-config');
    const config = configNode ? JSON.parse(configNode.textContent || '{}') : {};
    const saveAllButton = document.querySelector('[data-save-all]');
    const saveState = document.querySelector('[data-save-state]');

    const AUTO_SAVE_DELAY = 350;
    const NUMBER_SAVE_DELAY = 600;

    const pctText = (value) => (value === null || value === undefined ? '未排计划' : `${Number(value).toFixed(1)}%`);
    const money = (value) => Number(value || 0).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const num = (value) => {
        const parsed = Number(value);
        return Number.isFinite(parsed) ? parsed : 0;
    };
    const clampPercent = (value) => Math.max(0, Math.min(100, Math.round(num(value) * 10) / 10));
    const nowText = () => new Date().toLocaleTimeString('zh-CN', { hour12: false });

    // ---- 1. 折叠 ----
    // 状态记忆：按项目存在 localStorage，刷新/筛选返回后保持用户上次的开合。
    // 只记「用户动过手」的分组，没动过的走服务端默认（统一收起）。
    const FOLD_KEY = 'boq-progress:fold:v1:' + num(config.projectId || 0);
    const readFolds = () => {
        try {
            const raw = window.localStorage.getItem(FOLD_KEY);
            const parsed = raw ? JSON.parse(raw) : null;
            return parsed && typeof parsed === 'object' ? parsed : {};
        } catch (error) {
            return {};
        }
    };
    const folds = readFolds();
    const writeFolds = () => {
        try {
            window.localStorage.setItem(FOLD_KEY, JSON.stringify(folds));
        } catch (error) {
            /* 隐私模式下写不进去就算了，不影响页面 */
        }
    };
    const scopeOf = (card) => card.dataset.scope || card.dataset.group || '';

    const setGroupOpen = (card, open, remember = true) => {
        card.dataset.open = open ? '1' : '0';
        const head = card.querySelector('[data-group-toggle]');
        if (head) {
            head.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        if (remember) {
            folds[scopeOf(card)] = open ? 1 : 0;
            writeFolds();
        }
    };

    // 筛选视图由服务端统一展开（要能看见结果），此时不套用记忆、也不写入记忆。
    if (!config.filterActive) {
        document.querySelectorAll('[data-group-card]').forEach((card) => {
            const remembered = folds[scopeOf(card)];
            if (remembered === 0 || remembered === 1) {
                setGroupOpen(card, remembered === 1, false);
            }
        });
    }

    document.querySelectorAll('[data-group-toggle]').forEach((head) => {
        const card = head.closest('[data-group-card]');
        if (!card) {
            return;
        }
        const toggle = () => setGroupOpen(card, card.dataset.open !== '1');
        head.addEventListener('click', (event) => {
            if (event.target.closest('button, input, a, select')) {
                return;
            }
            toggle();
        });
        head.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                toggle();
            }
        });
    });

    document.querySelectorAll('[data-groups-expand]').forEach((button) => {
        button.addEventListener('click', () => {
            document.querySelectorAll('[data-group-card]').forEach((card) => setGroupOpen(card, true));
        });
    });
    document.querySelectorAll('[data-groups-collapse]').forEach((button) => {
        button.addEventListener('click', () => {
            document.querySelectorAll('[data-group-card]').forEach((card) => setGroupOpen(card, false));
        });
    });

    // ---- 1b. 特征描述：默认两行，点开看全文；工具栏一个按钮整页切换 ----
    const descToggle = document.querySelector('[data-desc-toggle]');
    document.querySelectorAll('[data-row-desc]').forEach((desc) => {
        desc.addEventListener('click', () => {
            desc.dataset.open = desc.dataset.open === '1' ? '0' : '1';
        });
    });
    if (descToggle) {
        descToggle.addEventListener('click', () => {
            const open = descToggle.getAttribute('aria-pressed') !== 'true';
            document.querySelectorAll('[data-row-desc]').forEach((desc) => {
                desc.dataset.open = open ? '1' : '0';
            });
            descToggle.setAttribute('aria-pressed', open ? 'true' : 'false');
            descToggle.textContent = open ? '描述收起' : '描述全文';
        });
    }

    // ---- 2. 顶栏状态 ----
    const rows = Array.from(document.querySelectorAll('[data-row]'));
    const failedRows = new Set();

    const reportState = (text, { dirty = false, retry = false } = {}) => {
        if (saveState) {
            saveState.textContent = text;
            saveState.dataset.dirty = dirty ? '1' : '0';
        }
        if (saveAllButton) {
            saveAllButton.hidden = !retry;
        }
    };

    const refreshIdleState = () => {
        if (failedRows.size > 0) {
            reportState(`${failedRows.size} 条保存失败，点「立即保存」重试`, { dirty: true, retry: true });
            return;
        }
        // 空闲时不留常驻文案，页面保持干净；成功提示几秒后自行淡出。
        reportState('');
    };

    let stateTimer = null;
    const flashSaved = () => {
        if (failedRows.size > 0) {
            return;
        }
        reportState(`已保存 ${nowText()}`);
        window.clearTimeout(stateTimer);
        stateTimer = window.setTimeout(() => {
            if (failedRows.size === 0) {
                reportState('');
            }
        }, 4000);
    };

    const flagRow = (row, text) => {
        const flag = row.querySelector('[data-row-flag]');
        if (flag) {
            flag.textContent = text;
        }
    };

    // ---- 3. 保存 ----
    // 行内滑块：填充宽度与手柄位置都由 --p（0~100）一个数驱动，
    // 0 时填充为零、手柄贴轨道起点；100 时铺满、手柄贴终点，端点不会"差一点"。
    const paintRowBar = (row, percent) => {
        const slider = row.querySelector('[data-slider]');
        if (!slider) {
            return;
        }
        const width = Math.max(0, Math.min(100, num(percent)));
        // --p 是唯一数据源：填充宽度与手柄位置都由它算，写一次两者同步。
        slider.style.setProperty('--p', String(width));
        const bar = row.querySelector('[data-row-bar]');
        if (bar) {
            bar.dataset.empty = width <= 0 ? '1' : '0';
        }
    };

    const paintRow = (row, item) => {
        row.dataset.percent = Number(item.percent).toFixed(2);
        row.dataset.planStart = item.planned_start_date || '';
        row.dataset.planEnd = item.planned_end_date || '';
        row.dataset.note = item.note || '';
        row.dataset.dirty = '0';

        const range = row.querySelector('[data-percent-range]');
        const number = row.querySelector('[data-percent-number]');
        const percent = String(Number(item.percent));
        if (range && range.value !== percent) {
            range.value = percent;
        }
        if (number && number.value !== percent) {
            number.value = percent;
        }
        paintRowBar(row, item.percent);

        const stateNode = row.querySelector('[data-state]');
        if (stateNode) {
            stateNode.innerHTML = `<span class="boqprog-chip boqprog-chip--${item.state}">${item.stateLabel}</span>`;
        }

        const delta = row.querySelector('[data-delta]');
        if (delta) {
            if (item.target === null || item.target === undefined) {
                delta.textContent = '未排计划';
            } else {
                const difference = Number(item.percent) - Number(item.target);
                const tone = difference > 0.049 ? 'is-pos' : (difference < -0.049 ? 'is-neg' : '');
                const sign = difference > 0 ? '+' : '';
                delta.innerHTML = `目标 ${Number(item.target).toFixed(1)}% · 偏差 <span class="${tone}">${sign}${difference.toFixed(1)}</span>`;
            }
        }
    };

    const applyStats = (scope, stats) => {
        if (!stats) {
            return;
        }
        // 分组/专业用 data-scope 或 data-stat-scope 标注；用 dataset 精确比对，
        // 避免分组名里有 "|"、"/" 时被选择器转义搞错。
        const nodes = Array.from(document.querySelectorAll('[data-stat-scope], [data-scope]'))
            .filter((node) => node.dataset.statScope === scope || node.dataset.scope === scope);
        if (nodes.length === 0) {
            return;
        }

        nodes.forEach((node) => {
            // 专业层包含各分组、分组层可能再包行：节点里的后代可能属于更内层的 scope。
            // 只改「归自己管」的元素，否则专业刷新会把每个分组的条都刷成专业汇总值。
            const owned = (element) => element.closest('[data-stat-scope], [data-scope]') === node;
            const set = (name, value) => {
                node.querySelectorAll(`[data-stat="${name}"]`).forEach((element) => {
                    if (owned(element)) {
                        element.textContent = value;
                    }
                });
            };
            set('wavg', pctText(stats.wavg));
            set('target', pctText(stats.target));
            set('countWavg', pctText(stats.countWavg));
            set('countText', stats.items ? `已完工 ${stats.done}/${stats.items} 项` : '无条目');
            set('avg', pctText(stats.avg));
            set('done', String(stats.done));
            set('doing', String(stats.doing));
            set('todo', String(stats.todo));
            set('overdue', String(stats.overdue));
            set('lagging', String(stats.lagging ?? 0));
            set('unplanned', String(stats.unplanned));
            set('amount', money(stats.amount));
            set('doneAmount', money(stats.doneAmount));

            node.querySelectorAll('[data-stat-bar="actual"]').forEach((bar) => {
                if (!owned(bar)) {
                    return;
                }
                const width = Math.max(0, Math.min(100, num(stats.wavg)));
                bar.style.width = `${width}%`;
                bar.dataset.empty = width <= 0 ? '1' : '0';
            });
            node.querySelectorAll('[data-stat-bar="count"]').forEach((bar) => {
                if (!owned(bar)) {
                    return;
                }
                const width = Math.max(0, Math.min(100, num(stats.countWavg)));
                bar.style.width = `${width}%`;
                bar.dataset.empty = width <= 0 ? '1' : '0';
            });
            node.querySelectorAll('[data-stat-bar="target"]').forEach((mark) => {
                if (!owned(mark)) {
                    return;
                }
                if (stats.target === null || stats.target === undefined) {
                    mark.remove();
                } else {
                    mark.style.left = `${Math.max(0, Math.min(100, num(stats.target)))}%`;
                }
            });
        });
    };

    const saveRow = async (row) => {
        if (row.dataset.saving === '1') {
            row.dataset.pending = '1';
            return;
        }
        row.dataset.saving = '1';
        row.dataset.pending = '0';
        flagRow(row, '保存中…');
        reportState('保存中…', { dirty: true });

        const body = new FormData();
        body.set('csrf_token', config.csrf || '');
        body.set('action', config.action || 'material.tender.boq.progress');
        body.set('async', '1');
        body.set('boq_item_id', row.dataset.item);
        body.set('percent', num(row.querySelector('[data-percent-number]')?.value));
        body.set('planned_start_date', row.querySelector('[data-plan-start-input]')?.value || '');
        body.set('planned_end_date', row.querySelector('[data-plan-end-input]')?.value || '');
        body.set('note', row.querySelector('[data-note-input]')?.value || '');

        try {
            const response = await fetch(window.location.href, {
                method: 'POST',
                body,
                headers: { 'X-Requested-With': 'fetch' },
                credentials: 'same-origin',
            });
            const payload = await response.json();
            if (!payload.ok) {
                throw new Error(payload.message || '保存失败');
            }
            paintRow(row, payload.item);
            failedRows.delete(row);
            flagRow(row, '');

            const group = row.closest('[data-group-card]');
            if (group && payload.stats) {
                applyStats('overall', payload.stats.overall);
                applyStats(`disc:${group.dataset.discipline}`, (payload.stats.disciplines || {})[group.dataset.discipline]);
                applyStats(`group:${group.dataset.discipline}|${group.dataset.group}`, (payload.stats.groups || {})[`${group.dataset.discipline}|${group.dataset.group}`]);
            }
            if (failedRows.size === 0) {
                flashSaved();
            }
        } catch (error) {
            row.dataset.dirty = '1';
            failedRows.add(row);
            flagRow(row, '未保存');
            reportState(`保存失败：${error.message}`, { dirty: true, retry: true });
        } finally {
            row.dataset.saving = '0';
            // 保存期间又改过：立刻补发一次，保证最后一次改动一定落库。
            if (row.dataset.pending === '1') {
                row.dataset.pending = '0';
                saveRow(row);
            }
        }
    };

    // ---- 4. 单行编辑 + 自动保存 ----
    rows.forEach((row) => {
        const range = row.querySelector('[data-percent-range]');
        const number = row.querySelector('[data-percent-number]');
        let timer = null;

        const schedule = (delay = AUTO_SAVE_DELAY) => {
            window.clearTimeout(timer);
            timer = window.setTimeout(() => saveRow(row), delay);
        };
        const scheduleNow = () => {
            window.clearTimeout(timer);
            saveRow(row);
        };

        const syncControls = (value, skip) => {
            const bounded = clampPercent(value);
            if (range && skip !== 'range' && num(range.value) !== bounded) {
                range.value = String(bounded);
            }
            if (number && skip !== 'number' && num(number.value) !== bounded) {
                number.value = String(bounded);
            }
            paintRowBar(row, bounded);
            return bounded;
        };

        if (range) {
            range.addEventListener('input', () => {
                syncControls(range.value, 'range');
                row.dataset.dirty = '1';
                schedule(AUTO_SAVE_DELAY);
            });
            // 松手立即落库，不必等防抖窗口。
            range.addEventListener('change', () => {
                syncControls(range.value, 'range');
                scheduleNow();
            });
        }

        if (number) {
            number.addEventListener('input', () => {
                const value = number.value === '' ? 0 : number.value;
                syncControls(value, 'number');
                row.dataset.dirty = '1';
                schedule(NUMBER_SAVE_DELAY);
            });
            number.addEventListener('change', () => {
                syncControls(number.value);
                scheduleNow();
            });
            number.addEventListener('blur', () => {
                syncControls(number.value);
            });
            number.addEventListener('keydown', (event) => {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    syncControls(number.value);
                    scheduleNow();
                }
            });
        }

        row.querySelectorAll('[data-quick]').forEach((button) => {
            button.addEventListener('click', () => {
                syncControls(button.dataset.quick);
                row.dataset.dirty = '1';
                scheduleNow();
            });
        });

        ['[data-plan-start-input]', '[data-plan-end-input]'].forEach((selector) => {
            const field = row.querySelector(selector);
            if (field) {
                field.addEventListener('change', scheduleNow);
            }
        });

        const note = row.querySelector('[data-note-input]');
        if (note) {
            note.addEventListener('change', scheduleNow);
            note.addEventListener('blur', () => {
                if (note.value !== (row.dataset.note || '')) {
                    scheduleNow();
                }
            });
        }
    });

    // 「立即保存」= 重试所有失败的、或强制提交所有脏行。
    if (saveAllButton) {
        saveAllButton.addEventListener('click', async () => {
            saveAllButton.disabled = true;
            const targets = rows.filter((row) => failedRows.has(row) || row.dataset.dirty === '1');
            for (const row of targets) {
                await saveRow(row);
            }
            saveAllButton.disabled = false;
            refreshIdleState();
        });
    }

    // 有未保存改动时离开页面提醒一次；自动保存通常在几百毫秒内完成。
    window.addEventListener('beforeunload', (event) => {
        if (rows.some((row) => row.dataset.dirty === '1' || row.dataset.saving === '1')) {
            event.preventDefault();
            event.returnValue = '';
        }
    });

    // ---- 4b. 形象进度确认单：先选期间再导出 ----
    const imageExportDialog = document.querySelector('[data-image-export-dialog]');
    if (imageExportDialog && typeof imageExportDialog.showModal === 'function') {
        document.querySelectorAll('[data-image-export-open]').forEach((button) => {
            button.addEventListener('click', () => imageExportDialog.showModal());
        });
        imageExportDialog.querySelectorAll('[data-image-export-close]').forEach((button) => {
            button.addEventListener('click', () => imageExportDialog.close());
        });
    }

    // ---- 5. 批量排期弹窗 ----
    const planDialog = document.querySelector('[data-plan-dialog]');
    if (planDialog && typeof planDialog.showModal === 'function') {
        const form = planDialog.querySelector('[data-plan-form]');
        const disciplineSelect = planDialog.querySelector('[data-plan-discipline-select]');
        const groupSelect = planDialog.querySelector('[data-plan-group-select]');
        const hint = planDialog.querySelector('[data-plan-hint]');
        const groups = Array.isArray(config.groups) ? config.groups : [];

        const fillGroups = () => {
            const discipline = disciplineSelect ? disciplineSelect.value : '';
            const options = groups.filter((group) => discipline === '' || group.discipline_code === discipline);
            groupSelect.innerHTML = '';
            options.forEach((group) => {
                const option = document.createElement('option');
                option.value = group.group_path;
                option.textContent = `${group.discipline_name} / ${group.group_path}（${group.items} 条）`;
                groupSelect.appendChild(option);
            });
            updateHint();
        };

        const updateHint = () => {
            const selected = groups.filter((group) => group.group_path === groupSelect.value
                && (!disciplineSelect || disciplineSelect.value === '' || group.discipline_code === disciplineSelect.value));
            const total = selected.reduce((sum, group) => sum + group.items, 0);
            if (hint) {
                hint.textContent = total > 0 ? `本次将影响 ${total} 条清单项的计划日期；完成度与备注不受影响。` : '请选择专业与分组。';
            }
        };

        const openFor = (discipline, path) => {
            if (disciplineSelect) {
                disciplineSelect.value = discipline || '';
            }
            fillGroups();
            if (path) {
                groupSelect.value = path;
            }
            updateHint();
            planDialog.showModal();
        };

        if (disciplineSelect) {
            disciplineSelect.addEventListener('change', fillGroups);
        }
        if (groupSelect) {
            groupSelect.addEventListener('change', updateHint);
        }

        document.querySelectorAll('[data-plan-open]').forEach((button) => {
            button.addEventListener('click', () => openFor('', ''));
        });
        document.querySelectorAll('[data-plan-group]').forEach((button) => {
            button.addEventListener('click', (event) => {
                event.stopPropagation();
                openFor(button.dataset.planDiscipline || '', button.dataset.planGroup || '');
            });
        });
        planDialog.querySelectorAll('[data-plan-close]').forEach((button) => {
            button.addEventListener('click', () => planDialog.close());
        });
        form.addEventListener('submit', (event) => {
            const isClear = event.submitter && event.submitter.name === 'clear_plan';
            const message = isClear
                ? '确认清除该分组的全部计划日期？完成度不会变。'
                : (hint ? hint.textContent : '确认提交本次排期？');
            if (!window.confirm(message)) {
                event.preventDefault();
            }
        });
    }

    // ---- 6. 危险动作确认 ----
    const resetForm = document.querySelector('[data-reset-form]');
    if (resetForm) {
        resetForm.addEventListener('submit', (event) => {
            if (!window.confirm('确认清空本项目全部清单进度？完成度会归零、计划与备注会清空，且不可撤销。建议先导出 Excel 或备份 JSON。')) {
                event.preventDefault();
            }
        });
    }
    const restoreInput = document.querySelector('[data-restore-input]');
    if (restoreInput) {
        restoreInput.addEventListener('change', () => {
            if (!restoreInput.files || restoreInput.files.length === 0) {
                return;
            }
            if (window.confirm('恢复备份只回写完成度、计划与备注，不会改动清单的数量、单价与编码。继续？')) {
                restoreInput.form.submit();
            } else {
                restoreInput.value = '';
            }
        });
    }

    refreshIdleState();
})();
