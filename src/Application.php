<?php
declare(strict_types=1);

namespace ProjectO;

use PDO;
use ProjectO\Plugin\PluginRegistry;
use ProjectO\Plugin\PluginResponse;
use ProjectO\Storage\StorageFactory;
use Throwable;

final class Application
{
    private AuthService $auth;
    private PluginRegistry $plugins;
    private PlatformAdministrationService $platformAdministration;

    public function __construct(private readonly PDO $db)
    {
        $this->auth = new AuthService($db);
        $this->plugins = new PluginRegistry(
            $db,
            dirname(__DIR__) . '/modules',
            StorageFactory::fromEnvironment($this->db)
        );
        $this->platformAdministration = new PlatformAdministrationService($db, $this->plugins);
    }

    public function run(): void
    {
        try {
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $this->handlePost();
                return;
            }

            $this->handleGet();
        } catch (HttpException $exception) {
            http_response_code($exception->statusCode);
            $this->render('error', ['message' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            error_log((string) $exception);
            http_response_code(500);
            $this->render('error', [
                'message' => '系统发生错误，请检查应用日志。',
            ]);
        }
    }

    private function handlePost(): void
    {
        if (!Support::verifyCsrfToken($_POST['csrf_token'] ?? null)) {
            throw new HttpException('表单已过期，请刷新页面后重试。', 419);
        }

        $action = $_POST['action'] ?? '';
        if (!is_string($action)) {
            throw new HttpException('操作参数无效。', 422);
        }
        if ($action === 'login') {
            $username = $_POST['username'] ?? '';
            $password = $_POST['password'] ?? '';
            $username = is_string($username) ? trim($username) : '';
            $password = is_string($password) ? $password : '';
            if (!$this->auth->login($username, $password)) {
                Support::flash('用户名或密码错误。', 'error');
                $this->redirect('?page=login');
            }

            $this->redirect('?page=projects');
        }

        Support::requireLogin();
        Support::setDisplayTimezone(Support::resolveTimezone($this->db));

        if ($action === 'logout') {
            $this->auth->logout();
            $this->redirect('?page=login');
        }

        if ($action === 'profile.save') {
            $this->saveProfile();
            return;
        }

        if ($action === 'profile.password') {
            $this->changePassword();
            return;
        }

        if ($action === 'profile.theme') {
            $this->saveThemePreference();
            return;
        }

        if (str_starts_with($action, 'admin.')) {
            $this->respond($this->platformAdministration->dispatch($action, $_POST));
        }

        $input = $_POST;
        if ($_FILES !== []) {
            $input['_files'] = $_FILES;
        }
        $response = $this->plugins->dispatch('POST', $action, $input);
        if ($response === null) {
            throw new HttpException('未找到对应操作。', 404);
        }
        $this->respond($response);
    }

    private function handleGet(): void
    {
        $page = $_GET['page'] ?? 'projects';
        if (!is_string($page)) {
            throw new HttpException('页面参数无效。', 422);
        }
        if ($page === 'login') {
            if (isset($_SESSION['user_id'])) {
                $this->redirect('?page=projects');
            }
            $this->render('login', ['title' => 'Sign in']);
            return;
        }

        // Public share pages are the only GET routes that skip the login gate,
        // and only when a plugin manifest explicitly declares them public. The
        // plugin handler still validates its own share token and limits every
        // read to the project the token was issued for.
        if ($this->plugins->isPublicRoute('GET', $page)) {
            Support::setDisplayTimezone(Support::resolveTimezone($this->db));
            $response = $this->plugins->dispatch('GET', $page, $_GET);
            if ($response === null) {
                throw new HttpException('页面不存在。', 404);
            }
            $this->respond($response);
            return;
        }

        Support::requireLogin();
        Support::setDisplayTimezone(Support::resolveTimezone($this->db));

        if ($page === 'module-asset') {
            $this->sendModuleAsset($_GET);
            return;
        }

        if ($page === 'profile') {
            $this->render(dirname(__DIR__) . '/views/profile.php', $this->profileData(), true);
            return;
        }

        if ($page === 'admin') {
            $section = $_GET['section'] ?? 'settings';
            if (!is_string($section)) {
                throw new HttpException('设置分区参数无效。', 422);
            }
            $this->render(
                dirname(__DIR__) . '/views/admin.php',
                $this->platformAdministration->pageData($section),
                true
            );
            return;
        }

        $response = $this->plugins->dispatch('GET', $page, $_GET);
        if ($response === null) {
            throw new HttpException('页面不存在。', 404);
        }

        $this->respond($response);
    }

    /**
     * Stream a manifest-declared plugin asset.
     *
     * The registry only knows files a plugin explicitly published from its own
     * public directory, so neither the module nor the file name can be used to
     * read anything else. Signed-in users only; assets carry no business data.
     *
     * @param array<string, mixed> $input
     */
    private function sendModuleAsset(array $input): void
    {
        $module = $input['module'] ?? '';
        $file = $input['file'] ?? '';
        if (!is_string($module) || !is_string($file)) {
            throw new HttpException('资源参数无效。', 422);
        }
        $path = $this->plugins->assetPath($module, $file);
        if ($path === null) {
            throw new HttpException('资源不存在。', 404);
        }
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $contentType = $extension === 'css' ? 'text/css' : 'application/javascript';
        $body = @file_get_contents($path);
        if ($body === false) {
            throw new HttpException('资源读取失败。', 500);
        }
        $version = $this->plugins->assetVersion($module, $file);
        $etag = '"' . $version . '"';

        header('Content-Type: ' . $contentType . '; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=31536000, immutable');
        header('ETag: ' . $etag);
        if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
            http_response_code(304);
            return;
        }
        header('Content-Length: ' . strlen($body));
        echo $body;
    }

