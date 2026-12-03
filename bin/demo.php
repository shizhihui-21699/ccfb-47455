<?php

declare(strict_types=1);

/**
 * 端到端演示脚本：
 *   php bin/demo.php [sqlite路径]
 *
 * 覆盖题目全部业务情形：
 *   外嫁女保留、学生/军人户籍迁出保留、入赘附条件、收养附条件、公职排除、
 *   人口股+农龄股折股、固化（生不增死不减）、继承（含非成员受限）、
 *   组织内部转让（审批+持股上限）、一户分户拆股、街道汇总。
 */

require __DIR__ . '/../vendor/autoload.php';

use Nongjing\App\Container;

$dbPath = $argv[1] ?? dirname(__DIR__) . '/data/demo.sqlite';
if (is_file($dbPath)) {
    unlink($dbPath);
}

$c = new Container($dbPath);
$c->db()->migrate();

$line = static function (string $title): void {
    echo "\n" . str_repeat('=', 72) . "\n{$title}\n" . str_repeat('-', 72) . "\n";
};

// ----------------------------------------------------------------------
// 1. 建两个村：红星村（默认章程，固定折股率）、前进村（加权认定 + 股权池模式）
// ----------------------------------------------------------------------
$hongxing = $c->villages()->create('红星村股份经济合作社', [
    // 演示村放宽持股上限到 30%，便于展示内部转让（默认章程为 5%）
    'transfer' => ['max_holding_ratio' => 0.3],
]);
$qianjin = $c->villages()->create('前进村股份经济合作社', [
    'membership' => ['mode' => 'weighted'],
    'equity' => ['mode' => 'pool'],
]);

$line('1. 建村完成（章程可配置，前进村使用加权认定 + 股权池模式）');
echo "红星村 id={$hongxing}，前进村 id={$qianjin}\n";

// ----------------------------------------------------------------------
// 2. 红星村入户、入人员（覆盖各类成员资格情形）
// ----------------------------------------------------------------------
$h1 = $c->persons()->createHousehold($hongxing, 'HX-001');
$h2 = $c->persons()->createHousehold($hongxing, 'HX-002');
$h3 = $c->persons()->createHousehold($hongxing, 'HX-003');
$h4 = $c->persons()->createHousehold($hongxing, 'HX-004');
$h5 = $c->persons()->createHousehold($hongxing, 'HX-005');
$h6 = $c->persons()->createHousehold($hongxing, 'HX-006');

// 户1：普通户（老两口 + 儿子 + 外嫁女，女儿户口未迁走）
$pLaozhang = $c->persons()->createPerson($hongxing, $h1, [
    'name' => '张老汉', 'birth_date' => '1955-03-01', 'gender' => '男',
]);
$pLaoli = $c->persons()->createPerson($hongxing, $h1, [
    'name' => '李老太', 'birth_date' => '1958-07-15', 'gender' => '女',
]);
$pZhangSon = $c->persons()->createPerson($hongxing, $h1, [
    'name' => '张建国', 'birth_date' => '1985-02-10', 'gender' => '男',
]);
$pMarriedOut = $c->persons()->createPerson($hongxing, $h1, [
    'name' => '张秀梅（外嫁女）', 'birth_date' => '1987-09-01', 'gender' => '女',
    'hukou_status' => 'local', 'tags' => ['married_out'],
]);

// 户2：大学生（户籍因就学迁出）+ 义务兵（户籍因服役迁出）
$pStudent = $c->persons()->createPerson($hongxing, $h2, [
    'name' => '王学生', 'birth_date' => '1999-11-20', 'gender' => '男',
    'hukou_status' => 'out', 'hukou_move_date' => '2017-09-01', 'tags' => ['student'],
]);
$pSoldier = $c->persons()->createPerson($hongxing, $h2, [
    'name' => '王铁军（义务兵）', 'birth_date' => '1997-05-05', 'gender' => '男',
    'hukou_status' => 'out', 'hukou_move_date' => '2016-09-01', 'tags' => ['serviceman'],
]);
// 对比组：职业军官（应排除）
$pOfficer = $c->persons()->createPerson($hongxing, $h2, [
    'name' => '王军官（职业军官）', 'birth_date' => '1990-01-01', 'gender' => '男',
    'hukou_status' => 'out', 'tags' => ['officer'],
]);

