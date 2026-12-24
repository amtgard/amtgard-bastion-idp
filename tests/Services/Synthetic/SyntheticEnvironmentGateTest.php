<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Services\Synthetic;

use Amtgard\IdP\Services\Synthetic\SyntheticEnvironmentGate;
use Amtgard\IdP\Services\Synthetic\SyntheticSeedConfig;
use Amtgard\IdP\Tests\Support\CapturedIdpLogging;
use PHPUnit\Framework\TestCase;

/**
 * Identity registry M7: fail-closed synthetic environment gate
 * (design §7) — flag + issuer allowlist + never prod. Every
 * decision branch logs and is asserted.
 */
final class SyntheticEnvironmentGateTest extends TestCase
{
    private CapturedIdpLogging $capture;
    private SyntheticEnvironmentGate $gate;

    protected function setUp(): void
    {
        $this->capture = CapturedIdpLogging::create();
        $this->gate = new SyntheticEnvironmentGate($this->capture->idpLogging);
    }

    private function assertDecisionLogged(string $action, string $outcome): void
    {
        foreach ($this->capture->handler('security')->getRecords() as $record) {
            if ($record->message === 'synthetic environment gate decision'
                && ($record->context['action'] ?? null) === $action
                && ($record->context['outcome'] ?? null) === $outcome) {
                $this->addToAssertionCount(1);

                return;
            }
        }
        $this->fail("Missing gate decision log action={$action} outcome={$outcome}");
    }

    public function testSeedRequiresExplicitFlag(): void
    {
        foreach ([null, '', '0', 'true', 'yes'] as $flag) {
            $decision = $this->gate->seedDecision($flag, 'https://idp-dev.amtgard.com');
            $this->assertFalse($decision->ok);
            $this->assertSame('seed_flag_missing', $decision->reason);
            $this->assertNull($decision->host);
        }
        $this->assertDecisionLogged('seed', 'seed_flag_missing');
    }

    public function testSeedAllowsGammaAndLoopback(): void
    {
        $gamma = $this->gate->seedDecision('1', 'https://idp-dev.amtgard.com');
        $this->assertTrue($gamma->ok);
        $this->assertSame('allowed', $gamma->reason);
        $this->assertSame('idp-dev.amtgard.com', $gamma->host);

        foreach (['http://localhost:37087', 'https://localhost', 'http://127.0.0.1:37087'] as $url) {
            $this->assertTrue($this->gate->seedDecision('1', $url)->ok, $url);
        }
        $this->assertDecisionLogged('seed', 'allowed');
    }

    public function testProdIssuerAlwaysForbidden(): void
    {
        foreach (['https://idp.amtgard.com', 'https://IDP.AMTGARD.COM/'] as $url) {
            $decision = $this->gate->seedDecision('1', $url);
            $this->assertFalse($decision->ok);
            $this->assertSame('prod_issuer_forbidden', $decision->reason);
            $this->assertSame('idp.amtgard.com', $decision->host);
        }
        $this->assertDecisionLogged('seed', 'prod_issuer_forbidden');

        // The gate script target check refuses prod too, flag or not.
        $target = $this->gate->targetDecision('https://idp.amtgard.com');
        $this->assertFalse($target->ok);
        $this->assertSame('prod_issuer_forbidden', $target->reason);
        $this->assertDecisionLogged('gate_target', 'prod_issuer_forbidden');
    }

    public function testMissingInvalidAndUnlistedIssuersRefused(): void
    {
        $cases = [
            [null, 'issuer_missing'],
            ['', 'issuer_missing'],
            ['   ', 'issuer_missing'],
            ['idp-dev.amtgard.com', 'issuer_invalid'],
            ['https://user:pass@idp-dev.amtgard.com', 'issuer_invalid'],
            ['https://example.org', 'issuer_not_allowlisted'],
            ['https://idp-dev.amtgard.com.evil.example', 'issuer_not_allowlisted'],
            ['https://sub.idp-dev.amtgard.com', 'issuer_not_allowlisted'],
        ];
        foreach ($cases as [$url, $reason]) {
            $decision = $this->gate->seedDecision('1', $url);
            $this->assertFalse($decision->ok, (string) $url);
            $this->assertSame($reason, $decision->reason, (string) $url);
            $this->assertDecisionLogged('seed', $reason);
        }
    }

    public function testSchemeRules(): void
    {
        // Gamma over http is refused; loopback http is the integ stack.
        $decision = $this->gate->seedDecision('1', 'http://idp-dev.amtgard.com');
        $this->assertFalse($decision->ok);
        $this->assertSame('issuer_scheme_forbidden', $decision->reason);
        $this->assertDecisionLogged('seed', 'issuer_scheme_forbidden');

        $ftp = $this->gate->seedDecision('1', 'ftp://localhost');
        $this->assertSame('issuer_scheme_forbidden', $ftp->reason);
    }

    public function testGateWithoutLoggerStillDecides(): void
    {
        // bin/seed-synthetic.php refuses before container bootstrap.
        $gate = new SyntheticEnvironmentGate();
        $this->assertFalse($gate->seedDecision(null, 'https://idp-dev.amtgard.com')->ok);
        $this->assertTrue($gate->targetDecision('https://idp-dev.amtgard.com')->ok);
    }

    public function testSeedConfigDefaultsAndOverrides(): void
    {
        $config = SyntheticSeedConfig::fromEnv([], 'https://idp-dev.amtgard.com/');
        $this->assertSame('synthetic-gate', $config->username);
        $this->assertSame('synthetic@example.invalid', $config->email);
        $this->assertSame('', $config->password);
        $this->assertSame('synthetic_gate', $config->clientId);
        $this->assertSame('', $config->clientSecret);
        $this->assertSame(
            'https://idp-dev.amtgard.com/synthetic-gate/callback',
            $config->redirectUri,
        );

        $custom = SyntheticSeedConfig::fromEnv([
            'IDP_SYNTHETIC_USERNAME' => ' gate-bot ',
            'IDP_SYNTHETIC_EMAIL' => 'bot@example.invalid',
            'IDP_SYNTHETIC_PASSWORD' => 'pw',
            'IDP_SYNTHETIC_CLIENT_ID' => 'gate_bot',
            'IDP_SYNTHETIC_CLIENT_SECRET' => 'secret123',
            'IDP_SYNTHETIC_REDIRECT_URI' => 'http://localhost:37087/cb',
        ], 'http://localhost:37087');
        $this->assertSame('gate-bot', $custom->username);
        $this->assertSame('bot@example.invalid', $custom->email);
        $this->assertSame('pw', $custom->password);
        $this->assertSame('gate_bot', $custom->clientId);
        $this->assertSame('secret123', $custom->clientSecret);
        $this->assertSame('http://localhost:37087/cb', $custom->redirectUri);
    }
}
