<?php

use App\Actions\Invoice\CreateInvoice;
use App\Actions\Invoice\UpdateInvoice;
use App\Models\CompanySetting;
use App\Models\Estimate;
use App\Models\FileDisk;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\Tax;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);
});

test('invoice has many invoice items', function () {
    $invoice = Invoice::factory()->hasItems(5)->create();

    $this->assertCount(5, $invoice->items);

    $this->assertTrue($invoice->items()->exists());
});

test('invoice has many taxes', function () {
    $invoice = Invoice::factory()->hasTaxes(5)->create();

    $this->assertCount(5, $invoice->taxes);

    $this->assertTrue($invoice->taxes()->exists());
});

test('invoice has many payments', function () {
    $invoice = Invoice::factory()->hasPayments(5)->create();

    $this->assertCount(5, $invoice->payments);

    $this->assertTrue($invoice->payments()->exists());
});

test('invoice belongs to customer', function () {
    $invoice = Invoice::factory()->forCustomer()->create();

    $this->assertTrue($invoice->customer()->exists());
});

test('get previous status', function () {
    $invoice = Invoice::factory()->create();

    $status = $invoice->getPreviousStatus();

    $this->assertEquals('DRAFT', $status);
});


test('create invoice', function () {
    $invoice = Invoice::factory()->raw([
        'use_custom_number' => true,
        'invoice_number' => 'UNIT-INV-000001',
    ]);

    $item = InvoiceItem::factory()->raw();

    $invoice['items'] = [];
    array_push($invoice['items'], $item);

    $invoice['taxes'] = [];
    array_push($invoice['taxes'], Tax::factory()->raw());

    $invoice_number = explode("-", $invoice['invoice_number']);
    $number_attributes['invoice_number'] = $invoice_number[0].'-'.sprintf('%06d', intval($invoice_number[1]));

    $response = app(CreateInvoice::class)($invoice, $invoice['items'], $invoice['taxes']);

    $this->assertDatabaseHas('invoice_items', [
        'invoice_id' => $response->id,
        'name' => $item['name'],
        'description' => $item['description'],
        'total' => $item['total'],
        'quantity' => $item['quantity'],
        'discount' => $item['discount'],
        'price' => $item['price'],
    ]);

    $this->assertDatabaseHas('invoices', [
        'invoice_number' => $invoice['invoice_number'],
        'notes' => $invoice['notes'],
        'customer_id' => $invoice['customer_id'],
        'template_name' => $invoice['template_name'],
    ]);
});

test('update invoice', function () {
    $invoice = Invoice::factory()->create();

    $newInvoice = Invoice::factory()->raw();

    $item = InvoiceItem::factory()->raw([
        'invoice_id' => $invoice->id,
    ]);

    $tax = Tax::factory()->raw([
        'invoice_id' => $invoice->id,
    ]);

    $newInvoice['items'] = [];
    $newInvoice['taxes'] = [];

    array_push($newInvoice['items'], $item);
    array_push($newInvoice['taxes'], $tax);

    $invoice_number = explode("-", $newInvoice['invoice_number']);

    $number_attributes['invoice_number'] = $invoice_number[0].'-'.sprintf('%06d', intval($invoice_number[1]));

    $response = app(UpdateInvoice::class)($invoice, $newInvoice, $newInvoice['items'], $newInvoice['taxes']);

    $this->assertDatabaseHas('invoice_items', [
        'invoice_id' => $response->id,
        'name' => $item['name'],
        'description' => $item['description'],
        'total' => $item['total'],
        'quantity' => $item['quantity'],
        'discount' => $item['discount'],
        'price' => $item['price'],
    ]);

    $this->assertDatabaseHas('invoices', [
        'invoice_number' => $newInvoice['invoice_number'],
        'notes' => $newInvoice['notes'],
        'customer_id' => $newInvoice['customer_id'],
        'template_name' => $newInvoice['template_name'],
    ]);
});

test('create items', function () {
    $invoice = Invoice::factory()->create();

    $items = [];

    $item = InvoiceItem::factory()->raw([
        'invoice_id' => $invoice->id,
        'title' => 'Display title',
        'totalTax' => 10,
        'taxes' => [
            Tax::factory()->raw([
                'type' => 'GENERAL',
                'tax_type' => 'VAT',
                'currency' => 'USD',
                'collective_tax' => false,
            ]),
        ],
    ]);

    array_push($items, $item);

    CreateInvoice::createItems($invoice, $items);

    $this->assertDatabaseHas('invoice_items', [
        'invoice_id' => $invoice->id,
        'description' => $item['description'],
        'price' => $item['price'],
        'tax' => $item['tax'],
        'quantity' => $item['quantity'],
        'total' => $item['total'],
    ]);
});

