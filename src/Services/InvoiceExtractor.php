<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

final class InvoiceExtractor
{
    private const MAX_FILE_BYTES = 10 * 1024 * 1024;

    private const MAX_RESPONSE_BYTES = 5 * 1024 * 1024;

    private const CONNECT_TIMEOUT_SECONDS = 10;

    private const TIMEOUT_SECONDS = 60;

    private const DEFAULT_API_URL = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent';

    private const DEFAULT_MODEL = 'gemini-2.5-flash';

    private const ALLOWED_MIME_TYPES = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    private const PROMPT = <<<'PROMPT'
Extract the invoice data from the attached invoice file.
Return only a single JSON object with no markdown, code fences, or commentary, using exactly this shape:
{
  "client_name": "string",
  "client_email": "string",
  "line_items": [
    { "description": "string", "quantity": 0, "price": 0 }
  ],
  "tax_rate": 0
}
Rules:
- Use an empty string when a value is unknown.
- "quantity" and "price" must be plain numbers without currency symbols or thousands separators.
- "price" is the unit price for one item.
- "tax_rate" is a percentage between 0 and 100 (for example 18 for 18%).
- Do not invent line items or totals.
PROMPT;

    private readonly string $apiUrl;

    private readonly string $apiKey;

    private readonly string $model;

    public function __construct(?string $apiUrl = null, ?string $apiKey = null, ?string $model = null)
    {
        $this->apiUrl = trim(
            $apiUrl
                ?? self::environmentValue('EXTRACTION_API_URL')
                ?? self::DEFAULT_API_URL
        );
        $this->apiKey = trim($apiKey ?? self::environmentValue('EXTRACTION_API_KEY') ?? '');

        $model = trim($model ?? self::environmentValue('EXTRACTION_API_MODEL') ?? '');
        $this->model = $model === '' ? self::DEFAULT_MODEL : $model;
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '';
    }

