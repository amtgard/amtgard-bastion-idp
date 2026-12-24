<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Controllers;

use Amtgard\IdP\Controllers\Resource\UsernameController;
use Amtgard\IdP\Persistence\Client\Entities\UserEntity;
use Amtgard\IdP\Services\Username\UsernameAvailability;
use Amtgard\IdP\Services\Username\UsernameClaimResult;
use Amtgard\IdP\Services\Username\UsernameRegistry;
use Amtgard\IdP\Tests\Support\CapturedIdpLogging;
use Amtgard\IdP\Utility\Security\CurrentUserResolverInterface;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Twig\Environment as TwigEnvironment;

final class UsernameControllerTest extends TestCase
{
    private CapturedIdpLogging $capture;

    protected function setUp(): void
    {
        $_SESSION = [];
        $this->capture = CapturedIdpLogging::create();
    }

    private function user(?string $userId = 'user-1'): ?UserEntity
    {
        if ($userId === null) {
            return null;
        }

        return new class ($userId) extends UserEntity {
            public function __construct(private readonly string $testUserId)
            {
            }

            public function getUserId(): string
            {
                return $this->testUserId;
            }
        };
    }

    private function controller(?UserEntity $user, UsernameRegistry $registry, ?TwigEnvironment $twig = null): UsernameController
    {
        $resolver = $this->createMock(CurrentUserResolverInterface::class);
        $resolver->method('resolve')->willReturn($user);

        return new UsernameController(
            $twig ?? $this->createMock(TwigEnvironment::class),
            $resolver,
            $registry,
            $this->capture->idpLogging,
        );
    }

    private function assertLogged(string $channel, string $message): void
    {
        foreach ($this->capture->handler($channel)->getRecords() as $record) {
            if ($record->message === $message) {
                $this->addToAssertionCount(1);

                return;
            }
        }
        $this->fail("No {$channel} log '{$message}'");
    }

    public function testClaimPageUnauthenticatedRedirectsToLogin(): void
    {
        $controller = $this->controller(null, $this->createMock(UsernameRegistry::class));
        $response = $controller->showClaimPage(
            (new ServerRequestFactory())->createServerRequest('GET', '/resources/profile/username'),
            (new ResponseFactory())->createResponse(),
        );

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/auth/login', $response->getHeaderLine('Location'));
        $this->assertLogged('app', 'username claim page redirect unauthenticated');
    }

    public function testClaimPageShowsClaimedNameAndSanitizesReturn(): void
    {
        $registry = $this->createMock(UsernameRegistry::class);
        $registry->method('claimedUsernameFor')->with('user-1')->willReturn('ada');
        $twig = $this->createMock(TwigEnvironment::class);
        $twig->expects($this->once())->method('render')
            ->with('username_claim.twig', $this->callback(static function (array $context): bool {
                return $context['claimedUsername'] === 'ada'
                    && $context['error'] === 'username_invalid'
                    && $context['returnTo'] === null;
            }))
            ->willReturn('claim page');

        $controller = $this->controller($this->user(), $registry, $twig);
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/resources/profile/username')
            ->withQueryParams(['error' => 'username_invalid', 'return' => 'https://evil.example/phish']);
        $response = $controller->showClaimPage($request, (new ResponseFactory())->createResponse());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('claim page', (string) $response->getBody());
        $this->assertLogged('app', 'username claim page served');
    }

    public function testClaimPageUnclaimedKeepsSafeReturn(): void
    {
        $registry = $this->createMock(UsernameRegistry::class);
        $registry->method('claimedUsernameFor')->willReturn(null);
        $twig = $this->createMock(TwigEnvironment::class);
        $twig->method('render')
            ->with('username_claim.twig', $this->callback(static function (array $context): bool {
                return $context['claimedUsername'] === null
                    && $context['returnTo'] === '/oauth/authorize';
            }))
            ->willReturn('form');

        $controller = $this->controller($this->user(), $registry, $twig);
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/resources/profile/username')
            ->withQueryParams(['return' => '/oauth/authorize']);
        $response = $controller->showClaimPage($request, (new ResponseFactory())->createResponse());
        $this->assertSame('form', (string) $response->getBody());
    }

    public function testAvailabilityUnauthenticated(): void
    {
        $controller = $this->controller(null, $this->createMock(UsernameRegistry::class));
        $response = $controller->availability(
            (new ServerRequestFactory())->createServerRequest('GET', '/resources/profile/username/availability'),
            (new ResponseFactory())->createResponse(),
        );

        $this->assertSame(401, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        $this->assertSame(['available' => false, 'reason' => 'unauthenticated'], $body);
        $this->assertLogged('security', 'username availability rejected');
    }

    public function testAvailabilityReturnsRegistryAnswer(): void
    {
        $registry = $this->createMock(UsernameRegistry::class);
        $registry->method('availability')->with('ada', 'user-1')
            ->willReturn(new UsernameAvailability(true, 'ok', 'ada'));

        $controller = $this->controller($this->user(), $registry);
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/resources/profile/username/availability')
            ->withQueryParams(['username' => 'ada']);
        $response = $controller->availability($request, (new ResponseFactory())->createResponse());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            ['available' => true, 'reason' => 'ok', 'username' => 'ada'],
            json_decode((string) $response->getBody(), true),
        );
        $this->assertSame(1, $_SESSION['username_availability_count']);
    }

