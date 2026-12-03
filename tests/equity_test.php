<?php

declare(strict_types=1);

/**
 * 领域规则自动化测试（零依赖，直接 php tests/equity_test.php 运行）。
 * 每个用例独立内存库，断言覆盖题目全部硬性规则。
 */

require __DIR__ . '/../vendor/autoload.php';

use Nongjing\App\Container;
use Nongjing\Domain\Charter;
use Nongjing\Domain\DomainException;
use Nongjing\Domain\Equity\FarmingAgeService;
use Nongjing\Domain\Membership\Person;

$passed = 0;
$failed = 0;

function check(string $name, bool $condition, string $detail = ''): void
{
    global $passed, $failed;
    if ($condition) {
        echo "  ✓ {$name}\n";
        $passed++;
    } else {
        echo "  ✗ {$name} {$detail}\n";
        $failed++;
    }
}

function checkThrows(string $name, callable $fn, ?string $messageContains = null): void
{
    global $passed, $failed;
    try {
        $fn();
        echo "  ✗ {$name}（预期抛异常但未抛出）\n";
        $failed++;
    } catch (DomainException $e) {
        if ($messageContains !== null && !str_contains($e->getMessage(), $messageContains)) {
            echo "  ✗ {$name}（异常信息不含 {$messageContains}，实际：{$e->getMessage()}）\n";
            $failed++;
            return;
        }
        echo "  ✓ {$name}\n";
        $passed++;
    }
}

function freshContainer(): Container
{
    $c = new Container(':memory:');
    $c->db()->migrate();
    return $c;
}

function personFixture(array $overrides = []): Person
{
    $row = array_merge([
        'id' => 1,
        'village_id' => 1,
        'household_id' => 1,
        'name' => '测试人',
        'id_card' => null,
        'gender' => '男',
        'birth_date' => '1970-01-01',
        'relation' => null,
        'hukou_status' => 'local',
        'hukou_move_date' => null,
        'tags_json' => '[]',
        'spouse_id' => null,
        'has_land_contract' => 1,
        'collective_security' => 1,
        'external_shares' => 0,
        'legal_adoption_registered' => 0,
        'cohabitation_start_date' => null,
        'manual_approved' => 0,
        'status' => 'alive',
        'death_date' => null,
    ], $overrides);
    return Person::fromRow($row);
}

// ======================================================================
echo "一、农龄计算\n";
// ======================================================================
$svc = new FarmingAgeService();
$charter = new Charter(); // 基准日 2018-12-31，16 起算、60 截止

// 1970-01-01 出生：2018 年满 48 岁，16 岁起算 → 32 年，未到 60
$years = $svc->farmingYears(personFixture(['birth_date' => '1970-01-01']), $charter);
check('1970年出生农龄=32年', $years === 32, "实际 {$years}");

// 1955-03-01 出生：2018 年 63 岁，农龄截到 60 岁 → 44 年
$years = $svc->farmingYears(personFixture(['birth_date' => '1955-03-01']), $charter);
check('1955年出生农龄截到60岁=44年', $years === 44, "实际 {$years}");

// 2005-06-01 出生：2018 年 13 岁，未到 16 → 0
$years = $svc->farmingYears(personFixture(['birth_date' => '2005-06-01']), $charter);
check('未满16周岁农龄=0', $years === 0, "实际 {$years}");

// 2002-06-01 出生：2018 年 16 岁但生日在 6 月，基准日 12 月已过生日 → 满 16，农龄 0 年
$years = $svc->farmingYears(personFixture(['birth_date' => '2002-06-01']), $charter);
check('刚满16周岁农龄=0', $years === 0, "实际 {$years}");

// ======================================================================
echo "二、成员资格规则\n";
// ======================================================================
$c = freshContainer();
$vid = $c->villages()->create('测试村');

$hh = $c->persons()->createHousehold($vid, 'T1');
$mk = function (array $data) use ($c, $vid, $hh) {
    return $c->persons()->createPerson($vid, $hh, $data);
};

