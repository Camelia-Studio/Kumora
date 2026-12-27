<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\ParentDirectory;
use App\Entity\User;
use App\Form\CreateDirectoryType;
use App\Form\FilePermissionType;
use App\Form\MoveFileType;
use App\Form\MoveType;
use App\Form\RenameType;
use App\Repository\ParentDirectoryRepository;
use App\Service\DirectoryAccess;
use App\Service\UserActionLogger;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class FilesController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface    $entityManager,
        private readonly ParentDirectoryRepository $parentDirectoryRepository,
        private readonly DirectoryAccess           $access,
        private readonly Filesystem $filesystem,
        private readonly UserActionLogger $actionLogger,
        private readonly string $dataDir,
    ) {
    }
    /**
     * @throws FilesystemException
     */
    #[Route('/files/', name: 'app_files_index')]
    #[IsGranted('ROLE_USER')]
    public function index(UrlGeneratorInterface $urlGenerator, #[MapQueryParameter('path')] string $path = ''): Response
    {
        return $this->render('files/index.html.twig', [
            'path' => $this->normalizePath($path),
        ]);
    }
    /**
     * @throws FilesystemException
     */
    #[Route('/files/file-proxy', name: 'app_files_proxy')]
    public function fileProxy(Filesystem $defaultAdapter, #[MapQueryParameter('filename')] string $filename, #[MapQueryParameter('preview')] bool $preview)
    {
        $file = $this->normalizePath($filename);

        // Si l'owner role sur le parent est visiteur, on peut accéder au fichier sans être connecté
        if (!$this->access->canRead($file)) {
            throw $this->createNotFoundException("Vous n'avez pas le droit d'accéder à ce fichier !");
        }

        $mimetype = $defaultAdapter->mimeType($file);
        if ('' === $mimetype) {
            $mimetype = 'application/octet-stream';
        }

        $response = new StreamedResponse(static function () use ($file, $defaultAdapter): void {
            $outputStream = fopen('php://output', 'w');
            $fileStream = $defaultAdapter->readStream($file);
            stream_copy_to_stream($fileStream, $outputStream);
        });

        $response->headers->set('Content-Type', $mimetype);

        if (!$preview) {
            $disposition = HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                preg_replace('/[\x00-\x1F\x80-\xFF]/', '', basename($file)),
            );
            $response->headers->set('Content-Disposition', $disposition);
        }

        return $response;
    }
    /**
     * @throws FilesystemException
     */
    #[Route('/files/file-delete', name: 'app_files_delete', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function fileDelete(Request $request, Filesystem $defaultAdapter, #[MapQueryParameter('filename')] string $filename): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('delete', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Action non autorisée.');

            return $this->redirectToRoute('app_files_index');
        }

        $file = $this->normalizePath($filename);

        if (str_contains($file, '/') && !$this->access->canWrite($file)) {
            throw $this->createNotFoundException("Vous n'avez pas le droit de supprimer ce fichier !");
        }

        if ('' !== $file && !str_starts_with($file, '.') && $defaultAdapter->fileExists($file)) {
            $defaultAdapter->delete($file);

            $this->actionLogger->logFileDelete($file);

            $this->addFlash('success', 'Le fichier a bien été supprimé.');
        } else {
            $this->addFlash('error', 'Le fichier n\'existe pas.');
        }

        return $this->redirectToRoute('app_files_index', [
            'path' => dirname($file),
        ]);
    }
    /**
     * @throws FilesystemException
     */
    #[Route('/files/directory-delete', name: 'app_files_delete_directory', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function directoryDelete(Request $request, Filesystem $defaultAdapter, #[MapQueryParameter('path')] string $path): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('delete', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Action non autorisée.');

            return $this->redirectToRoute('app_files_index');
        }

        $path = $this->normalizePath($path);

        if (!$this->access->canWrite($path)) {
            throw $this->createNotFoundException("Vous n'avez pas le droit de supprimer ce dossier !");
        }

        if (!$this->access->canWriteTree($path)) {
            return $this->refuseTree($path);
        }

        if ('' !== $path && !str_starts_with($path, '.') && $defaultAdapter->directoryExists($path)) {
            $defaultAdapter->deleteDirectory($path);
            // Avant de retirer les droits : ils disent si le dossier était privé
            $this->actionLogger->logFolderDelete($path);
            $this->access->removeRights($path);

            $this->addFlash('success', 'Le dossier a bien été supprimé.');
        } else {
            $this->addFlash('error', 'Le dossier n\'existe pas.');
        }

        $newPath = dirname($path);

        if ('.' === $newPath) {
            $newPath = '';
        }

        return $this->redirectToRoute('app_files_index', [
            'path' => $newPath,
        ]);
    }
    /**
     * @throws FilesystemException
     */
    #[Route('/files/rename', name: 'app_files_rename')]
    #[IsGranted('ROLE_USER')]
    public function rename(#[MapQueryParameter('path')] string $filepath, Request $request, Filesystem $defaultAdapter): Response
    {
        $filepath = $this->normalizePath($filepath);

        if ('' === $filepath || str_starts_with($filepath, '.') || !$defaultAdapter->fileExists($filepath)) {
            throw $this->createNotFoundException("Ce fichier n'existe pas !");
        }

        if (str_contains($filepath, '/') && !$this->access->canWrite($filepath)) {
            throw $this->createNotFoundException("Vous n'avez pas le droit de renommer ce fichier !");
        }

        $data = [
            'newName' => pathinfo($filepath, PATHINFO_BASENAME),
        ];
        $form = $this->createForm(RenameType::class, $data);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();

            $newName = $data['newName'];

            $newPath = dirname($filepath) . '/' . $newName;

            // Flysystem écraserait l'élément existant
            if (basename($filepath) !== $newName && $defaultAdapter->has($newPath)) {
                $form->get('newName')->addError(new FormError('Ce nom est déjà pris.'));

                return $this->render('files/rename.html.twig', [
                    'form' => $form->createView(),
                    'filepath' => $filepath,
                    'type' => 'fichier',
                    'path' => dirname($filepath),
                ]);
            }

            $defaultAdapter->move($filepath, $newPath);

            $this->actionLogger->logFileRename(
                pathinfo($filepath, PATHINFO_BASENAME),
                $newName,
                $newPath
            );

            $this->addFlash('success', 'Le fichier a bien été renommé.');

            return $this->redirectToRoute('app_files_index', [
                'path' => dirname($filepath),
            ]);
        }

        return $this->render('files/rename.html.twig', [
            'form' => $form->createView(),
            'filepath' => $filepath,
            'type' => 'fichier',
            'path' => dirname($filepath),
        ]);
    }
    /**
     * @throws FilesystemException
     */
    #[Route('/files/create-directory', name: 'app_files_create_directory')]
    #[IsGranted('ROLE_USER')]
    public function createDirectory(Request $request, Filesystem $defaultAdapter, #[MapQueryParameter('base')] string $basePath): Response
    {
        $basePath = $this->normalizePath($basePath);

        // Tout le monde peut créer un dossier racine, mais pas écrire dans celui d'un autre
        if ('' !== $basePath && !$this->access->canWrite($basePath)) {
            throw $this->createNotFoundException("Vous n'avez pas le droit de créer de sous-dossier dans ce dossier !");
        }
        $isRootDirectory = '' === $basePath;
        $form = $this->createForm(CreateDirectoryType::class, null, [
            'is_root_directory' => $isRootDirectory,
        ]);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();

            $name = $data['name'];

            $folderPath = '' === $basePath ? $name : $basePath . '/' . $name;

            // Les droits d'un dossier sont retrouvés par son chemin : il doit être libre en base aussi
            if ($defaultAdapter->has($folderPath)
                || null !== $this->parentDirectoryRepository->findOneBy(['name' => $folderPath])
            ) {
                $this->addFlash('error', 'Le dossier existe déjà.');

                return $this->redirectToRoute('app_files_index', [
                    'path' => $basePath,
                ]);
            }

            $defaultAdapter->createDirectory($folderPath);

            $defaultAdapter->write($folderPath . '/.gitkeep', '');

            // si basePath est vide, on crée un parentDirectory
            if ($isRootDirectory) {
                /**
                 * @var User $user
                 */
                $user = $this->getUser();
                $parentDirectory = new ParentDirectory();
                $parentDirectory->setName($name);
                $parentDirectory->setUserCreated($user);

                // Récupérer les données du formulaire pour les permissions
                $ownerRole = $form->get('ownerRole')->getData();
                $typeDossier = $form->get('typeDossier')->getData();
                $permissions = $form->get('parentDirectoryPermissions')->getData();

                $parentDirectory->setOwnerRole($ownerRole ?? $user->getAccessGroup());
                $parentDirectory->setIsPublic('shared' === $typeDossier);

                // Ajouter les permissions supplémentaires
                if (is_iterable($permissions)) {
                    foreach ($permissions as $permission) {
                        $permission->setParentDirectory($parentDirectory);
                        $parentDirectory->addParentDirectoryPermission($permission);
                    }
                }

                $this->entityManager->persist($parentDirectory);
                $this->entityManager->flush();

                // Log de l'action de création de dossier racine avec métadonnées de confidentialité
                $this->actionLogger->logFolderCreate($folderPath, ['is_public' => $parentDirectory->isPublic()]);
            } else {
                // Log de l'action de création de sous-dossier
                $this->actionLogger->logFolderCreate($folderPath);
            }

            $this->addFlash('success', 'Le dossier a bien été créé.');

            return $this->redirectToRoute('app_files_index', [
                'path' => $basePath,
            ]);
        }

        return $this->render('files/create_directory.html.twig', [
            'form' => $form->createView(),
            'basePath' => $basePath,
            'isRootDirectory' => $isRootDirectory,
        ]);
    }
    /**
     * @throws FilesystemException
     */
    #[Route('/files/rename-directory', name: 'app_files_rename-directory')]
    #[IsGranted('ROLE_USER')]
    public function renameDirectory(#[MapQueryParameter('path')] string $filepath, Request $request, Filesystem $defaultAdapter): Response
    {
        $filepath = $this->normalizePath($filepath);

        if (!$this->access->canWrite($filepath)) {
            throw $this->createNotFoundException("Vous n'avez pas le droit de renommer ce dossier !");
        }

        if ('' === $filepath || str_starts_with($filepath, '.') || !$defaultAdapter->directoryExists($filepath)) {
            throw $this->createNotFoundException("Ce dossier n'existe pas !");
        }

        if (!$this->access->canWriteTree($filepath)) {
            return $this->refuseTree($filepath);
        }

        $data = [
            'newName' => pathinfo($filepath, PATHINFO_BASENAME),
        ];
        $form = $this->createForm(RenameType::class, $data);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();

            $newName = $data['newName'];

            $newPath = str_contains($filepath, '/') ? dirname($filepath) . '/' . $newName : $newName;

            // Les droits d'un dossier sont retrouvés par son chemin : deux dossiers ne peuvent pas porter le même
            if (basename($filepath) !== $newName && (
                $defaultAdapter->has($newPath)
                || null !== $this->parentDirectoryRepository->findOneBy(['name' => $newPath])
            )) {
                $form->get('newName')->addError(new FormError('Ce nom est déjà pris.'));

                return $this->render('files/rename.html.twig', [
                    'form' => $form->createView(),
                    'filepath' => $filepath,
                    'type' => 'dossier',
                    'path' => $this->normalizePath(dirname($filepath)),
                ]);
            }

            $defaultAdapter->move($filepath, $newPath);

            // Les droits suivent, une fois le dossier vraiment renommé
            $this->access->moveRights($filepath, $newPath);

            $this->actionLogger->logFolderRename(
                pathinfo($filepath, PATHINFO_BASENAME),
                $newName,
                $newPath
            );

            $this->addFlash('success', 'Le dossier a bien été renommé.');

            return $this->redirectToRoute('app_files_index', [
                'path' => dirname($filepath),
            ]);
        }

        return $this->render('files/rename.html.twig', [
            'form' => $form->createView(),
            'filepath' => $filepath,
            'type' => 'dossier',
            'path' => $this->normalizePath(dirname($filepath)),
        ]);
    }
    /**
     * @throws FilesystemException
     */
    #[Route('/files/calculate-size', name: 'app_files_calculate_size', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function calculateSize(#[MapQueryParameter('path')] string $path, Filesystem $defaultAdapter): Response
    {
        $path = $this->normalizePath($path);

        // Vérifier les permissions
        if ('' !== $path && !$this->access->canReach($path)) {
            return $this->json(['error' => 'Accès interdit'], 403);
        }

        if (!$defaultAdapter->directoryExists($path)) {
            return $this->json(['error' => 'Le dossier n\'existe pas'], 404);
        }

        // Calculer la taille du dossier
        $files = $defaultAdapter->listContents($path, true);
        $size = 0;
        // Les fichiers à la racine n'ont pas de droits : tout le monde les voit
        $readable = ['.' => true];

        foreach ($files as $file) {
            if ('file' === $file['type']) {
                $directory = dirname((string) $file['path']);
                $readable[$directory] ??= $this->access->canRead($directory);
                $size += $readable[$directory] ? $file['fileSize'] ?? 0 : 0;
            }
        }

        return $this->json([
            'success' => true,
            'size' => $size,
            'path' => $path,
        ]);
    }

    /**
     * @throws FilesystemException
     */
    #[Route('/files/upload-ajax', name: 'app_files_upload_ajax', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function uploadAjax(#[MapQueryParameter('path')] string $path, Request $request, Filesystem $defaultAdapter): Response
    {
        $path = $this->normalizePath($path);

        if ('' === $path) {
            return $this->json(['error' => 'Vous ne pouvez pas téléverser de fichier à la racine !'], 400);
        }

        if (!$this->access->canWrite($path)) {
            return $this->json(['error' => 'Vous n\'avez pas le droit de téléverser des fichiers dans ce dossier !'], 403);
        }

        if (!$defaultAdapter->directoryExists($path)) {
            return $this->json(['error' => 'Ce dossier n\'existe pas !'], 404);
        }

        $files = $request->files->get('upload')['files'] ?? [];
        $uploadData = $request->request->all('upload');
        $paths = $uploadData['paths'] ?? [];

        if ([] === $files) {
            return $this->json(['error' => 'Aucun fichier reçu'], 400);
        }

        // Récupérer le chemin relatif de chaque fichier (peut inclure des sous-dossiers).
        // Tout est contrôlé avant le premier enregistrement : le lot est accepté ou refusé en entier.
        $relativePaths = [];
        foreach ($files as $index => $file) {
            if ($file instanceof UploadedFile) {
                $relativePath = $this->cleanRelativePath($paths[$index] ?? $file->getClientOriginalName());

                if (null === $relativePath) {
                    return $this->json(['error' => 'Le chemin d\'un fichier n\'est pas valide.'], 400);
                }

                // Un sous-dossier peut avoir ses propres droits
                if (!$this->access->canWrite($path . '/' . $relativePath)) {
                    return $this->json(['error' => 'Vous n\'avez pas le droit de téléverser des fichiers dans l\'un de ces sous-dossiers !'], 403);
                }

                $relativePaths[$index] = $relativePath;
            }
        }

        $uploadedCount = 0;
        foreach ($files as $index => $file) {
            if ($file instanceof UploadedFile) {
                $relativePath = $relativePaths[$index];

                // Extraire le dossier et le nom du fichier
                $dirname = dirname($relativePath);
                $filename = basename($relativePath);

                // Construire le chemin de destination
                $targetDir = $path;
                if ('.' !== $dirname && '' !== $dirname) {
                    $targetDir = $path . '/' . $dirname;

                    // Créer les sous-dossiers si nécessaire
                    if (!$defaultAdapter->directoryExists($targetDir)) {
                        $defaultAdapter->createDirectory($targetDir);
                    }
                }

                $filePath = $targetDir . '/' . $filename;

                // Vérifier si le fichier existe déjà et générer un nom unique si nécessaire
                if ($defaultAdapter->fileExists($filePath)) {
                    $uniquePath = $this->generateUniqueFilename($defaultAdapter, $targetDir, $filename);
                    // Extraire juste le nom du fichier du chemin complet
                    $filename = basename($uniquePath);
                    $filePath = $uniquePath;
                }

                $file->move($this->dataDir . '/uploads/' . $targetDir, $filename);

                // Log de l'action d'upload
                $this->actionLogger->logFileUpload($filePath, $file);
                ++$uploadedCount;
            }
        }

        return $this->json([
            'success' => true,
            'message' => sprintf('%d fichier(s) uploadé(s) avec succès', $uploadedCount),
            'count' => $uploadedCount,
        ]);
    }

    /**
     * Chemin envoyé par le navigateur, relatif au dossier de destination.
     * Renvoie null s'il pourrait en sortir ou si Flysystem le refuserait.
     */
    private function cleanRelativePath(mixed $path): ?string
    {
        if (!is_string($path) || 1 !== preg_match('/^\P{C}+$/Du', $path)) {
            return null;
        }

        $path = trim(str_replace('\\', '/', $path), '/');

        if ([] !== array_intersect(explode('/', $path), ['', '.', '..'])) {
            return null;
        }

        return $path;
    }

    private function normalizePath(string $path): string
    {
        return DirectoryAccess::normalizePath($path);
    }

    /**
     * Le dossier contient un sous-dossier aux droits plus stricts : le supprimer ou le déplacer toucherait à son contenu.
     */
    private function refuseTree(string $path): RedirectResponse
    {
        $this->addFlash('error', 'Ce dossier contient un sous-dossier que vous n\'avez pas le droit de modifier.');

        return $this->redirectToRoute('app_files_index', ['path' => $this->normalizePath(dirname($path))]);
    }

    /**
     * @throws FilesystemException
     */
    #[Route('/files/file-edit-permission', name: 'app_files_file_edit_permission')]
    #[IsGranted('ROLE_USER')]
    public function fileRead(#[MapQueryParameter('path')] string $path, Request $request): Response
    {
        $path = $this->normalizePath($path);
        $parentDir = $this->access->find($path);

        if (!$parentDir instanceof ParentDirectory || !$this->filesystem->directoryExists($path)) {
            throw $this->createNotFoundException("Ce dossier n'existe pas !");
        }

        if (!$this->access->canEditPermissions($parentDir)) {
            $this->addFlash('error', 'Vous n\'avez pas le droit de modifier les permissions de ce dossier.');

            return $this->redirectToRoute('app_files_index');
        }

        $folderPath = $this->normalizePath(dirname($path));
        $inheritedFrom = null;

        // Le sous-dossier hérite encore : ses propres droits partent d'une copie, enregistrée à l'envoi du formulaire
        if ($parentDir->getName() !== $path) {
            $inheritedFrom = $parentDir->getName();
            $parentDir = $parentDir->copyFor($path);
        }

        $form = $this->createForm(FilePermissionType::class, $parentDir);

        $form->get('typeDossier')->setData($parentDir->isPublic() ? 'shared' : 'private');

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $datas = $form->getData();
            $typeDossier = $form->get('typeDossier')->getData();

            $oldPermissions = $parentDir->isPublic() ? 'public' : 'private';
            $newPermissions = 'shared' === $typeDossier ? 'public' : 'private';

            if ('shared' === $typeDossier) {
                $datas->setIsPublic(true);
            } else {
                $datas->setIsPublic(false);
            }

            foreach ($datas->getParentDirectoryPermissions() as $parentPerm) {
                $this->entityManager->persist($parentPerm);
            }
            $this->entityManager->persist($datas);

            $this->entityManager->flush();

            $this->actionLogger->logPermissionChange(
                $parentDir->getName(),
                $oldPermissions,
                $newPermissions
            );

            $this->addFlash('success', 'Les permissions ont bien été modifiées.');

            return $this->redirectToRoute('app_files_index', ['path' => $folderPath]);
        }

        return $this->render('files/file_edit.html.twig', [
            'parentDir' => $parentDir,
            'folderPath' => $folderPath,
            'inheritedFrom' => $inheritedFrom,
            'form' => $form->createView(),
        ]);
    }

    /**
     * Retire les droits propres d'un sous-dossier, qui reprend ceux du dossier parent.
     */
    #[Route('/files/reset-permission', name: 'app_files_reset_permission', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function resetPermission(#[MapQueryParameter('path')] string $path, Request $request): RedirectResponse
    {
        $path = $this->normalizePath($path);
        $directory = $this->parentDirectoryRepository->findOneBy(['name' => $path]);

        if (!$this->isCsrfTokenValid('reset_permission', $request->request->getString('_token'))
            || !str_contains($path, '/')
            || !$this->access->canEditPermissions($directory)
        ) {
            $this->addFlash('error', 'Action non autorisée.');

            return $this->redirectToRoute('app_files_index');
        }

        $oldPermissions = true === $directory?->isPublic() ? 'public' : 'private';
        if ($directory instanceof ParentDirectory) {
            $this->entityManager->remove($directory);
            $this->entityManager->flush();
        }

        $newPermissions = true === $this->access->find($path)?->isPublic() ? 'public' : 'private';
        $this->actionLogger->logPermissionChange($path, $oldPermissions, $newPermissions);

        $this->addFlash('success', 'Le dossier reprend les permissions de son dossier parent.');

        return $this->redirectToRoute('app_files_index', ['path' => $this->normalizePath(dirname($path))]);
    }
    /**
     * @throws FilesystemException
     */
    #[Route('/files/move', name: 'app_files_move')]
    #[IsGranted('ROLE_USER')]
    public function move(#[MapQueryParameter('path')] string $path, Request $request): Response
    {
        $path = $this->normalizePath($path);

        if (!$this->access->canWrite($path)) {
            throw $this->createNotFoundException("Vous n'avez pas le droit de déplacer ce fichier !");
        }

        if (!$this->access->canWriteTree($path)) {
            return $this->refuseTree($path);
        }
        $fileInfo = [];

        if ($this->filesystem->fileExists($path)) {
            $fileInfo['type'] = 'file';
            $formType = MoveFileType::class;
        } elseif ($this->filesystem->directoryExists($path)) {
            $fileInfo['type'] = 'directory';
            $formType = MoveType::class;
        } else {
            throw $this->createNotFoundException("Ce fichier ou dossier n'existe pas !");
        }

        $newPath = [
            'path' => '',
        ];

        // Construire la liste des chemins à exclure
        $excludePaths = [];

        if ('directory' === $fileInfo['type']) {
            // Exclure le dossier en cours de déplacement
            $excludePaths[] = $path;
        }

        // Ajouter le dossier parent du fichier/dossier
        $folderPath = $this->normalizePath(dirname($path));
        if ('' !== $folderPath) {
            $excludePaths[] = $folderPath;
        }

        // Construire l'URL d'autocomplétion avec les chemins à exclure
        $form = $this->createForm($formType, $newPath, [
            'suggestions_url' => $this->generateUrl('chemin_autocomplete', [
                'type' => 'file',
                'exclude' => json_encode($excludePaths, JSON_UNESCAPED_SLASHES),
            ]),
        ]);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();

            $newPath = $this->normalizePath((string) $data['path']);

            $redirectPath = $this->normalizePath($newPath);

            if ('file' === $fileInfo['type']) {
                if ("" === $redirectPath) {
                    $form->get('path')->addError(new FormError("Tu ne peux pas déplacer ce fichier à la racine !"));

                    return $this->render('files/move.html.twig', [
                        'form' => $form,
                        'path' => $path,
                        'fileinfo' => $fileInfo,
                        'folderPath' => $folderPath,
                    ]);
                }

                // Vérifier si le fichier existe déjà et générer un nouveau nom si nécessaire
                $finalPath = $newPath . '/' . basename($path);
                if ($this->filesystem->fileExists($finalPath)) {
                    $finalPath = $this->generateUniqueFilename($this->filesystem, $newPath, basename($path));
                }

                $name = explode('/', $newPath)[0];
                $parentDirectory = $this->access->find($newPath);
                // Un dossier présent sur le disque mais inconnu en base n'appartient pas à celui qui le vise
                if ($parentDirectory instanceof ParentDirectory
                    ? !$this->isGranted('file_write', $parentDirectory)
                    : $this->filesystem->has($name)) {
                    $form->get('path')->addError(new FormError("Vous n'avez pas le droit de déplacer ce fichier dans ce dossier !"));
                    return $this->render('files/move.html.twig', [
                        'form' => $form,
                        'path' => $path,
                        'fileinfo' => $fileInfo,
                        'folderPath' => $folderPath,
                    ]);
                }

                if (!$parentDirectory instanceof ParentDirectory) {
                    /**
                     * @var User $user
                     */
                    $user = $this->getUser();
                    $parentDirectory = new ParentDirectory();
                    $parentDirectory->setName($name);
                    $parentDirectory->setOwnerRole($user->getAccessGroup());
                    $parentDirectory->setIsPublic(true);
                    $parentDirectory->setUserCreated($user);
                    $this->entityManager->persist($parentDirectory);
                    $this->entityManager->flush();
                }

                $this->filesystem->move($path, $finalPath);

                $this->actionLogger->logFileMove(
                    $path,
                    $finalPath
                );
            } else {
                // Vérifier si le dossier existe déjà et générer un nouveau nom si nécessaire
                $finalPath = $newPath . '/' . basename($path);
                if ($this->filesystem->directoryExists($finalPath)) {
                    $finalPath = $this->generateUniqueFilename($this->filesystem, $newPath, basename($path));
                }

                $finalPath = $this->normalizePath($finalPath);
                $name = explode('/', $finalPath)[0];
                $parentDirectory = $this->access->find($finalPath);
                // Un sous-dossier déplacé à la racine garde ses propres droits, s'il en a
                $keepsItsRights = !str_contains($finalPath, '/') && null !== $this->parentDirectoryRepository->findOneBy(['name' => $path]);
                if ($parentDirectory instanceof ParentDirectory
                    ? !$this->isGranted('file_write', $parentDirectory)
                    : $this->filesystem->has($name)) {
                    $form->get('path')->addError(new FormError("Vous n'avez pas le droit de déplacer ce dossier dans ce dossier !"));
                    return $this->render('files/move.html.twig', [
                        'form' => $form,
                        'path' => $path,
                        'fileinfo' => $fileInfo,
                        'folderPath' => $folderPath,
                    ]);
                }

                if (!$parentDirectory instanceof ParentDirectory && !$keepsItsRights) {
                    /**
                     * @var User $user
                     */
                    $user = $this->getUser();
                    $parentDirectory = new ParentDirectory();
                    $parentDirectory->setName($name);
                    $parentDirectory->setOwnerRole($user->getAccessGroup());
                    $parentDirectory->setIsPublic(true);
                    $parentDirectory->setUserCreated($user);
                    $this->entityManager->persist($parentDirectory);
                    $this->entityManager->flush();
                }

                $this->filesystem->move($path, $finalPath);

                $this->access->moveRights($path, $finalPath);

                $this->actionLogger->logFolderMove(
                    $path,
                    $finalPath
                );

                $redirectPath = $finalPath;
            }

            return $this->redirectToRoute('app_files_index', [
                'path' => $redirectPath,
            ]);
        }

        return $this->render('files/move.html.twig', [
            'form' => $form->createView(),
            'path' => $path,
            'fileinfo' => $fileInfo,
            'folderPath' => $folderPath,
        ]);
    }

    /**
     * @throws FilesystemException
     */
    #[Route('/files/bulk-delete', name: 'app_files_bulk_delete', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function bulkDelete(Request $request, Filesystem $defaultAdapter): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('delete', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Action non autorisée.');

            return $this->redirectToRoute('app_files_index');
        }

        $files = json_decode((string) $request->request->get('files', '[]'), true);
        $currentPath = $request->request->get('currentPath', '');

        if (!is_array($files) || 0 === count($files)) {
            $this->addFlash('error', 'Aucun fichier sélectionné.');

            return $this->redirectToRoute('app_files_index', ['path' => $currentPath]);
        }

        $deletedCount = 0;
        $errors = [];

        foreach ($files as $file) {
            $file = $this->normalizePath((string) $file);

            if ('' === $file || str_starts_with($file, '.')) {
                continue;
            }

            // Vérifier les permissions, y compris quand l'élément est lui-même un dossier racine
            if (!$this->access->canWriteTree($file)) {
                $errors[] = basename($file) . ' (permissions insuffisantes)';
                continue;
            }

            try {
                if ($defaultAdapter->fileExists($file)) {
                    $defaultAdapter->delete($file);
                    $this->actionLogger->logFileDelete($file);
                    ++$deletedCount;
                } elseif ($defaultAdapter->directoryExists($file)) {
                    $defaultAdapter->deleteDirectory($file);
                    $this->actionLogger->logFolderDelete($file);
                    $this->access->removeRights($file);
                    ++$deletedCount;
                }
            } catch (\Exception) {
                $errors[] = basename($file) . ' (erreur lors de la suppression)';
            }
        }

        if ($deletedCount > 0) {
            $this->addFlash('success', sprintf('%d élément(s) supprimé(s) avec succès.', $deletedCount));
        }

        if (count($errors) > 0) {
            $this->addFlash('error', 'Erreurs: ' . implode(', ', $errors));
        }

        return $this->redirectToRoute('app_files_index', ['path' => $currentPath]);
    }

    /**
     * @throws FilesystemException
     */
    #[Route('/files/bulk-move', name: 'app_files_bulk_move', methods: ['POST', 'GET'])]
    #[IsGranted('ROLE_USER')]
    public function bulkMove(Request $request, Filesystem $defaultAdapter): Response
    {
        // Distinguer la sélection initiale de la soumission du formulaire
        if ($request->isMethod('POST') && $request->request->has('files') && !$request->request->has('move_file')) {
            $files = json_decode((string) $request->request->get('files', '[]'), true);
            $currentPath = $request->request->get('currentPath', '');

            if (!is_array($files) || 0 === count($files)) {
                $this->addFlash('error', 'Aucun fichier sélectionné.');

                return $this->redirectToRoute('app_files_index', ['path' => $currentPath]);
            }

            // Nettoyer puis stocker les fichiers sélectionnés en session
            $request->getSession()->remove('bulk_move_files');
            $request->getSession()->remove('bulk_move_source_path');
            $request->getSession()->set('bulk_move_files', $files);
            $request->getSession()->set('bulk_move_source_path', $currentPath);

            return $this->redirectToRoute('app_files_bulk_move');
        }

        $files = $request->getSession()->get('bulk_move_files', []);
        $sourcePath = $request->getSession()->get('bulk_move_source_path', '');

        if (!is_array($files) || 0 === count($files)) {
            $this->addFlash('error', 'Aucun fichier à déplacer.');

            return $this->redirectToRoute('app_files_index');
        }

        // Construire la liste des chemins à exclure (fichiers/dossiers sélectionnés + leurs dossiers parents)
        $excludePaths = [];
        foreach ($files as $file) {
            // Ajouter le fichier/dossier lui-même
            $excludePaths[] = $file;

            // Ajouter le dossier parent du fichier
            $parentDir = $this->normalizePath(dirname((string) $file));
            if ('' !== $parentDir && !in_array($parentDir, $excludePaths, true)) {
                $excludePaths[] = $parentDir;
            }
        }

        // Construire l'URL d'autocomplétion avec les chemins à exclure
        $form = $this->createForm(MoveFileType::class, null, [
            'suggestions_url' => $this->generateUrl('chemin_autocomplete', [
                'type' => 'file',
                'exclude' => json_encode($excludePaths, JSON_UNESCAPED_SLASHES),
            ]),
        ]);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $destination = $form->get('path')->getData();
            $destination = $this->normalizePath($destination);

            if (!$defaultAdapter->directoryExists($destination)) {
                $this->addFlash('error', 'Le dossier de destination n\'existe pas.');

                return $this->redirectToRoute('app_files_bulk_move');
            }

            $movedCount = 0;
            $errors = [];

            foreach ($files as $file) {
                $file = $this->normalizePath((string) $file);

                if ('' === $file || str_starts_with($file, '.')) {
                    continue;
                }

                // Vérifier qu'on ne déplace pas un dossier dans lui-même ou ses sous-dossiers
                if ($defaultAdapter->directoryExists($file) && str_starts_with($destination . '/', $file . '/')) {
                    $errors[] = basename($file) . ' (impossible de déplacer un dossier dans lui-même)';
                    continue;
                }

                // Vérifier les permissions source, y compris quand l'élément est lui-même un dossier racine
                if (!$this->access->canWriteTree($file)) {
                    $errors[] = basename($file) . ' (permissions source insuffisantes)';
                    continue;
                }

                // Vérifier les permissions destination
                if (!$this->access->canWrite($destination)) {
                    $errors[] = basename($file) . ' (permissions destination insuffisantes)';
                    continue;
                }

                try {
                    $fileName = basename($file);
                    $newPath = $destination . '/' . $fileName;

                    if ($defaultAdapter->fileExists($file)) {
                        // Vérifier si le fichier existe déjà et générer un nouveau nom si nécessaire
                        if ($defaultAdapter->fileExists($newPath)) {
                            $newPath = $this->generateUniqueFilename($defaultAdapter, $destination, $fileName);
                        }
                        $defaultAdapter->move($file, $newPath);
                        $this->actionLogger->logFileMove($file, $newPath);
                        ++$movedCount;
                    } elseif ($defaultAdapter->directoryExists($file)) {
                        // Vérifier si le dossier existe déjà et générer un nouveau nom si nécessaire
                        if ($defaultAdapter->directoryExists($newPath)) {
                            $newPath = $this->generateUniqueFilename($defaultAdapter, $destination, $fileName);
                        }
                        // Pour les dossiers, on doit les copier puis supprimer l'original
                        $this->copyDirectory($defaultAdapter, $file, $newPath);
                        $defaultAdapter->deleteDirectory($file);

                        $this->access->moveRights($file, $newPath);

                        $this->actionLogger->logFolderMove($file, $newPath);
                        ++$movedCount;
                    }
                } catch (\Exception) {
                    $errors[] = basename($file) . ' (erreur lors du déplacement)';
                }
            }

            // Nettoyer la session
            $request->getSession()->remove('bulk_move_files');
            $request->getSession()->remove('bulk_move_source_path');

            if ($movedCount > 0) {
                $this->addFlash('success', sprintf('%d élément(s) déplacé(s) avec succès.', $movedCount));
            }

            if (count($errors) > 0) {
                $this->addFlash('error', 'Erreurs: ' . implode(', ', $errors));
            }

            return $this->redirectToRoute('app_files_index', ['path' => $destination]);
        }

        return $this->render('files/bulk_move.html.twig', [
            'form' => $form->createView(),
            'files' => $files,
            'sourcePath' => $sourcePath,
        ]);
    }

    /**
     * @throws FilesystemException
     */
    private function copyDirectory(Filesystem $filesystem, string $source, string $destination): void
    {
        $files = $filesystem->listContents($source, true);

        foreach ($files as $file) {
            $path = $file['path'];
            $newPath = str_replace($source, $destination, $path);

            if ('file' === $file['type']) {
                $content = $filesystem->read($path);
                $filesystem->write($newPath, $content);
            } else {
                $filesystem->createDirectory($newPath);
            }
        }
    }

    /**
     * Génère un nom de fichier unique en ajoutant un suffixe si nécessaire.
     */
    private function generateUniqueFilename(Filesystem $filesystem, string $directory, string $filename): string
    {
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        $nameWithoutExt = pathinfo($filename, PATHINFO_FILENAME);
        $counter = 1;

        do {
            $newFilename = $nameWithoutExt . '_' . $counter . ('' === $extension ? '' : '.' . $extension);
            $newPath = $directory . '/' . $newFilename;
            ++$counter;
        } while ($filesystem->fileExists($newPath) || $filesystem->directoryExists($newPath));

        return $newPath;
    }
}
