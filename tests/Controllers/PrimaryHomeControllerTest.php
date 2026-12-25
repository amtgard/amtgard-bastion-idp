<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Controllers;

use Amtgard\IdP\Controllers\Resource\PrimaryHomeController;
use Amtgard\IdP\Persistence\Client\Entities\UserEntity;
use Amtgard\IdP\Services\Host\PrimaryHome;
use Amtgard\IdP\Services\Host\PrimaryHomeResult;
use Amtgard\IdP\Tests\Support\CapturedIdpLogging;
use Amtgard\IdP\Utility\Security\CurrentUserResolverInterface;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class PrimaryHomeControllerTest extends TestCase
{
    private CapturedIdpLogging $capture;

    protected function setUp(): void
    {
        $this->capture = CapturedIdpLogging::create();
    }

    private function user(): UserEntity
    {
        return new class extends UserEntity {
            public function getUserId(): string
            {
                return 'user-1';
            }
        };
    }

    private function controller(?UserEntity $user, PrimaryHome $primaryHome): PrimaryHomeController
    {
        $resolver = $this->createMock(CurrentUserResolverInterface::class);
        $resolver->method('resolve')->willReturn($user);

        return new PrimaryHomeController($resolver, $primaryHome, $this->capture->idpLogging);
    }

    /** @param array<string, mixed> $body */
    private function post(PrimaryHomeController $controller, array $body): \Psr\Http\Message\ResponseInterface
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/resources/profile/primary-home')
            ->withParsedBody($body);

        return $controller->update($request, (new ResponseFactory())->createResponse());
    }

    private function assertLogged(string $message, ?string $outcome = null): void
    {
        foreach ($this->capture->handler('app')->getRecords() as $record) {
            if ($record->message === $message
                && ($outcome === null || ($record->context['outcome'] ?? null) === $outcome)) {
                $this->addToAssertionCount(1);

                return;
            }
        }
        $this->fail("No app log '{$message}' outcome " . var_export($outcome, true));
    }

    public function testUnauthenticatedRedirectsToLogin(): void
    {
        $primaryHome = $this->createMock(PrimaryHome::class);
        $primaryHome->expects($this->never())->method('update');

        $response = $this->post($this->controller(null, $primaryHome), [
            'primary_host_id' => '1',
            'primary_home_visibility' => 'public',
        ]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/auth/login', $response->getHeaderLine('Location'));
        $this->assertLogged('primary home update redirect unauthenticated');
    }

    public function testSetPublicHostRedirectsWithSuccess(): void
    {
        $primaryHome = $this->createMock(PrimaryHome::class);
        $primaryHome->expects($this->once())
            ->method('update')
            ->with('user-1', 3, 'public')
            ->willReturn(new PrimaryHomeResult(true, 'updated', 3, 'public'));

        $response = $this->post($this->controller($this->user(), $primaryHome), [
            'primary_host_id' => '3',
            'primary_home_visibility' => 'public',
        ]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(
            '/resources/profile/identity?success=primary_home_updated',
            $response->getHeaderLine('Location'),
        );
        $this->assertLogged('primary home update submitted', 'updated');
    }

    public function testClearWithEmptyHostId(): void
    {
        $primaryHome = $this->createMock(PrimaryHome::class);
        $primaryHome->expects($this->once())
            ->method('update')
            ->with('user-1', null, 'private')
            ->willReturn(new PrimaryHomeResult(true, 'cleared', null, 'private'));

        $response = $this->post($this->controller($this->user(), $primaryHome), [
            'primary_host_id' => '',
            'primary_home_visibility' => 'private',
        ]);

        $this->assertSame(
            '/resources/profile/identity?success=primary_home_cleared',
            $response->getHeaderLine('Location'),
        );
        $this->assertLogged('primary home update submitted', 'cleared');
    }

    public function testMissingFieldsClearWithEmptyVisibility(): void
    {
        $primaryHome = $this->createMock(PrimaryHome::class);
        $primaryHome->expects($this->once())
            ->method('update')
            ->with('user-1', null, '')
            ->willReturn(new PrimaryHomeResult(false, 'invalid_visibility', null, 'private'));

        $response = $this->post($this->controller($this->user(), $primaryHome), []);

        $this->assertSame(
            '/resources/profile/identity?error=primary_home_invalid_visibility',
            $response->getHeaderLine('Location'),
        );
        $this->assertLogged('primary home update submitted', 'invalid_visibility');
    }

    public function testRejectedHostRedirectsWithError(): void
    {
        $primaryHome = $this->createMock(PrimaryHome::class);
        $primaryHome->method('update')
            ->willReturn(new PrimaryHomeResult(false, 'host_not_active', null, 'private'));

        $response = $this->post($this->controller($this->user(), $primaryHome), [
            'primary_host_id' => 4,
            'primary_home_visibility' => 'public',
        ]);

        $this->assertSame(
            '/resources/profile/identity?error=primary_home_host_not_active',
            $response->getHeaderLine('Location'),
        );
        $this->assertLogged('primary home update submitted', 'host_not_active');
    }

    public function testNonNumericHostIdRejectedBeforeService(): void
    {
        $primaryHome = $this->createMock(PrimaryHome::class);
        $primaryHome->expects($this->never())->method('update');

        $response = $this->post($this->controller($this->user(), $primaryHome), [
            'primary_host_id' => '1; DROP TABLE hosts',
            'primary_home_visibility' => 'public',
        ]);

        $this->assertSame(
            '/resources/profile/identity?error=primary_home_invalid',
            $response->getHeaderLine('Location'),
        );
        $this->assertLogged('primary home update rejected', 'invalid_host_id');
    }

    public function testArrayHostIdRejectedBeforeService(): void
    {
        $primaryHome = $this->createMock(PrimaryHome::class);
        $primaryHome->expects($this->never())->method('update');

        $response = $this->post($this->controller($this->user(), $primaryHome), [
            'primary_host_id' => ['1'],
            'primary_home_visibility' => 'public',
        ]);

        $this->assertSame(
            '/resources/profile/identity?error=primary_home_invalid',
            $response->getHeaderLine('Location'),
        );
        $this->assertLogged('primary home update rejected', 'invalid_host_id');
    }

    public function testSanitizedReturnToSurvivesSaveErrorAndInvalid(): void
    {
        $primaryHome = $this->createMock(PrimaryHome::class);
        $primaryHome->method('update')->willReturnOnConsecutiveCalls(
            new PrimaryHomeResult(true, 'cleared', null, 'private'),
            new PrimaryHomeResult(false, 'host_not_active', null, 'private'),
        );
        $controller = $this->controller($this->user(), $primaryHome);
        $body = ['primary_host_id' => '', 'primary_home_visibility' => 'private', 'return_to' => '/oauth/authorize'];
        $this->assertSame('/resources/profile/identity?success=primary_home_cleared&return=%2Foauth%2Fauthorize', $this->post($controller, $body)->getHeaderLine('Location'));
        $this->assertSame('/resources/profile/identity?error=primary_home_host_not_active&return=%2Foauth%2Fauthorize', $this->post($controller, $body)->getHeaderLine('Location'));
        $body['primary_host_id'] = 'x';
        $this->assertSame('/resources/profile/identity?error=primary_home_invalid&return=%2Foauth%2Fauthorize', $this->post($controller, $body)->getHeaderLine('Location'));
    }

    public function testUnsafeReturnToDropped(): void
    {
        $primaryHome = $this->createMock(PrimaryHome::class);
        $primaryHome->method('update')->willReturn(new PrimaryHomeResult(true, 'cleared', null, 'private'));
        $response = $this->post($this->controller($this->user(), $primaryHome), [
            'primary_host_id' => '', 'primary_home_visibility' => 'private', 'return_to' => '//evil.example',
        ]);
        $this->assertSame('/resources/profile/identity?success=primary_home_cleared', $response->getHeaderLine('Location'));
    }
}
