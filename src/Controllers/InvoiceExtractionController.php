<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\InvoiceExtractor;
use RuntimeException;
use Throwable;

final class InvoiceExtractionController
{
    private const MAX_FILE_BYTES = 10 * 1024 * 1024;

    public function __construct(private readonly InvoiceExtractor $extractor)
    {
    }

    public function extract(): void
    {
        if (!$this->extractor->isConfigured()) {
            $this->respond(503, [
                'success' => false,
                'error' => 'Invoice extraction is not configured. Set EXTRACTION_API_URL and EXTRACTION_API_KEY.',
            ]);

            return;
        }

        $file = $_FILES['invoice_file'] ?? null;

        if (!is_array($file)) {
            $this->respond(400, [
                'success' => false,
                'error' => 'Upload an invoice file to extract.',
            ]);

            return;
        }

        $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

        if ($uploadError === UPLOAD_ERR_NO_FILE) {
            $this->respond(400, [
                'success' => false,
                'error' => 'Upload an invoice file to extract.',
            ]);

            return;
        }

        if ($uploadError !== UPLOAD_ERR_OK) {
            $this->respond(400, [
                'success' => false,
                'error' => $this->uploadErrorMessage($uploadError),
            ]);

            return;
        }

        $tmpName = (string) ($file['tmp_name'] ?? '');

        if ($tmpName === '' || !is_uploaded_file($tmpName)) {
            $this->respond(400, [
                'success' => false,
                'error' => 'The uploaded invoice file could not be verified.',
            ]);

            return;
        }

        $size = filesize($tmpName);

        if ($size === false || $size <= 0) {
            $this->respond(400, [
                'success' => false,
                'error' => 'The uploaded invoice file is empty or unreadable.',
            ]);

            return;
        }

        if ($size > self::MAX_FILE_BYTES) {
            $this->respond(413, [
                'success' => false,
                'error' => 'The invoice file must be 10 MB or smaller.',
            ]);

            return;
        }

        try {
            $data = $this->extractor->extract(
                $tmpName,
                null,
                (string) ($file['name'] ?? 'invoice')
            );

            $this->respond(200, [
                'success' => true,
                'data' => $data,
            ]);
        } catch (RuntimeException $exception) {
            $this->respond(502, [
                'success' => false,
                'error' => $exception->getMessage(),
            ]);
        } catch (Throwable $exception) {
            $this->respond(500, [
                'success' => false,
                'error' => 'Invoice extraction failed. Please try again.',
            ]);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function respond(int $statusCode, array $payload): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        echo json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    private function uploadErrorMessage(int $error): string
    {
        return match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The invoice file is too large for this server.',
            UPLOAD_ERR_PARTIAL => 'The invoice upload was incomplete. Please try again.',
            UPLOAD_ERR_NO_TMP_DIR => 'The server upload directory is missing.',
            UPLOAD_ERR_CANT_WRITE => 'The server could not write the uploaded invoice file.',
            UPLOAD_ERR_EXTENSION => 'A server extension stopped the invoice upload.',
            default => 'The invoice upload failed.',
        };
    }
}
