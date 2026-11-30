<?php

namespace App\Actions\PaymentMethod;

use App\Actions\Action;
use App\Models\PaymentMethod;
use Illuminate\Support\Facades\DB;

class CreatePaymentMethod implements Action
{
    public function __invoke(array $data): PaymentMethod
    {
        return DB::transaction(fn (): PaymentMethod => PaymentMethod::create($data));
    }
}
