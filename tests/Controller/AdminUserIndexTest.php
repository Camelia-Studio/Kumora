<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AccessGroup;
use App\Entity\ParentDirectory;
use App\Entity\ResetPasswordRequest;
use App\Entity\User;
use App\Entity\UserAction;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Suppressions depuis l'administration : utilisateurs et groupes d'accès.
 */
final class AdminUserIndexTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // La base SQLite en mémoire disparaît si le noyau redémarre
        $this->client->disableReboot();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $admin = (new User())
            ->setEmail('admin@example.org')
            ->setFullname('Admin')
            ->setPassword('unused')
            ->setRoles(['ROLE_ADMIN'])
        ;
        $member = (new User())
            ->setEmail('o\'neil<b>@example.org')
            ->setFullname('Membre')
            ->setPassword('unused')
            ->setRoles(['ROLE_USER'])
        ;
        $entityManager->persist($admin);
        $entityManager->persist($member);
        $entityManager->persist((new AccessGroup())->setName('Conseil')->setPosition(1));
        $entityManager->persist((new AccessGroup())->setName('L\'équipe<b>')->setPosition(2));
        $entityManager->flush();

        $this->client->loginUser($admin);
    }

    /**
     * @param class-string $entity
     */
    #[DataProvider('provideDeleteCases')]
    public function testEveryDeleteButtonAsksForConfirmation(string $index, string $deletePath, string $entity): void
    {
        $crawler = $this->client->request('GET', $index);
        self::assertResponseIsSuccessful();

        // Deux éléments, une ligne chacun : le même tableau sert sur ordinateur et sur mobile
        $buttons = $crawler->filter('button[form="deleteForm"]');
        self::assertCount(2, $buttons);
        foreach ($buttons as $button) {
            self::assertStringStartsWith('event.preventDefault(); confirmSubmit(this, ', $button->getAttribute('onclick'));
        }

        // Le nom est injecté en HTML dans la modale : il ne doit apporter ni balise ni guillemet
        $onclick = (string) $crawler->filter(sprintf('button[formaction="%s2"]', $deletePath))->attr('onclick');
        self::assertStringNotContainsString('<b>', $onclick);
        self::assertDoesNotMatchRegularExpression('/o\'neil|L\'équipe/', $onclick);
    }

    /**
     * @param class-string $entity
     */
    #[DataProvider('provideDeleteCases')]
    public function testDeleteNeedsAPostWithAValidToken(string $index, string $deletePath, string $entity): void
    {
        $repository = self::getContainer()->get(EntityManagerInterface::class)->getRepository($entity);

        $this->client->request('GET', $deletePath . '2');
        self::assertResponseStatusCodeSame(405);
        self::assertSame(2, $repository->count());

        foreach ([[], ['_token' => 'faux']] as $parameters) {
            $this->client->request('POST', $deletePath . '2', $parameters);
            self::assertResponseRedirects($index);
            self::assertSame(2, $repository->count());
        }

        $crawler = $this->client->request('GET', $index);
        $this->client->submit($crawler->filter(sprintf('button[formaction="%s2"]', $deletePath))->form());
        self::assertResponseRedirects($index);
        self::assertSame(1, $repository->count());
    }

    public function testDeletedUserLeavesNoReferenceBehind(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        // SQLite ne vérifie les clés étrangères que sur demande, contrairement à MySQL
        $entityManager->getConnection()->executeStatement('PRAGMA foreign_keys = ON');

        $admin = $entityManager->find(User::class, 1);
        $member = $entityManager->find(User::class, 2);
        foreach (['Admin' => $admin, 'Membre' => $member] as $name => $user) {
            $entityManager->persist((new ParentDirectory())->setName($name)->setIsPublic(false)->setUserCreated($user));
            $entityManager->persist((new UserAction())->setUser($user)->setActionType(UserAction::ACTION_FOLDER_CREATE)->setDescription($name));
            $entityManager->persist(new ResetPasswordRequest($user, new \DateTimeImmutable('+1 hour'), $name, 'unused'));
        }
        $entityManager->flush();

        $crawler = $this->client->request('GET', '/admin/users');
        $this->client->submit($crawler->filter('button[formaction="/admin/users/delete/2"]')->form());
        self::assertResponseRedirects('/admin/users');

        $entityManager->clear();
        self::assertNull($entityManager->find(User::class, 2));

        // Le dossier privé reste, sans s'ouvrir à l'administrateur
        $admin = $entityManager->find(User::class, 1);
        $token = new UsernamePasswordToken($admin, 'main', $admin->getRoles());
        $decisionManager = self::getContainer()->get('security.access.decision_manager');
        foreach (['Admin' => $admin, 'Membre' => null] as $name => $creator) {
            $directory = $entityManager->getRepository(ParentDirectory::class)->findOneBy(['name' => $name]);
            self::assertInstanceOf(ParentDirectory::class, $directory);
            self::assertSame($creator, $directory->getUserCreated());
            self::assertSame(null !== $creator, $decisionManager->decide($token, ['file_read'], $directory));
        }

        $actions = $entityManager->getRepository(UserAction::class);
        self::assertSame(2, $actions->count());
        self::assertSame(1, $actions->count(['user' => null]));

        $requests = $entityManager->getRepository(ResetPasswordRequest::class)->findAll();
        self::assertCount(1, $requests);
        self::assertSame(1, $requests[0]->getUser()->getId());

        $this->client->request('GET', '/admin/');
        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{string, string, class-string}>
     */
    public static function provideDeleteCases(): iterable
    {
        yield 'utilisateur' => ['/admin/users', '/admin/users/delete/', User::class];
        yield 'groupe d\'accès' => ['/admin/access-group', '/admin/access-group/', AccessGroup::class];
    }
}
