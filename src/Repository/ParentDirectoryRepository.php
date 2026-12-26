<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ParentDirectory;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ParentDirectory>
 */
class ParentDirectoryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ParentDirectory::class);
    }

    /**
     * Le dossier du chemin, ou le plus proche au-dessus.
     */
    public function findClosest(string $path): ?ParentDirectory
    {
        $names = [];
        $name = '';
        foreach (explode('/', $path) as $part) {
            $name = '' === $name ? $part : $name . '/' . $part;
            $names[] = $name;
        }

        $closest = null;
        foreach ($this->findBy(['name' => $names]) as $directory) {
            if (null === $closest || strlen((string) $directory->getName()) > strlen((string) $closest->getName())) {
                $closest = $directory;
            }
        }

        return $closest;
    }

    /**
     * Les sous-dossiers du chemin, à toute profondeur, qui ont leurs propres droits.
     *
     * @return list<ParentDirectory>
     */
    public function findInside(string $path): array
    {
        $prefix = $path . '/';

        // Pas de LIKE : il ignore la casse avec SQLite, et « _ » ou « % » peuvent figurer dans un nom
        return array_values($this->createQueryBuilder('p')
            ->andWhere('SUBSTRING(p.name, 1, :length) = :prefix')
            ->setParameter('length', mb_strlen($prefix))
            ->setParameter('prefix', $prefix)
            ->getQuery()
            ->getResult());
    }

    //    /**
    //     * @return ParentDirectory[] Returns an array of ParentDirectory objects
    //     */
    //    public function findByExampleField($value): array
    //    {
    //        return $this->createQueryBuilder('p')
    //            ->andWhere('p.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->orderBy('p.id', 'ASC')
    //            ->setMaxResults(10)
    //            ->getQuery()
    //            ->getResult()
    //        ;
    //    }

    //    public function findOneBySomeField($value): ?ParentDirectory
    //    {
    //        return $this->createQueryBuilder('p')
    //            ->andWhere('p.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->getQuery()
    //            ->getOneOrNullResult()
    //        ;
    //    }
}
