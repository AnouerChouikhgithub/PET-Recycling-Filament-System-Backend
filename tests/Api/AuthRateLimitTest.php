<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Api\EventSubscriber\AuthRateLimitSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * The auth rate limiter's surfaces — proven deterministically.
 *
 * Production bounds login (5 / 5 min / IP, config/packages/rate_limiter.yaml);
 * dev and test switch that limiter to the no_limit policy so local sign-in is
 * unlimited. Register (3 / 10 min) and refresh (30 / 5 min) stay limited in
 * every environment. Here the subscriber is exercised with real
 * RateLimiterFactory instances: a limiter set to ONE request per window lets
 * the first consume pass and bounces the second with the envelope's 429 + the
 * Retry-After header.
 */
final class AuthRateLimitTest extends TestCase
{
    public function testLoginIsBoundedByTheProductionPolicy(): void
    {
        $subscriber = new AuthRateLimitSubscriber(
            $this->limiter('auth_login_bounded', 1),
            $this->limiter('auth_register_bounded', 1000),
            $this->limiter('auth_refresh_bounded', 1000),
        );

        $request = Request::create('/api/auth/login', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.7']);

        $first = $this->runSubscriber($subscriber, $request);
        self::assertNull($first, 'first attempt must pass through to the firewalls');

        $response = $this->runSubscriber($subscriber, $request);
        self::assertNotNull($response, 'second attempt must be blocked once the window is spent');
        self::assertSame(429, $response->getStatusCode());
        self::assertSame('TOO_MANY_REQUESTS', json_decode((string) $response->getContent(), true)['error']['code']);
        self::assertNotEmpty($response->headers->get('Retry-After'), '429 must carry Retry-After');
        self::assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
    }

    public function testNoLimitPolicyAllowsUnlimitedLogin(): void
    {
        // Exactly what dev/test configure for limiter.auth_login.
        $subscriber = new AuthRateLimitSubscriber(
            $this->noLimitLimiter('auth_login_unlimited'),
            $this->limiter('auth_register_unlimited', 1000),
            $this->limiter('auth_refresh_unlimited', 1000),
        );

        $request = Request::create('/api/auth/login', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.8']);

        for ($attempt = 1; $attempt <= 50; $attempt++) {
            self::assertNull(
                $this->runSubscriber($subscriber, $request),
                "login attempt {$attempt} must pass through — dev/test sign-in is unlimited",
            );
        }
    }

    public function testRegisterSurfaceIsRateLimitedSeparately(): void
    {
        $subscriber = new AuthRateLimitSubscriber(
            $this->limiter('auth_login_sep', 1000),
            $this->limiter('auth_register_sep', 1),
            $this->limiter('auth_refresh_register', 1000),
        );

        $register = Request::create('/api/auth/register', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.9']);
        $this->runSubscriber($subscriber, $register);
        $blocked = $this->runSubscriber($subscriber, $register);
        self::assertNotNull($blocked);
        self::assertSame(429, $blocked->getStatusCode(), 'register limiter must be independent of login');
    }

    public function testOtherRoutesAreNeverLimited(): void
    {
        $subscriber = new AuthRateLimitSubscriber(
            $this->limiter('auth_login_other', 0),
            $this->limiter('auth_register_other', 0),
            $this->limiter('auth_refresh_other', 1000),
        );

        foreach (['/api/machines', '/api/auth/me', '/api/machines/x/telemetry'] as $path) {
            self::assertNull(
                $this->runSubscriber($subscriber, Request::create($path, 'GET')),
                "{$path} must not touch the auth limiters",
            );
        }
    }

    public function testRefreshEndpointHasItsOwnPerIpBudget(): void
    {
        $subscriber = new AuthRateLimitSubscriber(
            $this->limiter('auth_refresh_login_iso', 1000),
            $this->limiter('auth_refresh_register_iso', 1000),
            $this->limiter('auth_refresh_iso', 1),
        );

        $request = Request::create('/api/auth/token/refresh', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.11']);

        $first = $this->runSubscriber($subscriber, $request);
        self::assertNull($first, 'the first rotation must pass through to the firewall');

        $blocked = $this->runSubscriber($subscriber, $request);
        self::assertNotNull($blocked, 'a burst on the public refresh endpoint must be limited');
        self::assertSame(429, $blocked->getStatusCode());
        self::assertSame('TOO_MANY_REQUESTS', json_decode((string) $blocked->getContent(), true)['error']['code']);
        self::assertGreaterThan(0, (int) $blocked->headers->get('Retry-After'));

        // A different client IP keeps its own budget.
        $otherClient = Request::create('/api/auth/token/refresh', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.12']);
        self::assertNull($this->runSubscriber($subscriber, $otherClient));
    }

    private function limiter(string $id, int $limit): RateLimiterFactory
    {
        return new RateLimiterFactory([
            'id' => $id,
            'policy' => 'fixed_window',
            'limit' => $limit,
            'interval' => '10 minutes',
        ], new InMemoryStorage());
    }

    private function noLimitLimiter(string $id): RateLimiterFactory
    {
        return new RateLimiterFactory([
            'id' => $id,
            'policy' => 'no_limit',
        ], new InMemoryStorage());
    }

    /**
     * onKernelRequest() is void and signals via $event->setResponse(); this
     * helper runs it on a real event built around a stub kernel so the test
     * can observe whether a response was attached. The stub throws if the
     * subscriber ever tries to delegate to the kernel — it must not.
     */
    private function runSubscriber(AuthRateLimitSubscriber $subscriber, Request $request): ?Response
    {
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                throw new \LogicException('the auth rate limiter must never handle the request itself');
            }
        };

        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        $subscriber->onKernelRequest($event);

        return $event->getResponse();
    }
}
