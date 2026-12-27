<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AccessGroup;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Une adresse refusée à l'envoi d'un e-mail ne doit pas pouvoir être enregistrée.
 */
final class EmailValidationTest extends WebTestCase
{
    private const INVALID = 'Cette adresse email n\'est pas valide';
    private const BLANK = 'Merci de renseigner une adresse email';
    private const TAKEN = 'Un compte existe déjà avec cet email';

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // La base SQLite en mémoire disparaît si le noyau redémarre
        $this->client->disableReboot();

        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($this->entityManager))->createSchema($this->entityManager->getMetadataFactory()->getAllMetadata());

        $admin = (new User())
            ->setEmail('admin@example.org')
            ->setFullname('Admin')
            ->setRoles(['ROLE_ADMIN'])
        ;
        $admin->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, 'mot-de-passe'));
        $this->entityManager->persist($admin);
        $this->entityManager->persist(
            (new User())
                ->setEmail('pris@example.org')
                ->setFullname('Membre')
                ->setPassword('unused')
                ->setRoles(['ROLE_USER'])
        );
        $this->entityManager->persist((new AccessGroup())->setName('Conseil')->setPosition(1));
        $this->entityManager->flush();

        $this->client->loginUser($admin);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideRefusedCases(): iterable
    {
        yield 'retour à la ligne' => ["\"x\r\nBcc: autre@example.org\"@example.org", self::INVALID];
        yield 'sans domaine' => ['membre', self::INVALID];
        yield 'points consécutifs' => ['a..b@example.org', self::INVALID];
        yield 'vide' => ['', self::BLANK];
        yield 'déjà prise' => ['pris@example.org', self::TAKEN];
    }

    #[DataProvider('provideRefusedCases')]
    public function testProfileRefusesTheAddress(string $email, string $message): void
    {
        $this->submitProfile($email);

        // Le formulaire est réaffiché, sans redirection
        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString($message, $this->pageText());
        self::assertSame(['admin@example.org', 'pris@example.org'], $this->storedEmails());
    }

    public function testProfileAcceptsAValidAddress(): void
    {
        $this->submitProfile('prenom.o\'neil+kumora@example.org');

        self::assertResponseRedirects('/profile');
        self::assertSame(['prenom.o\'neil+kumora@example.org', 'pris@example.org'], $this->storedEmails());
    }

    #[DataProvider('provideRefusedCases')]
    public function testAdministrationRefusesTheAddress(string $email, string $message): void
    {
        $this->submitNewUser($email);

        // Le formulaire est réaffiché, sans redirection
        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString($message, $this->pageText());
        self::assertSame(['admin@example.org', 'pris@example.org'], $this->storedEmails());
    }

    public function testAdministrationAcceptsAValidAddress(): void
    {
        $this->submitNewUser('nouveau@example.org');

        self::assertResponseRedirects('/admin/users');
        self::assertContains('nouveau@example.org', $this->storedEmails());
    }

    public function testCommandRefusesAnInvalidAddress(): void
    {
        $tester = $this->runCreateUser('a..b@example.org');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString(self::INVALID, $tester->getDisplay());
        self::assertSame(['admin@example.org', 'pris@example.org'], $this->storedEmails());
    }

    public function testCommandAcceptsAValidAddress(): void
    {
        $tester = $this->runCreateUser('nouveau@example.org');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertContains('nouveau@example.org', $this->storedEmails());
    }

    private function submitProfile(string $email): void
    {
        $this->client->request('GET', '/profile/edit/email');
        $this->client->submitForm('Enregistrer', [
            'email_form[email]' => $email,
            'email_form[password]' => 'mot-de-passe',
        ]);
    }

    private function submitNewUser(string $email): void
    {
        $this->client->request('GET', '/admin/users/edit/0');
        $this->client->submitForm('Enregistrer', [
            'user_admin[fullname]' => 'Nouveau',
            'user_admin[email]' => $email,
            'user_admin[plainPassword]' => 'mot-de-passe',
        ]);
    }

    private function runCreateUser(string $email): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:create-user'));
        $tester->setInputs(['Nouveau', $email, 'mot-de-passe', 'no']);
        $tester->execute([]);

        return $tester;
    }

    private function pageText(): string
    {
        return $this->client->getCrawler()->filter('form')->text();
    }

    /**
     * @return list<string>
     */
    private function storedEmails(): array
    {
        return $this->entityManager->getConnection()->fetchFirstColumn('SELECT email FROM user ORDER BY id');
    }
}
