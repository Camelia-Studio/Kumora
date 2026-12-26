<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class AdminUserIndexTest extends WebTestCase
{
    public function testEveryDeleteLinkAsksForConfirmation(): void
    {
        $client = self::createClient();
        // La base SQLite en mémoire disparaît si le noyau redémarre
        $client->disableReboot();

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
        $entityManager->flush();

        $client->loginUser($admin);
        $crawler = $client->request('GET', self::getContainer()->get('router')->generate('app_admin_user_index'));

        self::assertResponseIsSuccessful();

        // Deux utilisateurs, une ligne chacun : le même tableau sert sur ordinateur et sur mobile
        $links = $crawler->filter('a[href*="/admin/users/delete/"]');
        self::assertCount(2, $links);
        $links->each(static function (Crawler $link): void {
            $onclick = (string) $link->attr('onclick');
            self::assertStringContainsString('event.preventDefault()', $onclick);
            self::assertStringContainsString('customConfirm(', $onclick);
        });

        // L'email est injecté en HTML dans la modale : il ne doit apporter ni balise ni guillemet
        $memberLink = $crawler->filter(sprintf('a[href$="/admin/users/delete/%d"]', $member->getId()))->first();
        self::assertStringNotContainsString('<b>', (string) $memberLink->attr('onclick'));
        self::assertStringNotContainsString('o\'neil', (string) $memberLink->attr('onclick'));
    }
}
