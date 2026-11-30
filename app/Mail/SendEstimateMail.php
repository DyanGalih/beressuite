<?php

namespace App\Mail;

use App\Models\EmailLog;
use App\Models\Estimate;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class SendEstimateMail extends Mailable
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
        public Estimate $estimate,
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
        $this->data['url'] = route('estimate', ['email_log' => $this->emailLog->token]);

        $mailContent = $this->from($this->data['from'], config('mail.from.name'))
            ->subject($this->data['subject'])
            ->markdown('emails.send.estimate', ['data' => $this->data]);

        if ($this->data['attach']['enabled'] ?? false) {
            $pdf = $this->estimate->getPDFData();
            $mailContent->attachData(
                $pdf->output(),
                $this->data['estimate']['estimate_number'].'.pdf'
            );
        }

        return $mailContent;
    }
}