// 户3：入赘女婿（配偶为本村成员，户籍迁入，原集体无股权）
$pDaughter = $c->persons()->createPerson($hongxing, $h3, [
    'name' => '陈家女儿', 'birth_date' => '1988-04-04', 'gender' => '女',
]);
$pSonInLaw = $c->persons()->createPerson($hongxing, $h3, [
    'name' => '赵入赘', 'birth_date' => '1986-08-08', 'gender' => '男',
    'hukou_status' => 'local', 'hukou_move_date' => '2012-05-01',
    'tags' => ['live_in_son_in_law'], 'external_shares' => false,
]);
$c->db()->execute('UPDATE persons SET spouse_id = ? WHERE id = ?', [$pDaughter, $pSonInLaw]);
$c->db()->execute('UPDATE persons SET spouse_id = ? WHERE id = ?', [$pSonInLaw, $pDaughter]);

// 户4：合法收养子女 + 事实收养子女
$pAdopted = $c->persons()->createPerson($hongxing, $h4, [
    'name' => '周合法收养子', 'birth_date' => '2010-06-01', 'gender' => '男',
    'tags' => ['adopted'], 'legal_adoption_registered' => true, 'hukou_status' => 'local',
]);
$pDeFacto = $c->persons()->createPerson($hongxing, $h4, [
    'name' => '吴事实收养女', 'birth_date' => '2008-03-01', 'gender' => '女',
    'tags' => ['de_facto_adopted'], 'cohabitation_start_date' => '2009-01-01',
    'manual_approved' => true, 'hukou_status' => 'local',
]);

// 户5：公务员（应排除）
$pCivil = $c->persons()->createPerson($hongxing, $h5, [
    'name' => '郑公务员', 'birth_date' => '1982-12-12', 'gender' => '男',
    'tags' => ['civil_servant'], 'collective_security' => false,
]);

// 户6：户籍迁出、承包地也退回、纳入城镇社保（三要素全失，应否定）
$pLost = $c->persons()->createPerson($hongxing, $h6, [
    'name' => '冯迁出户', 'birth_date' => '1975-05-05', 'gender' => '男',
    'hukou_status' => 'out', 'hukou_move_date' => '2010-03-01',
    'has_land_contract' => false, 'collective_security' => false,
]);

$line('2. 红星村人员建档完成，开始成员资格认定（清人界定）');
$determine = $c->membership()->determineAll($hongxing);
foreach ($determine['items'] as $item) {
    printf(
        "  [%s] %-20s 规则=%-28s %s\n",
        $item['is_member'] ? '成员' : '否决',
        $item['person_name'],
        $item['rule_code'],
        $item['reason']
    );
}
echo "\n  合计：成员 {$determine['members']} 人，否决 {$determine['non_members']} 人\n";

// ----------------------------------------------------------------------
// 3. 固化预演 + 执行
// ----------------------------------------------------------------------
$line('3. 股权固化预演（人口股 + 农龄股，固定折股率：人均100股，每年农龄10股）');
$preview = $c->solidification()->preview($hongxing);
foreach ($preview['allocations'] as $a) {
    $person = $c->persons()->requirePerson($a['person_id']);
    printf(
        "  %-20s 农龄%2d年  人口股%4d  农龄股%4d  合计%4d\n",
        $person->name, $a['farming_years'],
        $a['population_shares'], $a['farming_shares'], $a['total_shares']
    );
}
echo "\n  全村合计：人口股 {$preview['totals']['population']}，"
    . "农龄股 {$preview['totals']['farming']}，总股数 {$preview['totals']['total']}\n";

$line('4. 执行股权固化（一次性确权建账）');
$frozen = $c->solidification()->freeze($hongxing);
echo "  基准日：{$frozen['base_date']}，确权成员 {$frozen['members']} 人，"
    . "固化总股数 {$frozen['totals']['total']}\n";

// ----------------------------------------------------------------------
// 5. 固化后：生不增、死不减
// ----------------------------------------------------------------------
$line('5. 固化后"生不增"：新生人口建档被拒');
try {
    $c->persons()->createPerson($hongxing, $h1, [
        'name' => '张新生（固化后出生）', 'birth_date' => '2020-01-01',
    ]);
    echo "  异常：应当拒绝却成功了\n";
} catch (\Nongjing\Domain\DomainException $e) {
    echo "  已拦截：{$e->getMessage()}\n";
}

