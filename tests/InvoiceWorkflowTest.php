<?php

declare(strict_types=1);

namespace Tests;

use App\Database;
use App\Repositories\ClientRepository;
use App\Repositories\InvoiceRepository;
use App\Repositories\SettingsRepository;
use App\Services\InvoiceDocument;
use App\Services\InvoiceNumber;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/src/helpers.php';

final class InvoiceWorkflowTest extends TestCase
{
    private \PDO $pdo;
    private InvoiceRepository $invoices;
    private ClientRepository $clients;
    private SettingsRepository $settings;

    protected function setUp(): void
    {
        $database = new Database(':memory:', dirname(__DIR__) . '/database/schema.sql');
        $this->pdo = $database->pdo();
        $this->invoices = new InvoiceRepository($this->pdo, new InvoiceNumber($this->pdo));
        $this->clients = new ClientRepository($this->pdo);
        $this->settings = new SettingsRepository($this->pdo);
    }

    public function testInvoiceNumbersNeverRepeatAfterVoiding(): void
    {
        $clientId = $this->createClient();

        $first = $this->createDraft($clientId, 'INV', '2026-01-01');
        $this->assertSame('INV-2026-0001', $first['invoice_number']);

        $this->assertTrue($this->invoices->markVoided($first['id']));

        $second = $this->createDraft($clientId, 'INV', '2026-01-02');
        $this->assertSame('INV-2026-0002', $second['invoice_number']);
        $this->assertNotSame($first['invoice_number'], $second['invoice_number']);
    }

    public function testSentInvoiceSnapshotDoesNotChangeAfterClientEdit(): void
    {
        $clientId = $this->clients->create([
            'name' => 'Acme Co',
            'email' => 'billing@acme.test',
            'company' => 'Acme',
            'address' => "1 Old Street\nOldtown",
            'tax_id' => 'TAX-1',
        ]);

        $invoice = $this->createDraft($clientId, 'INV', '2026-02-01');
        $invoiceId = $invoice['id'];

        $client = $this->clients->find($clientId);
        $this->settings->save([
            'name' => 'My Biz',
            'email' => 'me@biz.test',
            'phone' => '',
            'website' => '',
            'address' => 'Biz Address',
            'tax_id' => '',
            'bank_details' => '',
            'logo_path' => '',
            'currency' => 'USD',
            'invoice_prefix' => 'INV',
            'default_tax_rate' => '0.00',
            'payment_terms' => 'Due in 30 days',
            'footer_note' => '',
        ]);
        $this->assertTrue($this->invoices->markSent($invoiceId, $client, $this->settings->get()));

        $this->clients->update($clientId, [
            'name' => 'Acme Co',
            'email' => 'billing@acme.test',
            'company' => 'Acme',
            'address' => "99 New Avenue\nNewtown",
            'tax_id' => 'TAX-1',
        ]);

        $document = new InvoiceDocument($this->invoices, $this->clients, $this->settings);
        $sent = $document->find($invoiceId);

        $this->assertNotNull($sent);
        $this->assertSame("1 Old Street\nOldtown", $sent['client']['address']);
        $this->assertSame('INV-2026-0001', $sent['invoice_number']);
    }

    public function testDraftEditUpdatesItemsAndTotalsWithoutChangingInvoiceNumber(): void
    {
        $clientId = $this->createClient();
        $invoice = $this->createDraft($clientId, 'INV', '2026-03-01');
        $originalNumber = $invoice['invoice_number'];

        $updated = $this->invoices->updateDraft([
            'id' => $invoice['id'],
            'client_id' => $clientId,
            'issue_date' => '2026-03-02',
            'due_date' => '2026-03-12',
            'currency' => 'USD',
            'notes' => 'updated',
            'subtotal_cents' => 4500,
            'discount_cents' => 0,
            'tax_cents' => 450,
            'total_cents' => 4950,
            'client_snapshot' => ['name' => 'Acme Co'],
            'seller_snapshot' => ['name' => 'Biz'],
            'items' => [
                [
                    'description' => 'Updated service',
                    'quantity_hundredths' => 150,
                    'unit_price_cents' => 3000,
                    'total_cents' => 4500,
                ],
            ],
        ]);

        $this->assertTrue($updated);

        $row = $this->invoices->find($invoice['id']);
        $items = $this->invoices->items($invoice['id']);

        $this->assertSame($originalNumber, $row['invoice_number']);
        $this->assertSame(4500, (int) $row['subtotal_cents']);
        $this->assertSame(450, (int) $row['tax_cents']);
        $this->assertSame(4950, (int) $row['total_cents']);
        $this->assertSame('2026-03-02', $row['issue_date']);
        $this->assertCount(1, $items);
        $this->assertSame('Updated service', $items[0]['description']);
        $this->assertSame(4500, (int) $items[0]['total_cents']);
    }

