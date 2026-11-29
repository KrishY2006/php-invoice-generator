<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

final class CrmSyncService
{
    private const MAX_RESPONSE_BYTES = 10 * 1024 * 1024;

    private const MAX_CLIENTS = 5000;

    private const CONNECT_TIMEOUT_SECONDS = 10;

    private const TIMEOUT_SECONDS = 60;

    private readonly string $apiUrl;

    private readonly string $apiKey;

    public function __construct(?string $apiUrl = null, ?string $apiKey = null)
    {
        $this->apiUrl = trim($apiUrl ?? self::environmentValue('CRM_API_URL') ?? '');
        $this->apiKey = trim($apiKey ?? self::environmentValue('CRM_API_KEY') ?? '');
    }

    public function isConfigured(): bool
    {
        return $this->apiUrl !== '' && $this->apiKey !== '';
    }

    /**
     * @return array<int, array{
     *     name: string,
     *     email: string,
     *     company: string|null,
     *     address: string|null,
     *     tax_id: string|null
     * }>
     */
    public function fetchClients(): array
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('CRM sync is not configured. Set CRM_API_URL and CRM_API_KEY.');
        }

        if (filter_var($this->apiUrl, FILTER_VALIDATE_URL) === false) {
            throw new RuntimeException('CRM_API_URL is not a valid URL.');
        }

        $scheme = strtolower((string) parse_url($this->apiUrl, PHP_URL_SCHEME));

        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException('CRM_API_URL must use HTTP or HTTPS.');
        }

        $authorization = preg_match('/^(?:Bearer|Token)\s+/i', $this->apiKey) === 1
            ? $this->apiKey
            : 'Bearer ' . $this->apiKey;

        $curl = curl_init();

        if ($curl === false) {
            throw new RuntimeException('The CRM request could not be started.');
        }

        curl_setopt_array($curl, [
            CURLOPT_URL => $this->apiUrl,
            CURLOPT_HTTPGET => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'PHP-Invoice-Generator/1.0',
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Authorization: ' . $authorization,
                'Expect:',
            ],
        ]);

        $body = curl_exec($curl);
        $curlError = curl_error($curl);
        $statusCode = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        if (PHP_VERSION_ID < 80000) {
            curl_close($curl);
        }

        if ($body === false) {
            throw new RuntimeException(
                $curlError === ''
                    ? 'The CRM API could not be reached.'
                    : 'The CRM API could not be reached. Please try again.'
            );
        }

        if (strlen($body) > self::MAX_RESPONSE_BYTES) {
            throw new RuntimeException('The CRM API returned an oversized response.');
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            throw new RuntimeException(sprintf('The CRM API returned HTTP %d.', $statusCode));
        }

        $decoded = json_decode($body, true);

        if (is_string($decoded)) {
            $decoded = json_decode($this->stripCodeFence($decoded), true);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('The CRM API returned an invalid response.');
        }

        $records = $this->extractClientList($decoded, 0);

        if ($records === null) {
            throw new RuntimeException('The CRM API did not return a list of clients.');
        }

        return $this->normalizeClients($records);
    }

    /**
     * @param array<mixed> $payload
     * @return array<int, mixed>|null
     */
    private function extractClientList(array $payload, int $depth): ?array
    {
        if ($depth > 8) {
            return null;
        }

        if (array_is_list($payload)) {
            return $this->looksLikeClientList($payload) ? $payload : null;
        }

        $listKeys = ['data', 'clients', 'results', 'records', 'items', 'contacts', 'customers', 'rows', 'payload'];

        foreach ($listKeys as $key) {
            if (!array_key_exists($key, $payload)) {
                continue;
            }

            $value = $payload[$key];

            if (is_array($value) && $value === []) {
                return [];
            }

            if (!is_array($value)) {
                continue;
            }

            $found = $this->extractClientList($value, $depth + 1);

            if ($found !== null) {
                return $found;
            }
        }

        if ($this->looksLikeClient($payload)) {
            return [$payload];
        }

        foreach ($payload as $value) {
            if (!is_array($value)) {
                continue;
            }

            $found = $this->extractClientList($value, $depth + 1);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param array<int, mixed> $items
     */
    private function looksLikeClientList(array $items): bool
    {
        foreach ($items as $item) {
            if (is_array($item) && $this->looksLikeClient($item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $item
     */
    private function looksLikeClient(array $item): bool
    {
        $keys = [
            'email',
            'email_address',
            'emailAddress',
            'primary_email',
            'primaryEmail',
            'contact_email',
            'contactEmail',
            'name',
            'full_name',
            'fullName',
            'first_name',
            'firstName',
            'company',
            'company_name',
            'companyName',
            'organization',
        ];

        foreach ($keys as $key) {
            if (array_key_exists($key, $item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, mixed> $records
     * @return array<int, array{
     *     name: string,
     *     email: string,
     *     company: string|null,
     *     address: string|null,
     *     tax_id: string|null
     * }>
     */
    private function normalizeClients(array $records): array
    {
        $clients = [];
        $seenEmails = [];

        foreach (array_slice($records, 0, self::MAX_CLIENTS) as $record) {
            if (!is_array($record)) {
                continue;
            }

            $email = $this->stringValue(
                $record['email']
                    ?? $record['email_address']
                    ?? $record['emailAddress']
                    ?? $record['primary_email']
                    ?? $record['primaryEmail']
                    ?? $record['contact_email']
                    ?? $record['contactEmail']
                    ?? '',
                255
            );

            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }

            $emailKey = strtolower($email);

            if (isset($seenEmails[$emailKey])) {
                continue;
            }

            $seenEmails[$emailKey] = true;

            $company = $this->stringValue(
                $record['company']
                    ?? $record['company_name']
                    ?? $record['companyName']
                    ?? $record['organization']
                    ?? $record['organisation']
                    ?? '',
                255
            );

            $name = $this->stringValue(
                $record['name']
                    ?? $record['full_name']
                    ?? $record['fullName']
                    ?? $record['display_name']
                    ?? $record['displayName']
                    ?? '',
                255
            );

            if ($name === '') {
                $firstName = $this->stringValue(
                    $record['first_name']
                        ?? $record['firstName']
                        ?? $record['given_name']
                        ?? '',
                    120
                );
                $lastName = $this->stringValue(
                    $record['last_name']
                        ?? $record['lastName']
                        ?? $record['family_name']
                        ?? '',
                    120
                );
                $name = trim($firstName . ' ' . $lastName);
            }

            if ($name === '') {
                $name = $company;
            }

            if ($name === '') {
                $localPart = strstr($email, '@', true);
                $name = is_string($localPart) && $localPart !== '' ? $localPart : $email;
            }

            $address = $this->addressValue(
                $record['address']
                    ?? $record['billing_address']
                    ?? $record['billingAddress']
                    ?? $record['address_line']
                    ?? $record['addressLine']
                    ?? $record['street']
                    ?? ''
            );

            $taxId = $this->stringValue(
                $record['tax_id']
                    ?? $record['taxId']
                    ?? $record['vat_number']
                    ?? $record['vatNumber']
                    ?? $record['vat']
                    ?? $record['gst_number']
                    ?? $record['gstNumber']
                    ?? '',
                100
            );

            $clients[] = [
                'name' => $this->stringValue($name, 255),
                'email' => $email,
                'company' => $company === '' ? null : $company,
                'address' => $address === '' ? null : $address,
                'tax_id' => $taxId === '' ? null : $taxId,
            ];
        }

        return $clients;
    }

    private function addressValue(mixed $value): string
    {
        if (is_string($value)) {
            return $this->stringValue($value, 1000);
        }

        if (!is_array($value)) {
            return '';
        }

        $parts = [];

        foreach ([
            'line1',
            'line_1',
            'address_line_1',
            'addressLine1',
            'street',
            'line2',
            'line_2',
            'address_line_2',
            'addressLine2',
            'city',
            'state',
            'province',
            'region',
            'postal_code',
            'postalCode',
            'zip',
            'zip_code',
            'country',
        ] as $key) {
            if (isset($value[$key]) && is_string($value[$key]) && trim($value[$key]) !== '') {
                $parts[] = trim($value[$key]);
            }
        }

        if ($parts === []) {
            foreach ($value as $part) {
                if (is_string($part) && trim($part) !== '') {
                    $parts[] = trim($part);
                }
            }
        }

        return $this->stringValue(implode(', ', array_values(array_unique($parts))), 1000);
    }

    private function stringValue(mixed $value, int $maxLength): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return '';
        }

        $value = trim((string) $value);

        if ($value === '') {
            return '';
        }

        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $maxLength, 'UTF-8');
        }

        return substr($value, 0, $maxLength);
    }

    private function stripCodeFence(string $text): string
    {
        $text = trim($text);

        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $text, $matches) === 1) {
            return trim($matches[1]);
        }

        return $text;
    }

    private static function environmentValue(string $key): ?string
    {
        foreach ([
            getenv($key),
            $_ENV[$key] ?? null,
            $_SERVER[$key] ?? null,
        ] as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }
}
