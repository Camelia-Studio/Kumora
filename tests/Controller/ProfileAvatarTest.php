<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ProfileAvatarTest extends WebTestCase
{
    private const FILENAME = 'phpunit-avatar.png';

    protected function tearDown(): void
    {
        @unlink(self::avatarPath());
        parent::tearDown();
    }

    public function testAvatarIsServedToItsOwner(): void
    {
        $client = $this->createClientWithAvatar();
        @mkdir(dirname(self::avatarPath()), recursive: true);
        copy(dirname(__DIR__, 2) . '/assets/images/logo.png', self::avatarPath());

        $crawler = $client->request('GET', '/profile');
        self::assertResponseIsSuccessful();
        $source = $crawler->filter('img.bo-profile-avatar')->attr('src');
        self::assertSame('/profile/avatar?v=' . self::FILENAME, $source);

        $client->request('GET', $source);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
    }

    public function testMissingFileIsNotFound(): void
    {
        $client = $this->createClientWithAvatar();
        $client->request('GET', '/profile/avatar');

        self::assertResponseStatusCodeSame(404);
    }

    private static function avatarPath(): string
    {
        return dirname(__DIR__, 2) . '/var/test-data/avatars/' . self::FILENAME;
    }

    private function createClientWithAvatar(): KernelBrowser
    {
        $client = self::createClient();
        // La base SQLite en mémoire disparaît si le noyau redémarre
        $client->disableReboot();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $user = (new User())
            ->setEmail('membre@example.org')
            ->setFullname('Membre')
            ->setPassword('unused')
            ->setRoles(['ROLE_USER'])
        ;
        $user->setAvatarFilename(self::FILENAME);
        $entityManager->persist($user);
        $entityManager->flush();
        $client->loginUser($user);

        return $client;
    }
}