// 普通三要素齐备 → 成员
$normal = $mk(['name' => '普通村民', 'birth_date' => '1980-01-01']);
$d = $c->membership()->determine($normal);
check('三要素齐备认定为成员', $d['is_member'] === true && $d['rule_code'] === 'COMPOSITE_THREE_FACTORS');

// 外嫁女户口未迁走 → 保留
$married = $mk(['name' => '外嫁女', 'birth_date' => '1985-01-01', 'tags' => ['married_out']]);
$d = $c->membership()->determine($married);
check('外嫁女户口未迁保留资格', $d['is_member'] === true && $d['rule_code'] === 'MARRIED_OUT_DAUGHTER_RETAINED');

// 外嫁女户口已迁走且无承包地 → 走综合认定被否
$marriedOut = $mk([
    'name' => '外嫁女已迁户', 'birth_date' => '1985-01-01', 'tags' => ['married_out'],
    'hukou_status' => 'out', 'has_land_contract' => false, 'collective_security' => false,
]);
$d = $c->membership()->determine($marriedOut);
check('外嫁女户口迁走且失去保障不予认定', $d['is_member'] === false);

// 大学生户籍迁出 → 保留
$student = $mk([
    'name' => '大学生', 'birth_date' => '1999-01-01',
    'hukou_status' => 'out', 'tags' => ['student'],
]);
$d = $c->membership()->determine($student);
check('大学生因就学迁户保留资格', $d['is_member'] === true && $d['rule_code'] === 'RETAINED_POLICY');

// 义务兵户籍迁出 → 保留
$soldier = $mk([
    'name' => '义务兵', 'birth_date' => '1997-01-01',
    'hukou_status' => 'out', 'tags' => ['serviceman'],
]);
$d = $c->membership()->determine($soldier);
check('义务兵因服役迁户保留资格', $d['is_member'] === true);

// 职业军官 → 排除
$officer = $mk([
    'name' => '军官', 'birth_date' => '1990-01-01',
    'hukou_status' => 'out', 'tags' => ['officer'],
]);
$d = $c->membership()->determine($officer);
check('职业军官不具备成员资格', $d['is_member'] === false && $d['rule_code'] === 'PUBLIC_SECTOR_EXCLUDED');

// 公务员 → 排除
$civil = $mk([
    'name' => '公务员', 'birth_date' => '1982-01-01', 'tags' => ['civil_servant'],
    'collective_security' => false,
]);
$d = $c->membership()->determine($civil);
check('公务员不具备成员资格', $d['is_member'] === false);

// 服刑人员 → 保留
$prisoner = $mk(['name' => '服刑人员', 'birth_date' => '1980-01-01', 'tags' => ['prisoner']]);
$d = $c->membership()->determine($prisoner);
check('服刑人员保留成员资格', $d['is_member'] === true);

// 入赘：先建配偶（本村成员）
$wife = $mk(['name' => '本村女方', 'birth_date' => '1988-01-01']);
$sonInLaw = $mk([
    'name' => '入赘女婿', 'birth_date' => '1986-01-01',
    'hukou_move_date' => '2012-01-01', 'tags' => ['live_in_son_in_law'],
]);
$c->db()->execute('UPDATE persons SET spouse_id = ? WHERE id = ?', [$wife, $sonInLaw]);
$c->db()->execute('UPDATE persons SET spouse_id = ? WHERE id = ?', [$sonInLaw, $wife]);
$d = $c->membership()->determine($sonInLaw);
check('入赘女婿条件齐备认定为成员', $d['is_member'] === true && $d['rule_code'] === 'LIVE_IN_SON_IN_LAW');

// 入赘：在原集体仍有股权 → 否决
$badSonInLaw = $mk([
    'name' => '不合格入赘', 'birth_date' => '1986-01-01',
    'tags' => ['live_in_son_in_law'], 'external_shares' => true,
]);
$d = $c->membership()->determine($badSonInLaw);
check('入赘女婿原集体有股权不予认定', $d['is_member'] === false && $d['rule_code'] === 'LIVE_IN_SON_IN_LAW');

