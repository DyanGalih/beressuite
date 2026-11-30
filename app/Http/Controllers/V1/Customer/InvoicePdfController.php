<?php

namespace App\Http\Controllers\V1\Customer;

use App\Http\Controllers\Controller;
use App\Http\Resources\Customer\InvoiceResource as CustomerInvoiceResource;
use App\Mail\InvoiceViewedMail;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\EmailLog;
use App\Models\Invoice;
use Illuminate\Http\Request;

class InvoicePdfController extends Controller
{
    public function getPdf(EmailLog $emailLog, Request $request): mixed
    {
        $invoice = $emailLog->validMailable(Invoice::class, $request->header('company'));
        abort_unless($invoice, 403, 'Invalid or expired document link.');

        if ($invoice->status == Invoice::STATUS_SENT || $invoice->status == Invoice::STATUS_DRAFT) {
            $invoice->status = Invoice::STATUS_VIEWED;
            $invoice->viewed = true;
            $invoice->save();
            $notifyInvoiceViewed = CompanySetting::getSetting(
                'notify_invoice_viewed',
                $invoice->company_id
            );

            if ($notifyInvoiceViewed == 'YES') {
                $data['invoice'] = Invoice::findOrFail($invoice->id)->toArray();
                $data['user'] = Customer::find($invoice->customer_id)->toArray();
                $notificationEmail = CompanySetting::getSetting(
                    'notification_email',
                    $invoice->company_id
                );

                \Mail::to($notificationEmail)->send(new InvoiceViewedMail($data));
            }
        }

        if ($request->has('pdf')) {
            return $invoice->getGeneratedPDFOrStream('invoice');
        }

        return view('app')->with([
            'customer_logo' => get_company_setting('customer_portal_logo', $invoice->company_id),
            'current_theme' => get_company_setting('customer_portal_theme', $invoice->company_id),
        ]);
    }

    public function getInvoice(EmailLog $emailLog): CustomerInvoiceResource
    {
        $invoice = $emailLog->validMailable(Invoice::class);
        abort_unless($invoice, 403, 'Invalid or expired document link.');

        $invoice->load([
            'items.taxes.taxType',
            'customer.currency',
            'customer.billingAddress.country',
            'customer.shippingAddress.country',
            'customer.fields.customField',
            'taxes.taxType',
            'taxes.currency',
            'company',
            'currency',
            'fields.customField',
        ]);

        return new CustomerInvoiceResource($invoice);
    }
}