test('create taxes', function () {
    $invoice = Invoice::factory()->create();

    $taxes = [];

    $tax = Tax::factory()->raw([
        'invoice_id' => $invoice->id,
        'type' => 'GENERAL',
        'tax_type' => 'VAT',
        'currency' => 'USD',
        'collective_tax' => false,
    ]);

    array_push($taxes, $tax);

    CreateInvoice::createTaxes($invoice, $taxes);

    $this->assertDatabaseHas('taxes', [
        'invoice_id' => $invoice->id,
        'name' => $tax['name'],
        'amount' => $tax['amount'],
    ]);
});

test('generate pdf deletes existing file within configured storage context', function () {
    $invoice = Invoice::factory()->create();
    $company = $invoice->company;

    \App\Models\CompanySetting::setSettings(['save_pdf_to_disk' => 'YES'], $company->id);

    $disk1 = \App\Models\FileDisk::factory()->create([
        'company_id' => $company->id,
        'set_as_default' => true,
        'driver' => 'local',
        'type' => \App\Models\FileDisk::DISK_TYPE_SYSTEM,
        'credentials' => [
            'root' => storage_path('framework/testing/disks/test-pdf-disk-1'),
        ],
    ]);

    $firstResult = $invoice->generatePDF('invoice', 'INV-001', false);
    $this->assertTrue($firstResult === true, is_string($firstResult) ? $firstResult : 'Failed first PDF generation');
    $firstMedia = $invoice->fresh()->getMedia('invoice')->first();
    $firstPath = $firstMedia->getPathRelativeToRoot();
    $this->assertTrue($disk1->withStorage(fn ($disk) => Storage::disk($disk)->exists($firstPath)));

    $disk2 = \App\Models\FileDisk::factory()->create([
        'company_id' => $company->id,
        'set_as_default' => false,
        'driver' => 'local',
        'type' => \App\Models\FileDisk::DISK_TYPE_SYSTEM,
        'credentials' => [
            'root' => storage_path('framework/testing/disks/test-pdf-disk-2'),
        ],
    ]);
    $disk2->setAsDefaultDisk();

    $secondResult = $invoice->generatePDF('invoice', 'INV-001', true);
    $this->assertTrue($secondResult === true, is_string($secondResult) ? $secondResult : 'Failed second PDF generation');
    $media = $invoice->fresh()->getMedia('invoice');
    $this->assertCount(1, $media);
    $this->assertEquals($disk2->id, $media->first()->getCustomProperty('file_disk_id'));
    $this->assertFalse($disk1->withStorage(fn ($disk) => Storage::disk($disk)->exists($firstPath)));
});

test('failed pdf replacement keeps the previous media file', function () {
    $invoice = Invoice::factory()->create();
    $company = $invoice->company;

    CompanySetting::setSettings(['save_pdf_to_disk' => 'YES'], $company->id);

    $fileDisk = FileDisk::factory()->create([
        'company_id' => $company->id,
        'set_as_default' => true,
        'driver' => 'local',
        'type' => FileDisk::DISK_TYPE_SYSTEM,
        'credentials' => [
            'root' => storage_path('framework/testing/disks/test-pdf-replacement'),
        ],
    ]);

    $oldPdf = UploadedFile::fake()->createWithContent('old-invoice.pdf', 'OLD-PDF');
    $fileDisk->withStorage(fn ($disk) => $invoice->addMedia($oldPdf->getPathname())
        ->withCustomProperties(['file_disk_id' => $fileDisk->id])
        ->usingFileName('old-invoice.pdf')
        ->toMediaCollection('invoice', $disk));

    $oldMedia = $invoice->fresh()->getMedia('invoice')->first();
    $oldPath = $oldMedia->getPathRelativeToRoot();
    $shouldFail = true;

    DB::listen(function ($query) use (&$shouldFail): void {
        $sql = strtolower($query->sql);
        if ($shouldFail && str_contains($sql, 'insert') && str_contains($sql, 'media')) {
            $shouldFail = false;

            throw new QueryException($query->connection->getName(), $query->sql, $query->bindings, new RuntimeException('forced media replacement failure'));
        }
    });

    $result = $invoice->fresh()->generatePDF('invoice', 'INV-001', true);
    $media = $invoice->fresh()->getMedia('invoice');

    expect($result)->toBeString()
        ->and($media)->toHaveCount(1)
        ->and($media->first()->id)->toBe($oldMedia->id)
        ->and($fileDisk->withStorage(fn ($disk) => Storage::disk($disk)->exists($oldPath)))->toBeTrue();
});

