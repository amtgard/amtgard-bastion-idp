<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Controllers;

use Amtgard\IdP\Controllers\Resource\ClientUsernameSearchController;
use Amtgard\IdP\Middleware\ConfidentialClientAuthMiddleware;
use Amtgard\IdP\Persistence\Server\Entities\Repository\Client;
use Amtgard\IdP\Services\Username\UsernameRegistry;
use Amtgard\IdP\Services\Username\UsernameSearchRateLimiter;
use Amtgard\IdP\Tests\Support\CapturedIdpLogging;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class ClientUsernameSearchControllerTest extends TestCase
{
    protected function setUp(): void
    {
        UsernameSearchRateLimiter::reset();
    }

    private function controller(
        UsernameRegistry $registry,
        ?UsernameSearchRateLimiter $limiter = null,
    ): ClientUsernameSearchController {
        return new ClientUsernameSearchController(
            $registry,
            $limiter ?? new UsernameSearchRateLimiter(),
            CapturedIdpLogging::create()->idpLogging,
        );
    }

    private function get(ClientUsernameSearchController $controller, ?string $q): ResponseInterface
    {
        $client = new class extends Client {
            public function getIdentifier(): string
            {
                return 'rhorho-flarum-staging';
            }
        };
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/resources/client/usernames/search')
            ->withQueryParams($q === null ? [] : ['q' => $q])
            ->withAttribute(ConfidentialClientAuthMiddleware::REQUEST_ATTRIBUTE, $client);

        return $controller->search($request, (new ResponseFactory())->createResponse());
    }

    public function testSearchReturnsUsernamesAndPrimaryHostOnly(): void
    {
        $registry = $this->createMock(UsernameRegistry::class);
        $registry->expects($this->once())->method('searchPeople')
            ->with('meg')
            ->willReturn([
                ['username' => 'megiddo', 'name' => 'Noah S', 'primary_host' => 'staging.rhorho.net'],
                ['username' => 'megatron', 'name' => null, 'primary_host' => null],
            ]);

        $response = $this->get($this->controller($registry), 'meg');
        $this->assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);
        $this->assertSame('megiddo', $payload['usernames'][0]['username']);
        $this->assertSame('staging.rhorho.net', $payload['usernames'][0]['primary_host']);
        $this->assertNull($payload['usernames'][1]['primary_host']);
        $this->assertStringNotContainsString('@example', (string) $response->getBody());
        $this->assertArrayNotHasKey('email', $payload['usernames'][0]);
    }

    public function testInvalidPrefixIs400(): void
    {
        $registry = $this->createStub(UsernameRegistry::class);
        $registry->method('searchPeople')->willReturn(null);
        $response = $this->get($this->controller($registry), 'm');
        $this->assertSame(400, $response->getStatusCode());
    }

    public function testRateLimitIs429(): void
    {
        $registry = $this->createStub(UsernameRegistry::class);
        $registry->method('searchPeople')->willReturn([]);
        $controller = $this->controller($registry, new UsernameSearchRateLimiter(1, 60));
        $this->assertSame(200, $this->get($controller, 'meg')->getStatusCode());
        $this->assertSame(429, $this->get($controller, 'meg')->getStatusCode());
    }
}
