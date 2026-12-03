<?php

declare(strict_types=1);

namespace Nongjing\App;

use Nongjing\Domain\Equity\FarmingAgeService;
use Nongjing\Domain\Equity\HouseholdSplitService;
use Nongjing\Domain\Equity\InheritanceService;
use Nongjing\Domain\Equity\MembershipServiceGateway;
use Nongjing\Domain\Equity\ShareCalculator;
use Nongjing\Domain\Equity\ShareLedger;
use Nongjing\Domain\Equity\SolidificationService;
use Nongjing\Domain\Equity\TransferService;
use Nongjing\Domain\Membership\MembershipService;
use Nongjing\Infrastructure\Database;
use Nongjing\Infrastructure\PersonRepository;
use Nongjing\Infrastructure\VillageRepository;

/**
 * 极简服务容器（手写装配，避免引入框架）：
 * 集中创建仓储、领域服务并管理单例，HTTP 与 CLI 共用同一套装配。
 */
final class Container
{
    private array $instances = [];

    public function __construct(public readonly string $dbPath)
    {
    }

    public function db(): Database
    {
        return $this->instances[Database::class] ??= (function () {
            // :memory: 库无目录；文件库确保父目录存在
            if ($this->dbPath !== ':memory:') {
                $dir = dirname($this->dbPath);
                if (!is_dir($dir)) {
                    mkdir($dir, 0775, true);
                }
            }
            $exists = is_file($this->dbPath);
            $db = new Database('sqlite:' . $this->dbPath);
            if (!$exists) {
                $db->migrate();
            }
            return $db;
        })();
    }

    public function villages(): VillageRepository
    {
        return $this->instances[VillageRepository::class] ??= new VillageRepository($this->db());
    }

    public function persons(): PersonRepository
    {
        return $this->instances[PersonRepository::class] ??= new PersonRepository($this->db());
    }

    public function membership(): MembershipService
    {
        return $this->instances[MembershipService::class] ??= new MembershipService(
            $this->db(), $this->villages(), $this->persons()
        );
    }

    public function ledger(): ShareLedger
    {
        return $this->instances[ShareLedger::class] ??= new ShareLedger($this->db());
    }

    public function farmingAge(): FarmingAgeService
    {
        return $this->instances[FarmingAgeService::class] ??= new FarmingAgeService();
    }

    public function calculator(): ShareCalculator
    {
        return $this->instances[ShareCalculator::class] ??= new ShareCalculator($this->farmingAge());
    }

    public function solidification(): SolidificationService
    {
        return $this->instances[SolidificationService::class] ??= new SolidificationService(
            $this->db(), $this->villages(), $this->persons(),
            $this->membership(), $this->calculator(), $this->ledger()
        );
    }

    public function membershipGateway(): MembershipServiceGateway
    {
        return $this->instances[MembershipServiceGateway::class] ??=
            new MembershipServiceGateway($this->membership());
    }

    public function inheritance(): InheritanceService
    {
        return $this->instances[InheritanceService::class] ??= new InheritanceService(
            $this->db(), $this->villages(), $this->persons(),
            $this->membershipGateway(), $this->ledger()
        );
    }

    public function transfer(): TransferService
    {
        return $this->instances[TransferService::class] ??= new TransferService(
            $this->db(), $this->villages(), $this->persons(),
            $this->membershipGateway(), $this->ledger()
        );
    }

    public function householdSplit(): HouseholdSplitService
    {
        return $this->instances[HouseholdSplitService::class] ??= new HouseholdSplitService(
            $this->db(), $this->villages(), $this->persons(), $this->ledger()
        );
    }
}
