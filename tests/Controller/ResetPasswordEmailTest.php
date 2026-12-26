<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class ResetPasswordEmailTest extends WebTestCase
{
    public function testEmailIsSentFromTheConfiguredAddress(): void
    {
        $client = self::createClient();
        // La base SQLite en mémoire disparaît si le noyau redémarre
        $client->disableReboot();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());
        $entityManager->persist(
            (new User())
                ->setEmail('membre@example.org')
                ->setFullname('Membre')
                ->setPassword('unused')
                ->setRoles(['ROLE_USER'])
        );
        $entityManager->flush();

        $client->request('GET', '/reset-password');
        $client->submitForm('Envoyer', ['reset_password_request_form[email]' => 'membre@example.org']);

        self::assertResponseRedirects('/reset-password/check-email');
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        // Valeurs de .env.test
        self::assertEquals([new Address('expediteur@example.org', 'Expéditeur de test')], $email->getFrom());
    }
}
