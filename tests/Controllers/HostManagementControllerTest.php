<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Controllers;

use Amtgard\IdP\Controllers\Management\HostManagementController;
use Amtgard\IdP\Persistence\Client\Entities\UserEntity;
use Amtgard\IdP\Services\Host\HostMutationResult;
use Amtgard\IdP\Services\Host\HostRegistry;
use Amtgard\IdP\Tests\Support\CapturedIdpLogging;
use Amtgard\IdP\Utility\Security\CurrentUserResolverInterface;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Twig\Environment as TwigEnvironment;

final class HostManagementControllerTest extends TestCase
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

    private function controller(
        ?UserEntity $user,
        HostRegistry $registry,
        ?TwigEnvironment $twig = null,
    ): HostManagementController {
        $resolver = $this->createMock(CurrentUserResolverInterface::class);
        $resolver->method('resolve')->willReturn($user);

        return new HostManagementController(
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

    public function testUnauthenticatedBranchesRedirectToProfile(): void
    {
        $controller = $this->controller(null, $this->createMock(HostRegistry::class));
        $factory = new ServerRequestFactory();
        $responses = new ResponseFactory();

        $list = $controller->listHosts(
            $factory->createServerRequest('GET', '/management/hosts'),
            $responses->createResponse(),
        );
        $create = $controller->createHost(
            $factory->createServerRequest('POST', '/management/hosts'),
            $responses->createResponse(),
        );
        $update = $controller->updateHost(
            $factory->createServerRequest('POST', '/management/hosts/1'),
            $responses->createResponse(),
            '1',
        );
        foreach ([$list, $create, $update] as $response) {
            $this->assertSame('/resources/profile', $response->getHeaderLine('Location'));
            $this->assertSame(302, $response->getStatusCode());
        }
        $this->assertLogged('security', 'host management rejected');
        $this->assertLogged('security', 'host create rejected');
        $this->assertLogged('security', 'host update rejected');
    }

    public function testListRendersHostsSerialAndEnums(): void
    {
        $hosts = [['domain' => 'rhorho-staging.example.org', 'status' => 'pending']];
        $registry = $this->createMock(HostRegistry::class);
        $registry->method('list')->willReturn(['hosts' => $hosts, 'serial' => 4]);
        $twig = $this->createMock(TwigEnvironment::class);
        $twig->expects($this->once())->method('render')
            ->with('management/hosts.twig', $this->callback(static function (array $context) use ($hosts): bool {
                return $context['hosts'] === $hosts
                    && $context['serial'] === 4
                    && $context['environments'] === HostRegistry::ENVIRONMENTS
                    && $context['statuses'] === HostRegistry::STATUSES
                    && $context['join_policies'] === HostRegistry::JOIN_POLICIES
                    && $context['success'] === 'host_created'
                    && $context['error'] === null;
            }))
            ->willReturn('hosts page');

        $controller = $this->controller($this->admin(), $registry, $twig);
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/management/hosts')
            ->withQueryParams(['success' => 'host_created']);
        $response = $controller->listHosts($request, (new ResponseFactory())->createResponse());

        $this->assertSame('hosts page', (string) $response->getBody());
        $this->assertLogged('audit', 'host management list served');
    }

    public function testCreateSuccessAndFailureRedirects(): void
    {
        $registry = $this->createMock(HostRegistry::class);
        $registry->method('create')
            ->with('admin-1', $this->callback(static fn (array $input): bool =>
                $input['domain'] === 'rhorho-staging.example.org'
                && $input['join_policy'] === 'approval'
                && $input['client_ids'] === 'a_client'))
            ->willReturnOnConsecutiveCalls(
                new HostMutationResult(true, 'created', ['domain' => 'rhorho-staging.example.org'], 1),
                new HostMutationResult(false, 'domain_taken', null, 1),
            );
        $controller = $this->controller($this->admin(), $registry);
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/management/hosts')
            ->withParsedBody([
                'domain' => 'rhorho-staging.example.org',
                'join_policy' => 'approval',
                'client_ids' => 'a_client',
                'ignored' => 'x',
            ]);

        $ok = $controller->createHost($request, (new ResponseFactory())->createResponse());
        $this->assertSame('/management/hosts?success=host_created', $ok->getHeaderLine('Location'));
        $bad = $controller->createHost($request, (new ResponseFactory())->createResponse());
        $this->assertSame('/management/hosts?error=domain_taken', $bad->getHeaderLine('Location'));
        $this->assertLogged('audit', 'host create submitted');
    }

    public function testUpdateSuccessUnchangedAndFailureRedirects(): void
    {
        $registry = $this->createMock(HostRegistry::class);
        $registry->method('update')
            ->willReturnOnConsecutiveCalls(
                new HostMutationResult(true, 'updated', ['domain' => 'x.example.org'], 2),
                new HostMutationResult(true, 'unchanged', ['domain' => 'x.example.org'], 2),
                new HostMutationResult(false, 'status_reason_required', ['domain' => 'x.example.org'], 2),
            );
        $controller = $this->controller($this->admin(), $registry);
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/management/hosts/7')
            ->withParsedBody(['domain' => ['nested'], 'status' => 'active']);

        $updated = $controller->updateHost($request, (new ResponseFactory())->createResponse(), '7');
        $this->assertSame('/management/hosts?success=host_updated', $updated->getHeaderLine('Location'));
        $unchanged = $controller->updateHost($request, (new ResponseFactory())->createResponse(), '7');
        $this->assertSame('/management/hosts?success=host_unchanged', $unchanged->getHeaderLine('Location'));
        $bad = $controller->updateHost($request, (new ResponseFactory())->createResponse(), '7');
        $this->assertSame(
            '/management/hosts?error=status_reason_required',
            $bad->getHeaderLine('Location'),
        );
        $this->assertLogged('audit', 'host update submitted');
    }
}