test('same-name pdf replacement keeps the newly published media file', function () {
    $invoice = Invoice::factory()->create();
    $company = $invoice->company;

    CompanySetting::setSettings(['save_pdf_to_disk' => 'YES'], $company->id);

    $fileDisk = FileDisk::factory()->create([
        'company_id' => $company->id,
        'set_as_default' => true,
        'driver' => 'local',
        'type' => FileDisk::DISK_TYPE_SYSTEM,
        'credentials' => [
            'root' => storage_path('framework/testing/disks/test-pdf-same-name-'.uniqid()),
        ],
    ]);

    $oldPdf = UploadedFile::fake()->createWithContent('INV-SAME.pdf', 'OLD-SAME-NAME-PDF');
    $fileDisk->withStorage(fn ($disk) => $invoice->addMedia($oldPdf->getPathname())
        ->withCustomProperties(['file_disk_id' => $fileDisk->id])
        ->usingFileName('INV-SAME.pdf')
        ->toMediaCollection('invoice', $disk));

    $oldMedia = $invoice->fresh()->getMedia('invoice')->first();
    $oldPath = $oldMedia->getPathRelativeToRoot();

    $result = $invoice->fresh()->generatePDF('invoice', 'INV-SAME', true);
    $media = $invoice->fresh()->getMedia('invoice');
    $newPath = $media->first()->getPathRelativeToRoot();
    $contents = $fileDisk->withStorage(fn ($disk) => Storage::disk($disk)->get($newPath));

    expect($result)->toBeTrue()
        ->and($media)->toHaveCount(1)
        ->and($media->first()->id)->not->toBe($oldMedia->id)
        ->and($newPath)->toBe($oldPath)
        ->and($contents)->not->toContain('OLD-SAME-NAME-PDF');
});

test('failed old media deletion after upload preserves the previous pdf', function () {
    $invoice = Invoice::factory()->create();
    $company = $invoice->company;

    CompanySetting::setSettings(['save_pdf_to_disk' => 'YES'], $company->id);

    $fileDisk = FileDisk::factory()->create([
        'company_id' => $company->id,
        'set_as_default' => true,
        'driver' => 'local',
        'type' => FileDisk::DISK_TYPE_SYSTEM,
        'credentials' => [
            'root' => storage_path('framework/testing/disks/test-pdf-rollback-'.uniqid()),
        ],
    ]);

    $oldPdf = UploadedFile::fake()->createWithContent('INV-ROLLBACK.pdf', 'OLD-ROLLBACK-PDF');
    $fileDisk->withStorage(fn ($disk) => $invoice->addMedia($oldPdf->getPathname())
        ->withCustomProperties(['file_disk_id' => $fileDisk->id])
        ->usingFileName('INV-ROLLBACK.pdf')
        ->toMediaCollection('invoice', $disk));

    $oldMedia = $invoice->fresh()->getMedia('invoice')->first();
    $oldPath = $oldMedia->getPathRelativeToRoot();
    $shouldFail = true;

    DB::listen(function ($query) use (&$shouldFail): void {
        $sql = strtolower($query->sql);
        if ($shouldFail && str_contains($sql, 'delete') && str_contains($sql, 'media')) {
            $shouldFail = false;

            throw new QueryException($query->connection->getName(), $query->sql, $query->bindings, new RuntimeException('forced old media deletion failure'));
        }
    });

    $result = $invoice->fresh()->generatePDF('invoice', 'INV-ROLLBACK', true);
    $media = $invoice->fresh()->getMedia('invoice');
    $contents = $fileDisk->withStorage(fn ($disk) => Storage::disk($disk)->get($oldPath));

    expect($result)->toBeString()
        ->and($media)->toHaveCount(1)
        ->and($media->first()->id)->toBe($oldMedia->id)
        ->and($fileDisk->withStorage(fn ($disk) => Storage::disk($disk)->exists($oldPath)))->toBeTrue()
        ->and($contents)->toContain('OLD-ROLLBACK-PDF');
});

test('same-name pdf replacement keeps the new media file for payment and estimate', function () {
    CompanySetting::setSettings(['save_pdf_to_disk' => 'YES'], 1);

    $fileDisk = FileDisk::factory()->create([
        'company_id' => 1,
        'set_as_default' => true,
        'driver' => 'local',
        'type' => FileDisk::DISK_TYPE_SYSTEM,
        'credentials' => [
            'root' => storage_path('framework/testing/disks/test-pdf-same-name-shared-'.uniqid()),
        ],
    ]);

    $cases = [
        [Payment::factory()->create(), 'payment', 'PAY-SAME'],
        [Estimate::factory()->create(), 'estimate', 'EST-SAME'],
    ];

    foreach ($cases as [$model, $collection, $fileName]) {
        $oldPdf = UploadedFile::fake()->createWithContent($fileName.'.pdf', 'OLD-'.$fileName.'-PDF');
        $fileDisk->withStorage(fn ($disk) => $model->addMedia($oldPdf->getPathname())
            ->withCustomProperties(['file_disk_id' => $fileDisk->id])
            ->usingFileName($fileName.'.pdf')
            ->toMediaCollection($collection, $disk));

        $oldMedia = $model->fresh()->getMedia($collection)->first();

        $result = $model->fresh()->generatePDF($collection, $fileName, true);
        $media = $model->fresh()->getMedia($collection);
        $path = $media->first()->getPathRelativeToRoot();
        $contents = $fileDisk->withStorage(fn ($disk) => Storage::disk($disk)->get($path));

        expect($result)->toBeTrue()
            ->and($media)->toHaveCount(1)
            ->and($media->first()->id)->not->toBe($oldMedia->id)
            ->and($contents)->not->toContain('OLD-'.$fileName.'-PDF');
    }
});
