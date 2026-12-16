<?php

namespace App\Repository;

use App\Entity\DailyBriefing;
use DateTimeImmutable;
use Doctrine\ORM\EntityRepository;

/**
 * @extends EntityRepository<DailyBriefing>
 */
class DailyBriefingRepository extends EntityRepository
{
    public function findByDate(DateTimeImmutable $date): ?DailyBriefing
    {
        return $this->findOneBy(['briefingDate' => $date]);
    }

    /**
     * @return DailyBriefing[]
     */
    public function findRecent(int $limit = 30): array
    {
        return $this->findBy([], ['briefingDate' => 'DESC'], max(1, min($limit, 100)));
    }
}
