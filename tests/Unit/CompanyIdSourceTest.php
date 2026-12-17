<?php

test('invoice and estimate DTOs read company id only from the middleware header', function () {
    foreach ([
        app_path('Data/Invoice/InvoiceData.php'),
        app_path('Data/Estimate/EstimateData.php'),
    ] as $path) {
        $contents = file_get_contents($path);

        expect($contents)->not->toContain("input('company_id')")
            ->not->toContain('$request->company_id')
            ->toContain("header('company')");
    }
});
