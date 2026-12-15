/**
 * 共享辅材目录的高效录入辅助：
 * - 保存后带 ?new=1 回到本页时，直接重新打开新增窗口（焦点落在名称，单位沿用上一次），
 *   这样连续登记同类辅材不用反复找入口。
 * - 按 “/” 直接聚焦搜索框；在搜索框里按 Esc 清空筛选并恢复完整列表。
 * 这些只是快捷方式，没有脚本时页面本身仍可正常新增、编辑、删除与筛选。
 */
(() => {
    if (document.body.dataset.auxiliaryEnhancer === 'ready') {
        return;
    }
    document.body.dataset.auxiliaryEnhancer = 'ready';

    const autoOpenDialog = document.querySelector('dialog[data-auto-open]');
    if (autoOpenDialog && typeof autoOpenDialog.showModal === 'function') {
        autoOpenDialog.showModal();
        const nameField = autoOpenDialog.querySelector('input[name="aux_name"]');
        if (nameField) {
            window.requestAnimationFrame(() => {
                nameField.focus();
                nameField.select();
            });
        }
    }

    // 编辑弹窗默认会聚焦“关闭”按钮；改登记项时人手在键盘上，直接落到名称输入框。
    document.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-dialog-open]');
        if (!trigger) {
            return;
        }
        const dialog = document.getElementById(trigger.dataset.dialogOpen);
        const nameField = dialog ? dialog.querySelector('input[name="aux_name"]') : null;
        if (nameField) {
            window.requestAnimationFrame(() => nameField.focus());
        }
    });

    const search = document.querySelector('[data-list-search]');
    if (search) {
        const isTypingTarget = (element) => element instanceof HTMLElement
            && (element.isContentEditable
                || ['INPUT', 'TEXTAREA', 'SELECT'].includes(element.tagName));

        document.addEventListener('keydown', (event) => {
            if (event.key !== '/' || event.metaKey || event.ctrlKey || event.altKey) {
                return;
            }
            if (isTypingTarget(event.target)) {
                return;
            }
            event.preventDefault();
            search.focus();
            search.select();
        });

        search.addEventListener('keydown', (event) => {
            if (event.key !== 'Escape' || search.value === '') {
                return;
            }
            // 交给页面已有的 [data-list-search] 处理：清空后派发 input 事件刷新列表。
            event.preventDefault();
            search.value = '';
            search.dispatchEvent(new Event('input', { bubbles: true }));
        });
    }
})();
