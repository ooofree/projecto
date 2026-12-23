# Project O · 页面主题改为用户设置 + 顶栏切换图标交付记录

范围：页面主题（浅色/深色）从「系统设置」的全局开关改为**账号级个人设置**，并在顶栏加入一键切换图标。新增 1 个迁移、1 个写入动作 `profile.theme`，未新增权限键（登录用户即可改自己的主题）。

## 一、改造内容

| # | 变化 | 落地方式 |
| --- | --- | --- |
| 1 | 主题归属 | 新增列 `Users.theme varchar(10) NULL`：`light` / `dark` / `NULL`（未选，跟随平台默认）。渲染时 `Application::resolveTheme()` 先取本人主题，为空或非法才回落到 `System_Settings.theme`（登录页等未登录页面始终用平台默认）。 |
| 2 | 系统设置 | `views/admin.php` 的「平台外观」删除「系统主题」下拉，改为说明「页面主题已改为个人设置」；`PlatformAdministrationService::saveSettings()` 的 `theme` 改为可选参数（传了就校验并保存，没传就不动原值），保证旧调用方/脚本仍兼容。 |
| 3 | 个人设置 | `views/profile.php` 新增「页面主题」面板（跟随平台默认 / 浅色 / 深色），POST `profile.theme`，隐藏域 `return=?page=profile`。 |
| 4 | 顶栏图标 | `views/layout.php` 账户区左侧新增无文字图标按钮（浅色下显示 ☾「切换为深色主题」，深色下显示 ☀「切换为浅色主题」），与登录、CSRF 同一 POST 通道；`return` 带回当前 `?page=…[&section=…]`，切换后停在原页面并提示「页面主题已保存」。 |
| 5 | 样式 | `public/assets/app.css` 新增 `.topbar-theme`（30×30 图标按钮，沿用 `--text-tertiary/--surface-2/--focus-ring` 令牌，深浅主题自动生效）。 |

权限与安全：写入走 CSRF + 会话用户（`ProfileService::saveTheme()` 校验 `user_id` 与取值），不信任客户端用户 ID；`return` 只接受 `^\?page=[a-z0-9-]{1,40}(&section=…)?$`，其余一律回 `?page=projects`，不会变成开放跳转。每次成功变更写审计 `profile.theme.update`（记录选中的主题名，不含敏感信息）。

## 二、改动文件

- `database/migrations/202612240001_user_theme.sql`：新增 `Users.theme`。
- `src/ProfileService.php`：新增 `saveTheme()` 与 `THEMES` 常量。
- `src/Application.php`：`resolveTheme()`、`saveThemePreference()`、`themeReturnTarget()`；`profileData()` 增 `userTheme` / `defaultTheme`；`render()` 改用解析后的主题。
- `src/PlatformAdministrationService.php`：`saveSettings()` 的 `theme` 改为可选。
- `views/layout.php`、`views/profile.php`、`views/admin.php`、`public/assets/app.css`：见上表。
- `FEATURES.md`：平台设置一条与能力表改为「主题（按用户）」。
- 测试：`tests/profile_service_test.php`（保存/覆盖/非法值 422/无会话 401/清空回落/审计计数）、`tests/layout_v21_smoke_test.php`（顶栏图标、`return` 值、本人主题覆盖平台默认、清空回落）、`tests/platform_administration_test.php`（系统设置不再出主题下拉）、`tests/document_management_test.php`（个人设置含主题面板）；其余冒烟测试的 `Users` 建表补 `theme` 列。

## 三、验证结果

- `composer test` 全部脚本通过（含上述新增断言）。
- `php -l` 通过改动涉及的 6 个 PHP 文件。
- 迁移已在开发库执行：`Applied migration: 202612240001_user_theme.sql`，`SHOW COLUMNS FROM Users` 已含 `theme varchar(10) NULL`。
- 浏览器侧：匿名登录页 200、`<body class="theme-light is-anonymous">`、无主题按钮；登录后顶栏图标可用，切换写入审计（`profile.theme.update`）并停留在原页面。

## 四、已知边界

- 平台默认主题（`System_Settings.theme`）仍保留在库里，只服务于未登录页面和「没有选主题」的账号；后台不再提供修改入口（需要时按接口 `admin.settings.save` 带 `theme` 仍可写）。
- 主题按账号存、不跟随设备；同一账号在不同浏览器看到的是同一个主题。
- 切换是一次表单提交（整页刷新），未做前端无刷新替换，与站内其他设置操作保持一致。
