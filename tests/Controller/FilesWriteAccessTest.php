<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AccessGroup;
use App\Entity\ParentDirectory;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Un membre ne doit rien pouvoir écrire hors des dossiers où il en a le droit.
 */
final class FilesWriteAccessTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $uploads;

    protected function setUp(): void
    {
        $this->uploads = dirname(__DIR__, 2) . '/var/test-data/uploads';
        $filesystem = new Filesystem();
        $filesystem->remove($this->uploads);
        $filesystem->dumpFile($this->uploads . '/Membre/note.txt', 'note');
        $filesystem->dumpFile($this->uploads . '/Membre/autre.txt', 'autre');
        $filesystem->dumpFile($this->uploads . '/Membre/sous/photo.txt', 'photo');
        $filesystem->dumpFile($this->uploads . '/Prive/secret.txt', 'secret');

        $this->client = self::createClient();
        // La base SQLite en mémoire disparaît si le noyau redémarre
        $this->client->disableReboot();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $group = (new AccessGroup())->setName('Membres')->setPosition(0);
        // Le groupe le plus bas ouvre ses dossiers à tous : il ne doit pas être celui des dossiers testés
        $visitors = (new AccessGroup())->setName('Visiteurs')->setPosition(1);
        $entityManager->persist($group);
        $entityManager->persist($visitors);

        $member = $this->createUser('membre@example.org', $group);
        $other = $this->createUser('autre@example.org', $group);
        $entityManager->persist($member);
        $entityManager->persist($other);
        foreach (['Membre' => $member, 'Prive' => $other] as $name => $owner) {
            $entityManager->persist((new ParentDirectory())
                ->setName($name)
                ->setOwnerRole($group)
                ->setIsPublic(false)
                ->setUserCreated($owner));
        }
        $entityManager->flush();

        $this->client->loginUser($member);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->uploads);
        parent::tearDown();
    }

    public function testUploadKeepsSubdirectories(): void
    {
        $this->upload('Membre', ['simple.txt', 'album/été 2026/image..1.txt']);

        self::assertResponseIsSuccessful();
        self::assertFileExists($this->uploads . '/Membre/simple.txt');
        self::assertFileExists($this->uploads . '/Membre/album/été 2026/image..1.txt');
    }

    #[DataProvider('provideUploadOutsideTheDirectoryIsRefusedCases')]
    public function testUploadOutsideTheDirectoryIsRefused(string $relativePath): void
    {
        $before = $this->snapshot();
        // Le premier fichier est valide : rien ne doit être enregistré pour autant
        $this->upload('Membre', ['valide.txt', $relativePath]);

        self::assertResponseStatusCodeSame(400);
        self::assertSame($before, $this->snapshot());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideUploadOutsideTheDirectoryIsRefusedCases(): iterable
    {
        yield 'dossier voisin' => ['../Prive/intrus.txt'];
        yield 'dossier voisin, antislash' => ['..\\Prive\\intrus.txt'];
        yield 'remontée au milieu' => ['album/../../Prive/intrus.txt'];
        yield 'hors des fichiers' => ['../../intrus.txt'];
        yield 'remontée seule' => ['..'];
        yield 'segment vide' => ['album//intrus.txt'];
        yield 'caractère de contrôle' => ["intrus\n.txt"];
        yield 'vide' => [''];
    }

    #[DataProvider('provideRenameStillWorksCases')]
    public function testRenameStillWorks(string $route, string $path, string $newName, string $expected): void
    {
        $this->rename($route, $path, $newName);

        self::assertResponseRedirects();
        self::assertFileExists($this->uploads . '/' . $expected);
        self::assertFileDoesNotExist($this->uploads . '/' . $path);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function provideRenameStillWorksCases(): iterable
    {
        yield 'fichier' => ['/files/rename', 'Membre/note.txt', 'l\'été.v2.txt', 'Membre/l\'été.v2.txt'];
        yield 'dossier' => ['/files/rename-directory', 'Membre/sous', 'album', 'Membre/album/photo.txt'];
    }

    #[DataProvider('provideInvalidRenameIsRefusedCases')]
    public function testInvalidRenameIsRefused(string $route, string $path, string $newName): void
    {
        $before = $this->snapshot();
        $this->rename($route, $path, $newName);

        self::assertFalse($this->client->getResponse()->isRedirection());
        self::assertSelectorExists('[name="rename[newName]"]');
        self::assertSame($before, $this->snapshot());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideInvalidRenameIsRefusedCases(): iterable
    {
        $targets = ['/files/rename' => 'Membre/note.txt', '/files/rename-directory' => 'Membre/sous'];

        foreach ($targets as $route => $path) {
            yield $route . ' : dossier voisin' => [$route, $path, '../Prive/intrus'];
            yield $route . ' : dossier voisin, antislash' => [$route, $path, '..\\Prive\\intrus'];
            yield $route . ' : fichier existant ailleurs' => [$route, $path, '../Prive/secret.txt'];
            yield $route . ' : sous-dossier' => [$route, $path, 'sous/intrus'];
            yield $route . ' : remontée' => [$route, $path, '..'];
            yield $route . ' : vide' => [$route, $path, ''];
            yield $route . ' : nom déjà pris' => [$route, $path, 'autre.txt'];
        }
    }

    public function testRootDirectoryRenameUpdatesItsAccess(): void
    {
        $this->rename('/files/rename-directory', 'Membre', 'Archives');

        self::assertResponseRedirects();
        self::assertFileExists($this->uploads . '/Archives/note.txt');
        self::assertSame(['Archives', 'Prive'], $this->rootDirectoryNames());
    }

    public function testRootDirectoryCannotTakeAnExistingName(): void
    {
        $before = $this->snapshot();
        $this->rename('/files/rename-directory', 'Membre', 'Prive');

        self::assertFalse($this->client->getResponse()->isRedirection());
        self::assertSame($before, $this->snapshot());
        // Deux dossiers du même nom donneraient à l'un les droits de l'autre
        self::assertSame(['Membre', 'Prive'], $this->rootDirectoryNames());

        $this->client->request('GET', '/files/file-proxy', ['filename' => 'Prive/secret.txt', 'preview' => '1']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testRootDirectoryCannotTakeANameKnownOnlyInDatabase(): void
    {
        (new Filesystem())->remove($this->uploads . '/Prive');
        $this->rename('/files/rename-directory', 'Membre', 'Prive');

        self::assertFalse($this->client->getResponse()->isRedirection());
        self::assertSame(['Membre', 'Prive'], $this->rootDirectoryNames());
    }

    #[DataProvider('provideBackslashDoesNotSkipTheAccessCheckCases')]
    public function testBackslashDoesNotSkipTheAccessCheck(string $method, string $uri): void
    {
        $before = $this->snapshot();
        $this->client->request($method, $uri, 'POST' === $method ? ['_token' => $this->deleteToken()] : []);

        self::assertResponseStatusCodeSame(404);
        self::assertSame($before, $this->snapshot());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideBackslashDoesNotSkipTheAccessCheckCases(): iterable
    {
        yield 'renommage' => ['GET', '/files/rename?path=Prive%5Csecret.txt'];
        yield 'suppression' => ['POST', '/files/file-delete?filename=Prive%5Csecret.txt'];
    }

    #[DataProvider('provideDeleteNeedsAPostWithAValidTokenCases')]
    public function testDeleteNeedsAPostWithAValidToken(string $uri, string $deleted): void
    {
        $before = $this->snapshot();

        $this->client->request('GET', $uri);
        self::assertResponseStatusCodeSame(405);
        self::assertSame($before, $this->snapshot());

        foreach ([[], ['_token' => 'faux']] as $parameters) {
            $this->client->request('POST', $uri, $parameters);
            self::assertResponseRedirects('/files/');
            self::assertSame($before, $this->snapshot());
            self::assertSame(['Membre', 'Prive'], $this->rootDirectoryNames());
        }

        $this->client->request('POST', $uri, ['_token' => $this->deleteToken()]);
        self::assertResponseRedirects();
        self::assertFileDoesNotExist($this->uploads . '/' . $deleted);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideDeleteNeedsAPostWithAValidTokenCases(): iterable
    {
        yield 'fichier' => ['/files/file-delete?filename=Membre/note.txt', 'Membre/note.txt'];
        yield 'sous-dossier' => ['/files/directory-delete?path=Membre/sous', 'Membre/sous'];
        yield 'dossier racine' => ['/files/directory-delete?path=Membre', 'Membre'];
    }

    #[DataProvider('provideDeleteButtonsSendTheirFormCases')]
    public function testDeleteButtonsSendTheirForm(string $viewMode): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->getRepository(User::class)->findOneBy(['email' => 'membre@example.org'])?->setPreferredViewMode($viewMode);
        $entityManager->flush();

        $crawler = $this->client->request('GET', '/files/?path=Membre');
        self::assertSelectorNotExists('a[href*="-delete"]');

        // Trois éléments : une ligne ou deux boutons de carte sur ordinateur, deux boutons de carte sur mobile
        $buttons = $crawler->filter('button[form="deleteForm"][formaction*="-delete"]');
        self::assertCount('list' === $viewMode ? 9 : 12, $buttons);
        foreach ($buttons as $button) {
            self::assertStringStartsWith('event.preventDefault(); confirmSubmit(this, ', $button->getAttribute('onclick'));
        }

        $button = $crawler->filter('button[formaction="/files/file-delete?filename=Membre/note.txt"]')->first();
        $this->client->submit($button->form());
        self::assertResponseRedirects();
        self::assertFileDoesNotExist($this->uploads . '/Membre/note.txt');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideDeleteButtonsSendTheirFormCases(): iterable
    {
        yield 'vue liste' => ['list'];
        yield 'vue grille' => ['grid'];
    }

    public function testBulkDeleteWithoutAValidTokenIsRefused(): void
    {
        $before = $this->snapshot();

        foreach ([[], ['_token' => 'faux']] as $parameters) {
            $this->client->request('POST', '/files/bulk-delete', ['files' => '["Membre/note.txt","Membre"]'] + $parameters);
            self::assertResponseRedirects('/files/');
            self::assertSame($before, $this->snapshot());
            self::assertSame(['Membre', 'Prive'], $this->rootDirectoryNames());
        }
    }

    public function testBulkDeleteSkipsForbiddenItems(): void
    {
        $this->bulkDelete(['Prive', 'Prive/secret.txt', 'Membre/note.txt']);

        self::assertResponseRedirects();
        self::assertFileExists($this->uploads . '/Prive/secret.txt');
        self::assertFileDoesNotExist($this->uploads . '/Membre/note.txt');
        self::assertSame(['Membre', 'Prive'], $this->rootDirectoryNames());
    }

    public function testBulkDeleteRemovesOwnRootDirectory(): void
    {
        $this->bulkDelete(['Membre']);

        self::assertResponseRedirects();
        self::assertDirectoryDoesNotExist($this->uploads . '/Membre');
        self::assertSame(['Prive'], $this->rootDirectoryNames());
    }

    public function testBulkMoveSkipsForbiddenItems(): void
    {
        $this->bulkMove(['Prive', 'Prive/secret.txt', 'Membre/note.txt'], 'Membre/sous');

        self::assertResponseRedirects();
        self::assertFileExists($this->uploads . '/Prive/secret.txt');
        self::assertDirectoryDoesNotExist($this->uploads . '/Membre/sous/Prive');
        self::assertFileDoesNotExist($this->uploads . '/Membre/sous/secret.txt');
        self::assertFileExists($this->uploads . '/Membre/sous/note.txt');
        self::assertSame(['Membre', 'Prive'], $this->rootDirectoryNames());
    }

    public function testBulkMoveToAForbiddenDirectoryIsRefused(): void
    {
        $before = $this->snapshot();
        $this->bulkMove(['Membre/note.txt'], 'Prive');

        self::assertSame($before, $this->snapshot());
    }

    public function testBulkMoveOfOwnRootDirectoryRemovesItsAccess(): void
    {
        $this->createDirectory('', 'Second');
        self::assertSame(['Membre', 'Prive', 'Second'], $this->rootDirectoryNames());

        $this->bulkMove(['Second'], 'Membre');

        self::assertFileExists($this->uploads . '/Membre/Second/.gitkeep');
        self::assertSame(['Membre', 'Prive'], $this->rootDirectoryNames());
    }

    public function testMoveStillWorks(): void
    {
        $this->move('Membre/note.txt', 'Membre/sous');
        self::assertResponseRedirects();
        self::assertFileExists($this->uploads . '/Membre/sous/note.txt');

        // Un dossier de destination inconnu est créé, au nom du membre
        $this->move('Membre/autre.txt', 'Nouveau');
        self::assertResponseRedirects();
        self::assertFileExists($this->uploads . '/Nouveau/autre.txt');
        self::assertSame(['Membre', 'Nouveau', 'Prive'], $this->rootDirectoryNames());
    }

    public function testMoveOfASubdirectoryKeepsTheAccessOfItsRootNamesake(): void
    {
        (new Filesystem())->dumpFile($this->uploads . '/Membre/Prive/leurre.txt', 'leurre');
        $this->move('Membre/Prive', 'Membre/sous');

        self::assertResponseRedirects();
        self::assertFileExists($this->uploads . '/Membre/sous/Prive/leurre.txt');
        self::assertSame(['Membre', 'Prive'], $this->rootDirectoryNames());
    }

    public function testMoveOfASubdirectoryToTheRootGivesItAnAccess(): void
    {
        $this->move('Membre/sous', '');

        self::assertResponseRedirects();
        self::assertFileExists($this->uploads . '/sous/photo.txt');
        self::assertSame(['Membre', 'Prive', 'sous'], $this->rootDirectoryNames());
    }

    public function testMoveOfOwnRootDirectoryRemovesItsAccess(): void
    {
        $this->createDirectory('', 'Second');
        $this->move('Second', 'Membre');

        self::assertResponseRedirects();
        self::assertFileExists($this->uploads . '/Membre/Second/.gitkeep');
        self::assertSame(['Membre', 'Prive'], $this->rootDirectoryNames());
    }

    #[DataProvider('provideMoveToAForbiddenDirectoryIsRefusedCases')]
    public function testMoveToAForbiddenDirectoryIsRefused(string $path, string $destination): void
    {
        $before = $this->snapshot();
        $this->move($path, $destination);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Vous n\'avez pas le droit de déplacer');
        self::assertSame($before, $this->snapshot());
        self::assertSame(['Membre', 'Prive'], $this->rootDirectoryNames());
    }

    #[DataProvider('provideMoveToAForbiddenDirectoryIsRefusedCases')]
    public function testMoveDoesNotClaimADirectoryMissingFromDatabase(string $path, string $destination): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->remove($entityManager->getRepository(ParentDirectory::class)->findOneBy(['name' => 'Prive']));
        $entityManager->flush();
        $before = $this->snapshot();
        $this->move($path, $destination);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($before, $this->snapshot());
        self::assertSame(['Membre'], $this->rootDirectoryNames());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideMoveToAForbiddenDirectoryIsRefusedCases(): iterable
    {
        foreach (['fichier' => 'Membre/note.txt', 'dossier' => 'Membre/sous'] as $type => $path) {
            yield $type => [$path, 'Prive'];
            yield $type . ', chemin relatif' => [$path, './Prive'];
            yield $type . ', antislash' => [$path, '.\\Prive'];
        }
    }

    public function testCreateDirectoryStillWorks(): void
    {
        $this->createDirectory('Membre', 'album');
        self::assertResponseRedirects();
        self::assertFileExists($this->uploads . '/Membre/album/.gitkeep');

        $this->createDirectory('Membre/sous', 'album');
        self::assertResponseRedirects();
        self::assertFileExists($this->uploads . '/Membre/sous/album/.gitkeep');
    }

    #[DataProvider('provideCreateDirectoryInAForbiddenDirectoryIsRefusedCases')]
    public function testCreateDirectoryInAForbiddenDirectoryIsRefused(string $base): void
    {
        $this->client->request('GET', '/files/create-directory?base=' . rawurlencode($base));

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideCreateDirectoryInAForbiddenDirectoryIsRefusedCases(): iterable
    {
        yield 'dossier racine' => ['Prive'];
        yield 'sous-dossier' => ['Prive/sous'];
        yield 'dossier inconnu' => ['Inconnu'];
    }

    #[DataProvider('provideInvalidDirectoryNameIsRefusedCases')]
    public function testInvalidDirectoryNameIsRefused(string $base, string $name): void
    {
        $before = $this->snapshot();
        $this->createDirectory($base, $name);

        self::assertFalse($this->client->getResponse()->isRedirection());
        self::assertSelectorExists('[name="create_directory[name]"]');
        self::assertSame($before, $this->snapshot());
        self::assertSame(['Membre', 'Prive'], $this->rootDirectoryNames());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideInvalidDirectoryNameIsRefusedCases(): iterable
    {
        yield 'dossier voisin, antislash' => ['Membre', '..\\Prive\\intrus'];
        yield 'dossier voisin' => ['Membre', '../Prive/intrus'];
        yield 'depuis la racine' => ['', 'Prive\\intrus'];
        yield 'remontée' => ['Membre', '..'];
        yield 'vide' => ['Membre', ''];
    }

    public function testRootDirectoryCannotBeCreatedWithANameKnownOnlyInDatabase(): void
    {
        (new Filesystem())->remove($this->uploads . '/Prive');
        $this->createDirectory('', 'Prive');

        self::assertDirectoryDoesNotExist($this->uploads . '/Prive');
        self::assertSame(['Membre', 'Prive'], $this->rootDirectoryNames());
    }

    /**
     * @param list<string> $files
     */
    private function bulkDelete(array $files): void
    {
        $this->client->request('POST', '/files/bulk-delete', [
            'files' => json_encode($files),
            'currentPath' => '',
            '_token' => $this->deleteToken(),
        ]);
    }

    private function deleteToken(): string
    {
        return (string) $this->client->request('GET', '/files/')->filter('#deleteForm [name="_token"]')->attr('value');
    }

    /**
     * @param list<string> $files
     */
    private function bulkMove(array $files, string $destination): void
    {
        $this->client->request('POST', '/files/bulk-move', ['files' => json_encode($files), 'currentPath' => '']);
        $crawler = $this->client->request('GET', '/files/bulk-move');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="move_file"]')->form(['move_file[path]' => $destination]));
    }

    private function move(string $path, string $destination): void
    {
        $crawler = $this->client->request('GET', '/files/move?path=' . rawurlencode($path));
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name^="move"]');
        $this->client->submit($form->form([$form->attr('name') . '[path]' => $destination]));
    }

    private function createDirectory(string $base, string $name): void
    {
        $this->client->request('GET', '/files/create-directory?base=' . rawurlencode($base));
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Créer', ['create_directory[name]' => $name]);
    }

    private function createUser(string $email, AccessGroup $group): User
    {
        return (new User())
            ->setEmail($email)
            ->setFullname($email)
            ->setPassword('unused')
            ->setRoles(['ROLE_USER'])
            ->setAccessGroup($group)
        ;
    }

    /**
     * @param list<string> $relativePaths
     */
    private function upload(string $directory, array $relativePaths): void
    {
        $files = [];
        foreach ($relativePaths as $relativePath) {
            $temporary = (string) tempnam(sys_get_temp_dir(), 'kumora');
            file_put_contents($temporary, 'envoi');
            $files[] = new UploadedFile($temporary, 'envoi.txt', 'text/plain', null, true);
        }

        $this->client->request(
            'POST',
            '/files/upload-ajax?path=' . rawurlencode($directory),
            ['upload' => ['paths' => $relativePaths]],
            ['upload' => ['files' => $files]],
        );

        foreach ($files as $file) {
            @unlink($file->getPathname());
        }
    }

    private function rename(string $route, string $path, string $newName): void
    {
        $this->client->request('GET', $route . '?path=' . rawurlencode($path));
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Renommer', ['rename[newName]' => $newName]);
    }

    /**
     * @return array<string, string>
     */
    private function snapshot(): array
    {
        $contents = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname($this->uploads), \FilesystemIterator::SKIP_DOTS));
        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            $contents[$file->getPathname()] = (string) file_get_contents($file->getPathname());
        }
        ksort($contents);

        return $contents;
    }

    /**
     * @return list<string|null>
     */
    private function rootDirectoryNames(): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $names = array_map(
            static fn (ParentDirectory $directory): ?string => $directory->getName(),
            $entityManager->getRepository(ParentDirectory::class)->findAll(),
        );
        sort($names);

        return $names;
    }
}
