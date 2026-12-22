// 项目设置：同一份对话框服务当前项目驾驶舱与项目卡片，值来自按钮上的 data-project。
(() => {
    const dialog = document.querySelector('[data-project-settings-dialog]') || document.getElementById('project-settings-dialog');
    if (!dialog || typeof dialog.showModal !== 'function') {
        return;
    }
    const form = dialog.querySelector('[data-project-settings-form]');
    const fields = form ? form.querySelectorAll('[data-field]') : [];

    const fill = (payload) => {
        fields.forEach((field) => {
            const key = field.getAttribute('data-field');
            const value = payload[key];
            field.value = value === undefined || value === null ? '' : String(value);
        });
        const title = dialog.querySelector('#project-settings-title');
        if (title && payload.project_name) {
            title.textContent = '项目设置 · ' + payload.project_name;
        }
    };

    document.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-project-settings]');
        if (!trigger) {
            return;
        }
        event.preventDefault();
        let payload = {};
        try {
            payload = JSON.parse(trigger.getAttribute('data-project') || '{}');
        } catch (error) {
            payload = {};
        }
        fill(payload);
        dialog.showModal();
        const first = form ? form.querySelector('input[name="project_name"]') : null;
        if (first) {
            first.focus();
        }
    });
})();