// 合法收养登记 + 户籍迁入 → 成员
$adopted = $mk([
    'name' => '合法养子', 'birth_date' => '2010-01-01',
    'tags' => ['adopted'], 'legal_adoption_registered' => true,
]);
$d = $c->membership()->determine($adopted);
check('合法收养登记子女认定为成员', $d['is_member'] === true && $d['rule_code'] === 'ADOPTED_CHILD');

// 事实收养未满年限/未表决 → 否决；满足后 → 成员
$deFactoNo = $mk([
    'name' => '事实收养未表决', 'birth_date' => '2012-01-01',
    'tags' => ['de_facto_adopted'], 'cohabitation_start_date' => '2013-01-01',
]);
$d = $c->membership()->determine($deFactoNo);
check('事实收养未经大会表决不予认定', $d['is_member'] === false);

$deFactoOk = $mk([
    'name' => '事实收养已确认', 'birth_date' => '2008-01-01',
    'tags' => ['de_facto_adopted'], 'cohabitation_start_date' => '2009-01-01',
    'manual_approved' => true,
]);
$d = $c->membership()->determine($deFactoOk);
check('事实收养满年限且大会确认认定为成员', $d['is_member'] === true);

// 三要素全失 → 否决
$lost = $mk([
    'name' => '迁出失地户', 'birth_date' => '1975-01-01',
    'hukou_status' => 'out', 'has_land_contract' => false, 'collective_security' => false,
]);
$d = $c->membership()->determine($lost);
check('三要素全失不予认定', $d['is_member'] === false);

// 基准日前死亡 → 否决
$deadBefore = $mk([
    'name' => '基准日前死亡', 'birth_date' => '1950-01-01',
    'status' => 'deceased', 'death_date' => '2017-01-01',
]);
$d = $c->membership()->determine($deadBefore);
check('基准日前死亡不认定', $d['is_member'] === false && $d['rule_code'] === 'DECEASED_BEFORE_BASE');

// 大会表决兜底
$manual = $mk(['name' => '大会特批', 'birth_date' => '1980-01-01', 'manual_approved' => true,
    'hukou_status' => 'out', 'has_land_contract' => false, 'collective_security' => false]);
$d = $c->membership()->determine($manual);
check('成员大会表决特殊认定', $d['is_member'] === true && $d['rule_code'] === 'ASSEMBLY_APPROVED');

// 认定留痕可追溯
$history = $c->membership()->determinations($normal);
check('认定结论留痕', count($history) >= 1 && isset($history[0]['factors']));

// ======================================================================
echo "三、加权认定模式（前进村口径）\n";
// ======================================================================
$wvid = $c->villages()->create('加权村', ['membership' => ['mode' => 'weighted']]);
$whh = $c->persons()->createHousehold($wvid, 'W1');
// 有户籍+保障、无承包地：0.4+0.3=0.7 ≥ 0.6 → 成员
$w1 = $c->persons()->createPerson($wvid, $whh, [
    'name' => '加权甲', 'birth_date' => '1980-01-01', 'has_land_contract' => false,
]);
$d = $c->membership()->determine($w1);
check('加权模式 0.7 分达线认定', $d['is_member'] === true);
// 仅户籍：0.4 < 0.6 → 否决
$w2 = $c->persons()->createPerson($wvid, $whh, [
    'name' => '加权乙', 'birth_date' => '1980-01-01',
    'has_land_contract' => false, 'collective_security' => false,
]);
$d = $c->membership()->determine($w2);
check('加权模式 0.4 分未达线否决', $d['is_member'] === false);

