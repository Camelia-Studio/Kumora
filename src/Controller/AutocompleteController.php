<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\ParentDirectoryRepository;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;

class AutocompleteController extends AbstractController
{
    /**
     * @throws FilesystemException
     */
    #[Route('/autocomplete/path/{type}', name: 'chemin_autocomplete')]
    public function autocomplete(
        Filesystem $defaultAdapter,
        ParentDirectoryRepository $parentDirectoryRepository,
        #[MapEntity(id: 'type')] string $type,
        #[MapQueryParameter('exclude')] string $exclude = ''
    ): Response {
        if (!in_array($type, ['directory', 'file'], true)) {
            throw $this->createNotFoundException('Type not found');
        }

        // Décoder les chemins à exclure
        $excludePaths = '' !== $exclude ? json_decode($exclude, true) : [];
        if (!is_array($excludePaths)) {
            $excludePaths = [];
        }

        $paths = [];

        if ('directory' === $type) {
            $paths[] = '/';
        }

        $files = $defaultAdapter->listContents('/', true);

        foreach ($files as $file) {
            if ('dir' === $file['type']) {
                $parts = explode('/', (string) $file['path']);

                $parentDirectory = $parentDirectoryRepository->findOneBy(['name' => $parts[0]]);

                if (null !== $parentDirectory && $this->isGranted('file_write', $parentDirectory)) {
                    // Ne pas inclure les chemins à exclure et leurs sous-dossiers
                    $shouldExclude = false;
                    foreach ($excludePaths as $excludePath) {
                        if ($file['path'] === $excludePath || str_starts_with((string) $file['path'], $excludePath . '/')) {
                            $shouldExclude = true;
                            break;
                        }
                    }

                    if (!$shouldExclude) {
                        $paths[] = $file['path'];
                    }
                }
            }
        }

        // Le navigateur filtre lui-même la liste pendant la saisie
        return $this->json(array_map(static fn ($path) => '/' . ltrim((string) $path, '/'), $paths));
    }
}
