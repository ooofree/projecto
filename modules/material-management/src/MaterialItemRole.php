<?php
declare(strict_types=1);

namespace ProjectO\Modules\MaterialManagement;

/**
 * 材料条目的「结构角色」与「业务性质」判定（40 号任务）。
 *
 * 两个概念严格分开：
 * - 结构角色只由 Material_Compositions 的父子计数派生：组合父项 / 组成子件 / 独立条目。
 *   独立条目只表示「没有组成关系」，不代表它是工序。
 * - 业务性质来自材料分类，不由结构关系、名称关键词或编码前缀推断。
 *   现有分类中只有明确的非实物分类（见 PROCESS_CATEGORY_NAMES）判为工序/措施项；
 *   其余有分类的条目按实物材料处理；未分类的条目为「未识别」。
 *
 * 分类审计结论见 41 号交付记录：当前库 133 条材料中，「非材料类」分类下 9 条全部是
 * 拆除/砌筑/隔墙类工序或措施项，与实物材料无交集；映射可确定性验证。
 * 该白名单只作为「业务性质来源」使用，不能反过来改变结构角色。
 */
final class MaterialItemRole
{
    public const ROLE_ASSEMBLY = 'assembly';
    public const ROLE_CHILD = 'child';
    public const ROLE_STANDALONE = 'standalone';

    public const NATURE_PROCESS = 'process';
    public const NATURE_MATERIAL = 'material';
    public const NATURE_UNKNOWN = 'unknown';

    /**
     * 非实物（工序/人工/措施）分类命名白名单。
     * 只在分类审计通过后维护；新增条目必须先核对存量数据。
     */
    public const PROCESS_CATEGORY_NAMES = ['非材料类'];

    public static function structureRole(int $childCount, int $parentCount): string
    {
        if ($childCount > 0) {
            return self::ROLE_ASSEMBLY;
        }
        if ($parentCount > 0) {
            return self::ROLE_CHILD;
        }

        return self::ROLE_STANDALONE;
    }

    public static function structureLabel(string $role): string
    {
        return match ($role) {
            self::ROLE_ASSEMBLY => '组合父项',
            self::ROLE_CHILD => '组成子件',
            default => '独立条目',
        };
    }

    /**
     * 业务性质：分类本身或其父分类命中白名单 → 工序；有分类 → 实物材料；无分类 → 未识别。
     * 结构角色不参与判断（否则独立实物材料会被误判为工序）。
     */
    public static function businessNature(?string $categoryName, ?string $parentCategoryName = null): string
    {
        foreach ([$categoryName, $parentCategoryName] as $name) {
            if (self::isProcessCategoryName($name)) {
                return self::NATURE_PROCESS;
            }
        }
        if ($categoryName !== null && trim($categoryName) !== '') {
            return self::NATURE_MATERIAL;
        }

        return self::NATURE_UNKNOWN;
    }

    public static function natureLabel(string $nature): string
    {
        return match ($nature) {
            self::NATURE_PROCESS => '工序/措施项',
            self::NATURE_MATERIAL => '实物材料',
            default => '未识别',
        };
    }

    public static function isProcessCategoryName(?string $name): bool
    {
        if ($name === null) {
            return false;
        }
        $name = trim($name);
        if ($name === '') {
            return false;
        }

        return in_array($name, self::PROCESS_CATEGORY_NAMES, true);
    }

    /**
     * 给材料目录行补上派生的角色字段，供页面与 JSON 共用同一口径。
     *
     * @param array<string, mixed> $material
     * @return array<string, mixed>
     */
    public static function decorate(array $material): array
    {
        $childCount = (int) ($material['child_count'] ?? 0);
        $parentCount = (int) ($material['parent_count'] ?? 0);
        $role = self::structureRole($childCount, $parentCount);
        $nature = self::businessNature(
            isset($material['category_name']) && $material['category_name'] !== null
                ? (string) $material['category_name']
                : null,
            isset($material['parent_category_name']) && $material['parent_category_name'] !== null
                ? (string) $material['parent_category_name']
                : null
        );

        $material['child_count'] = $childCount;
        $material['parent_count'] = $parentCount;
        $material['structure_role'] = $role;
        $material['structure_role_label'] = self::structureLabel($role);
        $material['business_nature'] = $nature;
        $material['business_nature_label'] = self::natureLabel($nature);
        if ($nature === self::NATURE_PROCESS) {
            $material['sample_required'] = 'exempt';
        }

        return $material;
    }
}