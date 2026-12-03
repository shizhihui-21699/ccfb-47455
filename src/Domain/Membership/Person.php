<?php

declare(strict_types=1);

namespace Nongjing\Domain\Membership;

/**
 * 人员档案（成员资格认定的输入模型）。
 * 由 persons 表行 hydrate 而来，规则只读不写。
 */
final class Person
{
    public int $id;
    public int $villageId;
    public int $householdId;
    public string $name;
    public ?string $idCard;
    public ?string $gender;
    public string $birthDate;
    public ?string $relation;

    /** local | out | community | none */
    public string $hukouStatus;
    public ?string $hukouMoveDate;

    /** @var array<int, string> 人员标签 */
    public array $tags;
    public ?int $spouseId;

    public bool $hasLandContract;
    public bool $collectiveSecurity;
    public bool $externalShares;
    public bool $legalAdoptionRegistered;
    public ?string $cohabitationStartDate;
    public bool $manualApproved;

    /** alive | deceased */
    public string $status;
    public ?string $deathDate;

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $p = new self();
        $p->id = (int) $row['id'];
        $p->villageId = (int) $row['village_id'];
        $p->householdId = (int) $row['household_id'];
        $p->name = (string) $row['name'];
        $p->idCard = $row['id_card'] !== null ? (string) $row['id_card'] : null;
        $p->gender = $row['gender'] !== null ? (string) $row['gender'] : null;
        $p->birthDate = (string) $row['birth_date'];
        $p->relation = $row['relation'] !== null ? (string) $row['relation'] : null;
        $p->hukouStatus = (string) $row['hukou_status'];
        $p->hukouMoveDate = $row['hukou_move_date'] !== null ? (string) $row['hukou_move_date'] : null;
        $p->tags = json_decode((string) $row['tags_json'], true, 512, JSON_THROW_ON_ERROR);
        $p->spouseId = $row['spouse_id'] !== null ? (int) $row['spouse_id'] : null;
        $p->hasLandContract = (bool) $row['has_land_contract'];
        $p->collectiveSecurity = (bool) $row['collective_security'];
        $p->externalShares = (bool) $row['external_shares'];
        $p->legalAdoptionRegistered = (bool) $row['legal_adoption_registered'];
        $p->cohabitationStartDate = $row['cohabitation_start_date'] !== null
            ? (string) $row['cohabitation_start_date'] : null;
        $p->manualApproved = (bool) $row['manual_approved'];
        $p->status = (string) $row['status'];
        $p->deathDate = $row['death_date'] !== null ? (string) $row['death_date'] : null;
        return $p;
    }

    public function hasTag(string $tag): bool
    {
        return in_array($tag, $this->tags, true);
    }
}