// ======================================================================
echo "四、固化与折股\n";
// ======================================================================
$c2 = freshContainer();
$vid2 = $c2->villages()->create('固化村');
$h = $c2->persons()->createHousehold($vid2, 'G1');
$p1 = $c2->persons()->createPerson($vid2, $h, ['name' => '甲', 'birth_date' => '1970-01-01']); // 农龄32
$p2 = $c2->persons()->createPerson($vid2, $h, ['name' => '乙', 'birth_date' => '2000-01-01']); // 农龄2
$p3 = $c2->persons()->createPerson($vid2, $h, [
    'name' => '丙（否决）', 'birth_date' => '1980-01-01',
    'hukou_status' => 'out', 'has_land_contract' => false, 'collective_security' => false,
]);

$preview = $c2->solidification()->preview($vid2);
check('预演成员数=2', $preview['members'] === 2);
// 固定模式：人均100，农龄每年10 → 甲 100+320=420，乙 100+20=120
$byPerson = array_column($preview['allocations'], null, 'person_id');
check('甲股权=420（100人口+320农龄）', $byPerson[$p1]['total_shares'] === 420);
check('乙股权=120（100人口+20农龄）', $byPerson[$p2]['total_shares'] === 120);
check('非成员不参与折股', !isset($byPerson[$p3]));

$frozen = $c2->solidification()->freeze($vid2);
check('固化总股数=540', $frozen['totals']['total'] === 540);
checkThrows('重复固化被拒绝', fn() => $c2->solidification()->freeze($vid2), '不能重复确权');
check('村庄已标记固化', $c2->villages()->isFrozen($vid2) === true);

// 生不增
checkThrows('固化后新增人口不增股', function () use ($c2, $vid2, $h) {
    $c2->persons()->createPerson($vid2, $h, ['name' => '新生儿', 'birth_date' => '2020-01-01']);
}, '生不增');

// 死不减：余额仍在
$beforeDeath = (int) $c2->ledger()->requireBalance($p1)['total_shares'];
$c2->persons()->markDeceased($p1, '2021-01-01');
$afterDeath = (int) $c2->ledger()->requireBalance($p1)['total_shares'];
check('死亡不减股', $beforeDeath === $afterDeath && $afterDeath === 420);

// 全村总额守恒
check('固化后全村总额不变', $c2->ledger()->villageTotalShares($vid2) === 540);

// ======================================================================
echo "五、继承\n";
// ======================================================================
// 甲死亡，乙继承全部（股数按实际余额取，不硬编码）
$p1Balance = (int) $c2->ledger()->requireBalance($p1)['total_shares'];
$inh = $c2->inheritance()->preview($p1, [
    ['heir_id' => $p2, 'total_shares' => $p1Balance],
]);
check('继承预验通过', $inh['estate_total'] === $p1Balance);
checkThrows('继承超额被拒', fn() => $c2->inheritance()->preview($p1, [
    ['heir_id' => $p2, 'total_shares' => $p1Balance + 1],
]), '不一致');

$c2->inheritance()->inherit($p1, [['heir_id' => $p2, 'total_shares' => $p1Balance]], '遗嘱');
check('被继承人余额归零', (int) $c2->ledger()->requireBalance($p1)['total_shares'] === 0);
check('继承人余额增加（120+420=540）', (int) $c2->ledger()->requireBalance($p2)['total_shares'] === 540);
check('继承后全村总额守恒', $c2->ledger()->villageTotalShares($vid2) === 540);

// 多继承人按比例拆分，两股分别守恒
$c3 = freshContainer();
$v3 = $c3->villages()->create('继承村');
$h3 = $c3->persons()->createHousehold($v3, 'I1');
$d1 = $c3->persons()->createPerson($v3, $h3, ['name' => '被继承人', 'birth_date' => '1955-01-01']);
$h3a = $c3->persons()->createHousehold($v3, 'I2');
$h3b = $c3->persons()->createHousehold($v3, 'I3');
$i1 = $c3->persons()->createPerson($v3, $h3a, ['name' => '继承人甲', 'birth_date' => '1980-01-01']);
$i2 = $c3->persons()->createPerson($v3, $h3b, ['name' => '继承人乙', 'birth_date' => '1982-01-01']);
$c3->solidification()->freeze($v3);
$v3TotalBefore = $c3->ledger()->villageTotalShares($v3);
$estate = $c3->ledger()->requireBalance($d1);
$estateTotal = (int) $estate['total_shares'];
$estatePop = (int) $estate['population_shares'];
$estateFarm = (int) $estate['farming_shares'];
// 继承前两位继承人各自余额
$i1Before = $c3->ledger()->requireBalance($i1);
$i2Before = $c3->ledger()->requireBalance($i2);
$c3->persons()->markDeceased($d1, '2021-01-01');

