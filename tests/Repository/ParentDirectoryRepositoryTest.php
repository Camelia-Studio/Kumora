<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\ParentDirectory;
use App\Repository\ParentDirectoryRepository;
use App\Tests\DatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Les droits viennent du dossier trouvé : un nom ressemblant ne doit jamais convenir.
 */
final class ParentDirectoryRepositoryTest extends KernelTestCase
{
    use DatabaseTrait;

    private const LOOKALIKES = ['Ecole', 'ecole', 'École', 'Ecole '];

    public function testLookalikeNamesAreDistinct(): void
    {
        $repository = $this->repositoryWith([...self::LOOKALIKES, ...array_map(static fn (string $name): string => $name . '/notes', self::LOOKALIKES)]);

        foreach (self::LOOKALIKES as $name) {
            self::assertSame($name, $repository->findOneBy(['name' => $name])?->getName());
            self::assertSame($name, $repository->findClosest($name . '/photos')?->getName());
            self::assertSame([$name . '/notes'], array_map(
                static fn (ParentDirectory $directory): ?string => $directory->getName(),
                $repository->findInside($name),
            ));
        }

        self::assertNotInstanceOf(ParentDirectory::class, $repository->findClosest('ÉCOLE'));
    }

    public function testLongPathIsKept(): void
    {
        $path = implode('/', array_fill(0, 10, str_repeat('é', 100)));

        self::assertSame($path, $this->repositoryWith([$path])->findClosest($path . '/photos')?->getName());
    }

    /**
     * @param list<string> $names
     */
    private function repositoryWith(array $names): ParentDirectoryRepository
    {
        $entityManager = self::resetDatabase();
        foreach ($names as $name) {
            $entityManager->persist((new ParentDirectory())->setName($name)->setIsPublic(false));
        }
        $entityManager->flush();
        $entityManager->clear();

        return self::getContainer()->get(ParentDirectoryRepository::class);
    }
}