    private function respond(PluginResponse $response): void
    {
        if ($response->type === 'redirect') {
            $location = $response->location;
            if (
                $location === null
                || preg_match('/[\r\n]/', $location) !== 0
                || !$this->isSafeRedirect($location)
            ) {
                throw new HttpException('插件返回了无效的跳转地址。', 500);
            }
            $this->redirect($location);
        }

        if ($response->type === 'download') {
            $this->sendDownload($response->data);
            return;
        }

        if ($response->type === 'inline') {
            $this->sendInline($response->data);
            return;
        }

        if ($response->type === 'raw') {
            $this->sendRaw($response->data);
            return;
        }

        if ($response->type === 'not_modified') {
            $this->sendNotModified($response->data['headers'] ?? []);
            return;
        }

        if ($response->type !== 'view' || $response->viewPath === null) {
            throw new HttpException('插件返回了无效的响应。', 500);
        }

        $this->render($response->viewPath, $response->data, true);
    }

    /**
     * Redirect targets must stay inside this application: an in-app query
     * ("?page=…"), a path under the app's own base directory, or an absolute URL
     * whose scheme/host/base all match the current request (the static share
     * publisher needs absolute links for chat clients). Foreign hosts,
     * protocol-relative "//evil" and backslashes are refused so a plugin can
     * never turn a response into an open redirect.
     */
    private function isSafeRedirect(string $location): bool
    {
        if (str_starts_with($location, '?')) {
            return true;
        }
        if (str_contains($location, '\\') || str_starts_with($location, '//')) {
            return false;
        }

        $base = self::requestBasePath();
        if (str_starts_with($location, '/')) {
            return $base !== '' && ($location === $base || str_starts_with($location, $base . '/'));
        }

        $parts = parse_url($location);
        if ($parts === false || !isset($parts['scheme'], $parts['host'], $parts['path'])) {
            return false;
        }
        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return false;
        }
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        $authority = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if ($host === '' || strcasecmp($authority, $host) !== 0) {
            return false;
        }

