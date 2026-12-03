<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The local password flow: only a hash is stored, the value is never printed,
 * unknown accounts and short passwords are refused, and a failure changes
 * nothing.
 *
 * The interactive path uses a hidden prompt (a real terminal); these tests use
 * the automation path (--password-env) so they never block, which exercises
 * the same hashing and persistence code.
 */
final class SetUserPasswordCommandTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    private UserPasswordHasherInterface $hasher;

    protected function setUp(): void
    {
        static::bootKernel();

        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em = $em;

        /** @var UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $this->hasher = $hasher;
    }

    protected function tearDown(): void
    {
        putenv('PWSET_TEST');
        parent::tearDown();
    }

    public function testPasswordIsReplacedAndNeverPrinted(): void
    {
        $user = $this->createUser('old-password-1');
        $newPassword = 'new-password-42';
        putenv('PWSET_TEST='.$newPassword);

        $tester = $this->tester();
        $status = $tester->execute(['email' => $user->getEmail(), '--password-env' => 'PWSET_TEST']);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringNotContainsString($newPassword, $tester->getDisplay(), 'the password must never be echoed');

        $reloaded = $this->reload($user);
        self::assertTrue($this->hasher->isPasswordValid($reloaded, $newPassword));
        self::assertFalse($this->hasher->isPasswordValid($reloaded, 'old-password-1'));
        self::assertNotSame($newPassword, $reloaded->getPassword(), 'only a hash may be stored');
    }

    public function testShortPasswordChangesNothing(): void
    {
        $user = $this->createUser('keep-me-456');
        putenv('PWSET_TEST=short');

        $tester = $this->tester();
        $status = $tester->execute(['email' => $user->getEmail(), '--password-env' => 'PWSET_TEST']);

        self::assertSame(Command::FAILURE, $status);
        self::assertTrue(
            $this->hasher->isPasswordValid($this->reload($user), 'keep-me-456'),
            'a refused password must leave the old one working',
        );
    }

    public function testEmptyEnvironmentVariableIsRefused(): void
    {
        $user = $this->createUser('keep-me-789');
        putenv('PWSET_TEST=');

        $tester = $this->tester();
        self::assertSame(Command::FAILURE, $tester->execute(['email' => $user->getEmail(), '--password-env' => 'PWSET_TEST']));
        self::assertTrue($this->hasher->isPasswordValid($this->reload($user), 'keep-me-789'));
    }

    public function testUnknownAccountIsRefused(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute([
            'email' => sprintf('nobody-%s@3awedlou.test', Uuid::v7()->toBase32()),
            '--password-env' => 'PWSET_TEST',
        ]));
    }

    private function tester(): CommandTester
    {
        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        return new CommandTester($application->find('app:user:set-password'));
    }

    private function createUser(string $password): User
    {
        $user = new User();
        $user->setEmail(sprintf('pw-%s@3awedlou.test', Uuid::v7()->toBase32()))
            ->setName('Password Test');
        $user->setPassword($this->hasher->hashPassword($user, $password));

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function reload(User $user): User
    {
        $this->em->clear();
        $reloaded = $this->em->find(User::class, $user->getId());
        if (!$reloaded instanceof User) {
            throw new \LogicException('User disappeared from the database.');
        }

        return $reloaded;
    }
}
