<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\ClientRepository;
use App\Services\CrmSyncService;
use RuntimeException;
use Throwable;

final class CrmSyncController
{
    public function __construct(
        private readonly ClientRepository $clients,
        private readonly CrmSyncService $crm,
    ) {
    }

    public function sync(): void
    {
        if (!$this->crm->isConfigured()) {
            $_SESSION['flash_error'] = 'CRM sync is not configured. Set CRM_API_URL and CRM_API_KEY.';

            \redirect('/clients');
        }

        try {
            $remoteClients = $this->crm->fetchClients();
        } catch (RuntimeException $exception) {
            $_SESSION['flash_error'] = $exception->getMessage();

            \redirect('/clients');
        } catch (Throwable $exception) {
            $_SESSION['flash_error'] = 'CRM sync failed. Please try again.';

            \redirect('/clients');
        }

        $existingByEmail = [];

        foreach ($this->clients->all() as $client) {
            $email = strtolower(trim((string) ($client['email'] ?? '')));

            if ($email === '') {
                continue;
            }

            $existingByEmail[$email] = $client;
        }

        $created = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($remoteClients as $remoteClient) {
            $email = strtolower(trim((string) ($remoteClient['email'] ?? '')));

            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $skipped++;
                continue;
            }

            $existing = $existingByEmail[$email] ?? null;
            $payload = $this->mergeClient($remoteClient, $existing);

            if ($existing === null) {
                try {
                    $this->clients->create($payload);
                    $created++;
                } catch (Throwable) {
                    $skipped++;
                }

                continue;
            }

            if ($this->clients->update((int) $existing['id'], $payload)) {
                $updated++;
            } else {
                $skipped++;
            }
        }

        if ($remoteClients === []) {
            $_SESSION['flash_success'] = 'CRM sync complete. No clients with valid email addresses were returned.';
        } else {
            $summary = [];

            if ($created > 0) {
                $summary[] = $created . ' added';
            }

            if ($updated > 0) {
                $summary[] = $updated . ' updated';
            }

            if ($skipped > 0) {
                $summary[] = $skipped . ' skipped';
            }

            $_SESSION['flash_success'] = 'CRM sync complete: ' . implode(', ', $summary) . '.';
        }

        \redirect('/clients');
    }

    /**
     * @param array<string, mixed> $remote
     * @param array<string, mixed>|null $existing
     * @return array<string, string>
     */
    private function mergeClient(array $remote, ?array $existing): array
    {
        $payload = [];

        foreach (['name', 'email', 'company', 'address', 'tax_id'] as $field) {
            $incoming = $remote[$field] ?? null;
            $value = is_string($incoming) ? trim($incoming) : '';

            if ($value === '' && $existing !== null) {
                $current = $existing[$field] ?? null;
                $value = is_string($current) ? trim($current) : '';
            }

            $payload[$field] = $value;
        }

        $payload['email'] = trim((string) ($remote['email'] ?? ''));

        return $payload;
    }
}
