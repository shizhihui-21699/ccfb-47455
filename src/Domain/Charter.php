<?php

declare(strict_types=1);

namespace Nongjing\Domain;

/**
 * 村（股份经济合作社）章程配置。
 *
 * 各村章程差异点全部通过本配置调整，未覆盖的键使用内置默认值（常见做法）。
 * 配置以 JSON 形式保存在 villages.charter_json 字段，可由管理端逐村修改。
 *
 * 配置分组：
 *  - membership      成员资格认定规则（户籍/承包地/生活保障三要素 + 特殊保留情形）
 *  - farming_age     农龄计算口径
 *  - equity          人口股、农龄股折股量化方式
 *  - solidification  股权固化（生不增、死不减）
 *  - inheritance     继承
 *  - transfer        组织内部转让
 *  - household_split 一户内分户拆股
 */
final class Charter
{
    /**
     * 常见做法默认章程。
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'membership' => [
                // 综合认定模式：
                //   strict  严格模式：户籍 + 承包地 + 生活保障 三者同时满足才认定
                //   weighted 加权模式：三要素按权重打分，达到分数线即认定（各村可调权重与分数线）
                'mode' => 'strict',
                'weighted' => [
                    'weights' => ['hukou' => 0.4, 'land' => 0.3, 'security' => 0.3],
                    'pass_score' => 0.6,
                ],
                // 是否要求本集体户籍（个别章程允许历史成员户籍在镇集体户仍认定，可关）
                'require_hukou' => true,
                // 公职人员（机关事业单位在编/国企正式人员）是否排除成员资格
                'exclude_civil_servant' => true,
                // 特殊保留情形开关与条件（常见做法，可逐村调整）
                'married_out_daughter' => [
                    // 外嫁女：户籍未迁出的保留资格
                    'enabled' => true,
                    'require_hukou_retained' => true,
                ],
                'student' => [
                    // 大中专学生：因就学迁出户籍的保留资格，毕业后是否迁回不影响固化时点认定
                    'enabled' => true,
                    'retain_after_graduation_years' => 2,
                ],
                'serviceman' => [
                    // 义务兵/士官：因服兵役迁出户籍的保留资格；军官（职业军人）按公职处理可排除
                    'enabled' => true,
                    'exclude_officer' => true,
                ],
                'prisoner' => [
                    // 服刑人员：保留成员资格
                    'enabled' => true,
                ],
                'live_in_son_in_law' => [
                    // 入赘女婿：结婚 + 户籍迁入 + 女方家庭承担赡养义务（在原集体无承包地/股权）
                    'enabled' => true,
                    'require_hukou_in' => true,
                    'require_no_external_shares' => true,
                    'require_spouse_member' => true,
                ],
                'adoption' => [
                    // 收养子女：合法收养登记 + 户籍迁入；事实收养需共同生活年限
                    'enabled' => true,
                    'require_legal_registration' => true,
                    'de_facto_cohabitation_years' => 3,
                ],
                // 经成员（代表）大会表决特殊认定的人员，直接认可（人工兜底通道）
                'allow_manual_approved' => true,
            ],
            'farming_age' => [
                // 农龄起算年龄（周岁），常见 16 周岁
                'start_age' => 16,
                // 农龄截止年龄（周岁），常见 60 周岁；null 表示算到固化基准日
                'end_age' => 60,
                // 不足一年是否按一年计（常见做法按满年计，false）
                'round_up_partial_year' => false,
            ],
            'equity' => [
                // 折股模式：
                //   fixed 固定折股率：每人 人口股 = 人口股基数，农龄股 = 农龄 × 每年农龄股
                //   pool  股权池模式：总人口股/总农龄股两个池子按权重分配，最大余数法取整
                'mode' => 'fixed',
                'fixed' => [
                    'per_capita_shares' => 100,
                    'per_farming_year_shares' => 10,
                ],
                'pool' => [
                    // 两池占集体总股权的权重，合计须为 1
                    'weight_population' => 0.6,
                    'weight_farming' => 0.4,
                    'total_collective_shares' => 1_000_000,
                ],
            ],
            'solidification' => [
                // 固化基准日（各村不同；建村时录入，这里只放占位默认）
                'base_date' => '2018-12-31',
                // 固化后：新增人口（出生/迁入）不增股，死亡不减股
                'no_increase_after' => true,
                'no_decrease_after' => true,
            ],
            'inheritance' => [
                'enabled' => true,
                // 继承人是否须为本组织成员：
                //   member_only   仅本组织成员可继承
                //   family_first  法定继承人可继承（非成员继承的股权只享收益权，受限）
                'heir_scope' => 'family_first',
                // 非成员继承人所持股权的限制
                'restrict_non_member' => true,
                'non_member_can_transfer' => false,
                // 是否允许遗嘱继承（章程常见：法定继承为主，遗嘱须备案）
                'allow_will' => true,
            ],
            'transfer' => [
                'enabled' => true,
                // 仅允许本组织内部转让
                'internal_only' => true,
                // 单人持股上限占集体总股权比例（防止股权集中），null 不限制
                'max_holding_ratio' => 0.05,
                // 是否须经合作社/街道审批备案
                'require_approval' => true,
                // 受让人是否须为成员
                'transferee_must_be_member' => true,
            ],
            'household_split' => [
                // 拆股方式：
                //   follow_person 按人头随人走：先把个人名下股权归集，再分入新户
                //   declaration   由户内协商申报分配比例，须户内全体成员签字确认
                //   auto_equal    不申报时按新户户内人口均分
                'method' => 'follow_person',
                'fallback_method' => 'auto_equal',
                'require_household_consent' => true,
                'require_approval' => true,
            ],
        ];
    }

    /**
     * @var array<string, mixed>
     */
    private array $config;

    /**
     * @param array<string, mixed>|null $overrides 村级覆盖项（与默认值深度合并）
     */
    public function __construct(?array $overrides = null)
    {
        $this->config = $overrides === null
            ? self::defaults()
            : self::merge(self::defaults(), $overrides);
    }

    /**
     * 点路径读取，例如 $charter->get('membership.mode')。
     */
    public function get(string $path, mixed $default = null): mixed
    {
        $node = $this->config;
        foreach (explode('.', $path) as $key) {
            if (!is_array($node) || !array_key_exists($key, $node)) {
                return $default;
            }
            $node = $node[$key];
        }
        return $node;
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->config;
    }

    /**
     * 深度合并：关联数组递归合并，标量/索引数组以覆盖值为准。
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    public static function merge(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if (
                is_array($value) &&
                isset($base[$key]) &&
                is_array($base[$key]) &&
                !array_is_list($value)
            ) {
                $base[$key] = self::merge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }
        return $base;
    }
}