        return $base !== '' && ($parts['path'] === $base || str_starts_with($parts['path'], $base . '/'));
    }

    /** The application's own base path, e.g. "/o/public" ("" when at root). */
    private static function requestBasePath(): string
    {
        $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php');
        $base = str_replace('\\', '/', dirname($script));

        return ($base === '/' || $base === '.' || $base === '') ? '' : rtrim($base, '/');
    }

    /** Stream a pre-rendered body (static share page) without layout wrapping. */
    private function sendRaw(array $data): void
    {
        $body = $data['body'] ?? null;
        $contentType = $data['content_type'] ?? null;
        if (!is_string($body) || !is_string($contentType) || preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+#i', $contentType) !== 1) {
            throw new HttpException('插件返回了无效的静态内容。', 500);
        }
        // Plugin-provided headers replace the entry script's defaults where
        // names collide (e.g. the static share page's own CSP, which allows
        // its inline CSS/JS while denying every network source).
        foreach (($data['headers'] ?? []) as $name => $value) {
            if (is_string($name) && preg_match('/^[A-Za-z0-9-]+$/', $name) === 1 && is_string($value) && preg_match('/[\r\n]/', $value) !== 1) {
                header($name . ': ' . $value);
            }
        }
        header('Content-Type: ' . $contentType);
        header('Content-Length: ' . strlen($body));
        echo $body;
    }

    private function sendNotModified(array $headers): void
    {
        http_response_code(304);
        foreach ($headers as $name => $value) {
            if (is_string($name) && preg_match('/^[A-Za-z0-9-]+$/', $name) === 1 && is_string($value) && preg_match('/[\r\n]/', $value) !== 1) {
                header($name . ': ' . $value);
            }
        }
    }

    private function render(string $view, array $viewData = [], bool $isAbsolutePath = false): void
    {
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);

        $escape = [Support::class, 'escape'];
        // The login form needs a CSRF token before any session user exists.
        // Only the anonymous public share view skips it: minting a token there
        // would hand every visitor a session credential and start a session
        // per crawler hit, and that view renders no forms at all.
        $isPublicShareView = $viewData['publicShareView'] ?? false;
        $csrfToken = $isPublicShareView === true ? '' : Support::csrfToken();
        $username = (string) ($_SESSION['username'] ?? '');
        // Top bar shows the recorded Chinese name; accounts without one fall
        // back to the login username (see views/layout.php).
        $displayName = (string) ($_SESSION['display_name'] ?? '');
        $canManagePlatform = isset($_SESSION['user_id'])
            && Support::hasPermission($this->db, 'manage_platform');
        $appearance = $this->platformAdministration->appearance();
        $theme = $this->resolveTheme((int) ($_SESSION['user_id'] ?? 0), $appearance['theme']);
        $platformName = $appearance['platform_name'];
        $brandMark = self::brandMark($platformName);
        // V2.1 sidebar: aggregate plugin-declared entries once per render. The
        // layout decides whether project groups apply (valid current project);
        // anonymous views receive an empty list. No authorization is added or
        // removed here — plugins already filtered their items by permission.
        $sidebarItems = isset($_SESSION['user_id']) ? $this->plugins->sidebarItems() : [];
        $projectDirectory = isset($_SESSION['user_id']) ? $this->plugins->projectDirectory() : [];
        // Project-home cards: only the project overview asks for its list under
        // the explicit projectOverview flag, so every other page skips the
        // aggregate query instead of paying for a badge it never renders.
        $projectProgress = isset($_SESSION['user_id']) && ($viewData['projectOverview'] ?? false) === true
            ? $this->plugins->projectProgress()
            : [];
        $db = $this->db;
        // The shell needs the current project on EVERY signed-in page, including
        // shared-catalogue views (brands/suppliers/…) that do not pass it
        // themselves. Resolve it from the server-side session exactly like the
        // plugins do; a view-provided value still wins (EXTR_SKIP below).
        if (isset($_SESSION['user_id']) && !array_key_exists('currentProject', $viewData)) {
            $currentProject = (new ProjectContext($this->db))->current();
        }
        extract($viewData, EXTR_SKIP);
        // V2.2 project cockpit: the home page asks for its cross-module figures
        // under the explicit projectOverview flag, so no other page pays for the
        // aggregate queries. Providers already applied their permission gates.
        $projectHomeSummary = ['metrics' => [], 'tasks' => [], 'costs' => []];
        if (
            isset($_SESSION['user_id'])
            && ($viewData['projectOverview'] ?? false) === true
            && is_array($currentProject ?? null)
        ) {
            $projectHomeSummary = $this->plugins->projectHomeSummary((int) $currentProject['project_id']);
        }
        $viewPath = $isAbsolutePath ? $view : dirname(__DIR__) . '/views/' . $view . '.php';
        if (!is_file($viewPath)) {
            throw new HttpException('页面模板不存在。', 500);
        }
        require $viewPath;
    }

    private function sendDownload(array $data): void
    {
        $filename = $data['filename'] ?? null;
        $contentType = $data['content_type'] ?? null;
        $body = $data['body'] ?? null;
        if (
            !is_string($filename)
            || $filename === ''
            || mb_strlen($filename, 'UTF-8') > 150
            || preg_match('/["\\;\x00-\x1F\x7F]/', $filename) === 1
        ) {
            throw new HttpException('插件返回了无效的下载文件名。', 500);
        }
        if (!is_string($contentType) || preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $contentType) !== 1) {
            throw new HttpException('插件返回了无效的下载类型。', 500);
        }
        if (!is_string($body)) {
            throw new HttpException('插件返回了无效的下载内容。', 500);
        }

        header('Content-Type: ' . $contentType);
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $filename) === 1) {
            header('Content-Disposition: attachment; filename="' . $filename . '"');
        } else {
            $fallback = preg_match('/\.[A-Za-z0-9]{1,10}$/', $filename) === 1
                ? 'download.' . substr($filename, (int) strrpos($filename, '.') + 1)
                : 'download';
            header("Content-Disposition: attachment; filename=\"{$fallback}\"; filename*=UTF-8''" . rawurlencode($filename));
        }
        header('Content-Length: ' . strlen($body));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store, max-age=0');
        echo $body;
    }

    private function sendInline(array $data): void
    {
        $filename = $data['filename'] ?? null;
        $contentType = $data['content_type'] ?? null;
        $body = $data['body'] ?? null;
        if (
            !is_string($filename)
            || $filename === ''
            || mb_strlen($filename, 'UTF-8') > 150
            || preg_match('/["\\;\x00-\x1F\x7F]/', $filename) === 1
        ) {
            throw new HttpException('插件返回了无效的图片文件名。', 500);
        }
        if (!is_string($contentType) || preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $contentType) !== 1) {
            throw new HttpException('插件返回了无效的图片类型。', 500);
        }
        if (!is_string($body)) {
            throw new HttpException('插件返回了无效的图片内容。', 500);
        }

        header('Content-Type: ' . $contentType);
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $filename) === 1) {
            header('Content-Disposition: inline; filename="' . $filename . '"');
        } else {
            $fallback = preg_match('/\.[A-Za-z0-9]{1,10}$/', $filename) === 1
                ? 'image.' . substr($filename, (int) strrpos($filename, '.') + 1)
                : 'image';
            header("Content-Disposition: inline; filename=\"{$fallback}\"; filename*=UTF-8''" . rawurlencode($filename));
        }
        header('Content-Length: ' . strlen($body));
        header('X-Content-Type-Options: nosniff');
        // The bytes live in the user's browser, not on this server. An object key
        // embeds 16 random bytes and is never rewritten in place (uploads INSERT
        // a new key, removals DELETE it), so a given URL always means the same
        // image: a year of freshness is safe, and "immutable" stops the browser
        // from revalidating on every reload. A replaced photo gets a brand-new
        // URL, which the freshly rendered page carries, so only the changed
        // image is ever fetched again. Sensitive attachments (e.g. receipts) may
        // supply a stricter policy such as "no-cache" so a deleted or revoked
        // image is revalidated before the browser reuses it.
        $cacheControl = $data['cache_control'] ?? null;
        if (!is_string($cacheControl) || preg_match('/^[A-Za-z0-9=,. *-]+$/', $cacheControl) !== 1) {
            $cacheControl = 'private, max-age=31536000, immutable';
        }
        header('Cache-Control: ' . $cacheControl);
        $etag = $data['etag'] ?? null;
        if (is_string($etag) && preg_match('/^"[A-Za-z0-9._-]+"$/', $etag) === 1) {
            // A validator for the cases where the browser does revalidate
            // (cache cleared, hard reload): the plugin can answer 304 from the
            // key alone, without reading the remote object at all.
            header('ETag: ' . $etag);
        }
        echo $body;
    }

    private function saveProfile(): void
    {
        $displayName = $_POST['display_name'] ?? '';
        $timezone = $_POST['timezone'] ?? '';
        if (!is_string($displayName) || !is_string($timezone)) {
            throw new HttpException('个人设置字段格式无效。', 422);
        }
        $profile = new ProfileService($this->db);
        $savedName = $profile->saveProfile(
            (int) ($_SESSION['user_id'] ?? 0),
            $displayName,
            $timezone
        );
        $_SESSION['display_name'] = $savedName;
        Support::flash('个人资料已保存。');
        $this->redirect('?page=profile');
    }

    private function changePassword(): void
    {
        $currentPassword = $_POST['current_password'] ?? '';
        $newPassword = $_POST['new_password'] ?? '';
        $confirmation = $_POST['new_password_confirmation'] ?? '';
        if (!is_string($currentPassword) || !is_string($newPassword) || !is_string($confirmation)) {
            throw new HttpException('密码字段格式无效。', 422);
        }

        (new ProfileService($this->db))->changePassword(
            (int) ($_SESSION['user_id'] ?? 0),
            $currentPassword,
            $newPassword,
            $confirmation
        );
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        Support::flash('密码已更新，下次登录请使用新密码。');
        $this->redirect('?page=profile');
    }

    /**
     * The page theme to render: the signed-in user's own choice, falling back
     * to the platform default (also used by the anonymous login page) when the
     * account has no preference. Only light/dark are ever returned.
     */
    private function resolveTheme(int $userId, string $platformDefault): string
    {
        if ($userId < 1) {
            return $platformDefault;
        }
        $statement = $this->db->prepare('SELECT theme FROM Users WHERE user_id = :user_id');
        $statement->execute(['user_id' => $userId]);
        $stored = $statement->fetchColumn();

        return is_string($stored) && in_array($stored, ProfileService::THEMES, true)
            ? $stored
            : $platformDefault;
    }

    /**
     * Saves the theme picked from the personal settings page or the top-bar
     * toggle, then returns to the page the switch was made on.
     */
    private function saveThemePreference(): void
    {
        $theme = $_POST['theme'] ?? '';
        $return = $_POST['return'] ?? '';
        if (!is_string($theme) || !is_string($return)) {
            throw new HttpException('主题字段格式无效。', 422);
        }
        (new ProfileService($this->db))->saveTheme((int) ($_SESSION['user_id'] ?? 0), $theme);
        Support::flash('页面主题已保存。');
        $this->redirect($this->themeReturnTarget($return));
    }

    /**
     * Only an in-app "?page=…" query is echoed back after a theme change, so a
     * forged return value can never turn the redirect into an open redirect.
     */
    private function themeReturnTarget(string $return): string
    {
        if (preg_match('/^\?page=[a-z0-9-]{1,40}(?:&(?:section=[a-z0-9-]{1,20}|record_id=[1-9][0-9]{0,9}))?$/', $return) === 1) {
            return $return;
        }

        return '?page=projects';
    }

    private function profileData(): array
    {
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        $statement = $this->db->prepare('SELECT username, display_name, timezone, theme FROM Users WHERE user_id = :user_id');
        $statement->execute(['user_id' => $userId]);
        $user = $statement->fetch() ?: ['username' => '', 'display_name' => null, 'timezone' => null, 'theme' => null];

        $defaultTimezone = 'Asia/Shanghai';
        $setting = $this->db->prepare("SELECT setting_value FROM System_Settings WHERE setting_key = 'timezone'");
        $setting->execute();
        $stored = $setting->fetchColumn();
        if (is_string($stored) && Support::isValidTimezone($stored)) {
            $defaultTimezone = $stored;
        }

        return [
            'title' => '个人设置',
            'currentUsername' => (string) ($_SESSION['username'] ?? ($user['username'] ?? '')),
            'currentDisplayName' => (string) ($_SESSION['display_name'] ?? ($user['display_name'] ?? '')),
            'userDisplayName' => (string) ($user['display_name'] ?? ''),
            'userTimezone' => (string) ($user['timezone'] ?? ''),
            'defaultTimezone' => $defaultTimezone,
            'effectiveTimezone' => Support::displayTimezone()->getName(),
            'timezones' => Support::timezoneOptions(),
            'currentLocalTime' => Support::nowLocal('Y-m-d H:i:s'),
            // Page theme is a personal preference; an empty value follows the
            // platform default that the anonymous pages also use.
            'userTheme' => (string) ($user['theme'] ?? ''),
            'defaultTheme' => $this->platformAdministration->appearance()['theme'],
        ];
    }

    private static function brandMark(string $platformName): string
    {
        $mark = mb_substr(trim($platformName), 0, 1, 'UTF-8');
        if ($mark === '') {
            return 'O';
        }

        return mb_strtoupper($mark, 'UTF-8');
    }

    private function redirect(string $location): never
    {
        header('Location: ' . $location, true, 303);
        exit;
    }
}
