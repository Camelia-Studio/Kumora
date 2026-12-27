<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Tests\DatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class ResetPasswordEmailTest extends WebTestCase
{
    use DatabaseTrait;

    public function testEmailIsSentFromTheConfiguredAddress(): void
    {
        $email = $this->requestReset('Membre');

        // Valeurs de .env.test
        self::assertEquals([new Address('expediteur@example.org', 'Expéditeur de test')], $email->getFrom());
    }

    public function testBothVersionsGreetTheMemberAndShareAWorkingLink(): void
    {
        $email = $this->requestReset('Zoé <b>L\'Été</b> & Cie');
        $html = new Crawler((string) $email->getHtmlBody());
        $text = (string) $email->getTextBody();

        // Le nom est échappé dans le HTML, et laissé tel quel dans le texte
        self::assertStringContainsString('Bonjour Zoé <b>L\'Été</b> & Cie,', $html->filter('body')->text());
        self::assertStringContainsString('Bonjour Zoé <b>L\'Été</b> & Cie,', $text);

        $link = $html->filter('a')->attr('href');
        self::assertNotNull($link);
        self::assertStringContainsString($link, $text);

        foreach ([$html->filter('body')->text(), $text] as $body) {
            self::assertStringContainsString('Le lien est valable 1 heure.', $body);
            self::assertStringContainsString('Si vous n’avez pas demandé cette réinitialisation', $body);
        }

        self::getClient()?->request('GET', $link);
        self::getClient()?->followRedirect();
        self::assertSelectorExists('input[type=password]');
    }

    private function requestReset(string $fullname): Email
    {
        $client = self::createClient();
        // Garde le même EntityManager d'une requête à l'autre
        $client->disableReboot();

        $entityManager = self::resetDatabase();
        $entityManager->persist(
            (new User())
                ->setEmail('membre@example.org')
                ->setFullname($fullname)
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

        return $email;
    }
}
