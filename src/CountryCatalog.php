<?php
declare(strict_types=1);

namespace ProjectO;

/**
 * 国家 / 地区代码目录（ISO 3166-1 alpha-2）。
 *
 * 供应商国家默认中国，其余通过下拉选择；这里只保留常用的贸易与项目所在地，
 * 未登记的代码在业务层会被拒绝，避免自由文本造成的脏数据。
 */
final class CountryCatalog
{
    public const DEFAULT_CODE = 'CN';

    private const DATA = <<<'COUNTRIES'
CN|中国
HK|中国香港
MO|中国澳门
TW|中国台湾
JP|日本
KR|韩国
SG|新加坡
MY|马来西亚
TH|泰国
VN|越南
ID|印度尼西亚
PH|菲律宾
IN|印度
PK|巴基斯坦
BD|孟加拉国
LK|斯里兰卡
MM|缅甸
KH|柬埔寨
LA|老挝
MN|蒙古
KZ|哈萨克斯坦
UZ|乌兹别克斯坦
AE|阿联酋
SA|沙特阿拉伯
QA|卡塔尔
KW|科威特
BH|巴林
OM|阿曼
IL|以色列
TR|土耳其
IR|伊朗
EG|埃及
ZA|南非
NG|尼日利亚
KE|肯尼亚
MA|摩洛哥
GB|英国
IE|爱尔兰
FR|法国
DE|德国
IT|意大利
ES|西班牙
PT|葡萄牙
NL|荷兰
BE|比利时
LU|卢森堡
CH|瑞士
AT|奥地利
SE|瑞典
NO|挪威
DK|丹麦
FI|芬兰
IS|冰岛
PL|波兰
CZ|捷克
SK|斯洛伐克
HU|匈牙利
RO|罗马尼亚
BG|保加利亚
GR|希腊
HR|克罗地亚
SI|斯洛文尼亚
RS|塞尔维亚
UA|乌克兰
RU|俄罗斯
LT|立陶宛
LV|拉脱维亚
EE|爱沙尼亚
US|美国
CA|加拿大
MX|墨西哥
BR|巴西
AR|阿根廷
CL|智利
PE|秘鲁
CO|哥伦比亚
EC|厄瓜多尔
AU|澳大利亚
NZ|新西兰
COUNTRIES;

    /** @return array<string, string> code => 中文名，按目录顺序 */
    public static function options(): array
    {
        $options = [];
        foreach (explode("\n", self::DATA) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            [$code, $name] = explode('|', $line, 2);
            $options[strtoupper($code)] = $name;
        }

        return $options;
    }

    public static function has(string $code): bool
    {
        return isset(self::options()[strtoupper(trim($code))]);
    }

    public static function label(?string $code): string
    {
        $code = strtoupper(trim((string) $code));
        if ($code === '') {
            return '';
        }

        return self::options()[$code] ?? $code;
    }
}