$half = intdiv($estateTotal, 2);
$rest = $estateTotal - $half;
$c3->inheritance()->inherit($d1, [
    ['heir_id' => $i1, 'total_shares' => $half],
    ['heir_id' => $i2, 'total_shares' => $rest],
]);
$b1 = $c3->ledger()->requireBalance($i1);
$b2 = $c3->ledger()->requireBalance($i2);

// 继承人增量之和 = 遗产总额
$gainedTotal = ((int) $b1['total_shares'] - (int) $i1Before['total_shares'])
    + ((int) $b2['total_shares'] - (int) $i2Before['total_shares']);
check('多继承人总数守恒', $gainedTotal === $estateTotal, "增量={$gainedTotal} 遗产={$estateTotal}");

$gainedPop = ((int) $b1['population_shares'] - (int) $i1Before['population_shares'])
    + ((int) $b2['population_shares'] - (int) $i2Before['population_shares']);
check('人口股分别守恒', $gainedPop === $estatePop, "增量={$gainedPop} 遗产人口股={$estatePop}");

$gainedFarm = ((int) $b1['farming_shares'] - (int) $i1Before['farming_shares'])
    + ((int) $b2['farming_shares'] - (int) $i2Before['farming_shares']);
check('农龄股分别守恒', $gainedFarm === $estateFarm, "增量={$gainedFarm} 遗产农龄股={$estateFarm}");

check('继承后被继承人余额归零', (int) $c3->ledger()->requireBalance($d1)['total_shares'] === 0);
check('继承全村总额守恒', $c3->ledger()->villageTotalShares($v3) === $v3TotalBefore);

// 非成员继承人：固化时无账户，继承自动开户并标记受限
$c3b = freshContainer();
$v3b = $c3b->villages()->create('受限继承村');
$h3b1 = $c3b->persons()->createHousehold($v3b, 'R1');
$deceased = $c3b->persons()->createPerson($v3b, $h3b1, ['name' => '被继承人', 'birth_date' => '1960-01-01']);
$memberHeir = $c3b->persons()->createPerson($v3b, $h3b1, ['name' => '成员继承人', 'birth_date' => '1985-01-01']);
// 非成员：三要素全失
$nonMember = $c3b->persons()->createPerson($v3b, $h3b1, [
    'name' => '非成员继承人', 'birth_date' => '1990-01-01',
    'hukou_status' => 'out', 'has_land_contract' => false, 'collective_security' => false,
]);
$c3b->solidification()->freeze($v3b);
check('非成员固化时无股权账户', $c3b->ledger()->balance($nonMember) === null);
$estate3 = (int) $c3b->ledger()->requireBalance($deceased)['total_shares'];
$c3b->persons()->markDeceased($deceased, '2021-01-01');
$c3b->inheritance()->inherit($deceased, [
    ['heir_id' => $nonMember, 'total_shares' => $estate3],
]);
$nmBalance = $c3b->ledger()->requireBalance($nonMember);
check('非成员继承自动开户', (int) $nmBalance['total_shares'] === $estate3);
check('非成员继承股权标记受限', (int) $nmBalance['restricted'] === 1);
check('受限继承后全村总额守恒', $c3b->ledger()->villageTotalShares($v3b)
    === (int) $c3b->ledger()->requireBalance($memberHeir)['total_shares'] + $estate3);
// 受限股权不得转让
checkThrows('受限股权不得转让', function () use ($c3b, $nonMember, $memberHeir) {
    $c3b->transfer()->request($nonMember, $memberHeir, 1);
}, '受限股权');