    /**
     * @return array{
     *     client_name: string,
     *     client_email: string,
     *     line_items: array<int, array{description: string, quantity: float, price: float}>,
     *     tax_rate: float
     * }
     */
    public function extract(string $filePath, ?string $mimeType = null, ?string $originalName = null): array
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('Invoice extraction is not configured. Set EXTRACTION_API_KEY.');
        }

        if (filter_var($this->apiUrl, FILTER_VALIDATE_URL) === false) {
            throw new RuntimeException('EXTRACTION_API_URL is not a valid URL.');
        }

        $scheme = strtolower((string) parse_url($this->apiUrl, PHP_URL_SCHEME));

        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException('EXTRACTION_API_URL must use HTTP or HTTPS.');
        }

        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new RuntimeException('The uploaded invoice file could not be read.');
        }

        $size = filesize($filePath);

        if ($size === false || $size <= 0) {
            throw new RuntimeException('The uploaded invoice file is empty.');
        }

        if ($size > self::MAX_FILE_BYTES) {
            throw new RuntimeException('The invoice file must be 10 MB or smaller.');
        }

        $mimeType = $this->detectMimeType($filePath, $mimeType);
        $contents = file_get_contents($filePath);

        if ($contents === false || $contents === '') {
            throw new RuntimeException('The uploaded invoice file could not be read.');
        }

        $requestBody = [
            'contents' => [
                [
                    'parts' => [
                        [
                            'text' => self::PROMPT,
                        ],
                        [
                            'inlineData' => [
                                'mimeType' => $mimeType,
                                'data' => base64_encode($contents),
                            ],
                        ],
                    ],
                ],
            ],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'temperature' => 0,
            ],
        ];

        $jsonBody = json_encode(
            $requestBody,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );

        $url = rtrim($this->apiUrl, '?&');
        $separator = str_contains($url, '?') ? '&' : '?';
        $url .= $separator . 'key=' . rawurlencode($this->apiKey);

        $curl = curl_init();

        if ($curl === false) {
            throw new RuntimeException('The invoice extraction request could not be started.');
        }

        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $jsonBody,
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
                'Content-Type: application/json',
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
                    ? 'The invoice extraction service could not be reached.'
                    : 'The invoice extraction service could not be reached. Please try again.'
            );
        }

        if (strlen($body) > self::MAX_RESPONSE_BYTES) {
            throw new RuntimeException('The invoice extraction service returned an oversized response.');
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            throw new RuntimeException(sprintf(
                'The invoice extraction service returned HTTP %d: %s',
                $statusCode,
                $body
            ));
        }

        return $this->normalizePayload($this->decodeResponse($body));
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeResponse(string $body): array
    {
        $decoded = json_decode($body, true);

        if (is_string($decoded)) {
            $decoded = json_decode($this->stripCodeFence($decoded), true);
        }

        if (!is_array($decoded)) {
            $decoded = $this->jsonObjectFromText($body);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('The invoice extraction service returned an invalid response.');
        }

        return $this->unwrapPayload($decoded, 0);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function unwrapPayload(array $payload, int $depth): array
    {
        if ($depth > 8) {
            throw new RuntimeException('The invoice extraction service returned an unreadable response.');
        }

        if ($this->looksLikeInvoice($payload)) {
            return $payload;
        }

        $candidates = [];

        foreach (['data', 'result', 'response', 'message', 'content', 'text', 'output', 'candidates'] as $key) {
            if (array_key_exists($key, $payload)) {
                $candidates[] = $payload[$key];
            }
        }

        if (isset($payload['choices'][0])) {
            $candidates[] = $payload['choices'][0];
        }

        foreach ($payload as $value) {
            if (is_array($value)) {
                $candidates[] = $value;
            }
        }

        foreach ($candidates as $candidate) {
            $found = $this->decodeEmbedded($candidate, $depth + 1);

            if ($found !== null) {
                return $found;
            }
        }

        throw new RuntimeException('The invoice extraction service did not return invoice data.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeEmbedded(mixed $value, int $depth): ?array
    {
        if ($depth > 8) {
            return null;
        }

        if (is_string($value)) {
            $decoded = json_decode($this->stripCodeFence($value), true);

            if (is_array($decoded)) {
                if ($this->looksLikeInvoice($decoded)) {
                    return $decoded;
                }

                foreach ($decoded as $nested) {
                    $found = $this->decodeEmbedded($nested, $depth + 1);

                    if ($found !== null) {
                        return $found;
                    }
                }
            }

            $fromText = $this->jsonObjectFromText($value);

            if ($fromText !== null) {
                if ($this->looksLikeInvoice($fromText)) {
                    return $fromText;
                }

                foreach ($fromText as $nested) {
                    $found = $this->decodeEmbedded($nested, $depth + 1);

                    if ($found !== null) {
                        return $found;
                    }
                }
            }

            return null;
        }

        if (!is_array($value)) {
            return null;
        }

        if ($this->looksLikeInvoice($value)) {
            return $value;
        }

        $text = $this->textFromBlocks($value);

        if ($text !== null) {
            $decoded = json_decode($this->stripCodeFence($text), true);

            if (is_array($decoded) && $this->looksLikeInvoice($decoded)) {
                return $decoded;
            }

            $fromText = $this->jsonObjectFromText($text);

            if ($fromText !== null && $this->looksLikeInvoice($fromText)) {
                return $fromText;
            }
        }

        foreach ($value as $nested) {
            $found = $this->decodeEmbedded($nested, $depth + 1);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function looksLikeInvoice(array $payload): bool
    {
        foreach ([
            'client_name',
            'clientName',
            'client_email',
            'clientEmail',
            'line_items',
            'lineItems',
            'items',
        ] as $key) {
            if (array_key_exists($key, $payload)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int|string, mixed> $blocks
     */
    private function textFromBlocks(array $blocks): ?string
    {
        $texts = [];

        foreach ($blocks as $block) {
            if (is_string($block)) {
                $texts[] = $block;
                continue;
            }

            if (!is_array($block)) {
                continue;
            }

            if (isset($block['text']) && is_string($block['text'])) {
                $texts[] = $block['text'];
                continue;
            }

            if (isset($block['content']) && is_array($block['content'])) {
                $nested = $this->textFromBlocks($block['content']);

                if ($nested !== null) {
                    $texts[] = $nested;
                }
            }
        }

        if ($texts === []) {
            return null;
        }

        return implode("\n", $texts);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function jsonObjectFromText(string $text): ?array
    {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');

        if ($start === false || $end === false || $end <= $start) {
            return null;
        }

        $decoded = json_decode(substr($text, $start, $end - $start + 1), true);

        return is_array($decoded) ? $decoded : null;
    }

    private function stripCodeFence(string $text): string
    {
        $text = trim($text);

        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $text, $matches) === 1) {
            return trim($matches[1]);
        }

        return $text;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{
     *     client_name: string,
     *     client_email: string,
     *     line_items: array<int, array{description: string, quantity: float, price: float}>,
     *     tax_rate: float
     * }
     */
    private function normalizePayload(array $payload): array
    {
        $clientName = $this->stringValue(
            $payload['client_name']
                ?? $payload['clientName']
                ?? $payload['customer_name']
                ?? $payload['customerName']
                ?? '',
            255
        );

        $clientEmail = $this->stringValue(
            $payload['client_email']
                ?? $payload['clientEmail']
                ?? $payload['customer_email']
                ?? $payload['customerEmail']
                ?? '',
            255
        );

        if ($clientEmail !== '' && filter_var($clientEmail, FILTER_VALIDATE_EMAIL) === false) {
            $clientEmail = '';
        }

        $taxRate = $this->numberValue(
            $payload['tax_rate']
                ?? $payload['taxRate']
                ?? $payload['tax']
                ?? 0,
            0.0,
            100.0,
            0.0
        );

        $rawItems = $payload['line_items']
            ?? $payload['lineItems']
            ?? $payload['items']
            ?? [];

        if (!is_array($rawItems)) {
            $rawItems = [];
        }

        $lineItems = [];

        foreach (array_slice(array_values($rawItems), 0, 100) as $rawItem) {
            if (!is_array($rawItem)) {
                continue;
            }

            $description = $this->stringValue(
                $rawItem['description']
                    ?? $rawItem['name']
                    ?? $rawItem['item']
                    ?? $rawItem['label']
                    ?? '',
                500
            );

            $quantity = $this->numberValue(
                $rawItem['quantity']
                    ?? $rawItem['qty']
                    ?? $rawItem['amount']
                    ?? 1,
                0.01,
                1_000_000_000.0,
                1.0
            );

            $price = $this->numberValue(
                $rawItem['price']
                    ?? $rawItem['unit_price']
                    ?? $rawItem['unitPrice']
                    ?? $rawItem['rate']
                    ?? 0,
                0.0,
                1_000_000_000_000.0,
                0.0
            );

            if ($description === '' && $price <= 0.0) {
                continue;
            }

            $lineItems[] = [
                'description' => $description,
                'quantity' => round($quantity, 2),
                'price' => round($price, 2),
            ];
        }

        return [
            'client_name' => $clientName,
            'client_email' => $clientEmail,
            'line_items' => $lineItems,
            'tax_rate' => round($taxRate, 2),
        ];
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

    private function numberValue(mixed $value, float $minimum, float $maximum, float $default): float
    {
        if (is_int($value) || is_float($value)) {
            $number = (float) $value;
        } elseif (is_string($value)) {
            $normalized = str_replace([',', ' ', '%'], '', trim($value));
            $normalized = preg_replace('/[^0-9.+\-]/', '', $normalized) ?? '';

            if (
                $normalized === ''
                || !is_numeric($normalized)
                || in_array($normalized, ['.', '+', '-'], true)
            ) {
                return $default;
            }

            $number = (float) $normalized;
        } else {
            return $default;
        }

        if (!is_finite($number)) {
            return $default;
        }

        return max($minimum, min($maximum, $number));
    }

    private function detectMimeType(string $filePath, ?string $provided): string
    {
        $header = @file_get_contents($filePath, false, null, 0, 8);

        if (is_string($header) && str_starts_with($header, '%PDF-')) {
            return 'application/pdf';
        }

        if (is_string($provided) && $provided !== '') {
            $provided = strtolower(trim(explode(';', $provided)[0]));

            if (array_key_exists($provided, self::ALLOWED_MIME_TYPES)) {
                return $provided;
            }
        }

        $imageInfo = @getimagesize($filePath);

        if (
            is_array($imageInfo)
            && isset($imageInfo['mime'])
            && is_string($imageInfo['mime'])
            && array_key_exists($imageInfo['mime'], self::ALLOWED_MIME_TYPES)
        ) {
            return $imageInfo['mime'];
        }

        throw new RuntimeException('Upload a PDF, JPEG, PNG, WebP, or GIF invoice file.');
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
