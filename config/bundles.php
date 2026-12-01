<?php

return [
    Symfony\Bundle\FrameworkBundle\FrameworkBundle::class => ['all' => true],
    Doctrine\Bundle\DoctrineBundle\DoctrineBundle::class => ['all' => true],
    Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle::class => ['all' => true],
    Symfony\Bundle\DebugBundle\DebugBundle::class => ['dev' => true],
    Symfony\Bundle\SecurityBundle\SecurityBundle::class => ['all' => true],
    Symfony\Bundle\MonologBundle\MonologBundle::class => ['all' => true],
    Symfony\Bundle\MakerBundle\MakerBundle::class => ['dev' => true],
    Lexik\Bundle\JWTAuthenticationBundle\LexikJWTAuthenticationBundle::class => ['all' => true],
    Nelmio\CorsBundle\NelmioCorsBundle::class => ['all' => true],
    Doctrine\Bundle\FixturesBundle\DoctrineFixturesBundle::class => ['dev' => true, 'test' => true],
    Gesdinet\JWTRefreshTokenBundle\GesdinetJWTRefreshTokenBundle::class => ['all' => true],

    // Test-only database isolation: every test runs inside a transaction that
    // is rolled back afterwards (DAMA doctrine-test-bundle). Registered through
    // Symfony's own per-environment map rather than by sniffing
    // $_SERVER['APP_ENV'] here: on a `bin/console --env=test` process Dotenv has
    // already set APP_ENV=dev, so a sniffing check is false and the test
    // container gets compiled WITHOUT the rollback middleware — which lets the
    // suite commit its rows and fail on every second run.
    DAMA\DoctrineTestBundle\DAMADoctrineTestBundle::class => ['test' => true],
];