// ======================================================================
echo "六、内部转让\n";
// ======================================================================
$c4 = freshContainer();
$v4 = $c4->villages()->create('转让村', [
    'transfer' => ['max_holding_ratio' => 0.5],
]);
$h4 = $c4->persons()->createHousehold($v4, 'T1');
$from = $c4->persons()->createPerson($v4, $h4, ['name' => '出让人', 'birth_date' => '1970-01-01']);
$to = $c4->persons()->createPerson($v4, $h4, ['name' => '受让人', 'birth_date' => '1972-01-01']);
$c4->solidification()->freeze($v4);
$villageTotal = $c4->ledger()->villageTotalShares($v4);

$fromBalance0 = (int) $c4->ledger()->requireBalance($from)['total_shares'];
$toBalance0 = (int) $c4->ledger()->requireBalance($to)['total_shares'];

// 受让人当前占比已接近 50%，只能再转入 10 股（压线不超限）
$resp = $c4->transfer()->request($from, $to, 10);
check('转让需审批（pending）', $resp['status'] === 'pending' && $resp['request_id'] !== null);
check('审批前余额未动',
    (int) $c4->ledger()->requireBalance($from)['total_shares'] === $fromBalance0);
$c4->transfer()->approve((int) $resp['request_id'], true);
check('审批后出让人余额减少 10',
    (int) $c4->ledger()->requireBalance($from)['total_shares'] === $fromBalance0 - 10);
check('审批后受让人余额增加 10',
    (int) $c4->ledger()->requireBalance($to)['total_shares'] === $toBalance0 + 10);
check('转让后全村总额守恒', $c4->ledger()->villageTotalShares($v4) === $villageTotal);

// 超过余额
checkThrows('超额转让被拒', fn() => $c4->transfer()->request($from, $to, 999_999), '超过持股余额');

// 持股上限：再转一笔会让受让人突破 50%
checkThrows('持股上限拦截', function () use ($c4, $from, $to) {
    $c4->transfer()->request($from, $to, 20);
}, '持股上限');

// 跨村转让
$otherV = $c4->villages()->create('邻村');
$otherH = $c4->persons()->createHousehold($otherV, 'O1');
$outsider = $c4->persons()->createPerson($otherV, $otherH, ['name' => '外村人', 'birth_date' => '1990-01-01']);
checkThrows('跨村转让被拒', fn() => $c4->transfer()->request($from, $outsider, 10), '内部转让');

// ======================================================================
echo "七、分户拆股\n";
// ======================================================================
$c5 = freshContainer();
$v5 = $c5->villages()->create('分户村');
$oldHh = $c5->persons()->createHousehold($v5, 'H1');
$kid1 = $c5->persons()->createPerson($v5, $oldHh, ['name' => '父', 'birth_date' => '1965-01-01']);
$kid2 = $c5->persons()->createPerson($v5, $oldHh, ['name' => '子', 'birth_date' => '1990-01-01']);
$kid3 = $c5->persons()->createPerson($v5, $oldHh, ['name' => '女', 'birth_date' => '1992-01-01']);
// 同村另一户（固化前建档），用于校验非原户人员不能混入分户
$otherHh2 = $c5->persons()->createHousehold($v5, 'H9');
$outsiderInVillage = $c5->persons()->createPerson($v5, $otherHh2, [
    'name' => '别户人', 'birth_date' => '1988-01-01',
]);
$c5->solidification()->freeze($v5);
$totalBefore = $c5->ledger()->villageTotalShares($v5);

// 新户必须挂靠原户
$newHh = $c5->persons()->createHousehold($v5, 'H1-A', $oldHh);
$sonBalance = $c5->ledger()->requireBalance($kid2);

// 记录分户前原户持股（村里还有别户，户维度守恒只比对原户→新老两户）
$holdings0 = $c5->ledger()->householdHoldings($v5);
$oldHouseholdSharesBefore = 0;
foreach ($holdings0 as $h0) {
    if ((int) $h0['household_id'] === $oldHh) {
        $oldHouseholdSharesBefore = (int) $h0['total_shares'];
    }
}

