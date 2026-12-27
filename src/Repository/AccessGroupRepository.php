<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AccessGroup;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AccessGroup>
 */
class AccessGroupRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AccessGroup::class);
    }

    public function getHighestRole(): AccessGroup
    {
        $qb = $this->createQueryBuilder('a');
        $accessGroup = $qb->orderBy('a.position', \SortDirection::Ascending)->setMaxResults(1)->getQuery()->getOneOrNullResult();

        if (null === $accessGroup) {
            return new AccessGroup();
        }

        return $accessGroup;
    }

    public function getSuperiorRole(AccessGroup $accessGroup): ?AccessGroup
    {
        $qb = $this->createQueryBuilder('a');
        $access = $qb->andWhere('a.position < :position')->setParameter('position', $accessGroup->getPosition())->orderBy('a.position', \SortDirection::Descending)->setMaxResults(1)->getQuery()->getOneOrNullResult();

        return $access ?? $this->createQueryBuilder('a')
            ->andWhere('a.position != :position')
            ->setParameter('position', $accessGroup->getPosition())
            ->orderBy('a.position', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function getInferiorRole(AccessGroup $accessGroup): ?AccessGroup
    {
        $qb = $this->createQueryBuilder('a');
        $access = $qb->andWhere('a.position > :position')->setParameter('position', $accessGroup->getPosition())->orderBy('a.position', \SortDirection::Descending)->setMaxResults(1)->getQuery()->getOneOrNullResult();

        return $access ?? $this->createQueryBuilder('a')
            ->andWhere('a.position != :position')
            ->setParameter('position', $accessGroup->getPosition())
            ->orderBy('a.position', \SortDirection::Ascending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function getLowestRole(): AccessGroup
    {
        $qb = $this->createQueryBuilder('a');
        $accessGroup = $qb->orderBy('a.position', \SortDirection::Descending)->setMaxResults(1)->getQuery()->getOneOrNullResult();

        if (null === $accessGroup) {
            return new AccessGroup();
        }

        return $accessGroup;
    }

    public function getHigherRoles(?AccessGroup $getOwnerRole): array
    {
        $qb = $this->createQueryBuilder('a');

        return $qb->andWhere('a.position < :position')->setParameter('position', $getOwnerRole?->getPosition() ?? 1)->getQuery()->getResult();
    }
}
