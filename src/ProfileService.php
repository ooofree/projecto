<?php
declare(strict_types=1);

namespace ProjectO;

use PDO;
use Throwable;

/**
 * Personal account settings for a signed-in user.
 */
final class ProfileService
{
    private const MINIMUM_PASSWORD_LENGTH = 12;
    private const MAX_DISPLAY_NAME_LENGTH = 100;
    /** Page themes a user may pick; an empty value follows the platform default. */
    public const THEMES = ['light', 'dark'];

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Saves the signed-in user's own page theme.
     *
     * The preference lives on the account (not in System_Settings), so two
     * people on the same installation can keep different themes. An empty
     * value clears the preference and falls back to the platform default
     * (the same value the anonymous login page uses).
     */
    public function saveTheme(int $userId, string $theme): void
    {
        if ($userId < 1) {
            throw new HttpException('登录状态无效，请重新登录。', 401);
        }
        $theme = trim($theme);
        if ($theme !== '' && !in_array($theme, self::THEMES, true)) {
            throw new HttpException('主题选项无效。', 422);
        }

        $statement = $this->db->prepare(
            'UPDATE Users SET theme = :theme WHERE user_id = :user_id'
        );
        $statement->execute([
            'theme' => $theme === '' ? null : $theme,
            'user_id' => $userId,
        ]);
        Support::audit(
            $this->db,
            'profile.theme.update',
            'Changed own page theme to ' . ($theme === '' ? 'platform default' : $theme) . '.'
        );
    }

    public function saveTimezone(int $userId, string $timezone): void
    {
        $timezone = trim($timezone);
        if ($timezone !== '' && !Support::isValidTimezone($timezone)) {
            throw new HttpException('时区选项无效。', 422);
        }
        $statement = $this->db->prepare(
            'UPDATE Users SET timezone = :timezone WHERE user_id = :user_id'
        );
        $statement->execute([
            'timezone' => $timezone === '' ? null : $timezone,
            'user_id' => $userId,
        ]);
    }

    /**
     * Saves the personal profile (display name + timezone) atomically, so an
     * invalid timezone cannot leave a half-applied name change behind.
     *
     * @return string the trimmed display name that was saved
     */
    public function saveProfile(int $userId, string $displayName, string $timezone): string
    {
        $this->db->beginTransaction();
        try {
            $savedName = $this->saveDisplayName($userId, $displayName);
            $this->saveTimezone($userId, $timezone);
            $this->db->commit();

            return $savedName;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Saves the Chinese name shown across the platform. The login username
     * stays unchanged; an empty name falls back to that username in the UI.
     *
     * @return string the trimmed name that was saved (may be empty)
     */
    public function saveDisplayName(int $userId, string $displayName): string
    {
        $displayName = trim($displayName);
        if (mb_strlen($displayName, 'UTF-8') > self::MAX_DISPLAY_NAME_LENGTH) {
            throw new HttpException('姓名最多为 ' . self::MAX_DISPLAY_NAME_LENGTH . ' 个字符。', 422);
        }
        if (preg_match('/[\x00-\x1F\x7F]/u', $displayName) === 1) {
            throw new HttpException('姓名不能包含控制字符。', 422);
        }
        if ($userId < 1) {
            throw new HttpException('登录状态无效，请重新登录。', 401);
        }

        $statement = $this->db->prepare(
            'UPDATE Users SET display_name = :display_name WHERE user_id = :user_id'
        );
        $statement->execute([
            'display_name' => $displayName === '' ? null : $displayName,
            'user_id' => $userId,
        ]);
        Support::audit($this->db, 'profile.display_name.update', 'Changed own display name.');

        return $displayName;
    }

    /**
     * Changes the signed-in user's own password after verifying the current one.
     * Password values are never written to the audit log.
     */
    public function changePassword(
        int $userId,
        string $currentPassword,
        string $newPassword,
        string $confirmation
    ): void {
        if ($userId < 1) {
            throw new HttpException('登录状态无效，请重新登录。', 401);
        }
        if ($currentPassword === '') {
            throw new HttpException('请输入当前密码。', 422);
        }
        if (strlen($newPassword) < self::MINIMUM_PASSWORD_LENGTH) {
            throw new HttpException('新密码至少需要 12 个字符。', 422);
        }
        if (!hash_equals($newPassword, $confirmation)) {
            throw new HttpException('两次输入的新密码不一致。', 422);
        }

        $statement = $this->db->prepare(
            'SELECT password_hash FROM Users WHERE user_id = :user_id AND is_active = 1'
        );
        $statement->execute(['user_id' => $userId]);
        $storedHash = $statement->fetchColumn();
        if (!is_string($storedHash) || $storedHash === '') {
            throw new HttpException('账号不存在或已停用，请重新登录。', 401);
        }
        if (!password_verify($currentPassword, $storedHash)) {
            throw new HttpException('当前密码不正确。', 422);
        }
        if (password_verify($newPassword, $storedHash)) {
            throw new HttpException('新密码不能与当前密码相同。', 422);
        }

        $update = $this->db->prepare(
            'UPDATE Users SET password_hash = :password_hash WHERE user_id = :user_id'
        );
        $update->execute([
            'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
            'user_id' => $userId,
        ]);
        Support::audit($this->db, 'profile.password.update', 'Changed own password.');
    }
}