// 预演（随人走）
$previewSplit = $c5->householdSplit()->preview($oldHh, $newHh, [$kid2]);
check('随人走预演股数=子持股',
    $previewSplit['plan'][0]['total_shares'] === (int) $sonBalance['total_shares']);

$splitResp = $c5->householdSplit()->split($oldHh, $newHh, [$kid2]);
check('分户需审批', $splitResp['status'] === 'pending');
$c5->householdSplit()->approve((int) $splitResp['request_id'], true);

$moved = $c5->persons()->requirePerson($kid2);
check('人员户归属已迁移', $moved->householdId === $newHh);
check('个人持股不因分户变化',
    (int) $c5->ledger()->requireBalance($kid2)['total_shares'] === (int) $sonBalance['total_shares']);
check('分户后全村股权守恒', $c5->ledger()->villageTotalShares($v5) === $totalBefore);

$holdings = $c5->ledger()->householdHoldings($v5);
$byHh = [];
foreach ($holdings as $hrow) {
    $byHh[(int) $hrow['household_id']] = $hrow;
}
check('两户分别持股权（原户拆分守恒）',
    (int) $byHh[$oldHh]['total_shares'] + (int) $byHh[$newHh]['total_shares']
    === $oldHouseholdSharesBefore);

// 非原户人员不能随迁
checkThrows('非原户人员分户被拒', function () use ($c5, $oldHh, $newHh, $outsiderInVillage) {
    $c5->householdSplit()->preview($oldHh, $newHh, [$outsiderInVillage]);
}, '不属于原户');

// declaration 申报守恒
$newHh2 = $c5->persons()->createHousehold($v5, 'H1-B', $oldHh);
$daughterBalance = $c5->ledger()->requireBalance($kid3);
checkThrows('申报超额被拒', function () use ($c5, $oldHh, $newHh2, $kid3, $daughterBalance) {
    $c5->householdSplit()->preview($oldHh, $newHh2, [$kid3], [
        ['person_id' => $kid3,
            'population_shares' => (int) $daughterBalance['population_shares'] + 1,
            'farming_shares' => 0],
    ]);
}, '超过本人持股');

$c5->householdSplit()->split($oldHh, $newHh2, [$kid3], [
    ['person_id' => $kid3,
        'population_shares' => 50,
        'farming_shares' => min(30, (int) $daughterBalance['farming_shares'])],
]);
// 审批（取最新 pending）
$req = $c5->db()->queryOne(
    "SELECT id FROM household_split_requests WHERE status = 'pending' ORDER BY id DESC LIMIT 1"
);
$c5->householdSplit()->approve((int) $req['id'], true);
check('申报分户后全村仍然守恒', $c5->ledger()->villageTotalShares($v5) === $totalBefore);

// ======================================================================
echo "八、股权池模式最大余数法\n";
// ======================================================================
$c6 = freshContainer();
$v6 = $c6->villages()->create('池子村', ['equity' => ['mode' => 'pool']]);
$h6 = $c6->persons()->createHousehold($v6, 'P1');
for ($i = 0; $i < 7; $i++) {
    $c6->persons()->createPerson($v6, $h6, [
        'name' => "成员{$i}", 'birth_date' => '1975-01-01',
    ]);
}
$f6 = $c6->solidification()->freeze($v6);
check('股权池总量精确分完（100万股）', $f6['totals']['total'] === 1_000_000);
$balances = $c6->ledger()->villageBalances($v6);
check('池子模式每人两股结构完整',
    count($balances) === 7
    && (int) array_sum(array_column($balances, 'population_shares')) === 600_000
    && (int) array_sum(array_column($balances, 'farming_shares')) === 400_000);

// ======================================================================
echo "\n" . str_repeat('=', 40) . "\n";
echo "结果：通过 {$passed} 项，失败 {$failed} 项\n";
exit($failed === 0 ? 0 : 1);
