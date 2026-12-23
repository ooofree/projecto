<?php
/**
 * 清单成本对比共用的金额格式化与差额着色。
 *
 * 被 cost-comparison.php（总表）与 cost-comparison-discipline.php（单专业三价页）共用，
 * 只为避免两个页面各写一套绿/红判断；调用方必须已在作用域里提供 $escape。
 *
 * 差额着色（2026-12-23）：正数＝清单价高于成本（有节余）=绿；负数＝成本超出清单价=红；
 * 0 与缺值不着色（阈值 ±0.0049 吸收浮点误差）。
 */
if (!isset($money)) {
    $money = static function ($value) use ($escape): string {
        return $value === null
            ? '<span class="muted">—</span>'
            : $escape(number_format((float) $value, 2));
    };
}
if (!isset($moneyOr)) {
    $moneyOr = static function ($value, string $empty) use ($escape): string {
        return $value === null
            ? '<span class="muted">' . $escape($empty) . '</span>'
            : $escape(number_format((float) $value, 2));
    };
}
if (!isset($number)) {
    $number = static function ($value, int $decimals = 2) use ($escape): string {
        return $value === null
            ? '<span class="muted">—</span>'
            : $escape(number_format((float) $value, $decimals));
    };
}
if (!isset($signClass)) {
    $signClass = static function ($value): string {
        if ($value === null || $value === '') {
            return '';
        }
        $diff = (float) $value;

        return $diff > 0.0049 ? ' is-pos' : ($diff < -0.0049 ? ' is-neg' : '');
    };
}
if (!isset($unitLabel)) {
    // 材料单位在库里多写成 m^2 / m^3，展示时转成上标，避免图里出现「m^2」。
    $unitLabel = static function ($unit): string {
        $text = (string) ($unit ?? '');

        return str_replace(['^2', '^3'], ['²', '³'], $text);
    };
}
if (!isset($signedNumber)) {
    // 纯数值差（量差这类不是金额的差）：同样正绿负红、0 与缺值不着色。
    $signedNumber = static function ($value, int $decimals = 2) use ($number, $signClass): string {
        if ($value === null) {
            return $number(null, $decimals);
        }
        $class = trim($signClass($value));
        $text = $number($value, $decimals);

        return $class === '' ? $text : '<span class="' . $class . '">' . $text . '</span>';
    };
}
if (!isset($signedMoney)) {
    $signedMoney = static function ($value, string $empty = '—') use ($moneyOr, $signClass): string {
        if ($value === null) {
            return $moneyOr(null, $empty);
        }
        $class = trim($signClass($value));
        $text = $moneyOr($value, $empty);

        return $class === '' ? $text : '<span class="' . $class . '">' . $text . '</span>';
    };
}
