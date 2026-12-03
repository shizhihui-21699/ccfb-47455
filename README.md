# 城郊街道农经站 · 集体经济组织股权分配服务

面向农村股份经济合作社的成员资格认定与股权管理服务，覆盖**清人界定 → 折股量化 →
固化确权 → 继承 / 内部转让 / 分户拆股**全流程。各村章程差异通过一份 JSON 配置调节，
无需改代码。

- 语言：PHP 8.3+（开发验证于 PHP 8.5），无重型框架依赖
- 存储：PDO + SQLite（可平滑切换 MySQL/PostgreSQL，领域层不绑定方言）
- 零依赖测试：`php tests/equity_test.php`，62 项断言

---

## 一、业务规则与实现口径

### 1. 成员资格综合认定（难点核心）

采用**规则管道 + 短路求值**，每条规则要么给出明确结论、要么声明不适用交给下一条，
保证每人结论唯一且可追溯到规则码（认定因子与理由全部留痕，供公示与异议复核）。

| 顺序 | 规则 | 口径 | 规则码 |
|---|---|---|---|
| 1 | 基准日前死亡 | 固化基准日前死亡的不认定；基准日后死亡的，基准日仍为成员，股权走继承 | `DECEASED_BEFORE_BASE` |
| 2 | 公职排除 | 机关事业单位在编/国企正式人员、职业军官，已享国家保障，不认定（可关） | `PUBLIC_SECTOR_EXCLUDED` |
| 3 | 政策保留 | 因**就学迁出户籍**的大中专学生、因**服兵役迁出**的义务兵/士官、**服刑人员**保留资格 | `RETAINED_POLICY` |
| 4 | 外嫁女 | **户口未迁走**、保留承包地且以本集体为基本生活保障的，保留资格 | `MARRIED_OUT_DAUGHTER_RETAINED` |
| 5 | 入赘女婿 | 婚姻存续 + 配偶为本组织成员 + 户籍迁入 + 原集体无承包地/股权 + 承担赡养义务 | `LIVE_IN_SON_IN_LAW` |
| 6 | 收养子女 | 合法收养：登记 + 户籍迁入；事实收养：共同生活满年限 + 成员（代表）大会确认 | `ADOPTED_CHILD` |
| 7 | 大会兜底 | 经成员（代表）大会表决的特殊人员直接认定（可关） | `ASSEMBLY_APPROVED` |
| 8 | 三要素综合 | **户籍 + 土地承包 + 生活保障**综合判断 | `COMPOSITE_THREE_FACTORS` |

三要素支持两种模式（章程可选）：

- `strict` 严格模式（默认）：三要素同时具备才认定；
- `weighted` 加权模式：户籍 0.4、承包地 0.3、保障 0.3（权重可调），达到分数线
  （默认 0.6）即认定，适合人口流动频繁的村。

### 2. 折股量化：人口股 + 农龄股

- **农龄**：满 `start_age`（默认 16 周岁）起算，到 `end_age`（默认 60 周岁）或固化
  基准日截止，按满年计；在校/服役年限与资格保留口径一致，计入农龄。
- 两种量化模式：
  - `fixed` 固定折股率（默认）：人口股人均 100，农龄股 = 农龄年数 × 10；
  - `pool` 股权池模式：集体总股数固定（默认 100 万），人口池/农龄池按权重
    （默认 60%/40%）分配，**最大余数法取整**，保证池子分文不差、总量守恒。

### 3. 股权固化：生不增、死不减

- 以章程**固化基准日**一次性确权建账，`freeze` 为一次性操作，重复执行被拒；
- 固化后新增人口（出生/迁入）建档即被领域层拦截，不分配股权（生不增）；
- 成员死亡股权不注销、余额保留，只能通过继承流转（死不减）。

### 4. 股权继承

- 继承人范围可配：`member_only`（仅成员）或 `family_first`（法定继承人，默认）；
- **非成员继承人**自动开立股权账户并标记 `restricted`：只享分红收益权，不得表决、
  不得转让；
- 多继承人按份额拆分，人口股/农龄股分别按比例划转，取整尾差由最后一名继承人承接，
  被继承人余额必须归零、总量严格守恒；
- 支持遗嘱（须备案标记）。

### 5. 内部转让

- 仅限本集体经济组织内部，跨村转让被拒；受让人原则上须为成员；
- 单人持股上限（默认占集体总股权 5%）、转让须审批（pending → approved/rejected）；
- 受限股权默认不得转让；审批通过前余额不动，通过后同比例划转人口股/农龄股。

### 6. 一户分户拆股

三种章程可选方式：

- `follow_person` 随人走（默认）：迁出成员个人股权整体带入新户；
- `declaration` 协商申报：户内全体签字确认逐人拆股明细，服务校验不超本人持股；
- `auto_equal` 均分兜底：按新户人口均分（最大余数法）。

分户只变更户归属、**个人持股总量不变**，随户划转股数记入流水 `split_*` 字段，
全村股权严格守恒；须挂靠原户、须审批。

---

## 二、目录结构

