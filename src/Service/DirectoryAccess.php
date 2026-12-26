<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ParentDirectory;
use App\Entity\User;
use App\Repository\AccessGroupRepository;
use App\Repository\ParentDirectoryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Droits d'un chemin.
 *
 * Un ParentDirectory porte les droits d'un dossier, retrouvé par son chemin complet. Un dossier racine
 * en a toujours un. Un sous-dossier peut avoir le sien, qui remplace alors celui du dossier parent,
 * pour lui et son contenu. Sinon, il hérite du plus proche.
 */
final readonly class DirectoryAccess
{
    public function __construct(
        private ParentDirectoryRepository $parentDirectoryRepository,
        private AccessGroupRepository $accessGroupRepository,
        private EntityManagerInterface $entityManager,
        private Security $security,
    ) {
    }

    public static function normalizePath(string $path): string
    {
        // Flysystem lit « \ » comme « / » : sans cela, les droits seraient vérifiés sur un autre chemin
        $path = str_replace('\\', '/', $path);
        // On retire les slashs en début et fin de chaîne
        $path = trim($path, '/');
        // On retire les chemins relatifs
        $path = str_replace('..', '', $path);
        // On retire les . qui sont seul dans la chaîne, en vérifiant qu'il n'y a pas de lettre avant ou après
        $path = (string) preg_replace('/(?<!\w)\.(?!\w)/', '', $path);

        // Les retraits ci-dessus peuvent laisser des slashs en trop, y compris au début
        return trim((string) preg_replace('~/+~', '/', $path), '/');
    }

    /**
     * Droits qui s'appliquent au chemin : les siens, ou ceux du plus proche dossier au-dessus.
     */
    public function find(string $path): ?ParentDirectory
    {
        return $this->parentDirectoryRepository->findClosest($path);
    }

    public function canRead(string $path): bool
    {
        return $this->isGranted('file_read', $this->find($path));
    }

    public function canWrite(string $path): bool
    {
        return $this->isGranted('file_write', $this->find($path));
    }

    /**
     * Le dossier est lisible, ou contient un sous-dossier qui l'est : il faut pouvoir le traverser.
     */
    public function canReach(string $path): bool
    {
        if ($this->canRead($path)) {
            return true;
        }

        foreach ($this->parentDirectoryRepository->findInside($path) as $directory) {
            if ($this->isGranted('file_read', $directory)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Écriture sur le dossier et sur tous ses sous-dossiers : nécessaire pour le supprimer, le renommer ou le déplacer.
     */
    public function canWriteTree(string $path): bool
    {
        if (!$this->canWrite($path)) {
            return false;
        }

        foreach ($this->parentDirectoryRepository->findInside($path) as $directory) {
            if (!$this->isGranted('file_write', $directory)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Le créateur du dossier, ou le groupe le plus élevé si le dossier est partagé.
     */
    public function canEditPermissions(?ParentDirectory $directory): bool
    {
        $user = $this->security->getUser();

        if (!$directory instanceof ParentDirectory || !$user instanceof User) {
            return false;
        }

        return $directory->getUserCreated() === $user
            || (true === $directory->isPublic() && $this->accessGroupRepository->getHighestRole() === $user->getAccessGroup());
    }

    /**
     * À appeler une fois le dossier déplacé ou renommé : les droits suivent leur dossier.
     */
    public function moveRights(string $from, string $to): void
    {
        $directory = $this->parentDirectoryRepository->findOneBy(['name' => $from]);

        if ($directory instanceof ParentDirectory) {
            if (!str_contains($from, '/') && str_contains($to, '/')) {
                // Ce n'est plus un dossier racine : il prend les droits de son nouvel emplacement
                $this->entityManager->remove($directory);
            } else {
                $this->rename($directory, $to);
            }
        }

        foreach ($this->parentDirectoryRepository->findInside($from) as $inside) {
            $this->rename($inside, $to . substr((string) $inside->getName(), strlen($from)));
        }

        $this->entityManager->flush();
    }

    /**
     * À appeler une fois le dossier supprimé : ses droits ne doivent pas resservir à un dossier du même nom.
     */
    public function removeRights(string $path): void
    {
        $directory = $this->parentDirectoryRepository->findOneBy(['name' => $path]);

        if ($directory instanceof ParentDirectory) {
            $this->entityManager->remove($directory);
        }

        foreach ($this->parentDirectoryRepository->findInside($path) as $inside) {
            $this->entityManager->remove($inside);
        }

        $this->entityManager->flush();
    }

    private function rename(ParentDirectory $directory, string $name): void
    {
        // Droits restés en base pour un dossier disparu du disque : deux dossiers ne peuvent pas porter le même nom
        $stale = $this->parentDirectoryRepository->findOneBy(['name' => $name]);
        if ($stale instanceof ParentDirectory && $stale !== $directory) {
            $this->entityManager->remove($stale);
        }

        $directory->setName($name);
    }

    private function isGranted(string $attribute, ?ParentDirectory $directory): bool
    {
        return $directory instanceof ParentDirectory && $this->security->isGranted($attribute, $directory);
    }
}
