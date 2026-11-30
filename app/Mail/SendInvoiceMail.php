<?php

namespace App\Mail;

use App\Models\EmailLog;
use App\Models\Invoice;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class SendInvoiceMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public $data = [];

    /**
     * Create a new message instance.
     *
     */
    public function __construct(
        array $data,
        public Invoice $invoice,
        public EmailLog $emailLog
    ) {
        $this->data = $data;
    }

    /**
     * Build the message.
     *
     */
    public function build(): self
    {
        $this->data['url'] = route('invoice', ['email_log' => $this->emailLog->token]);

        $mailContent = $this->from($this->data['from'], config('mail.from.name'))
            ->subject($this->data['subject'])
            ->markdown('emails.send.invoice', ['data' => $this->data]);

        if ($this->data['attach']['enabled'] ?? false) {
            $pdf = $this->invoice->getPDFData();
            $mailContent->attachData(
                $pdf->output(),
                $this->data['invoice']['invoice_number'].'.pdf'
            );
        }

        return $mailContent;
    }
}
