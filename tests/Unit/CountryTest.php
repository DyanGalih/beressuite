<?php

use App\Models\Address;
use App\Models\Country;
use App\Models\Currency;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);
});

test('country has many addresses', function () {
    $country = Country::find(1);

    $address = Address::factory()->count(5)->create([
        'country_id' => $country->id,
    ]);

    $this->assertTrue($country->address()->exists());
});

test('rerunning database seeder preserves and repairs reference data', function () {
    $countryId = Country::find(1)->id;
    $currencyCount = Currency::count();
    $currencyCode = 'USD';
    $currencyId = Currency::where('code', $currencyCode)->value('id');

    DB::table('countries')->where('id', $countryId)->update([
        'code' => 'ZZ',
        'name' => 'Stale Country',
        'phonecode' => 0,
    ]);
    DB::table('currencies')->where('code', $currencyCode)->update([
        'name' => 'Stale Currency',
        'symbol' => '!',
    ]);
    DB::table('countries')->where('id', 2)->delete();
    DB::table('currencies')->where('code', 'MKD')->delete();
    DB::table('countries')->insert([
        'id' => 999,
        'code' => 'ZZZ',
        'name' => 'Outside Dataset',
        'phonecode' => 999,
    ]);

    $address = Address::factory()->create([
        'country_id' => $countryId,
    ]);

    $exitCode = Artisan::call('db:seed', [
        '--class' => 'DatabaseSeeder',
        '--force' => true,
    ]);

    $persistedAddress = Address::find($address->id);
    $country = Country::find($countryId);
    $currency = Currency::where('code', $currencyCode)->first();
    $restoredCountry = Country::find(2);
    $restoredCurrency = Currency::where('code', 'MKD')->first();
    $outOfDatasetCountry = Country::find(999);

    $this->assertSame(0, $exitCode);
    $this->assertNotNull($persistedAddress);
    $this->assertEquals($countryId, $persistedAddress->country_id);
    $this->assertNotNull($country);
    $this->assertEquals('AF', $country->code);
    $this->assertEquals('Afghanistan', $country->name);
    $this->assertEquals(93, $country->phonecode);
    $this->assertNotNull($currency);
    $this->assertEquals('USD', $currency->code);
    $this->assertEquals($currencyId, $currency->id);
    $this->assertEquals('US Dollar', $currency->name);
    $this->assertEquals('$', $currency->symbol);
    $this->assertNotNull($restoredCountry);
    $this->assertEquals('AL', $restoredCountry->code);
    $this->assertEquals('Albania', $restoredCountry->name);
    $this->assertEquals(355, $restoredCountry->phonecode);
    $this->assertNotNull($restoredCurrency);
    $this->assertEquals('MKD', $restoredCurrency->code);
    $this->assertEquals('Macedonian Denar', $restoredCurrency->name);
    $this->assertNotNull($outOfDatasetCountry);
    $this->assertEquals(999, $outOfDatasetCountry->id);
    $this->assertEquals('ZZZ', $outOfDatasetCountry->code);
    $this->assertEquals('Outside Dataset', $outOfDatasetCountry->name);
    $this->assertEquals(999, $outOfDatasetCountry->phonecode);
    $this->assertSame($currencyCount, Currency::count());
});
