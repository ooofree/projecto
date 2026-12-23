<?php
$content = '';
ob_start();
?>
<section class="page-heading">
    <div>
        <p class="eyebrow">账户</p>
        <h1>个人设置</h1>
        <p class="muted">当前账号：<?= $escape($currentUsername) ?>（登录名）<?= $currentDisplayName !== '' ? '，显示姓名：' . $escape($currentDisplayName) : '' ?>。项目时间统一以 UTC 存储；页面按你的当地时区显示。</p>
    </div>
</section>

<section class="panel">
    <div class="panel-heading">
        <div>
            <h2>个人资料</h2>
            <p class="muted">登录用户名保持不变；姓名 / 昵称用于页面、任务负责人和操作记录中的中文显示，留空则显示登录用户名。</p>
        </div>
    </div>
    <form method="post" action="" class="form-grid">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
        <input type="hidden" name="action" value="profile.save">
        <label>
            姓名 / 昵称
            <input name="display_name" value="<?= $escape($userDisplayName) ?>" maxlength="100" placeholder="例如：张三">
        </label>
        <label>
            时区
            <select name="timezone">
                <option value="" <?= $userTimezone === '' ? 'selected' : '' ?>>使用项目默认（<?= $escape($defaultTimezone) ?>）</option>
                <?php foreach ($timezones as $zone): ?>
                    <option value="<?= $escape($zone) ?>" <?= $userTimezone === $zone ? 'selected' : '' ?>><?= $escape($zone) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <div class="field-wide">
            <button class="button button-primary" type="submit">保存个人设置</button>
        </div>
    </form>
</section>

<section class="panel" id="theme">
    <div class="panel-heading">
        <div>
            <h2>页面主题</h2>
            <p class="muted">主题跟随你自己的账号，不影响其他用户。也可以直接点顶栏的图标快速切换深浅色。</p>
        </div>
    </div>
    <form method="post" action="" class="form-grid">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
        <input type="hidden" name="action" value="profile.theme">
        <input type="hidden" name="return" value="?page=profile">
        <label>
            页面主题
            <select name="theme">
                <option value="" <?= $userTheme === '' ? 'selected' : '' ?>>跟随平台默认（<?= $defaultTheme === 'dark' ? '深色' : '浅色' ?>）</option>
                <option value="light" <?= $userTheme === 'light' ? 'selected' : '' ?>>浅色</option>
                <option value="dark" <?= $userTheme === 'dark' ? 'selected' : '' ?>>深色</option>
            </select>
        </label>
        <div class="field-wide">
            <button class="button button-primary" type="submit">保存主题</button>
        </div>
    </form>
</section>

<section class="panel" id="password">
    <div class="panel-heading">
        <div>
            <h2>更改密码</h2>
            <p class="muted">验证当前密码后设置新密码，新密码至少 12 个字符。修改成功后，下次登录请使用新密码。</p>
        </div>
    </div>
    <form method="post" action="" class="form-grid profile-password-form">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
        <input type="hidden" name="action" value="profile.password">
        <label>
            当前密码
            <input type="password" name="current_password" autocomplete="current-password" required>
        </label>
        <label>
            新密码（至少 12 位）
            <input type="password" name="new_password" minlength="12" autocomplete="new-password" required>
        </label>
        <label>
            确认新密码
            <input type="password" name="new_password_confirmation" minlength="12" autocomplete="new-password" required>
        </label>
        <div class="field-wide">
            <button class="button button-primary" type="submit">更新密码</button>
        </div>
    </form>
</section>
<?php $content = ob_get_clean(); require dirname(__DIR__) . '/views/layout.php'; ?>
