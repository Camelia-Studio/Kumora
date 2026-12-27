<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ParentDirectory;
use App\Entity\ResetPasswordRequest;
use App\Entity\User;
use App\Entity\UserAction;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

/**
 * @extends ServiceEntityRepository<User>
 */
class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Used to upgrade (rehash) the user's password automatically over time.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->persist($user);
        $this->getEntityManager()->flush();
    }

    /**
     * Supprime le compte sans laisser de référence vers lui : SQLite ne vérifie pas les clés étrangères.
     * Ses dossiers et ses actions restent, sans auteur, et n'ouvrent de droits à personne d'autre.
     */
    public function delete(User $user): void
    {
        $this->getEntityManager()->wrapInTransaction(static function (EntityManagerInterface $entityManager) use ($user): void {
            foreach ([
                sprintf('DELETE FROM %s r WHERE r.user = :user', ResetPasswordRequest::class),
                sprintf('UPDATE %s a SET a.user = NULL WHERE a.user = :user', UserAction::class),
                sprintf('UPDATE %s d SET d.userCreated = NULL WHERE d.userCreated = :user', ParentDirectory::class),
            ] as $dql) {
                $entityManager->createQuery($dql)->setParameter('user', $user)->execute();
            }

            $entityManager->remove($user);
        });
    }

    //    /**
    //     * @return User[] Returns an array of User objects
    //     */
    //    public function findByExampleField($value): array
    //    {
    //        return $this->createQueryBuilder('u')
    //            ->andWhere('u.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->orderBy('u.id', 'ASC')
    //            ->setMaxResults(10)
    //            ->getQuery()
    //            ->getResult()
    //        ;
    //    }

    //    public function findOneBySomeField($value): ?User
    //    {
    //        return $this->createQueryBuilder('u')
    //            ->andWhere('u.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->getQuery()
    //            ->getOneOrNullResult()
    //        ;
    //    }
}