    public function testAvailabilityMissingOrNonStringCandidateIsInvalidInput(): void
    {
        $registry = $this->createMock(UsernameRegistry::class);
        $registry->expects($this->exactly(2))->method('availability')->with('', 'user-1')
            ->willReturn(new UsernameAvailability(false, 'invalid', ''));

        $controller = $this->controller($this->user(), $registry);
        foreach ([[], ['username' => ['nested']]] as $params) {
            $request = (new ServerRequestFactory())
                ->createServerRequest('GET', '/resources/profile/username/availability')
                ->withQueryParams($params);
            $response = $controller->availability($request, (new ResponseFactory())->createResponse());
            $this->assertSame('invalid', json_decode((string) $response->getBody(), true)['reason']);
        }
    }

    public function testAvailabilityThrottleAfterLimitAndWindowReset(): void
    {
        $registry = $this->createMock(UsernameRegistry::class);
        $registry->method('availability')
            ->willReturn(new UsernameAvailability(true, 'ok', 'ada'));
        $controller = $this->controller($this->user(), $registry);
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/resources/profile/username/availability')
            ->withQueryParams(['username' => 'ada']);

        $_SESSION['username_availability_window'] = time();
        $_SESSION['username_availability_count'] = 29;
        $response = $controller->availability($request, (new ResponseFactory())->createResponse());
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(30, $_SESSION['username_availability_count']);

        $throttled = $controller->availability($request, (new ResponseFactory())->createResponse());
        $this->assertSame(429, $throttled->getStatusCode());
        $this->assertSame('throttled', json_decode((string) $throttled->getBody(), true)['reason']);
        $this->assertLogged('security', 'username availability throttled');

        $_SESSION['username_availability_window'] = time() - 61;
        $reset = $controller->availability($request, (new ResponseFactory())->createResponse());
        $this->assertSame(200, $reset->getStatusCode());
        $this->assertSame(1, $_SESSION['username_availability_count']);
    }

    public function testClaimUnauthenticatedRedirectsToLogin(): void
    {
        $controller = $this->controller(null, $this->createMock(UsernameRegistry::class));
        $response = $controller->claim(
            (new ServerRequestFactory())->createServerRequest('POST', '/resources/profile/username'),
            (new ResponseFactory())->createResponse(),
        );

        $this->assertSame('/auth/login', $response->getHeaderLine('Location'));
        $this->assertLogged('app', 'username claim redirect unauthenticated');
    }

    public function testClaimSuccessRedirectsToProfileOrReturn(): void
    {
        $registry = $this->createMock(UsernameRegistry::class);
        $registry->method('claim')->with('user-1', 'ada')
            ->willReturn(new UsernameClaimResult(true, 'claimed', 'ada'));
        $controller = $this->controller($this->user(), $registry);

        $plain = $controller->claim(
            (new ServerRequestFactory())->createServerRequest('POST', '/resources/profile/username')
                ->withParsedBody(['username' => 'ada']),
            (new ResponseFactory())->createResponse(),
        );
        $this->assertSame('/resources/profile?success=username_claimed', $plain->getHeaderLine('Location'));

        $withReturn = $controller->claim(
            (new ServerRequestFactory())->createServerRequest('POST', '/resources/profile/username')
                ->withParsedBody(['username' => 'ada', 'return_to' => '/oauth/authorize']),
            (new ResponseFactory())->createResponse(),
        );
        $this->assertSame('/oauth/authorize', $withReturn->getHeaderLine('Location'));
        $this->assertLogged('app', 'username claim submitted');
    }

    public function testClaimFailureRedirectsMapReasons(): void
    {
        $cases = [
            'already_claimed' => '/resources/profile?error=username_already_claimed',
            'invalid' => '/resources/profile/username?error=username_invalid',
            'unavailable' => '/resources/profile/username?error=username_unavailable',
            'mirror_failed' => '/resources/profile/username?error=username_claim_failed',
        ];
        foreach ($cases as $reason => $location) {
            $registry = $this->createMock(UsernameRegistry::class);
            $registry->method('claim')
                ->willReturn(new UsernameClaimResult(false, $reason, 'ada'));
            $controller = $this->controller($this->user(), $registry);
            $response = $controller->claim(
                (new ServerRequestFactory())->createServerRequest('POST', '/resources/profile/username')
                    ->withParsedBody(['username' => 'ada']),
                (new ResponseFactory())->createResponse(),
            );
            $this->assertSame($location, $response->getHeaderLine('Location'), $reason);
        }
    }

    public function testClaimFailurePreservesReturnAndHandlesNonStringBody(): void
    {
        $registry = $this->createMock(UsernameRegistry::class);
        $registry->expects($this->once())->method('claim')->with('user-1', '')
            ->willReturn(new UsernameClaimResult(false, 'invalid', ''));
        $controller = $this->controller($this->user(), $registry);

        $response = $controller->claim(
            (new ServerRequestFactory())->createServerRequest('POST', '/resources/profile/username')
                ->withParsedBody(['username' => ['nested'], 'return_to' => '/oauth/authorize']),
            (new ResponseFactory())->createResponse(),
        );
        $this->assertSame(
            '/resources/profile/username?error=username_invalid&return=%2Foauth%2Fauthorize',
            $response->getHeaderLine('Location'),
        );
    }
}
