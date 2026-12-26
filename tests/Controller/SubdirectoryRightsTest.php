<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AccessGroup;
use App\Entity\ParentDirectory;
use App\Entity\ParentDirectoryPermission;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Un sous-dossier peut avoir ses propres droits, plus stricts ou plus ouverts que ceux de son parent.
 *
 * « Docs » est ouvert aux invités, sauf « Docs/prive ». « Ferme » leur est fermé, sauf « Ferme/a/ouvert ».
 */
final class SubdirectoryRightsTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $uploads;
    private User $owner;
    private User $guest;

    protected function setUp(): void
    {
        $this->uploads = dirname(__DIR__, 2) . '/var/test-data/uploads';
        $filesystem = new Filesystem();
        $filesystem->remove($this->uploads);
        foreach ([
            'Docs/note.txt', 'Docs/prive/secret.txt', 'Docs/prive/fond/abysse.txt', 'Docs/prive_bis/bis.txt',
            'Ferme/cache.txt', 'Ferme/a/cache2.txt', 'Ferme/a/ouvert/lu.txt', 'Ferme/b/cache3.txt',
        ] as $file) {
            $filesystem->dumpFile($this->uploads . '/' . $file, '0123456789');
        }

        $this->client = self::createClient();
        // La base SQLite en mémoire disparaît si le noyau redémarre
        $this->client->disableReboot();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $members = (new AccessGroup())->setName('Membres')->setPosition(1);
        $guests = (new AccessGroup())->setName('Invités')->setPosition(2);
        $visitors = (new AccessGroup())->setName('Visiteurs')->setPosition(3);
        $this->owner = $this->createUser('proprietaire@example.org', $members);
        $this->guest = $this->createUser('invite@example.org', $guests);
        foreach ([$members, $guests, $visitors, $this->owner, $this->guest] as $entity) {
            $entityManager->persist($entity);
        }
        foreach (['Docs' => true, 'Docs/prive' => false, 'Ferme' => false, 'Ferme/a/ouvert' => true] as $path => $open) {
            $directory = (new ParentDirectory())->setName($path)->setOwnerRole($members)->setIsPublic($open)->setUserCreated($this->owner);
            if ($open) {
                $directory->addParentDirectoryPermission((new ParentDirectoryPermission())->setRole($guests)->setRead(true)->setWrite('Docs' === $path));
            }
            $entityManager->persist($directory);
        }
        $entityManager->flush();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->uploads);
        parent::tearDown();
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('provideListingFollowsTheClosestRightsCases')]
    public function testListingFollowsTheClosestRights(string $path, string $search, array $expected): void
    {
        $this->client->loginUser($this->guest);

        self::assertSame($expected, $this->listing($path, $search));
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function provideListingFollowsTheClosestRightsCases(): iterable
    {
        yield 'racine' => ['', '', ['Docs', 'Ferme']];
        yield 'dossier ouvert' => ['Docs', '', ['Docs/note.txt', 'Docs/prive_bis']];
        yield 'dossier fermé à traverser' => ['Ferme', '', ['Ferme/a']];
        yield 'niveau intermédiaire' => ['Ferme/a', '', ['Ferme/a/ouvert']];
        yield 'sous-dossier ouvert' => ['Ferme/a/ouvert', '', ['Ferme/a/ouvert/lu.txt']];
        // Un dossier interdit ramène à la racine
        yield 'sous-dossier fermé' => ['Docs/prive', '', ['Docs', 'Ferme']];
        yield 'contenu du sous-dossier fermé' => ['Docs/prive/fond', '', ['Docs', 'Ferme']];
        yield 'sous-dossier fermé, slashs en trop' => ['Docs///prive', '', ['Docs', 'Ferme']];
        yield 'sous-dossier fermé, antislash' => ['Docs\\prive', '', ['Docs', 'Ferme']];
        yield 'dossier frère non ouvert' => ['Ferme/b', '', ['Docs', 'Ferme']];
        yield 'recherche' => ['', '.txt', ['Docs/note.txt', 'Docs/prive_bis/bis.txt', 'Ferme/a/ouvert/lu.txt']];
    }

    public function testOwnerSeesEverything(): void
    {
        $this->client->loginUser($this->owner);

        self::assertSame(['Docs/note.txt', 'Docs/prive', 'Docs/prive_bis'], $this->listing('Docs'));
        self::assertSame(['Docs/prive/fond', 'Docs/prive/secret.txt'], $this->listing('Docs/prive'));
    }

    #[DataProvider('provideReadFollowsTheClosestRightsCases')]
    public function testReadFollowsTheClosestRights(string $file, int $status): void
    {
        $this->client->loginUser($this->guest);
        $this->client->request('GET', '/files/file-proxy', ['filename' => $file, 'preview' => '1']);

        self::assertResponseStatusCodeSame($status);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideReadFollowsTheClosestRightsCases(): iterable
    {
        yield 'dossier ouvert' => ['Docs/note.txt', 200];
        yield 'sous-dossier fermé' => ['Docs/prive/secret.txt', 404];
        yield 'contenu du sous-dossier fermé' => ['Docs/prive/fond/abysse.txt', 404];
        yield 'nom proche du sous-dossier fermé' => ['Docs/prive_bis/bis.txt', 200];
        yield 'sous-dossier ouvert' => ['Ferme/a/ouvert/lu.txt', 200];
        yield 'dossier traversé' => ['Ferme/a/cache2.txt', 404];
    }

    public function testSizeOnlyCountsReadableFiles(): void
    {
        $this->client->loginUser($this->guest);

        foreach (['Docs' => 20, 'Ferme' => 10] as $path => $size) {
            $this->client->request('GET', '/files/calculate-size', ['path' => $path]);
            self::assertResponseIsSuccessful();
            self::assertSame($size, json_decode((string) $this->client->getResponse()->getContent(), true)['size']);
        }

        $this->client->request('GET', '/files/calculate-size', ['path' => 'Docs/prive']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testSuggestionsOnlyShowWritableDirectories(): void
    {
        $this->client->loginUser($this->guest);
        $this->client->request('GET', '/autocomplete/path/file');

        $paths = json_decode((string) $this->client->getResponse()->getContent(), true);
        sort($paths);
        self::assertSame(['/Docs', '/Docs/prive_bis'], $paths);
    }

    public function testNothingIsWrittenInAClosedSubdirectory(): void
    {
        $this->client->loginUser($this->guest);
        $before = $this->files();

        $temporary = (string) tempnam(sys_get_temp_dir(), 'kumora');
        $this->client->request(
            'POST',
            '/files/upload-ajax?path=Docs',
            ['upload' => ['paths' => ['prive/intrus.txt']]],
            ['upload' => ['files' => [new UploadedFile($temporary, 'intrus.txt', 'text/plain', null, true)]]],
        );
        self::assertResponseStatusCodeSame(403);
        @unlink($temporary);

        $token = $this->token();
        foreach (['/files/file-delete?filename=Docs/prive/secret.txt', '/files/directory-delete?path=Docs/prive'] as $uri) {
            $this->client->request('POST', $uri, ['_token' => $token]);
            self::assertResponseStatusCodeSame(404);
        }
        foreach (['/files/rename?path=Docs/prive/secret.txt', '/files/rename-directory?path=Docs/prive', '/files/move?path=Docs/prive', '/files/create-directory?base=Docs/prive'] as $uri) {
            $this->client->request('GET', $uri);
            self::assertResponseStatusCodeSame(404);
        }

        $crawler = $this->client->request('GET', '/files/move?path=Docs/note.txt');
        $this->client->submit($crawler->filter('form[name="move_file"]')->form(['move_file[path]' => 'Docs/prive']));
        self::assertResponseStatusCodeSame(422);

        self::assertSame($before, $this->files());
    }

    public function testParentOfAClosedSubdirectoryCannotBeDeletedRenamedOrMoved(): void
    {
        $this->client->loginUser($this->guest);
        $before = $this->files();

        $this->client->request('POST', '/files/directory-delete?path=Docs', ['_token' => $this->token()]);
        self::assertResponseRedirects();
        foreach (['/files/rename-directory?path=Docs', '/files/move?path=Docs'] as $uri) {
            $this->client->request('GET', $uri);
            self::assertResponseRedirects();
        }
        $this->client->request('POST', '/files/bulk-delete', ['files' => '["Docs","Docs/prive"]', '_token' => $this->token()]);
        self::assertResponseRedirects();

        self::assertSame($before, $this->files());
        self::assertSame(['Docs', 'Docs/prive', 'Ferme', 'Ferme/a/ouvert'], $this->directoriesWithRights());
    }

    public function testRightsFollowARenamedDirectory(): void
    {
        $this->client->loginUser($this->owner);
        $this->client->request('GET', '/files/rename-directory?path=Docs');
        $this->client->submitForm('Renommer', ['rename[newName]' => 'Archives']);

        self::assertResponseRedirects();
        self::assertSame(['Archives', 'Archives/prive', 'Ferme', 'Ferme/a/ouvert'], $this->directoriesWithRights());
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('provideRightsFollowAMovedDirectoryCases')]
    public function testRightsFollowAMovedDirectory(string $path, string $destination, array $expected): void
    {
        $this->client->loginUser($this->owner);
        $crawler = $this->client->request('GET', '/files/move?path=' . $path);
        $this->client->submit($crawler->filter('form[name="move"]')->form(['move[path]' => $destination]));

        self::assertResponseRedirects();
        self::assertSame($expected, $this->directoriesWithRights());
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function provideRightsFollowAMovedDirectoryCases(): iterable
    {
        yield 'vers un autre dossier' => ['Docs/prive', 'Ferme', ['Docs', 'Ferme', 'Ferme/a/ouvert', 'Ferme/prive']];
        yield 'à la racine' => ['Docs/prive', '', ['Docs', 'Ferme', 'Ferme/a/ouvert', 'prive']];
        yield 'dossier racine, avec son contenu' => ['Docs', 'Ferme', ['Ferme', 'Ferme/Docs/prive', 'Ferme/a/ouvert']];
    }

    public function testClosedSubdirectoryStaysClosedAtTheRoot(): void
    {
        $this->client->loginUser($this->owner);
        $crawler = $this->client->request('GET', '/files/move?path=Docs/prive');
        $this->client->submit($crawler->filter('form[name="move"]')->form(['move[path]' => '']));

        $this->client->loginUser($this->guest);
        $this->client->request('GET', '/files/file-proxy', ['filename' => 'prive/secret.txt', 'preview' => '1']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testRightsAreRemovedWithTheirDirectory(): void
    {
        $this->client->loginUser($this->owner);
        $token = $this->token();

        $this->client->request('POST', '/files/directory-delete?path=Ferme/a', ['_token' => $token]);
        self::assertSame(['Docs', 'Docs/prive', 'Ferme'], $this->directoriesWithRights());

        $this->client->request('POST', '/files/bulk-delete', ['files' => '["Docs"]', '_token' => $token]);
        self::assertSame(['Ferme'], $this->directoriesWithRights());
    }

    public function testSubdirectoryGetsItsOwnRightsThenInheritsAgain(): void
    {
        $this->client->loginUser($this->owner);
        $uri = '/files/file-edit-permission?path=Docs/prive_bis';

        $this->client->request('GET', $uri);
        self::assertSelectorTextContains('main', 'suit les permissions de « Docs »');
        self::assertSelectorNotExists('#resetPermissionForm');
        // Ouvrir la page ne change rien
        self::assertNotContains('Docs/prive_bis', $this->directoriesWithRights());

        $this->client->submitForm('Enregistrer', ['file_permission[typeDossier]' => 'private']);
        self::assertResponseRedirects('/files/?path=Docs');
        self::assertContains('Docs/prive_bis', $this->directoriesWithRights());
        self::assertFalse($this->guestCanRead('Docs/prive_bis/bis.txt'));
        self::assertTrue($this->guestCanRead('Docs/note.txt'));

        $this->client->loginUser($this->owner);
        $crawler = $this->client->request('GET', $uri);
        $this->client->request('POST', '/files/reset-permission?path=Docs/prive_bis', ['_token' => 'faux']);
        self::assertContains('Docs/prive_bis', $this->directoriesWithRights());

        $this->client->submit($crawler->filter('#resetPermissionForm')->form());
        self::assertResponseRedirects('/files/?path=Docs');
        self::assertNotContains('Docs/prive_bis', $this->directoriesWithRights());
        self::assertTrue($this->guestCanRead('Docs/prive_bis/bis.txt'));
    }

    public function testRootDirectoryKeepsItsRights(): void
    {
        $this->client->loginUser($this->owner);
        $crawler = $this->client->request('GET', '/files/file-edit-permission?path=Docs/prive');
        $token = (string) $crawler->filter('#resetPermissionForm [name="_token"]')->attr('value');

        $this->client->request('POST', '/files/reset-permission?path=Docs', ['_token' => $token]);
        self::assertContains('Docs', $this->directoriesWithRights());
    }

    public function testGuestCannotEditRights(): void
    {
        $this->client->loginUser($this->guest);

        foreach (['Docs', 'Docs/prive', 'Docs/prive_bis', 'Ferme/a/ouvert'] as $path) {
            $this->client->request('GET', '/files/file-edit-permission', ['path' => $path]);
            self::assertResponseRedirects('/files/');
        }
    }

    /**
     * Chemins affichés, lus sur les cases à cocher des cartes mobiles.
     *
     * @return list<string>
     */
    private function listing(string $path, string $search = ''): array
    {
        $crawler = $this->client->request('GET', '/files/', ['path' => $path, 'search' => $search]);
        self::assertResponseIsSuccessful();

        $paths = $crawler->filter('.bo-mobile-only .bo-file-check')->each(
            static fn (Crawler $node): string => (string) $node->attr('data-live-file-path-param'),
        );
        sort($paths);

        return $paths;
    }

    private function guestCanRead(string $file): bool
    {
        $this->client->loginUser($this->guest);
        $this->client->request('GET', '/files/file-proxy', ['filename' => $file, 'preview' => '1']);

        return 200 === $this->client->getResponse()->getStatusCode();
    }

    private function token(): string
    {
        return (string) $this->client->request('GET', '/files/')->filter('#deleteForm [name="_token"]')->attr('value');
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        $files = [];
        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->uploads, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = $file->getPathname();
        }
        sort($files);

        return $files;
    }

    /**
     * @return list<string>
     */
    private function directoriesWithRights(): array
    {
        $names = array_map(
            static fn (ParentDirectory $directory): string => (string) $directory->getName(),
            self::getContainer()->get(EntityManagerInterface::class)->getRepository(ParentDirectory::class)->findAll(),
        );
        sort($names);

        return $names;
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
}
