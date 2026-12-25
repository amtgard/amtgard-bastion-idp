<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Controllers;

use Amtgard\IdP\Controllers\Management\UsernameManagementController;
use Amtgard\IdP\Persistence\Client\Entities\UserEntity;
use Amtgard\IdP\Services\Username\UsernameClaimResult;
use Amtgard\IdP\Services\Username\UsernameRegistry;
use Amtgard\IdP\Tests\Support\CapturedIdpLogging;
use Amtgard\IdP\Utility\Security\CurrentUserResolverInterface;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Twig\Environment as TwigEnvironment;

final class UsernameManagementControllerTest extends TestCase
{
    private CapturedIdpLogging $capture;

    protected function setUp(): void
    {
        $this->capture = CapturedIdpLogging::create();
    }

    private function admin(): UserEntity
    {
        return new class extends UserEntity {
            public function getUserId(): string
            {
                return 'admin-1';
            }
        };
    }

    private function controller(?UserEntity $user, UsernameRegistry $registry, ?TwigEnvironment $twig = null): UsernameManagementController
    {
        $resolver = $this->createMock(CurrentUserResolverInterface::class);
        $resolver->method('resolve')->willReturn($user);

        return new UsernameManagementController(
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

    public function testListUnauthenticatedRedirectsToProfile(): void
    {
        $controller = $this->controller(null, $this->createMock(UsernameRegistry::class));
        $response = $controller->listUsernames(
            (new ServerRequestFactory())->createServerRequest('GET', '/management/usernames'),
            (new ResponseFactory())->createResponse(),
        );

        $this->assertSame('/resources/profile', $response->getHeaderLine('Location'));
        $this->assertLogged('security', 'username management rejected');
    }

    public function testListRendersSearchResults(): void
    {
        $claims = [['username' => 'ada', 'status' => 'claimed']];
        $registry = $this->createMock(UsernameRegistry::class);
        $registry->method('search')->with('ada')->willReturn($claims);
        $twig = $this->createMock(TwigEnvironment::class);
        $twig->expects($this->once())->method('render')
            ->with('management/usernames.twig', $this->callback(static function (array $context) use ($claims): bool {
                return $context['claims'] === $claims
                    && $context['query'] === 'ada'
                    && $context['success'] === 'username_renamed'
                    && $context['error'] === null;
            }))
            ->willReturn('list page');

        $controller = $this->controller($this->admin(), $registry, $twig);
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/management/usernames')
            ->withQueryParams(['q' => 'ada', 'success' => 'username_renamed']);
        $response = $controller->listUsernames($request, (new ResponseFactory())->createResponse());

        $this->assertSame('list page', (string) $response->getBody());
        $this->assertLogged('audit', 'username management list served');
    }

    public function testListNonStringQueryBecomesEmpty(): void
    {
        $registry = $this->createMock(UsernameRegistry::class);
        $registry->expects($this->once())->method('search')->with('')->willReturn([]);
        $twig = $this->createMock(TwigEnvironment::class);
        $twig->method('render')->willReturn('list');

        $controller = $this->controller($this->admin(), $registry, $twig);
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/management/usernames')
            ->withQueryParams(['q' => ['nested']]);
        $controller->listUsernames($request, (new ResponseFactory())->createResponse());
    }

    public function testRenameSuccessAndFailureRedirects(): void
    {
        $registry = $this->createMock(UsernameRegistry::class);
        $registry->method('adminRename')
            ->willReturnOnConsecutiveCalls(
                new UsernameClaimResult(true, 'renamed', 'ada-lovelace'),
                new UsernameClaimResult(false, 'note_required', 'ada'),
            );
        $controller = $this->controller($this->admin(), $registry);
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/management/usernames/ada/rename')
            ->withParsedBody(['new_username' => 'ada-lovelace', 'note' => 'reason']);

        $ok = $controller->rename($request, (new ResponseFactory())->createResponse(), 'ada');
        $this->assertSame('/management/usernames?success=username_renamed', $ok->getHeaderLine('Location'));

        $failed = $controller->rename($request, (new ResponseFactory())->createResponse(), 'ada');
        $this->assertSame('/management/usernames?error=note_required', $failed->getHeaderLine('Location'));
        $this->assertLogged('audit', 'username rename submitted');
    }

    public function testRenameUnauthenticated(): void
    {
        $controller = $this->controller(null, $this->createMock(UsernameRegistry::class));
        $response = $controller->rename(
            (new ServerRequestFactory())->createServerRequest('POST', '/management/usernames/ada/rename'),
            (new ResponseFactory())->createResponse(),
            'ada',
        );

        $this->assertSame('/resources/profile', $response->getHeaderLine('Location'));
        $this->assertLogged('security', 'username rename rejected');
    }

    public function testReserveSuccessFailureAndUnauthenticated(): void
    {
        $registry = $this->createMock(UsernameRegistry::class);
        $registry->method('reserve')->with('admin-1', 'polaris', 'kingdom')
            ->willReturnOnConsecutiveCalls(
                new UsernameClaimResult(true, 'reserved', 'polaris'),
                new UsernameClaimResult(false, 'unavailable', 'polaris'),
            );
        $controller = $this->controller($this->admin(), $registry);
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/management/usernames/reserve')
            ->withParsedBody(['username' => 'polaris', 'note' => 'kingdom']);

        $ok = $controller->reserve($request, (new ResponseFactory())->createResponse());
        $this->assertSame('/management/usernames?success=username_reserved', $ok->getHeaderLine('Location'));
        $failed = $controller->reserve($request, (new ResponseFactory())->createResponse());
        $this->assertSame('/management/usernames?error=unavailable', $failed->getHeaderLine('Location'));
        $this->assertLogged('audit', 'username reserve submitted');

        $anon = $this->controller(null, $this->createMock(UsernameRegistry::class));
        $response = $anon->reserve($request, (new ResponseFactory())->createResponse());
        $this->assertSame('/resources/profile', $response->getHeaderLine('Location'));
        $this->assertLogged('security', 'username reserve rejected');
    }

    public function testReleaseSuccessFailureUnauthenticatedAndNonStringBody(): void
    {
        $registry = $this->createMock(UsernameRegistry::class);
        $registry->method('release')
            ->willReturnOnConsecutiveCalls(
                new UsernameClaimResult(true, 'released', 'polaris'),
                new UsernameClaimResult(false, 'not_reserved', 'polaris'),
            );
        $controller = $this->controller($this->admin(), $registry);
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/management/usernames/polaris/release')
            ->withParsedBody(['note' => ['nested']]);

        $ok = $controller->release($request, (new ResponseFactory())->createResponse(), 'polaris');
        $this->assertSame('/management/usernames?success=username_released', $ok->getHeaderLine('Location'));
        $failed = $controller->release($request, (new ResponseFactory())->createResponse(), 'polaris');
        $this->assertSame('/management/usernames?error=not_reserved', $failed->getHeaderLine('Location'));
        $this->assertLogged('audit', 'username release submitted');

        $anon = $this->controller(null, $this->createMock(UsernameRegistry::class));
        $response = $anon->release($request, (new ResponseFactory())->createResponse(), 'polaris');
        $this->assertSame('/resources/profile', $response->getHeaderLine('Location'));
        $this->assertLogged('security', 'username release rejected');
    }
}