$line('6. 固化后"死不减"：张老汉死亡，股权不注销，走继承');
$c->persons()->markDeceased($pLaozhang, '2021-06-30');
$estate = $c->ledger()->requireBalance($pLaozhang);
echo "  张老汉遗产：人口股 {$estate['population_shares']}，"
    . "农龄股 {$estate['farming_shares']}，合计 {$estate['total_shares']}（死亡后余额仍在）\n";

// 继承：儿子继承 70%，外嫁女儿继承 30%
$sonBalance = $c->ledger()->requireBalance($pZhangSon);
$daughterBalance = $c->ledger()->requireBalance($pMarriedOut);
$inheritTotal = (int) $estate['total_shares'];
$toSon = (int) floor($inheritTotal * 0.7);
$toDaughter = $inheritTotal - $toSon;

$inheritPreview = $c->inheritance()->preview($pLaozhang, [
    ['heir_id' => $pZhangSon, 'total_shares' => $toSon],
    ['heir_id' => $pMarriedOut, 'total_shares' => $toDaughter],
]);
echo "  继承预演：";
foreach ($inheritPreview['plan'] as $p) {
    printf("%s→%d股(成员:%s)；", $p['heir_name'], $p['total_shares'], $p['heir_is_member'] ? '是' : '否');
}
echo "\n";
$c->inheritance()->inherit($pLaozhang, [
    ['heir_id' => $pZhangSon, 'total_shares' => $toSon],
    ['heir_id' => $pMarriedOut, 'total_shares' => $toDaughter],
], '法定继承');
$estateAfter = $c->ledger()->requireBalance($pLaozhang);
echo "  继承完成：张老汉余额 {$estateAfter['total_shares']}（应归零），"
    . "张建国余额 {$sonBalance['total_shares']}→" . $c->ledger()->requireBalance($pZhangSon)['total_shares'] . "，"
    . "张秀梅余额 {$daughterBalance['total_shares']}→" . $c->ledger()->requireBalance($pMarriedOut)['total_shares'] . "\n";

// 非成员继承人（冯迁出户）受限股权示例：李老太去世后由非成员继承
$line('7. 非成员继承受限 + 转让规则');
$c->persons()->markDeceased($pLaoli, '2022-03-15');
$laoliEstate = (int) $c->ledger()->requireBalance($pLaoli)['total_shares'];
try {
    $nonMemberPlan = $c->inheritance()->preview($pLaoli, [
        ['heir_id' => $pLost, 'total_shares' => $laoliEstate],
    ]);
    $restricted = $nonMemberPlan['plan'][0]['restricted'];
    echo "  冯迁出户（非成员）可继承 {$laoliEstate} 股，"
        . ($restricted ? '已标记 restricted：仅享收益权，不得表决、不得转让' : '未受限') . "\n";
    $c->inheritance()->inherit($pLaoli, [
        ['heir_id' => $pLost, 'total_shares' => $laoliEstate],
    ], '法定继承（非成员）');
    $lostBalance = $c->ledger()->requireBalance($pLost);
    echo "  继承完成：冯迁出户持股 {$lostBalance['total_shares']}，restricted={$lostBalance['restricted']}\n";
} catch (\Nongjing\Domain\DomainException $e) {
    echo "  规则拦截：{$e->getMessage()}\n";
}

// 内部转让：张建国向王学生转让 20 股（需审批；默认 5% 持股上限内）
$transferResp = $c->transfer()->request($pZhangSon, $pStudent, 20, '户间协议转让');
echo "  转让申请已提交：request_id={$transferResp['request_id']}，状态={$transferResp['status']}\n";
$approved = $c->transfer()->approve((int) $transferResp['request_id'], true);
echo "  审批通过，流水号：{$approved['transaction_no']}\n";

// 受限股权（冯迁出户继承所得）不得转让
try {
    $c->transfer()->request($pLost, $pStudent, 5);
    echo "  异常：受限股权转让应当被拦截\n";
} catch (\Nongjing\Domain\DomainException $e) {
    echo "  受限股权转让已拦截：{$e->getMessage()}\n";
}

