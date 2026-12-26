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
    public function testBackslashDoesNotSkipTheAccessCheck(string $uri): void
    {
        $before = $this->snapshot();
        $this->client->request('GET', $uri);

        self::assertResponseStatusCodeSame(404);
        self::assertSame($before, $this->snapshot());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideBackslashDoesNotSkipTheAccessCheckCases(): iterable
    {
        yield 'renommage' => ['/files/rename?path=Prive%5Csecret.txt'];
        yield 'suppression' => ['/files/file-delete?filename=Prive%5Csecret.txt'];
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
