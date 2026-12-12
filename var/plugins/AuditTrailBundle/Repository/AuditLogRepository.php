<?php

namespace KimaiPlugin\AuditTrailBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use KimaiPlugin\AuditTrailBundle\Entity\AuditLog;

final class AuditLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AuditLog::class);
    }

    /**
     * @return array{items: AuditLog[], total: int}
     */
    public function search(?string $term, ?string $type, ?string $action, int $page, int $size): array
    {
        $query = $this->createQueryBuilder('audit');
        $count = $this->createQueryBuilder('auditCount')->select('COUNT(auditCount.id)');

        foreach ([$query, $count] as $builder) {
            if ($term !== null && $term !== '') {
                $builder->andWhere('audit' . ($builder === $count ? 'Count' : '') . '.actorUsername LIKE :term OR audit' . ($builder === $count ? 'Count' : '') . '.entityLabel LIKE :term')
                    ->setParameter('term', '%' . addcslashes($term, '%_') . '%');
            }
            if ($type !== null && $type !== '') {
                $builder->andWhere('audit' . ($builder === $count ? 'Count' : '') . '.entityType = :type')->setParameter('type', $type);
            }
            if ($action !== null && $action !== '') {
                $builder->andWhere('audit' . ($builder === $count ? 'Count' : '') . '.action = :action')->setParameter('action', $action);
            }
        }

        $total = (int) $count->getQuery()->getSingleScalarResult();
        $items = $query->orderBy('audit.occurredAt', 'DESC')
            ->addOrderBy('audit.id', 'DESC')
            ->setFirstResult(($page - 1) * $size)
            ->setMaxResults($size)
            ->getQuery()
            ->getResult();

        return ['items' => $items, 'total' => $total];
    }
}
