<?php

declare(strict_types=1);

namespace Nongjing\Http;

use Nongjing\App\Container;
use Nongjing\Domain\DomainException;
use Throwable;

/**
 * API 内核：路由装配 + 请求分发 + 统一错误处理。
 *
 * 接口分组：
 *  /api/villages                         村与章程配置
 *  /api/membership                       成员资格认定/公示
 *  /api/solidification                   固化预演/执行
 *  /api/equity                           台账、流水、户持股
 *  /api/inheritance                      继承
 *  /api/transfers                        内部转让
 *  /api/household-splits                 分户拆股
 *  /api/street                           街道层面汇总
 */
final class ApiKernel
{
    public function __construct(private readonly Container $c)
    {
    }

    public function handle(string $method, string $path): void
    {
        $router = new Router();
        $this->register($router);

        $matched = $router->match($method, $path);
        if ($matched === null) {
            JsonResponse::error(404, "接口不存在：{$method} {$path}");
        }

        try {
            ($matched['handler'])($matched['params']);
        } catch (DomainException $e) {
            JsonResponse::error(422, $e->getMessage(), $e->getContext());
        } catch (Throwable $e) {
            JsonResponse::error(500, '服务内部错误：' . $e->getMessage());
        }
    }

    private function register(Router $r): void
    {
        // ---------- 健康检查 ----------
        $r->get('/api/health', function () {
            JsonResponse::send(['status' => 'ok', 'service' => 'nongjing-equity']);
        });

        // ---------- 村与章程 ----------
        $r->get('/api/villages', function () {
            JsonResponse::send($this->c->villages()->all());
        });

        $r->post('/api/villages', function () {
            $body = Request::body();
            $id = $this->c->villages()->create(
                (string) Request::require($body, 'name'),
                $body['charter'] ?? null
            );
            JsonResponse::send(['id' => $id], 201);
        });

        $r->get('/api/villages/{id}/charter', function ($p) {
            JsonResponse::send($this->c->villages()->charter((int) $p['id'])->all());
        });

        $r->post('/api/villages/{id}/charter', function ($p) {
            $body = Request::body();
            $charter = $this->c->villages()->updateCharter((int) $p['id'], $body);
            JsonResponse::send(['charter' => $charter->all()]);
        });

        // ---------- 户与人员 ----------
        $r->post('/api/villages/{id}/households', function ($p) {
            $body = Request::body();
            $householdId = $this->c->persons()->createHousehold(
                (int) $p['id'],
                (string) Request::require($body, 'household_no'),
                isset($body['parent_household_id']) ? (int) $body['parent_household_id'] : null
            );
            JsonResponse::send(['id' => $householdId], 201);
        });

        $r->post('/api/households/{id}/persons', function ($p) {
            $body = Request::body();
            $household = $this->c->persons()->requireHousehold((int) $p['id']);
            $villageId = (int) $household['village_id'];

            // 固化后新增人口：生不增（人员可建档，但不分股）
            if ($this->c->villages()->isFrozen($villageId)) {
                $this->c->solidification()->assertNoIncrease($villageId);
            }

            $personId = $this->c->persons()->createPerson($villageId, (int) $p['id'], $body);
            JsonResponse::send(['id' => $personId], 201);
        });

        $r->get('/api/villages/{id}/persons', function ($p) {
            $persons = $this->c->persons()->byVillage((int) $p['id']);
            JsonResponse::send(array_map(static fn($m) => [
                'id' => $m->id,
                'household_id' => $m->householdId,
                'name' => $m->name,
                'birth_date' => $m->birthDate,
                'hukou_status' => $m->hukouStatus,
                'tags' => $m->tags,
                'status' => $m->status,
            ], $persons));
        });

        $r->post('/api/persons/{id}/death', function ($p) {
            $body = Request::body();
            $this->c->persons()->markDeceased(
                (int) $p['id'],
                (string) Request::require($body, 'death_date')
            );
            JsonResponse::send(['person_id' => (int) $p['id'], 'status' => 'deceased']);
        });

        // ---------- 成员资格认定 ----------
        $r->post('/api/membership/determine/{personId}', function ($p) {
            $body = Request::body();
            $result = $this->c->membership()->determine(
                (int) $p['personId'],
                $body['determined_at'] ?? null
            );
            JsonResponse::send($result);
        });

        $r->post('/api/villages/{id}/membership/determine-all', function ($p) {
            JsonResponse::send($this->c->membership()->determineAll((int) $p['id']));
        });

        $r->get('/api/villages/{id}/membership/roster', function ($p) {
            JsonResponse::send($this->c->membership()->memberRoster((int) $p['id']));
        });

        $r->get('/api/persons/{id}/membership', function ($p) {
            JsonResponse::send($this->c->membership()->determinations((int) $p['id']));
        });

        // ---------- 固化 ----------
        $r->get('/api/villages/{id}/solidification/preview', function ($p) {
            JsonResponse::send($this->c->solidification()->preview((int) $p['id']));
        });

        $r->post('/api/villages/{id}/solidification/freeze', function ($p) {
            JsonResponse::send($this->c->solidification()->freeze((int) $p['id']));
        });

        // ---------- 股权台账 ----------
        $r->get('/api/villages/{id}/equity/balances', function ($p) {
            JsonResponse::send($this->c->ledger()->villageBalances((int) $p['id']));
        });

        $r->get('/api/persons/{id}/equity/balance', function ($p) {
            JsonResponse::send($this->c->ledger()->requireBalance((int) $p['id']));
        });

        $r->get('/api/villages/{id}/equity/households', function ($p) {
            JsonResponse::send($this->c->ledger()->householdHoldings((int) $p['id']));
        });

        $r->get('/api/villages/{id}/equity/transactions', function ($p) {
            JsonResponse::send($this->c->ledger()->transactions((int) $p['id']));
        });

        $r->get('/api/persons/{id}/equity/transactions', function ($p) {
            $person = $this->c->persons()->requirePerson((int) $p['id']);
            JsonResponse::send($this->c->ledger()->transactions($person->villageId, (int) $p['id']));
        });

        // ---------- 继承 ----------
        $r->post('/api/inheritance/preview', function () {
            $body = Request::body();
            JsonResponse::send($this->c->inheritance()->preview(
                (int) Request::require($body, 'deceased_id'),
                Request::require($body, 'allocation')
            ));
        });

        $r->post('/api/inheritance', function () {
            $body = Request::body();
            JsonResponse::send($this->c->inheritance()->inherit(
                (int) Request::require($body, 'deceased_id'),
                Request::require($body, 'allocation'),
                $body['remark'] ?? null
            ));
        });

        // ---------- 内部转让 ----------
        $r->post('/api/transfers', function () {
            $body = Request::body();
            JsonResponse::send($this->c->transfer()->request(
                (int) Request::require($body, 'from_person_id'),
                (int) Request::require($body, 'to_person_id'),
                (int) Request::require($body, 'total_shares'),
                $body['remark'] ?? null
            ));
        });

        $r->post('/api/transfers/{id}/approve', function ($p) {
            $body = Request::body();
            JsonResponse::send($this->c->transfer()->approve(
                (int) $p['id'],
                (bool) Request::require($body, 'pass'),
                $body['remark'] ?? null
            ));
        });

        $r->get('/api/villages/{id}/transfers/pending', function ($p) {
            JsonResponse::send($this->c->transfer()->pendingRequests((int) $p['id']));
        });

        // ---------- 分户拆股 ----------
        $r->post('/api/household-splits/preview', function () {
            $body = Request::body();
            JsonResponse::send($this->c->householdSplit()->preview(
                (int) Request::require($body, 'old_household_id'),
                (int) Request::require($body, 'new_household_id'),
                Request::require($body, 'moving_person_ids'),
                $body['declaration'] ?? null
            ));
        });

        $r->post('/api/household-splits', function () {
            $body = Request::body();
            JsonResponse::send($this->c->householdSplit()->split(
                (int) Request::require($body, 'old_household_id'),
                (int) Request::require($body, 'new_household_id'),
                Request::require($body, 'moving_person_ids'),
                $body['declaration'] ?? null,
                $body['remark'] ?? null
            ));
        });

        $r->post('/api/household-splits/{id}/approve', function ($p) {
            $body = Request::body();
            JsonResponse::send($this->c->householdSplit()->approve(
                (int) $p['id'],
                (bool) Request::require($body, 'pass'),
                $body['remark'] ?? null
            ));
        });

        // ---------- 街道汇总 ----------
        $r->get('/api/street/summary', function () {
            $rows = [];
            foreach ($this->c->villages()->all() as $village) {
                $vid = (int) $village['id'];
                $rows[] = [
                    'village_id' => $vid,
                    'name' => $village['name'],
                    'frozen' => $village['frozen_at'] !== null,
                    'total_shares' => $this->c->ledger()->villageTotalShares($vid),
                    'households' => count($this->c->ledger()->householdHoldings($vid)),
                ];
            }
            JsonResponse::send($rows);
        });
    }
}
