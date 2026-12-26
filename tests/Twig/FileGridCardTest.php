<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use App\Entity\AccessGroup;
use App\Entity\ParentDirectory;
use App\Entity\ParentDirectoryPermission;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

final class FileGridCardTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

    private User $owner;
    private User $reader;
    private ParentDirectory $directory;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $board = (new AccessGroup())->setName('Conseil')->setPosition(1);
        $members = (new AccessGroup())->setName('Membre')->setPosition(50);
        $visitors = (new AccessGroup())->setName('Visiteur')->setPosition(100);
        $this->owner = $this->createUser('owner@example.org', $board);
        $this->reader = $this->createUser('reader@example.org', $members);
        $this->directory = (new ParentDirectory())
            ->setName('docs')
            ->setIsPublic(true)
            ->setOwnerRole($board)
            ->setUserCreated($this->owner)
            ->addParentDirectoryPermission((new ParentDirectoryPermission())->setRole($members)->setRead(true)->setWrite(false))
        ;

        foreach ([$board, $members, $visitors, $this->owner, $this->reader, $this->directory] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('provideActionsMatchTheListViewCases')]
    public function testActionsMatchTheListView(string $user, string $type, bool $atRoot, array $expected): void
    {
        $user = 'owner' === $user ? $this->owner : $this->reader;
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        $path = $atRoot ? 'docs' : 'docs/element';
        $crawler = $this->renderTwigComponent('FileGridCard', [
            'file' => [
                'type' => $type,
                'path' => $path,
                'relativePath' => $path,
                'last_modified' => time(),
                'size' => 10,
                'url' => '/download',
                'previewUrl' => '/preview',
            ],
            'parentDirectory' => $this->directory,
            'selectedFiles' => [],
            'search' => '',
            'atRoot' => $atRoot,
        ])->crawler();

        $desktop = $crawler->filter('.bo-file-overlay > [title]')->each(static fn (Crawler $node): string => (string) $node->attr('title'));
        $mobile = $crawler->filter('.bo-file-actions > button, .bo-file-actions > a')->each(static fn (Crawler $node): string => trim($node->text()));

        self::assertSame($expected, $desktop);
        self::assertSame(str_replace('Modifier les permissions', 'Permissions', $expected), $mobile);
    }

    /**
     * @return iterable<string, array{string, string, bool, list<string>}>
     */
    public static function provideActionsMatchTheListViewCases(): iterable
    {
        yield 'fichier, écriture' => ['owner', 'file', false, ['Voir', 'Copier le lien', 'Télécharger', 'Renommer', 'Déplacer', 'Supprimer']];
        yield 'fichier, lecture seule' => ['reader', 'file', false, ['Voir', 'Copier le lien', 'Télécharger']];
        yield 'dossier racine, écriture' => ['owner', 'dir', true, ['Modifier les permissions', 'Renommer', 'Déplacer', 'Supprimer']];
        yield 'sous-dossier, écriture' => ['owner', 'dir', false, ['Renommer', 'Déplacer', 'Supprimer']];
        yield 'dossier racine, lecture seule' => ['reader', 'dir', true, []];
    }

    public function testBackslashInTheNameIsEscapedForJavaScript(): void
    {
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($this->owner, 'main', $this->owner->getRoles()));

        $crawler = $this->renderTwigComponent('FileGridCard', [
            'file' => [
                'type' => 'file',
                'path' => 'docs/a\\b.png',
                'relativePath' => 'a\\b.png',
                'last_modified' => time(),
                'size' => 10,
                'url' => '/download',
                'previewUrl' => '/preview',
            ],
            'parentDirectory' => $this->directory,
            'selectedFiles' => [],
            'search' => '',
        ])->crawler();

        self::assertStringStartsWith('openPreviewModal(\'a\\\\b.png\', ', (string) $crawler->filter('.bo-file-preview')->attr('onclick'));
    }

    private function createUser(string $email, AccessGroup $accessGroup): User
    {
        return (new User())
            ->setEmail($email)
            ->setFullname($email)
            ->setPassword('unused')
            ->setRoles(['ROLE_USER'])
            ->setAccessGroup($accessGroup)
        ;
    }
}
