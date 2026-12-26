<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AccessGroup;
use App\Entity\ParentDirectory;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;

/**
 * « Voir » et « Copier le lien » reçoivent le nom et l'adresse du fichier dans du JavaScript.
 */
final class FilePreviewLinksTest extends WebTestCase
{
    private string $uploads;

    protected function setUp(): void
    {
        $this->uploads = dirname(__DIR__, 2) . '/var/test-data/uploads';
        (new Filesystem())->remove($this->uploads);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->uploads);
        parent::tearDown();
    }

    #[DataProvider('provideNameIsPassedUnchangedToJavaScriptCases')]
    public function testNameIsPassedUnchangedToJavaScript(string $name, string $viewMode): void
    {
        (new Filesystem())->dumpFile($this->uploads . '/Membre/' . $name, 'contenu');

        $client = self::createClient();
        // La base SQLite en mémoire disparaît si le noyau redémarre
        $client->disableReboot();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $group = (new AccessGroup())->setName('Membres')->setPosition(0);
        $member = (new User())
            ->setEmail('membre@example.org')
            ->setFullname('Membre')
            ->setPassword('unused')
            ->setRoles(['ROLE_USER'])
            ->setAccessGroup($group)
        ;
        $member->setPreferredViewMode($viewMode);
        $directory = (new ParentDirectory())->setName('Membre')->setOwnerRole($group)->setIsPublic(false)->setUserCreated($member);
        foreach ([$group, $member, $directory] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();

        $client->loginUser($member);
        $crawler = $client->request('GET', '/files/?path=Membre');
        self::assertResponseIsSuccessful();

        $router = self::getContainer()->get('router');
        $previewUrl = 'http://localhost' . $router->generate('app_files_proxy', ['filename' => 'Membre/' . $name, 'preview' => true]);
        $downloadUrl = 'http://localhost' . $router->generate('app_files_proxy', ['filename' => 'Membre/' . $name, 'preview' => false]);

        // Une carte mobile (trois boutons « Voir »), plus la ligne de la liste (deux) ou la carte de la grille (trois)
        $previews = $this->onclicks($crawler, 'openPreviewModal(');
        self::assertCount('list' === $viewMode ? 5 : 6, $previews);
        foreach ($previews as $onclick) {
            self::assertSame([$name, $previewUrl, $downloadUrl], $this->stringArguments($onclick));
        }

        $copies = $this->onclicks($crawler, 'navigator.clipboard.writeText(');
        self::assertCount('list' === $viewMode ? 3 : 4, $copies);
        foreach ($copies as $onclick) {
            self::assertSame($previewUrl, $this->stringArguments($onclick)[0]);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideNameIsPassedUnchangedToJavaScriptCases(): iterable
    {
        foreach (['list', 'grid'] as $viewMode) {
            yield $viewMode . ', apostrophe' => ['l\'affiche.png', $viewMode];
            yield $viewMode . ', guillemets' => ['le "grand" été.png', $viewMode];
            yield $viewMode . ', code JavaScript' => ['\'+alert(1)+\'<b>.png', $viewMode];
        }
    }

    /**
     * @return list<string>
     */
    private function onclicks(Crawler $crawler, string $call): array
    {
        return array_values(array_filter(
            $crawler->filter('[onclick]')->each(static fn (Crawler $node): string => (string) $node->attr('onclick')),
            static fn (string $onclick): bool => str_starts_with($onclick, $call),
        ));
    }

    /**
     * Textes entre apostrophes, tels que le navigateur les lirait.
     *
     * @return list<string>
     */
    private function stringArguments(string $javascript): array
    {
        preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/u", $javascript, $matches);

        return array_map(
            static fn (string $literal): string => (string) json_decode('"' . $literal . '"', true, 2, JSON_THROW_ON_ERROR),
            $matches[1],
        );
    }
}
