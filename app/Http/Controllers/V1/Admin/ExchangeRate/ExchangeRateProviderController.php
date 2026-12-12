<?php

namespace App\Http\Controllers\V1\Admin\ExchangeRate;

use App\Http\Controllers\Controller;
use App\Http\Requests\ExchangeRateProviderRequest;
use App\Http\Resources\ExchangeRateProviderResource;
use App\Models\ExchangeRateProvider;
use App\Traits\ExchangeRateProvidersTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class ExchangeRateProviderController extends Controller
{
    use ExchangeRateProvidersTrait;

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request): \Illuminate\Http\Resources\Json\AnonymousResourceCollection
    {
        $this->authorize('viewAny', ExchangeRateProvider::class);

        $limit = $request->has('limit') ? $request->limit : 5;

        $exchangeRateProviders = ExchangeRateProvider::whereCompany($request->header('company'))->with('company')->paginate($limit);

        return ExchangeRateProviderResource::collection($exchangeRateProviders);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(ExchangeRateProviderRequest $request): \Illuminate\Http\JsonResponse|\App\Http\Resources\ExchangeRateProviderResource
    {
        $this->authorize('create', ExchangeRateProvider::class);

        $payload = $request->getExchangeRateProviderPayload();
        $query = ExchangeRateProvider::checkActiveCurrencies(
            $payload['currencies'] ?? [],
            $request->header('company')
        );

        if (count($query) !== 0) {
            return respondJson('currency_used', 'Currency used.');
        }

        $checkConverterApi = $this->checkProviderStatus($payload);

        if ($checkConverterApi->status() == 200) {
            $exchangeRateProvider = ExchangeRateProvider::createFromPayload($payload);

            $exchangeRateProvider->loadMissing('company');

            return new ExchangeRateProviderResource($exchangeRateProvider);
        }

        return $checkConverterApi;
    }

    /**
     * Display the specified resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function show(ExchangeRateProvider $exchangeRateProvider): \App\Http\Resources\ExchangeRateProviderResource
    {
        $this->authorize('view', $exchangeRateProvider);

        $exchangeRateProvider->loadMissing('company');

        return new ExchangeRateProviderResource($exchangeRateProvider);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function update(ExchangeRateProviderRequest $request, ExchangeRateProvider $exchangeRateProvider): \Illuminate\Http\JsonResponse|\App\Http\Resources\ExchangeRateProviderResource
    {
        $this->authorize('update', $exchangeRateProvider);

        $query = $exchangeRateProvider->checkUpdateActiveCurrencies(
            $request->input('currencies', []),
            (bool) $request->input('active'),
            $request->header('company')
        );

        if (count($query) !== 0) {
            return respondJson('currency_used', 'Currency used.');
        }

        $providedKey = $request->key;
        if (! $request->filled('key')) {
            $isSameDriver = $request->driver === $exchangeRateProvider->driver;
            $isSameEndpoint = data_get($request->driver_config, 'url') === data_get($exchangeRateProvider->driver_config, 'url');
            if (! ($isSameDriver && $isSameEndpoint)) {
                return respondJson('key_required', 'A key is required when the driver or URL changes.');
            }
        }

        $payload = $request->getExchangeRateProviderPayload();
        $statusCheckPayload = $payload;
        if (! filled($providedKey)) {
            $statusCheckPayload['key'] = $exchangeRateProvider->key;
            unset($payload['key']);
        }

        $checkConverterApi = $this->checkProviderStatus($statusCheckPayload);

        if ($checkConverterApi->status() == 200) {
            $exchangeRateProvider->updateFromPayload($payload);

            $exchangeRateProvider->loadMissing('company');

            return new ExchangeRateProviderResource($exchangeRateProvider);
        }

        return $checkConverterApi;
    }

    private function checkProviderStatus(array $data)
    {
        switch ($data['driver']) {
            case 'currency_freak':
                $url = "https://api.currencyfreaks.com/latest?apikey=".$data['key']."&symbols=INR&base=USD";
                $response = Http::get($url)->json();

                if (($response['success'] ?? true) === false) {
                    return respondJson($response['error']['message'], $response['error']['message']);
                }

                return response()->json([
                    'exchangeRate' => array_values($response['rates']),
                ], 200);

            case 'currency_layer':
                $url = "https://api.currencylayer.com/live?access_key=".$data['key']."&source=INR&currencies=USD";
                $response = Http::get($url)->json();

                if (($response['success'] ?? true) === false) {
                    return respondJson($response['error']['info'], $response['error']['info']);
                }

                return response()->json([
                    'exchangeRate' => array_values($response['quotes']),
                ], 200);

            case 'open_exchange_rate':
                $url = "https://openexchangerates.org/api/latest.json?app_id=".$data['key']."&base=INR&symbols=USD";
                $response = Http::get($url)->json();

                if (array_key_exists('error', $response)) {
                    return respondJson($response['message'], $response['description']);
                }

                return response()->json([
                    'exchangeRate' => array_values($response['rates']),
                ], 200);

            case 'currency_converter':
                $url = $this->getCurrencyConverterUrl($data['driver_config']);
                $url = $url."/api/v7/convert?apiKey=".$data['key'];
                $query = 'INR_USD';
                $response = Http::get($url."&q={$query}&compact=y")->json();

                return response()->json([
                    'exchangeRate' => array_values($response[$query]),
                ], 200);
        }
    }

    /**
     * Remove the specified resource from storage.
     *
     * @return \Illuminate\Http\Response
     */
    public function destroy(ExchangeRateProvider $exchangeRateProvider): \Illuminate\Http\JsonResponse
    {
        $this->authorize('delete', $exchangeRateProvider);

        if ($exchangeRateProvider->active == true) {
            return respondJson('provider_active', 'Provider Active.');
        }

        $exchangeRateProvider->delete();

        return response()->json([
            'success' => true,
        ]);
    }
}