    public function testEditingSentOrPaidInvoiceIsRejectedServerSide(): void
    {
        $clientId = $this->createClient();
        $sentInvoice = $this->createDraft($clientId, 'INV', '2026-04-01');
        $this->assertTrue($this->invoices->markSent($sentInvoice['id'], $this->clients->find($clientId), $this->settings->get()));

        $sentResult = $this->invoices->updateDraft($this->updatePayload($sentInvoice['id'], $clientId, 9999, 'Should not apply'));
        $sentRow = $this->invoices->find($sentInvoice['id']);
        $sentItems = $this->invoices->items($sentInvoice['id']);

        $this->assertFalse($sentResult);
        $this->assertSame('INV-2026-0001', $sentRow['invoice_number']);
        $this->assertSame(1000, (int) $sentRow['total_cents']);
        $this->assertSame('Original service', $sentItems[0]['description']);

        $paidInvoice = $this->createDraft($clientId, 'INV', '2026-04-02');
        $this->assertTrue($this->invoices->markSent($paidInvoice['id'], $this->clients->find($clientId), $this->settings->get()));
        $this->assertTrue($this->invoices->markPaid($paidInvoice['id']));

        $paidResult = $this->invoices->updateDraft($this->updatePayload($paidInvoice['id'], $clientId, 8888, 'Should not apply'));
        $paidRow = $this->invoices->find($paidInvoice['id']);
        $paidItems = $this->invoices->items($paidInvoice['id']);

        $this->assertFalse($paidResult);
        $this->assertSame('INV-2026-0002', $paidRow['invoice_number']);
        $this->assertSame(1000, (int) $paidRow['total_cents']);
        $this->assertSame('Original service', $paidItems[0]['description']);
    }

    private function createClient(): int
    {
        return $this->clients->create([
            'name' => 'Acme Co',
            'email' => 'billing@acme.test',
            'company' => 'Acme',
            'address' => '123 Main St',
            'tax_id' => '',
        ]);
    }

    /**
     * @return array{id:int,invoice_number:string}
     */
    private function createDraft(int $clientId, string $prefix, string $issueDate): array
    {
        return $this->invoices->save([
            'client_id' => $clientId,
            'invoice_prefix' => $prefix,
            'issue_date' => $issueDate,
            'due_date' => $issueDate,
            'currency' => 'USD',
            'notes' => null,
            'subtotal_cents' => 1000,
            'discount_cents' => 0,
            'tax_cents' => 0,
            'total_cents' => 1000,
            'client_snapshot' => ['name' => 'Acme Co'],
            'seller_snapshot' => ['name' => 'Biz'],
            'items' => [
                [
                    'description' => 'Original service',
                    'quantity_hundredths' => 100,
                    'unit_price_cents' => 1000,
                    'total_cents' => 1000,
                ],
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function updatePayload(int $id, int $clientId, int $totalCents, string $description): array
    {
        return [
            'id' => $id,
            'client_id' => $clientId,
            'issue_date' => '2026-04-10',
            'due_date' => '2026-04-20',
            'currency' => 'USD',
            'notes' => 'changed',
            'subtotal_cents' => $totalCents,
            'discount_cents' => 0,
            'tax_cents' => 0,
            'total_cents' => $totalCents,
            'client_snapshot' => ['name' => 'Acme Co'],
            'seller_snapshot' => ['name' => 'Biz'],
            'items' => [
                [
                    'description' => $description,
                    'quantity_hundredths' => 100,
                    'unit_price_cents' => $totalCents,
                    'total_cents' => $totalCents,
                ],
            ],
        ];
    }
}
