<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Services\Username;

use Amtgard\IdP\Services\Username\UsernameSearchRateLimiter;
use PHPUnit\Framework\TestCase;

final class UsernameSearchRateLimiterTest extends TestCase
{
    protected function setUp(): void
    {
        UsernameSearchRateLimiter::reset();
    }

    public function testFixedWindowPerClient(): void
    {
        $limiter = new UsernameSearchRateLimiter(2, 60);
        $this->assertTrue($limiter->allow('client-a', 1000));
        $this->assertTrue($limiter->allow('client-a', 1001));
        $this->assertFalse($limiter->allow('client-a', 1002));
        $this->assertTrue($limiter->allow('client-b', 1002), 'other clients unaffected');
        $this->assertTrue($limiter->allow('client-a', 1061), 'window rolls');
    }
}
