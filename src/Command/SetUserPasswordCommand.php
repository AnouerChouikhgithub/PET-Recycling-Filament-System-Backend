<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\RefreshTokenRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Sets a local account password interactively.
 *
 *     php bin/console app:user:set-password anouer@3awedlou.app
 *
 * The value is read with a HIDDEN prompt and never echoed, never accepted as a
 * command-line argument (argv is visible to other processes and lands in shell
 * history) and never logged. Only the configured hash is stored.
 *
 * For automation only, `--password-env=VAR` reads the value from VAR, so a
 * test can supply it without a terminal; the value itself is still never an
 * argv member and is never printed.
 *
 * Existing refresh tokens for the account are revoked, so a stolen long-lived
 * session does not survive a password change. Already-issued access JWTs stay
 * valid until they expire — they are stateless by design; wait out their TTL
 * (or change JWT_PASSPHRASE, which invalidates all of them) if that matters.
 */
#[AsCommand(
    name: 'app:user:set-password',
    description: 'Set a user password via a hidden prompt (nothing is echoed or logged).',
)]
final class SetUserPasswordCommand extends Command
{
    private const MIN_LENGTH = 8;

    public function __construct(
        private readonly UserRepository $users,
        private readonly RefreshTokenRepository $refreshTokens,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED, 'Account email (e.g. anouer@3awedlou.app)')
            // Automation escape hatch: the value still never touches argv or
            // output — only the NAME of an environment variable is passed.
            ->addOption('password-env', null, InputOption::VALUE_REQUIRED, 'Read the new password from this environment variable instead of prompting (automation only)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $email = strtolower(trim((string) $input->getArgument('email')));
        $user = $this->users->findByEmail($email);
        if (null === $user) {
            $io->error(sprintf('No account with email "%s".', $email));

            return Command::FAILURE;
        }

        $envName = $input->getOption('password-env');
        if (null !== $envName) {
            $fromEnv = getenv((string) $envName);
            if (false === $fromEnv || '' === $fromEnv) {
                $io->error(sprintf('Environment variable "%s" is empty or unset.', $envName));

                return Command::FAILURE;
            }
            $password = $fromEnv;
            $repeat = $fromEnv;
        } else {
            $password = $io->askHidden('New password (input hidden)', static function (?string $value): string {
                if (null === $value || strlen($value) < self::MIN_LENGTH) {
                    throw new \RuntimeException(sprintf('Password must be at least %d characters.', self::MIN_LENGTH));
                }

                return $value;
            });

            $repeat = $io->askHidden('Repeat password (input hidden)');
        }

        if ($password !== $repeat) {
            $io->error('The two passwords do not match. Nothing was changed.');

            return Command::FAILURE;
        }

        if (strlen((string) $password) < self::MIN_LENGTH) {
            $io->error(sprintf('Password must be at least %d characters. Nothing was changed.', self::MIN_LENGTH));

            return Command::FAILURE;
        }

        $user->setPassword($this->passwordHasher->hashPassword($user, (string) $password));
        $this->em->flush();

        $revoked = $this->refreshTokens->deleteByUser($user);

        $io->success(sprintf('Password updated for %s (hash only).', $user->getEmail()));
        $io->writeln(sprintf('Refresh tokens revoked: %d', $revoked));
        $io->writeln('Access tokens already issued stay valid until they expire (stateless JWT).');

        return Command::SUCCESS;
    }
}
