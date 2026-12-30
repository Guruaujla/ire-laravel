<?php

declare(strict_types=1);

namespace Ezee\IntegrationRuntime\Laravel\Console;

use Ezee\IntegrationRuntime\Accounting;
use Ezee\IntegrationRuntime\Client;
use Ezee\IntegrationRuntime\Exception\RuntimeProblemException;
use Ezee\IntegrationRuntime\Jobs;
use Illuminate\Console\Command;

/** Proves configuration and signing with read-only calls. Never writes. */
final class CheckCommand extends Command
{
    protected $signature = 'integration-runtime:check {--tenant= : Runtime tenant_id to prove tenant scope and report its accounting connection}';

    protected $description = 'Check Integration Runtime connectivity, credentials and signing (read-only)';

    public function handle(Client $client, Jobs $jobs, Accounting $accounting): int
    {
        $health = $client->send('GET', '/v1/health');
        if ($health->getStatusCode() !== 200) {
            $this->error('Runtime unreachable: GET /v1/health returned HTTP ' . $health->getStatusCode());

            return self::FAILURE;
        }
        $this->info('Runtime reachable.');

        // A signed lookup of a tenant that does not exist: 404 tenant.not_found
        // proves app, key, secret and clock; 401 means signing or credentials.
        $probe = $client->send('GET', '/v1/tenants/by-external-id/integration-runtime-check');
        $status = $probe->getStatusCode();
        if ($status === 401) {
            $this->error('Signature rejected (HTTP 401). Check INTEGRATION_RUNTIME_APP_ID, _KEY_ID, _SECRET and the server clock.');

            return self::FAILURE;
        }
        if ($status === 403) {
            $this->error('Signed request refused (HTTP 403). Ask the operator to provision this app and key.');

            return self::FAILURE;
        }
        // Only a lookup answer proves signing. A 429 can come from the
        // pre-auth shield and a 5xx proves nothing, so neither confirms setup.
        $code = null;
        $decoded = json_decode((string) $probe->getBody(), true);
        if (is_array($decoded) && is_string($decoded['code'] ?? null)) {
            $code = $decoded['code'];
        }
        if ($status !== 200 && ! ($status === 404 && $code === 'tenant.not_found')) {
            $this->error('Signing not confirmed: HTTP ' . $status . ($code !== null ? ' ' . $code : '') . '. Retry later; this is not proof of a working setup.');

            return self::FAILURE;
        }
        // The probe asks for a customer that does not exist, so 404 is the usual good answer.
        $this->info('Signed request accepted: URL, app, key and secret are correct.');

        $tenant = $this->option('tenant');
        if (is_string($tenant) && $tenant !== '') {
            try {
                $jobs->list($tenant, ['limit' => 1]);
                $this->info('Tenant scope OK for ' . $tenant . '.');
            } catch (RuntimeProblemException $e) {
                $this->error('Tenant read failed: HTTP ' . $e->httpStatus . ' ' . $e->problemCode);

                return self::FAILURE;
            }
            $this->reportAccountingConnection($accounting, $tenant);
        }

        return self::SUCCESS;
    }

    /**
     * Report, not enforce: a tenant that has not connected yet is a normal
     * state, so only the setup check above decides the exit code.
     */
    private function reportAccountingConnection(Accounting $accounting, string $tenant): void
    {
        try {
            $body = $accounting->providers($tenant);
        } catch (RuntimeProblemException $e) {
            $this->warn('Accounting providers read failed: HTTP ' . $e->httpStatus . ' ' . $e->problemCode);

            return;
        } catch (\Throwable $e) {
            // An unreadable response is reported too; it never fails the command.
            $this->warn('Accounting providers read failed: ' . $e->getMessage());

            return;
        }
        $state = is_string($body['connection_state'] ?? null) ? $body['connection_state'] : 'unknown';
        $connection = is_array($body['connection'] ?? null) ? $body['connection'] : [];
        if ($state === 'connected') {
            $this->info(sprintf(
                'Accounting connection: %s (%s).',
                is_string($connection['connection_id'] ?? null) ? $connection['connection_id'] : '?',
                is_string($connection['provider_key'] ?? null) ? $connection['provider_key'] : '?',
            ));
        } elseif ($state === 'none') {
            $this->warn('Accounting connection: none. The tenant has not connected a provider yet.');
        } elseif ($state === 'multiple') {
            $this->warn('Accounting connection: multiple. Writes are refused until the tenant has exactly one; disconnect the extra one.');
        } else {
            $this->warn('Accounting connection: ' . $state . ' (not recognised by this package version).');
        }
    }
}
