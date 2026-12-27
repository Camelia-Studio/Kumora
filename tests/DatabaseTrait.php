<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;

/**
 * Les tables viennent des migrations, à lancer une fois avant les tests (voir README).
 */
trait DatabaseTrait
{
    /**
     * Vide les tables et remet leurs identifiants à 1.
     */
    private static function resetDatabase(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $entityManager->getConnection();

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
            $connection->executeStatement(sprintf('TRUNCATE TABLE `%s`', $metadata->getTableName()));
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');

        return $entityManager;
    }
}