```
src/
  Support/Clock.php                  统一时钟（领域只依赖固定基准日，结果可复现）
  Domain/
    Charter.php                      村章程配置（默认值 + 深度合并 + 点路径读取）
    DomainException.php              业务异常（HTTP 映射 422）
    Membership/
      Person.php                     人员档案
      Rule.php RuleContext.php       规则接口与运行上下文
      MembershipEngine.php           规则管道
      Rules/                         8 条认定规则
      MembershipService.php          认定/留痕/公示
    Equity/
      FarmingAgeService.php          农龄
      ShareCalculator.php            折股量化（fixed / pool + 最大余数法）
      ShareLedger.php                股权台账（余额 + 流水，唯一记账入口）
      SolidificationService.php      固化（预演/执行，生不增死不减）
      InheritanceService.php         继承
      TransferService.php            内部转让
      HouseholdSplitService.php      分户拆股
  Infrastructure/
    Database.php                     PDO 封装 + 建表
    VillageRepository.php            村/章程仓储
    PersonRepository.php             户/人员仓储（含生不增硬拦截）
  App/Container.php                  手写服务容器
  Http/                              路由、请求、JSON 响应、API 内核
public/index.php                     前端控制器
bin/demo.php                         端到端演示（覆盖全部情形）
tests/equity_test.php                62 项零依赖断言
```

## 三、关键设计约束

1. **余额只能由流水变动**：固化开账建零余额账户，初始股权由 `INITIAL` 流水贷记；
   继承/转让/分户全部记流水，禁止直接改余额。
2. **守恒**：任何交易后全村总股数不变；继承时被继承人归零、继承人增量之和等于遗产；
   分户时个人持股不变。均有自动化测试守护。
3. **留痕**：每次认定保存规则码、三要素因子快照、理由和时间，支持公示与历史追溯。
4. **事务 + 乐观锁**：跨表变动在数据库事务内完成，余额更新带 `version` 乐观锁。
5. **可配置**：村与村差异全部落在 `charter_json`，`Charter::defaults()` 是常见做法基线。

## 四、运行

```bash
composer dump-autoload

# 1) 端到端演示（外嫁女/学生/军人/入赘/收养/公职/固化/继承/转让/分户/双村口径）
php bin/demo.php

# 2) 自动化测试（62 项）
php tests/equity_test.php

# 3) HTTP 服务
NJ_DB_PATH=data/nongjing.sqlite php -S 127.0.0.1:8080 -t public
```

## 五、HTTP 接口（节选）

| 方法 | 路径 | 说明 |
|---|---|---|
| POST | `/api/villages` | 建村，body 可带 `charter` 覆盖项 |
| GET/POST | `/api/villages/{id}/charter` | 查看/修改章程 |
| POST | `/api/villages/{id}/households` | 建户（可带 `parent_household_id`） |
| POST | `/api/households/{id}/persons` | 建人员（固化后触发"生不增"422） |
| POST | `/api/membership/determine/{personId}` | 单人认定 |
| POST | `/api/villages/{id}/membership/determine-all` | 全村清人界定 |
| GET | `/api/villages/{id}/membership/roster` | 基准日成员公示名单 |
| GET | `/api/villages/{id}/solidification/preview` | 固化预演（不落库） |
| POST | `/api/villages/{id}/solidification/freeze` | 执行固化 |
| GET | `/api/villages/{id}/equity/balances` | 全员股权台账 |
| GET | `/api/villages/{id}/equity/households` | 户维度持股 |
| GET | `/api/villages/{id}/equity/transactions` | 股权流水 |
| POST | `/api/inheritance/preview`、`/api/inheritance` | 继承预演/办理 |
| POST | `/api/transfers`、`/api/transfers/{id}/approve` | 内部转让申请/审批 |
| POST | `/api/household-splits/preview`、`/api/household-splits` | 分户预演/申请 |
| POST | `/api/household-splits/{id}/approve` | 分户审批 |
| GET | `/api/street/summary` | 街道层面各村汇总 |

业务规则冲突统一返回 `422`，body 含 `error` 与 `context`；未知接口返回 `404`。

### 请求示例

```bash
curl -X POST http://127.0.0.1:8080/api/villages \
  -H 'Content-Type: application/json' \
  -d '{"name":"红星村","charter":{"transfer":{"max_holding_ratio":0.3}}}'
```

## 六、可配置项一览（Charter）

| 分组 | 关键项 | 默认 |
|---|---|---|
| membership | `mode`（strict/weighted）、三要素权重与分数线 | strict，0.4/0.3/0.3，0.6 |
| membership | 公职排除、外嫁女/学生/军人/服刑/入赘/收养/大会兜底各开关与条件 | 全开，常见条件 |
| farming_age | 起算/截止年龄、不足一年是否进位 | 16 / 60 / 否 |
| equity | `mode`（fixed/pool）、人均股、每年农龄股、池权重、总股数 | fixed，100，10，60/40，100万 |
| solidification | 基准日、生不增、死不减 | 2018-12-31，均开 |
| inheritance | 继承人范围、非成员受限、遗嘱 | family_first，受限，允许 |
| transfer | 仅限内部、持股上限、须审批、受让人须成员 | 是，5%，是，是 |
| household_split | 拆股方式、兜底方式、须户内同意、须审批 | follow_person，auto_equal，是，是 |
