<?php

declare(strict_types=1);

namespace Amtgard\IdP\Tests\Integration;

use PDO;

/**
 * Identity registry M7: synthetic seed + headless gate on the integ
 * stack (design §7). Seed refusals are fail-closed (flag, prod
 * issuer), the seeded account holds a source='synthetic' claim and
 * no policy claims, the gate drives login → authorize → approve →
 * token → userinfo asserting preferred_username, a simulated
 * first run exercises the claim gate, and password rotation works
 * by re-seeding. No test-login endpoint exists anywhere in this.
 */
final class SyntheticGateIntegTest extends IntegTestCase
{
    private const PASSWORD = 'integ-synthetic-pass';
    private const ROTATED_PASSWORD = 'integ-synthetic-pass-rotated';
    // >=32 alphanumeric: seeder entropy floor (adversarial blocker 4).
    private const CLIENT_SECRET = 'integSyntheticSecret0123456789abcdefABCDEF';

    public function testSeedRefusalsGateFlowClaimGateAndRotation(): void
    {
        // Fail-closed refusals write nothing.
        $noFlag = $this->runScript('bin/seed-synthetic.php', ['IDP_SYNTHETIC_SEED' => '']);
        $this->assertSame(1, $noFlag['exit']);
        $this->assertSame('seed_flag_missing', $noFlag['json']['reason'] ?? null);

        $prod = $this->runScript('bin/seed-synthetic.php', [
            'IDP_SYNTHETIC_SEED' => '1',
            'APP_URL' => 'https://idp.amtgard.com',
        ]);
        $this->assertSame(1, $prod['exit']);
        $this->assertSame('prod_issuer_forbidden', $prod['json']['reason'] ?? null);
        $this->assertNull($this->syntheticUserRow(), 'refused seed must not create the user');

        // Seed: user + synthetic claim + gated dev client, no policy claims.
        $seed = $this->runScript('bin/seed-synthetic.php', $this->seedEnv(self::PASSWORD));
        $this->assertSame(0, $seed['exit'], $seed['output']);
        $this->assertTrue($seed['json']['ok'] ?? false);
        $this->assertSame('created', $seed['json']['user'] ?? null);
        $this->assertSame('claimed', $seed['json']['claim'] ?? null);
        $this->assertSame('created', $seed['json']['client'] ?? null);
        $this->assertStringNotContainsString(self::PASSWORD, $seed['output']);
        $this->assertStringNotContainsString(self::CLIENT_SECRET, $seed['output']);

        $pdo = $this->pdo();
        $claim = $pdo->query(
            "SELECT status, source FROM username_claims WHERE username = 'synthetic-gate'",
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['status' => 'claimed', 'source' => 'synthetic'], $claim);
        $user = $this->syntheticUserRow();
        $this->assertNotNull($user);
        $this->assertSame('synthetic-gate', $user['username']);
        $policyClaims = (int) $pdo->query(
            'SELECT COUNT(*) FROM user_policy_claims WHERE user_id = ' . (int) $user['id'],
        )->fetchColumn();
        $this->assertSame(0, $policyClaims, 'synthetic account must hold no policy claims');
        $client = $pdo->query(
            "SELECT is_confidential, is_dev, requires_username_claim, iam_service
             FROM clients WHERE client_id = 'synthetic_gate'",
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(1, (int) $client['is_confidential']);
        $this->assertSame(1, (int) $client['is_dev']);
        $this->assertSame(1, (int) $client['requires_username_claim']);
        $this->assertNull($client['iam_service']);

        // Gate: claimed already, approve first time, then consented.
        $gate = $this->runScript('bin/synthetic-gate.php', $this->gateEnv(self::PASSWORD), [$this->integBaseUrl()]);
        $this->assertSame(0, $gate['exit'], $gate['output']);
        $this->assertTrue($gate['json']['ok'] ?? false);
        $this->assertSame('not_encountered', $gate['json']['claim_gate'] ?? null);
        $this->assertSame('encountered', $gate['json']['approve'] ?? null);
        $this->assertSame('synthetic-gate', $gate['json']['preferred_username'] ?? null);
        $this->assertSame('verified', $gate['json']['id_token_signature'] ?? null);
        $this->assertIsInt($gate['json']['registry_serial'] ?? null);
        $this->assertStringNotContainsString(self::PASSWORD, $gate['output']);
        $this->assertStringNotContainsString(self::CLIENT_SECRET, $gate['output']);

        $gateAgain = $this->runScript('bin/synthetic-gate.php', $this->gateEnv(self::PASSWORD), [$this->integBaseUrl()]);
        $this->assertSame(0, $gateAgain['exit'], $gateAgain['output']);
        $this->assertSame('already_consented', $gateAgain['json']['approve'] ?? null);

        // Simulated first run: unclaim + drop consent, gate must walk
        // the claim gate and approve interstitials.
        $pdo->exec("DELETE FROM username_claims WHERE username = 'synthetic-gate'");
        $pdo->exec('UPDATE users SET username = \'\' WHERE id = ' . (int) $user['id']);
        $stmt = $pdo->prepare('DELETE FROM user_client_authorizations WHERE user_identifier = ?');
        $stmt->execute([(string) $user['user_id']]);

        $firstRun = $this->runScript('bin/synthetic-gate.php', $this->gateEnv(self::PASSWORD), [$this->integBaseUrl()]);
        $this->assertSame(0, $firstRun['exit'], $firstRun['output']);
        $this->assertSame('encountered', $firstRun['json']['claim_gate'] ?? null);
        $this->assertSame('encountered', $firstRun['json']['approve'] ?? null);
        $this->assertSame('synthetic-gate', $firstRun['json']['preferred_username'] ?? null);

        // Gate reclaim above recorded source='self'; restore the
        // synthetic marker the seeder requires before it will
        // converge an existing account (blocker 4 fail-closed).
        $pdo->exec("UPDATE username_claims SET source = 'synthetic' WHERE username = 'synthetic-gate'");

        // Rotation by re-seed: new password works, old one is rejected.
        $rotate = $this->runScript('bin/seed-synthetic.php', $this->seedEnv(self::ROTATED_PASSWORD));
        $this->assertSame(0, $rotate['exit'], $rotate['output']);
        $this->assertSame('existing', $rotate['json']['user'] ?? null);
        $this->assertSame('rotated', $rotate['json']['password'] ?? null);
        $this->assertSame('unchanged', $rotate['json']['client'] ?? null);

        $gateRotated = $this->runScript(
            'bin/synthetic-gate.php',
            $this->gateEnv(self::ROTATED_PASSWORD),
            [$this->integBaseUrl()],
        );
        $this->assertSame(0, $gateRotated['exit'], $gateRotated['output']);
        $this->assertTrue($gateRotated['json']['ok'] ?? false);

        $gateOldPassword = $this->runScript(
            'bin/synthetic-gate.php',
            $this->gateEnv(self::PASSWORD),
            [$this->integBaseUrl()],
        );
        $this->assertSame(1, $gateOldPassword['exit']);
        $this->assertSame('login_rejected', $gateOldPassword['json']['reason'] ?? null);

        // Gate refuses a prod target before any HTTP.
        $gateProd = $this->runScript(
            'bin/synthetic-gate.php',
            $this->gateEnv(self::ROTATED_PASSWORD),
            ['https://idp.amtgard.com'],
        );
        $this->assertSame(1, $gateProd['exit']);
        $this->assertSame('prod_issuer_forbidden', $gateProd['json']['reason'] ?? null);
    }

    /** @return array<string, string> */
    private function seedEnv(string $password): array
    {
        return [
            'IDP_SYNTHETIC_SEED' => '1',
            'IDP_SYNTHETIC_PASSWORD' => $password,
            'IDP_SYNTHETIC_CLIENT_SECRET' => self::CLIENT_SECRET,
        ];
    }

    /** @return array<string, string> */
    private function gateEnv(string $password): array
    {
        return [
            'IDP_SYNTHETIC_PASSWORD' => $password,
            'IDP_SYNTHETIC_CLIENT_SECRET' => self::CLIENT_SECRET,
        ];
    }

    /**
     * @param array<string, string> $env
     * @param list<string> $args
     * @return array{exit: int, output: string, json: array<string, mixed>}
     */
    private function runScript(string $script, array $env, array $args = []): array
    {
        $root = dirname(__DIR__, 2);
        $processEnv = [
            'PATH' => (string) getenv('PATH'),
            'ENVIRONMENT' => 'DEV_INTEG',
            'APP_URL' => $this->integBaseUrl(),
        ];
        foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $key) {
            $value = getenv($key);
            if (is_string($value) && $value !== '') {
                $processEnv[$key] = $value;
            }
        }
        $processEnv = array_merge($processEnv, $env);

        $command = array_merge([PHP_BINARY, $root . '/' . $script], $args);
        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            $processEnv,
        );
        $this->assertIsResource($process, 'failed to start ' . $script);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        // CLI scripts may emit PHP warnings before the JSON line.
        $json = null;
        foreach (array_reverse(explode("\n", trim($stdout))) as $line) {
            if (str_starts_with(trim($line), '{')) {
                $json = json_decode(trim($line), true);
                break;
            }
        }

        return [
            'exit' => $exit,
            'output' => trim($stdout . "\n" . $stderr),
            'json' => is_array($json) ? $json : [],
        ];
    }

    /** @return array<string, mixed>|null */
    private function syntheticUserRow(): ?array
    {
        $row = $this->pdo()->query(
            "SELECT id, user_id, username FROM users WHERE email = 'synthetic@example.invalid'",
        )->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function pdo(): PDO
    {
        return new PDO(
            sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                (string) (getenv('DB_HOST') ?: '127.0.0.1'),
                (string) (getenv('DB_PORT') ?: '36307'),
                (string) (getenv('DB_NAME') ?: 'idp'),
            ),
            (string) (getenv('DB_USER') ?: 'idp'),
            (string) (getenv('DB_PASS') ?: 'secret'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }
}
