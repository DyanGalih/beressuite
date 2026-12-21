<?php

namespace App\Traits;

use App\Models\Address;
use App\Models\CompanySetting;
use App\Models\FileDisk;
use App\Models\Invoice;
use App\Support\HtmlSanitizer;
use Carbon\Carbon;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

trait GeneratesPdfTrait
{
    public function getGeneratedPDFOrStream(string $collection_name): Response
    {
        $pdf = $this->getGeneratedPDF($collection_name);
        if ($pdf && file_exists($pdf['path'])) {
            return response()->make(file_get_contents($pdf['path']), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$pdf['file_name'].'"',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        $locale = CompanySetting::getSetting('language',  $this->company_id);

        App::setLocale($locale);

        $pdf = $this->getPDFData();

        return response()->make($pdf->stream(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$this[$collection_name.'_number'].'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function getGeneratedPDF(string $collection_name): Collection|false
    {
        try {
            $media = $this->getMedia($collection_name)
                ->first(fn ($media) => ! $media->hasCustomProperty('pdf_invalidated_at'));

            if ($media) {
                $file_disk = FileDisk::whereCompany($this->company_id)->find($media->custom_properties['file_disk_id'] ?? null);

                if (! $file_disk) {
                    return false;
                }

                $path = $file_disk->withStorage(fn () => $file_disk->driver === 'local'
                    ? $media->getPath()
                    : $media->getTemporaryUrl(Carbon::now()->addMinutes(5)));

                return collect([
                    'path' => $path,
                    'file_name' => $media->file_name,
                ]);
            }
        } catch (\Exception $e) {
            return false;
        }

        return false;
    }

    public function invalidateGeneratedPDF(string $collection_name): void
    {
        foreach ($this->getMedia($collection_name) as $media) {
            $media->setCustomProperty('pdf_invalidated_at', Carbon::now())->save();
        }

        DB::afterCommit(function () use ($collection_name): void {
            try {
                DB::transaction(function () use ($collection_name): void {
                    $locked = $this->newQuery()
                        ->whereKey($this->getKey())
                        ->where('company_id', $this->company_id)
                        ->lockForUpdate()
                        ->first();

                    if ($locked) {
                        $locked->deleteGeneratedPDFMedia($collection_name, true);
                    }
                });
            } catch (\Throwable $e) {
                Log::warning('Failed to delete invalidated PDF media.', [
                    'company_id' => $this->company_id,
                    'model_id' => $this->getKey(),
                    'collection' => $collection_name,
                    'exception' => $e,
                ]);
            }
        });
    }

    public function generatePDF(string $collection_name, string $file_name, bool $deleteExistingFile = false): bool|int|string
    {
        $save_pdf_to_disk = CompanySetting::getSetting('save_pdf_to_disk',  $this->company_id);

        if ($save_pdf_to_disk !== 'YES') {
            return 0;
        }

        $file_disk = FileDisk::whereCompany($this->company_id)->whereSetAsDefault(true)->first();
        if (! $file_disk) {
            return false;
        }

        $locale = CompanySetting::getSetting('language',  $this->company_id);

        App::setLocale($locale);

        $guardPublication = $this instanceof Invoice && $collection_name === 'invoice';
        $renderModel = $this;

        if ($guardPublication) {
            $renderModel = Invoice::whereCompany($this->company_id)->find($this->id);
            if (! $renderModel) {
                return false;
            }
        }

        $sourceRevision = $guardPublication
            ? $renderModel->getPdfSourceRevision()
            : null;
        $pdf = $renderModel->getPDFData();

        $temporaryDirectory = 'temp/'.$collection_name.'/'.$this->id.'/'.bin2hex(random_bytes(16));
        $temporaryPath = $temporaryDirectory.'/temp.pdf';
        $uploadedMedia = null;
        $fileSnapshots = [];
        $committed = false;

        try {
            Storage::disk('local')->put($temporaryPath, $pdf->output());

            $media = Storage::disk('local')->path($temporaryPath);
            $publish = function ($model) use (
                $collection_name,
                $deleteExistingFile,
                $file_disk,
                $media,
                $file_name,
                $guardPublication,
                &$uploadedMedia,
                &$fileSnapshots,
                &$committed
            ): void {
                $existingMedia = $model->getMedia($collection_name);
                $fileSnapshots = $guardPublication
                    ? $model->snapshotGeneratedPDFMediaFiles($existingMedia)
                    : [];

                $uploadedMedia = $file_disk->withStorage(fn ($disk) => $model->addMedia($media)
                    ->withCustomProperties(['file_disk_id' => $file_disk->id])
                    ->usingFileName($file_name.'.pdf')
                    ->toMediaCollection($collection_name, $disk));

                if ($guardPublication) {
                    DB::afterCommit(function () use (&$committed): void {
                        $committed = true;
                    });
                }

                if (! $deleteExistingFile) {
                    if (! $guardPublication) {
                        $committed = true;
                    }

                    return;
                }

                $model->deleteGeneratedPDFMediaRecords($existingMedia);

                $cleanup = fn () => $model->deleteGeneratedPDFMediaFiles(
                    $existingMedia,
                    $model->media()->where('collection_name', $collection_name)->get()
                );

                if ($guardPublication) {
                    DB::afterCommit($cleanup);
                } else {
                    $cleanup();
                    $committed = true;
                }
            };

            if ($guardPublication) {
                return DB::transaction(function () use ($sourceRevision, $publish): bool {
                    $invoice = Invoice::whereCompany($this->company_id)
                        ->lockForUpdate()
                        ->find($this->id);

                    if (! $invoice || $invoice->getPdfSourceRevision() !== $sourceRevision) {
                        return false;
                    }

                    $publish($invoice);

                    return true;
                });
            }

            $publish($this);
            $committed = true;

            return true;
        } catch (\Throwable $e) {
            if ($guardPublication && ! $committed) {
                if ($uploadedMedia instanceof Media) {
                    $this->deleteGeneratedPDFMediaFile($uploadedMedia);
                }

                $this->restoreGeneratedPDFMediaFiles($fileSnapshots);
            }

            return $e->getMessage();
        } finally {
            Storage::disk('local')->deleteDirectory($temporaryDirectory);
        }
    }

    protected function getPdfSourceRevision(): string
    {
        $this->load(['items.taxes', 'taxes', 'fields']);
        $invoiceAttributes = [];
        foreach ([
            'company_id',
            'customer_id',
            'invoice_date',
            'due_date',
            'invoice_number',
            'reference_number',
            'template_name',
            'tax_per_item',
            'discount_per_item',
            'notes',
            'discount_type',
            'discount',
            'discount_val',
            'sub_total',
            'total',
            'tax',
        ] as $attribute) {
            $invoiceAttributes[$attribute] = $this->getRawOriginal($attribute);
        }

        return hash('sha256', serialize([
            'invoice' => $invoiceAttributes,
            'items' => $this->items->map(fn ($item) => [
                'item' => $item->getRawOriginal(),
                'taxes' => $item->taxes->map(fn ($tax) => $tax->getRawOriginal())->all(),
            ])->all(),
            'taxes' => $this->taxes->map(fn ($tax) => $tax->getRawOriginal())->all(),
            'fields' => $this->fields->map(fn ($field) => $field->getRawOriginal())->all(),
        ]));
    }

    protected function deleteGeneratedPDFMedia(string $collection_name, bool $invalidatedOnly = false): void
    {
        $delete = function ($model) use ($collection_name, $invalidatedOnly): void {
            $allMedia = $model->media()->where('collection_name', $collection_name)->get();
            $media = $allMedia->filter(fn ($existingMedia) => ! $invalidatedOnly || $existingMedia->hasCustomProperty('pdf_invalidated_at'));

            if ($media->isEmpty()) {
                return;
            }

            $model->deleteGeneratedPDFMediaRecords($media);
            $currentMedia = $model->media()->where('collection_name', $collection_name)->get();
            $model->deleteGeneratedPDFMediaFiles($media, $currentMedia);
        };

        if ($this instanceof Invoice && $collection_name === 'invoice') {
            DB::transaction(function () use ($delete): void {
                $invoice = Invoice::whereCompany($this->company_id)
                    ->lockForUpdate()
                    ->find($this->getKey());

                if ($invoice) {
                    $delete($invoice);
                }
            });

            return;
        }

        $delete($this);
    }

    protected function deleteGeneratedPDFMediaRecords(Collection $media): void
    {
        foreach ($media as $existingMedia) {
            $existingMedia->newQuery()->whereKey($existingMedia->getKey())->delete();
        }
    }

    protected function generatedPDFMediaDisk(Media $media): ?FileDisk
    {
        $mediaDiskId = $media->getCustomProperty('file_disk_id') ?? ($media->custom_properties['file_disk_id'] ?? null);

        if ($mediaDiskId) {
            return FileDisk::whereCompany($this->company_id)->find($mediaDiskId);
        }

        return FileDisk::whereCompany($this->company_id)->whereSetAsDefault(true)->first();
    }

    protected function snapshotGeneratedPDFMediaFiles(Collection $media): array
    {
        $snapshots = [];

        foreach ($media as $existingMedia) {
            $mediaDisk = $this->generatedPDFMediaDisk($existingMedia);
            if (! $mediaDisk) {
                continue;
            }

            $path = $existingMedia->getPathRelativeToRoot();
            $contents = $mediaDisk->withStorage(
                fn ($disk) => Storage::disk($disk)->exists($path) ? Storage::disk($disk)->get($path) : null
            );

            if ($contents !== null) {
                $snapshots[] = [
                    'disk_id' => $mediaDisk->id,
                    'path' => $path,
                    'contents' => $contents,
                ];
            }
        }

        return $snapshots;
    }

    protected function restoreGeneratedPDFMediaFiles(array $snapshots): void
    {
        foreach ($snapshots as $snapshot) {
            $mediaDisk = FileDisk::whereCompany($this->company_id)->find($snapshot['disk_id']);
            if (! $mediaDisk) {
                continue;
            }

            $mediaDisk->withStorage(
                fn ($disk) => Storage::disk($disk)->put($snapshot['path'], $snapshot['contents'])
            );
        }
    }

    protected function deleteGeneratedPDFMediaFile(Media $media): void
    {
        $mediaDisk = $this->generatedPDFMediaDisk($media);
        if (! $mediaDisk) {
            return;
        }

        $path = $media->getPathRelativeToRoot();
        $mediaDisk->withStorage(fn ($disk) => Storage::disk($disk)->delete($path));
    }

    protected function deleteGeneratedPDFMediaFiles(Collection $media, ?Collection $currentMedia = null): void
    {
        $currentPaths = [];

        foreach ($currentMedia ?? collect() as $current) {
            $currentDisk = $this->generatedPDFMediaDisk($current);
            if ($currentDisk) {
                $currentPaths[$currentDisk->id.'|'.$current->getPathRelativeToRoot()] = true;
            }
        }

        foreach ($media as $existingMedia) {
            $mediaDisk = $this->generatedPDFMediaDisk($existingMedia);
            if (! $mediaDisk) {
                continue;
            }

            $path = $existingMedia->getPathRelativeToRoot();
            if (isset($currentPaths[$mediaDisk->id.'|'.$path])) {
                continue;
            }

            $mediaDisk->withStorage(fn ($disk) => Storage::disk($disk)->delete($path));
        }
    }

    public function getFieldsArray(): array
    {
        try {
            $customer = $this->customer;
        } catch (\Illuminate\Database\LazyLoadingViolationException) {
            $customer = $this->relationLoaded('customer') ? $this->customer : null;
        }

        try {
            $company = $this->company;
        } catch (\Illuminate\Database\LazyLoadingViolationException) {
            $company = $this->relationLoaded('company') ? $this->company : null;
        }

        try {
            $shippingAddress = $customer?->shippingAddress ?? new Address();
        } catch (\Illuminate\Database\LazyLoadingViolationException) {
            $shippingAddress = ($customer?->relationLoaded('shippingAddress') ? $customer->shippingAddress : null) ?? new Address();
        }

        try {
            $billingAddress = $customer?->billingAddress ?? new Address();
        } catch (\Illuminate\Database\LazyLoadingViolationException) {
            $billingAddress = ($customer?->relationLoaded('billingAddress') ? $customer->billingAddress : null) ?? new Address();
        }

        try {
            $companyAddress = $company?->address ?? new Address();
        } catch (\Illuminate\Database\LazyLoadingViolationException) {
            $companyAddress = ($company?->relationLoaded('address') ? $company->address : null) ?? new Address();
        }

        $fields = [
            '{SHIPPING_ADDRESS_NAME}' => $shippingAddress->name,
            '{SHIPPING_COUNTRY}' => $shippingAddress->country_name,
            '{SHIPPING_STATE}' => $shippingAddress->state,
            '{SHIPPING_CITY}' => $shippingAddress->city,
            '{SHIPPING_ADDRESS_STREET_1}' => $shippingAddress->address_street_1,
            '{SHIPPING_ADDRESS_STREET_2}' => $shippingAddress->address_street_2,
            '{SHIPPING_PHONE}' => $shippingAddress->phone,
            '{SHIPPING_ZIP_CODE}' => $shippingAddress->zip,
            '{BILLING_ADDRESS_NAME}' => $billingAddress->name,
            '{BILLING_COUNTRY}' => $billingAddress->country_name,
            '{BILLING_STATE}' => $billingAddress->state,
            '{BILLING_CITY}' => $billingAddress->city,
            '{BILLING_ADDRESS_STREET_1}' => $billingAddress->address_street_1,
            '{BILLING_ADDRESS_STREET_2}' => $billingAddress->address_street_2,
            '{BILLING_PHONE}' => $billingAddress->phone,
            '{BILLING_ZIP_CODE}' => $billingAddress->zip,
            '{COMPANY_NAME}' => $company?->name,
            '{COMPANY_COUNTRY}' => $companyAddress->country_name,
            '{COMPANY_STATE}' => $companyAddress->state,
            '{COMPANY_CITY}' => $companyAddress->city,
            '{COMPANY_ADDRESS_STREET_1}' => $companyAddress->address_street_1,
            '{COMPANY_ADDRESS_STREET_2}' => $companyAddress->address_street_2,
            '{COMPANY_PHONE}' => $companyAddress->phone,
            '{COMPANY_ZIP_CODE}' => $companyAddress->zip,
            '{CONTACT_DISPLAY_NAME}' => $customer?->name,
            '{PRIMARY_CONTACT_NAME}' => $customer?->contact_name,
            '{CONTACT_EMAIL}' => $customer?->email,
            '{CONTACT_PHONE}' => $customer?->phone,
            '{CONTACT_WEBSITE}' => $customer?->website,
        ];

        try {
            $customFields = $this->fields ?? collect();
        } catch (\Illuminate\Database\LazyLoadingViolationException) {
            $customFields = $this->relationLoaded('fields') ? $this->fields : collect();
        }

        if ($this->relationLoaded('fields') && $this->fields) {
            $this->fields->loadMissing('customField');
        }

        try {
            $customerCustomFields = $customer?->fields ?? collect();
        } catch (\Illuminate\Database\LazyLoadingViolationException) {
            $customerCustomFields = ($customer?->relationLoaded('fields') ? $customer->fields : collect());
        }

        if ($customer && $customer->relationLoaded('fields') && $customer->fields) {
            $customer->fields->loadMissing('customField');
        }

        foreach ($customFields as $customField) {
            try {
                $cf = $customField->customField;
                if ($cf) {
                    $fields['{'.$cf->slug.'}'] = $customField->defaultAnswer;
                }
            } catch (\Illuminate\Database\LazyLoadingViolationException) {
                if ($customField->relationLoaded('customField') && $customField->customField) {
                    $fields['{'.$customField->customField->slug.'}'] = $customField->defaultAnswer;
                }
            }
        }

        foreach ($customerCustomFields as $customField) {
            try {
                $cf = $customField->customField;
                if ($cf) {
                    $fields['{'.$cf->slug.'}'] = $customField->defaultAnswer;
                }
            } catch (\Illuminate\Database\LazyLoadingViolationException) {
                if ($customField->relationLoaded('customField') && $customField->customField) {
                    $fields['{'.$customField->customField->slug.'}'] = $customField->defaultAnswer;
                }
            }
        }

        foreach ($fields as $key => $field) {
            $fields[$key] = htmlspecialchars($field ?? '', ENT_QUOTES, 'UTF-8');
        }

        return $fields;
    }

    public function getFormattedString(?string $format): string
    {
        if ($format === null || $format === '') {
            return '';
        }

        if (str_contains($format, '{')) {
            $this->loadMissing(['fields.customField', 'customer.fields.customField']);

            if (method_exists($this, 'items')) {
                $this->loadMissing('items.fields.customField');
            }
        }

        $values = array_merge($this->getFieldsArray(), $this->getExtraFields());

        $str = nl2br(strtr($format, $values));

        $str = preg_replace('/{(.*?)}/', '', $str);

        $str = preg_replace("/<[^\/>]*>([\s]?)*<\/[^>]*>/", '', $str);

        $str = str_replace('<p>', '', $str);

        $str = str_replace('</p>', '</br>', $str);

        return HtmlSanitizer::sanitize($str);
    }
}
