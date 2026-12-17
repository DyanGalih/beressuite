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

trait GeneratesPdfTrait
{
    public function getGeneratedPDFOrStream(string $collection_name): Response
    {
        $pdf = $this->getGeneratedPDF($collection_name);
        if ($pdf && file_exists($pdf['path'])) {
            return response()->make(file_get_contents($pdf['path']), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$pdf['file_name'].'"',
            ]);
        }

        $locale = CompanySetting::getSetting('language',  $this->company_id);

        App::setLocale($locale);

        $pdf = $this->getPDFData();

        return response()->make($pdf->stream(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$this[$collection_name.'_number'].'.pdf"',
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
                $this->deleteGeneratedPDFMedia($collection_name, true);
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

        try {
            Storage::disk('local')->put($temporaryPath, $pdf->output());

            $media = Storage::disk('local')->path($temporaryPath);
            $publish = function ($model) use ($collection_name, $deleteExistingFile, $file_disk, $media, $file_name, $guardPublication): void {
                $existingMedia = $deleteExistingFile ? $model->getMedia($collection_name) : collect();

                $file_disk->withStorage(fn ($disk) => $model->addMedia($media)
                    ->withCustomProperties(['file_disk_id' => $file_disk->id])
                    ->usingFileName($file_name.'.pdf')
                    ->toMediaCollection($collection_name, $disk));

                if ($deleteExistingFile) {
                    $model->deleteGeneratedPDFMediaRecords($existingMedia);

                    $cleanup = fn () => $model->deleteGeneratedPDFMediaFiles($existingMedia);

                    if ($guardPublication) {
                        DB::afterCommit($cleanup);
                    } else {
                        $cleanup();
                    }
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

            return true;
        } catch (\Throwable $e) {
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
        $media = $this->getMedia($collection_name)
            ->filter(fn ($existingMedia) => ! $invalidatedOnly || $existingMedia->hasCustomProperty('pdf_invalidated_at'));

        $this->deleteGeneratedPDFMediaFiles($media);
    }

    protected function deleteGeneratedPDFMediaRecords(Collection $media): void
    {
        foreach ($media as $existingMedia) {
            $existingMedia->newQuery()->whereKey($existingMedia->getKey())->delete();
        }
    }

    protected function deleteGeneratedPDFMediaFiles(Collection $media): void
    {
        $file_disk = FileDisk::whereCompany($this->company_id)->whereSetAsDefault(true)->first();

        foreach ($media as $existingMedia) {
            $mediaDiskId = $existingMedia->getCustomProperty('file_disk_id') ?? ($existingMedia->custom_properties['file_disk_id'] ?? null);
            $mediaDisk = $mediaDiskId
                ? FileDisk::whereCompany($this->company_id)->find($mediaDiskId)
                : $file_disk;

            if ($mediaDisk) {
                $mediaDisk->withStorage(fn () => $existingMedia->delete());
            } else {
                $existingMedia->delete();
            }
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
