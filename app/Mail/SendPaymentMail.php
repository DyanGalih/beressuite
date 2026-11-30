<?php

namespace App\Mail;

use App\Models\EmailLog;
use App\Models\Payment;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class SendPaymentMail extends Mailable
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
        public Payment $payment,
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
        $this->data['url'] = route('payment', ['email_log' => $this->emailLog->token]);

        $mailContent = $this->from($this->data['from'], config('mail.from.name'))
            ->subject($this->data['subject'])
                    ->markdown('emails.send.payment', ['data' => $this->data]);

        if ($this->data['attach']['enabled'] ?? false) {
            $pdf = $this->payment->getPDFData();
            $mailContent->attachData(
                $pdf->output(),
                $this->data['payment']['payment_number'].'.pdf'
            );
        }

        return $mailContent;
    }
}
