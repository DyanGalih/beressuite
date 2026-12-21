<?php

use App\Actions\Invoice\UpdateInvoice;
use App\Jobs\GenerateInvoicePdfJob;
use App\Models\CompanySetting;
use App\Models\EmailLog;
use App\Models\FileDisk;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);
});

function createStoredInvoicePdf(string $content = 'OLD-STORED-INVOICE-PDF'): array
{
    $user = User::findOrFail(1);
    $company = $user->companies()->firstOrFail();
    $invoice = Invoice::factory()->create([
        'company_id' => $company->id,
        'invoice_number' => 'INV-FRESH-ORIGINAL',
        'status' => Invoice::STATUS_SENT,
    ]);

    $fileDisk = FileDisk::factory()->create([
        'company_id' => $company->id,
        'set_as_default' => true,
        'driver' => 'local',
        'credentials' => [
            'root' => storage_path('framework/testing/disks/invoice-pdf-freshness-'.uniqid()),
        ],
    ]);

    $oldPdf = UploadedFile::fake()->createWithContent('old-invoice.pdf', $content);
    $fileDisk->withStorage(fn ($disk) => $invoice->addMedia($oldPdf->getPathname())
        ->withCustomProperties(['file_disk_id' => $fileDisk->id])
        ->usingFileName('old-invoice.pdf')
        ->toMediaCollection('invoice', $disk));

    return [$invoice, $company, $fileDisk];
}