// 向村外人员转让应被拦截
$outside = $c->persons()->createHousehold($qianjin, 'QJ-001');
$outsider = $c->persons()->createPerson($qianjin, $outside, [
    'name' => '外村人', 'birth_date' => '1990-01-01',
]);
try {
    $c->transfer()->request($pZhangSon, $outsider, 10);
    echo "  异常：跨村转让应当被拦截\n";
} catch (\Nongjing\Domain\DomainException $e) {
    echo "  跨村转让已拦截：{$e->getMessage()}\n";
}

// ----------------------------------------------------------------------
// 8. 分户拆股：户1 张建国分立新户
// ----------------------------------------------------------------------
$line('8. 一户分户拆股：张建国从 HX-001 分户（默认 follow_person 随人走）');
$newHousehold = $c->persons()->createHousehold($hongxing, 'HX-001-A', $h1);
$before = $c->ledger()->householdHoldings($hongxing);
$splitResp = $c->householdSplit()->split($h1, $newHousehold, [$pZhangSon], null, '子辈成家分户');
echo "  分户申请：request_id={$splitResp['request_id']}，状态={$splitResp['status']}\n";
$splitDone = $c->householdSplit()->approve((int) $splitResp['request_id'], true);
echo "  审批通过，流水：" . implode(', ', $splitDone['transaction_nos']) . "\n";

$after = $c->ledger()->householdHoldings($hongxing);
echo "  户持股变化：\n";
foreach ($after as $row) {
    printf("    户 %-8s 持股 %d 股（%d 人）\n", $row['household_no'], $row['total_shares'], $row['member_count']);
}
$villageTotalBefore = array_sum(array_column($before, 'total_shares'));
$villageTotalAfter = array_sum(array_column($after, 'total_shares'));
echo "  守恒校验：分户前全村 {$villageTotalBefore} 股，分户后 {$villageTotalAfter} 股，"
    . ($villageTotalBefore === $villageTotalAfter ? '一致 ✓' : '不一致 ✗') . "\n";

// ----------------------------------------------------------------------
// 9. 前进村：加权认定 + 股权池模式
// ----------------------------------------------------------------------
$line('9. 前进村：加权三要素认定 + 股权池最大余数法折股');
$qh = $c->persons()->createHousehold($qianjin, 'QJ-100');
$q1 = $c->persons()->createPerson($qianjin, $qh, [
    'name' => '前进村甲', 'birth_date' => '1970-01-01',
]);
$q2 = $c->persons()->createPerson($qianjin, $qh, [
    'name' => '前进村乙（无承包地）', 'birth_date' => '1972-01-01',
    'has_land_contract' => false,
]);
$q3 = $c->persons()->createPerson($qianjin, $qh, [
    'name' => '前进村丙（无承包地无集体保障）', 'birth_date' => '1974-01-01',
    'has_land_contract' => false, 'collective_security' => false,
]);
$qDet = $c->membership()->determineAll($qianjin);
foreach ($qDet['items'] as $item) {
    printf("  [%s] %-24s 得分=%s 规则=%s\n",
        $item['is_member'] ? '成员' : '否决',
        $item['person_name'],
        $item['factors']['score'] ?? '-',
        $item['rule_code']
    );
}
$qFrozen = $c->solidification()->freeze($qianjin);
echo "  前进村固化总股数 {$qFrozen['totals']['total']}（股权池 1,000,000 股，人口池60%/农龄池40%）\n";

// ----------------------------------------------------------------------
// 10. 街道汇总
// ----------------------------------------------------------------------
$line('10. 城郊街道汇总');
foreach ($c->villages()->all() as $v) {
    $vid = (int) $v['id'];
    printf(
        "  %-24s 固化:%s 总股数:%d 持股权户数:%d\n",
        $v['name'],
        $v['frozen_at'] ?? '未固化',
        $c->ledger()->villageTotalShares($vid),
        count($c->ledger()->householdHoldings($vid))
    );
}

$line('演示完成');
echo "数据库文件：{$dbPath}\n";
echo "可用 `php -S 127.0.0.1:8080 -t public` 启动 HTTP 接口（NJ_DB_PATH 指向同一库）。\n";
