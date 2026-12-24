<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config;
use App\Middleware\Auth;
use App\Repositories\InvoiceRepository;
use App\Repositories\SettingsRepository;
use RuntimeException;

final class DashboardController
{
    public function __construct(
        private readonly Config $config,
        private readonly InvoiceRepository $invoices,
        private readonly SettingsRepository $settings,
    ) {
    }

    public function index(): void
    {
        $profile = $this->settings->get();

        render($this->config->basePath(), 'dashboard', [
            'title' => 'Dashboard',
            'active' => 'dashboard',
            'email' => Auth::userEmail() ?? 'Admin',
            'summary' => $this->invoices->summary(gmdate('Y-m'), date('Y-m-d')),
            'currency' => strtoupper((string) ($profile['currency'] ?? 'USD')),
        ]);
    }

    public function exportCsv(): void
    {
        $output = fopen('php://output', 'w');

        if ($output === false) {
            throw new RuntimeException('Unable to open the CSV output stream.');
        }

        $filename = 'invoices-' . date('Y-m-d') . '.csv';

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');

        fputcsv($output, [
            csvSafe('Invoice Number'),
            csvSafe('Status'),
            csvSafe('Issue Date'),
            csvSafe('Due Date'),
            csvSafe('Currency'),
            csvSafe('Client'),
            csvSafe('Company'),
            csvSafe('Subtotal'),
            csvSafe('Discount'),
            csvSafe('Tax'),
            csvSafe('Total'),
            csvSafe('Paid At'),
            csvSafe('Created At'),
            csvSafe('Notes'),
        ], ',', '"', '');

        foreach ($this->invoices->exportRows() as $invoice) {
            fputcsv($output, [
                csvSafe((string) ($invoice['invoice_number'] ?? '')),
                csvSafe((string) ($invoice['status'] ?? '')),
                csvSafe((string) ($invoice['issue_date'] ?? '')),
                csvSafe((string) ($invoice['due_date'] ?? '')),
                csvSafe((string) ($invoice['currency'] ?? '')),
                csvSafe((string) ($invoice['client_name'] ?? '')),
                csvSafe((string) ($invoice['client_company'] ?? '')),
                $this->amount($invoice['subtotal_cents'] ?? 0),
                $this->amount($invoice['discount_cents'] ?? 0),
                $this->amount($invoice['tax_cents'] ?? 0),
                $this->amount($invoice['total_cents'] ?? 0),
                csvSafe((string) ($invoice['paid_at'] ?? '')),
                csvSafe((string) ($invoice['created_at'] ?? '')),
                csvSafe((string) ($invoice['notes'] ?? '')),
            ], ',', '"', '');
        }

        fclose($output);
    }

    private function amount(mixed $cents): string
    {
        return number_format(((int) $cents) / 100, 2, '.', '');
    }
}