test('renders current invoice PDF through admin and EmailLog routes while regeneration is pending', function () {
    [$invoice, $company] = createStoredInvoicePdf();
    $user = User::findOrFail(1);
    Sanctum::actingAs($user, ['*']);
    $oldPdfContent = 'OLD-STORED-INVOICE-PDF';

    $emailLog = EmailLog::factory()->create([
        'mailable_type' => Invoice::class,
        'mailable_id' => $invoice->id,
        'token' => 'fresh-invoice-pdf-token',
    ]);

    Queue::fake();

    $updatedInvoice = Invoice::factory()->raw([
        'company_id' => $company->id,
        'customer_id' => $invoice->customer_id,
        'invoice_number' => 'INV-FRESH-UPDATED',
        'unique_hash' => $invoice->unique_hash,
        'items' => [InvoiceItem::factory()->raw(['company_id' => $company->id])],
        'taxes' => [],
    ]);

    $this->withHeaders(['company' => (string) $company->id])
        ->putJson("/api/v1/invoices/{$invoice->id}", $updatedInvoice)
        ->assertOk();

    Queue::assertPushed(GenerateInvoicePdfJob::class);

    $adminResponse = $this->withHeaders(['company' => (string) $company->id])
        ->get("/invoices/pdf/{$invoice->unique_hash}");
    $emailResponse = $this->withHeaders(['company' => (string) $company->id])
        ->get("/customer/invoices/view/{$emailLog->token}?pdf=1");

    expect($adminResponse->status())->toBe(200)
        ->and($adminResponse->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($adminResponse->headers->get('Cache-Control'))->toContain('private')
        ->and($adminResponse->headers->get('Cache-Control'))->toContain('no-store')
        ->and($adminResponse->headers->get('Content-Disposition'))->toContain('INV-FRESH-UPDATED.pdf')
        ->and($adminResponse->getContent())->not->toContain($oldPdfContent);
    expect($emailResponse->status())->toBe(200)
        ->and($emailResponse->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($emailResponse->headers->get('Cache-Control'))->toContain('private')
        ->and($emailResponse->headers->get('Cache-Control'))->toContain('no-store')
        ->and($emailResponse->headers->get('Content-Disposition'))->toContain('INV-FRESH-UPDATED.pdf')
        ->and($emailResponse->getContent())->not->toContain($oldPdfContent);
});

test('viewing an invoice does not invalidate its stored PDF', function () {
    [$invoice, $company] = createStoredInvoicePdf();
    $emailLog = EmailLog::factory()->create([
        'mailable_type' => Invoice::class,
        'mailable_id' => $invoice->id,
        'token' => 'fresh-invoice-view-token',
    ]);

    Mail::fake();

    $response = $this->withHeaders(['company' => (string) $company->id])
        ->get("/customer/invoices/view/{$emailLog->token}?pdf=1");

    expect($response->headers->get('Cache-Control'))->toContain('private')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->getContent())->toContain('OLD-STORED-INVOICE-PDF')
        ->and($invoice->fresh()->getMedia('invoice'))->toHaveCount(1)
        ->and($invoice->fresh()->getMedia('invoice')->first()->hasCustomProperty('pdf_invalidated_at'))->toBeFalse();
});

test('regeneration replaces invalidated media with current PDF content', function () {
    [$invoice, $company] = createStoredInvoicePdf();
    CompanySetting::setSettings(['save_pdf_to_disk' => 'YES'], $company->id);
    Sanctum::actingAs(User::findOrFail(1), ['*']);
    Queue::fake();

    $payload = Invoice::factory()->raw([
        'company_id' => $company->id,
        'customer_id' => $invoice->customer_id,
        'invoice_number' => 'INV-FRESH-UPDATED',
        'unique_hash' => $invoice->unique_hash,
        'items' => [InvoiceItem::factory()->raw(['company_id' => $company->id])],
        'taxes' => [],
    ]);

    $this->withHeaders(['company' => (string) $company->id])
        ->putJson("/api/v1/invoices/{$invoice->id}", $payload)
        ->assertOk();

    $queuedJob = null;
    Queue::assertPushed(GenerateInvoicePdfJob::class, function (GenerateInvoicePdfJob $job) use (&$queuedJob): bool {
        $queuedJob = $job;

        return true;
    });

    $queuedJob->handle();
    $media = $invoice->fresh()->getMedia('invoice');
    $generated = $invoice->fresh()->getGeneratedPDF('invoice');

    expect($media)->toHaveCount(1)
        ->and($media->first()->hasCustomProperty('pdf_invalidated_at'))->toBeFalse()
        ->and($media->first()->file_name)->toBe('INV-FRESH-UPDATED.pdf')
        ->and($generated)->not->toBeFalse()
        ->and(file_exists($generated['path']))->toBeTrue()
        ->and(file_get_contents($generated['path']))->not->toContain('OLD-STORED-INVOICE-PDF');
});

test('invalidated cleanup does not delete a replacement published after its media snapshot', function () {
    [$invoice, $company, $fileDisk] = createStoredInvoicePdf('OLD-RACE-INVOICE-PDF');
    $oldMedia = $invoice->fresh()->getMedia('invoice')->first();
    $oldPath = $oldMedia->getPathRelativeToRoot();
    $replacementInserted = false;

    DB::listen(function ($query) use (&$replacementInserted, $invoice, $fileDisk, $oldPath): void {
        $sql = strtolower($query->sql);
        if ($replacementInserted || ! str_contains($sql, 'delete') || ! str_contains($sql, 'media')) {
            return;
        }

        $replacementInserted = true;
        $replacement = UploadedFile::fake()->createWithContent(basename($oldPath), 'NEW-RACE-INVOICE-PDF');

        $fileDisk->withStorage(fn ($disk) => $invoice->addMedia($replacement->getPathname())
            ->withCustomProperties(['file_disk_id' => $fileDisk->id])
            ->usingFileName(basename($oldPath))
            ->toMediaCollection('invoice', $disk));
    });

    DB::transaction(fn () => $invoice->invalidateGeneratedPDF('invoice'));

    $media = $invoice->fresh()->getMedia('invoice');
    $generated = $invoice->fresh()->getGeneratedPDF('invoice');

    expect($replacementInserted)->toBeTrue()
        ->and($media)->toHaveCount(1)
        ->and($media->first()->getPathRelativeToRoot())->toBe($oldPath)
        ->and($generated)->not->toBeFalse()
        ->and(file_get_contents($generated['path']))->toContain('NEW-RACE-INVOICE-PDF');
});

test('a rolled-back invoice update leaves the previous PDF usable', function () {
    [$invoice] = createStoredInvoicePdf();
    $shouldFail = true;

    DB::listen(function ($query) use (&$shouldFail): void {
        if ($shouldFail && str_contains(strtolower($query->sql), 'update') && str_contains(strtolower($query->sql), 'invoices')) {
            $shouldFail = false;

            throw new QueryException($query->connection->getName(), $query->sql, $query->bindings, new RuntimeException('forced invoice rollback'));
        }
    });

    expect(fn () => app(UpdateInvoice::class)($invoice, [
        'invoice_number' => 'INV-FRESH-ROLLBACK',
        'customer_id' => $invoice->customer_id,
        'total' => $invoice->total,
        'items' => [],
        'taxes' => [],
    ]))->toThrow(QueryException::class);

    $storedMedia = $invoice->fresh()->getMedia('invoice')->first();
    $generated = $invoice->fresh()->getGeneratedPDF('invoice');

    expect($storedMedia->hasCustomProperty('pdf_invalidated_at'))->toBeFalse()
        ->and($generated)->not->toBeFalse()
        ->and(file_get_contents($generated['path']))->toContain('OLD-STORED-INVOICE-PDF');
});

test('invalidated pdf cleanup runs inside a locked database transaction', function () {
    [$invoice, $company] = createStoredInvoicePdf();
    Sanctum::actingAs(User::findOrFail(1), ['*']);
    Queue::fake();
    $mediaDeleteTransactionLevels = [];

    DB::listen(function ($query) use (&$mediaDeleteTransactionLevels): void {
        $sql = strtolower($query->sql);
        if (str_contains($sql, 'delete') && str_contains($sql, 'media')) {
            $mediaDeleteTransactionLevels[] = DB::transactionLevel();
        }
    });

    $updatedInvoice = Invoice::factory()->raw([
        'company_id' => $company->id,
        'customer_id' => $invoice->customer_id,
        'invoice_number' => 'INV-FRESH-CLEANUP-LOCK',
        'unique_hash' => $invoice->unique_hash,
        'items' => [InvoiceItem::factory()->raw(['company_id' => $company->id])],
        'taxes' => [],
    ]);

    $this->withHeaders(['company' => (string) $company->id])
        ->putJson("/api/v1/invoices/{$invoice->id}", $updatedInvoice)
        ->assertOk();

    expect($mediaDeleteTransactionLevels)->not->toBeEmpty()
        ->and(min($mediaDeleteTransactionLevels))->toBeGreaterThan(1);
});

test('an in-flight stale invoice generation is refused before replacing media', function () {
    [$invoice, $company] = createStoredInvoicePdf();
    CompanySetting::setSettings(['save_pdf_to_disk' => 'YES'], $company->id);
    $changedDuringRender = false;

    DB::listen(function ($query) use (&$changedDuringRender, $invoice): void {
        $sql = strtolower($query->sql);
        if (! $changedDuringRender && str_contains($sql, 'select') && str_contains($sql, 'invoices')) {
            $changedDuringRender = true;
            Invoice::whereKey($invoice->id)->update(['notes' => 'changed during render']);
        }
    });

    $result = $invoice->generatePDF('invoice', 'INV-FRESH-STALE', true);
    $generated = $invoice->fresh()->getGeneratedPDF('invoice');

    expect($result)->toBeFalse()
        ->and($generated)->not->toBeFalse()
        ->and(file_get_contents($generated['path']))->toContain('OLD-STORED-INVOICE-PDF');
});

test('invoice generation renders from the same current instance used for its revision', function () {
    [$invoice, $company] = createStoredInvoicePdf();
    CompanySetting::setSettings(['save_pdf_to_disk' => 'YES'], $company->id);
    $staleInvoice = $invoice->fresh();

    Invoice::whereKey($invoice->id)->update([
        'invoice_number' => 'INV-FRESH-CURRENT',
    ]);
    $staleInvoice->setAttribute('invoice_number', 'INV-FRESH-STALE');

    $result = $staleInvoice->generatePDF('invoice', 'INV-FRESH-CURRENT', true);
    $generated = $invoice->fresh()->getGeneratedPDF('invoice');
    $pdfContent = file_get_contents($generated['path']);
    $currentTitle = "\xFE\xFF".mb_convert_encoding('Invoice - INV-FRESH-CURRENT', 'UTF-16BE', 'UTF-8');
    $staleTitle = "\xFE\xFF".mb_convert_encoding('Invoice - INV-FRESH-STALE', 'UTF-16BE', 'UTF-8');

    expect($result)->toBeTrue()
        ->and($generated)->not->toBeFalse()
        ->and($pdfContent)->toContain($currentTitle);
    expect($pdfContent)->not->toContain($staleTitle);
});

test('bookkeeping changes during rendering do not reject current PDF generation', function () {
    [$invoice, $company] = createStoredInvoicePdf();
    CompanySetting::setSettings(['save_pdf_to_disk' => 'YES'], $company->id);
    $changedDuringRender = false;

    DB::listen(function ($query) use (&$changedDuringRender, $invoice): void {
        $sql = strtolower($query->sql);
        if (! $changedDuringRender && str_contains($sql, 'select') && str_contains($sql, 'invoices')) {
            $changedDuringRender = true;
            Invoice::whereKey($invoice->id)->update([
                'status' => Invoice::STATUS_VIEWED,
                'viewed' => true,
            ]);
        }
    });

    $result = $invoice->generatePDF('invoice', 'INV-FRESH-BOOKKEEPING', true);

    expect($result)->toBeTrue()
        ->and($invoice->fresh()->getMedia('invoice'))->toHaveCount(1);
});

test('invoice PDF routes preserve authentication and company boundaries', function () {
    [$invoice, $company] = createStoredInvoicePdf();
    $emailLog = EmailLog::factory()->create([
        'mailable_type' => Invoice::class,
        'mailable_id' => $invoice->id,
        'token' => 'fresh-invoice-boundary-token',
    ]);

    $this->get("/invoices/pdf/{$invoice->unique_hash}")
        ->assertRedirect('/login');

    $this->withHeaders(['company' => (string) ($company->id + 999)])
        ->get("/customer/invoices/view/{$emailLog->token}?pdf=1")
        ->assertForbidden();
});
