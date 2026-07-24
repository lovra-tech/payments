<?php

namespace Dpsoft\Payments\Classes;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Dpsoft\Payments\Interfaces\PaymentInterface;
use Dpsoft\Payments\Classes\BaseController;

class FawaterkPayment extends BaseController implements PaymentInterface
{
    public $fawaterk_api_key;
    public $fawaterk_client_id;
    public $fawaterk_client_secret;
    public $fawaterk_base_url;
    public $fawaterk_mode;
    public $fawaterk_currency;
    public $fawaterk_provider_key;
    public $fawaterk_checkout_mode;
    public $fawaterk_iframe_js_url;
    public $fawaterk_iframe_listing;
    public $verify_route_name;
    public $app_name;

    public function __construct()
    {
        $this->fawaterk_api_key = config('dpsoft-payments.FAWATERK_API_KEY');
        $this->fawaterk_client_id = config('dpsoft-payments.FAWATERK_CLIENT_ID');
        $this->fawaterk_client_secret = config('dpsoft-payments.FAWATERK_CLIENT_SECRET');
        $this->fawaterk_mode = config('dpsoft-payments.FAWATERK_MODE', 'test');
        $this->fawaterk_base_url = config('dpsoft-payments.FAWATERK_BASE_URL') ?: $this->getDefaultBaseUrl();
        $this->fawaterk_currency = config('dpsoft-payments.FAWATERK_CURRENCY', 'EGP');
        $this->fawaterk_provider_key = config('dpsoft-payments.FAWATERK_PROVIDER_KEY');
        $this->fawaterk_checkout_mode = strtolower(config('dpsoft-payments.FAWATERK_CHECKOUT_MODE', 'redirect'));
        $this->fawaterk_iframe_js_url = config('dpsoft-payments.FAWATERK_IFRAME_JS_URL', 'https://app.fawaterk.com/fawaterkPlugin/fawaterkPlugin.js');
        $this->fawaterk_iframe_listing = config('dpsoft-payments.FAWATERK_IFRAME_LISTING', 'horizontal');
        $this->verify_route_name = config('dpsoft-payments.VERIFY_ROUTE_NAME');
        $this->app_name = config('dpsoft-payments.APP_NAME');
    }

    private function getDefaultBaseUrl(): string
    {
        return $this->fawaterk_mode === 'live' ? 'https://app.fawaterk.com' : 'https://staging.fawaterk.com';
    }

    private function getAccessToken(): string
    {
        if (empty($this->fawaterk_client_id) || empty($this->fawaterk_client_secret)) {
            throw new \RuntimeException('Fawaterk OAuth credentials are not configured. Set FAWATERK_CLIENT_ID and FAWATERK_CLIENT_SECRET in your .env (dashboard → Integrations → OAuth client credentials).');
        }

        $cacheKey = 'fawaterk_access_token_' . md5($this->fawaterk_client_id . $this->fawaterk_base_url);
        $cached = Cache::get($cacheKey);
        if ($cached) {
            return $cached;
        }

        $response = Http::post($this->fawaterk_base_url . '/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $this->fawaterk_client_id,
            'client_secret' => $this->fawaterk_client_secret,
        ]);

        $data = $response->json();
        if (!$response->successful() || empty($data['access_token'])) {
            $error = $data['error'] ?? 'unknown';
            $description = $data['error_description'] ?? $data['message'] ?? $response->body();
            throw new \RuntimeException("Failed to obtain Fawaterk access token: [{$error}] {$description}");
        }

        $expiresIn = max(60, ($data['expires_in'] ?? 3600) - 60);
        Cache::put($cacheKey, $data['access_token'], now()->addSeconds($expiresIn));

        return $data['access_token'];
    }

    private function getAuthHeaders(): array
    {
        return [
            'Authorization' => 'Bearer ' . $this->getAccessToken(),
            'Content-Type' => 'application/json',
        ];
    }

    /**
     * @param mixed $amount
     * @param mixed $user_id
     * @param mixed $user_first_name
     * @param mixed $user_last_name
     * @param mixed $user_email
     * @param mixed $user_phone
     * @param mixed $source
     * @return array
     */
    public function pay($amount = null, $user_id = null, $user_first_name = null, $user_last_name = null, $user_email = null, $user_phone = null, $source = null): array
    {
        $this->setPassedVariablesToGlobal($amount, $user_id, $user_first_name, $user_last_name, $user_email, $user_phone, $source);

        $required_fields = ['amount', 'user_first_name', 'user_last_name'];
        $this->checkRequiredFields($required_fields, 'FAWATERK');

        $this->currency = $this->currency ?? $this->fawaterk_currency;

        if ($this->fawaterk_checkout_mode === 'iframe') {
            return $this->payWithIframe();
        }

        return $this->payWithRedirect();
    }

    private function buildPaymentRequestBody(): array
    {
        $localReference = $this->user_id ? (string) $this->user_id : uniqid();
        $verifyUrl = route($this->verify_route_name, ['gateway' => 'fawaterk']);

        return [
            'cartTotal' => (float) $this->formatAmount($this->amount, $this->currency),
            'currency' => $this->currency,
            'customer' => [
                'first_name' => $this->user_first_name,
                'last_name' => $this->user_last_name,
                'email' => $this->user_email ?? '',
                'phone' => $this->user_phone ?? '',
                'address' => '',
            ],
            'cartItems' => [
                [
                    'name' => 'Payment - ' . ($this->app_name ?? 'Service'),
                    'price' => (float) $this->formatAmount($this->amount, $this->currency),
                    'quantity' => 1,
                ],
            ],
            'redirectionUrls' => [
                'successUrl' => $verifyUrl . '?status=success&ref=' . urlencode($localReference),
                'failUrl' => $verifyUrl . '?status=fail&ref=' . urlencode($localReference),
                'pendingUrl' => $verifyUrl . '?status=pending&ref=' . urlencode($localReference),
                'webhookUrl' => $verifyUrl . '_json',
            ],
            'pay_load' => [
                'reference' => $localReference,
                'amount' => $this->amount,
                'currency' => $this->currency,
            ],
            'tr_number' => $localReference,
        ];
    }

    private function payWithRedirect(): array
    {
        $payload = $this->buildPaymentRequestBody();
        $localReference = $payload['tr_number'];

        try {
            $response = Http::withHeaders($this->getAuthHeaders())
                ->post($this->fawaterk_base_url . '/api/v3/createTransaction', $payload);

            $responseData = $response->json();

            if (!$response->successful() || ($responseData['status'] ?? '') !== 'success' || empty($responseData['data']['url'])) {
                $message = $responseData['message'] ?? $response->body();
                if (is_array($message)) {
                    $message = json_encode($message, JSON_UNESCAPED_UNICODE);
                }
                return [
                    'payment_id' => $localReference,
                    'html' => '<p>Fawaterk payment creation failed: ' . e($message) . '</p>',
                    'redirect_url' => '',
                    'success' => false,
                    'message' => __('dpsoft::messages.PAYMENT_FAILED'),
                    'process_data' => $responseData,
                ];
            }

            return [
                'payment_id' => $responseData['data']['intent_key'] ?? $localReference,
                'redirect_url' => $responseData['data']['url'],
                'html' => '',
            ];
        } catch (\Exception $e) {
            return [
                'payment_id' => $localReference,
                'html' => '<p>Fawaterk payment error: ' . e($e->getMessage()) . '</p>',
                'redirect_url' => '',
                'success' => false,
                'message' => __('dpsoft::messages.PAYMENT_FAILED'),
                'process_data' => ['error' => $e->getMessage()],
            ];
        }
    }

    private function payWithIframe(): array
    {
        if (empty($this->fawaterk_api_key) || empty($this->fawaterk_provider_key)) {
            return [
                'payment_id' => null,
                'html' => '<p>Fawaterk iframe requires FAWATERK_API_KEY and FAWATERK_PROVIDER_KEY.</p>',
                'redirect_url' => '',
                'success' => false,
                'message' => __('dpsoft::messages.PAYMENT_FAILED'),
                'process_data' => [],
            ];
        }

        $domain = $this->getIframeDomain();
        $hashKey = $this->generateIframeHashKey($domain);
        $requestBody = $this->buildPaymentRequestBody();

        $pluginConfig = [
            'envType' => $this->fawaterk_mode === 'live' ? 'live' : 'test',
            'hashKey' => $hashKey,
            'style' => ['listing' => $this->fawaterk_iframe_listing],
            'requestBody' => $requestBody,
        ];

        $pluginConfigJson = json_encode($pluginConfig, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP);

        $html = <<<HTML
<div id="fawaterkDivId"></div>
<script src="{$this->fawaterk_iframe_js_url}"></script>
<script>
(function() {
    var pluginConfig = {$pluginConfigJson};
    fawaterkCheckoutV2(pluginConfig);
})();
</script>
HTML;

        return [
            'payment_id' => $requestBody['tr_number'],
            'html' => $html,
            'redirect_url' => '',
        ];
    }

    private function getIframeDomain(): string
    {
        $domain = '';
        if (function_exists('request') && request()) {
            $domain = rtrim(request()->getSchemeAndHttpHost(), '/');
        }
        if (empty($domain)) {
            $domain = rtrim(config('app.url', 'https://example.com'), '/');
        }
        return $domain;
    }

    private function generateIframeHashKey(string $domain): string
    {
        $queryParam = "Domain={$domain}&ProviderKey={$this->fawaterk_provider_key}";
        return hash_hmac('sha256', $queryParam, $this->fawaterk_api_key, false);
    }

    /**
     * @param Request $request
     * @return array
     */
    public function verify(Request $request): array
    {
        $identifier = $request->input('intent_key')
            ?? $request->input('transaction_key')
            ?? $request->input('invoice_key')
            ?? $request->input('invoiceKey');
        $invoiceId = $request->input('invoice_id')
            ?? $request->input('invoiceId')
            ?? $request->input('transaction_id');
        $ref = $request->input('ref');
        $status = $request->input('status') ?? $request->input('invoice_status') ?? 'success';

        if (!$identifier && !$invoiceId && !$ref) {
            return [
                'success' => false,
                'payment_id' => null,
                'message' => __('dpsoft::messages.PAYMENT_FAILED') . ': Missing transaction identifier',
                'process_data' => $request->all(),
            ];
        }

        if (in_array(strtolower($status), ['fail', 'failed', 'cancel', 'cancelled', 'expired'])) {
            return [
                'success' => false,
                'payment_id' => $identifier ?? $invoiceId ?? $ref,
                'message' => __('dpsoft::messages.PAYMENT_FAILED'),
                'process_data' => $request->all(),
            ];
        }

        try {
            $lookupKey = $identifier ?? $invoiceId;
            $response = Http::withHeaders($this->getAuthHeaders())
                ->post($this->fawaterk_base_url . '/api/v3/getTransactionData', [
                    'intent_key' => $lookupKey,
                ]);

            $responseData = $response->json();

            if (!$response->successful() || ($responseData['status'] ?? '') !== 'success') {
                $paymentId = $identifier ?? $ref ?? $invoiceId;
                return [
                    'success' => false,
                    'payment_id' => $paymentId,
                    'message' => __('dpsoft::messages.PAYMENT_FAILED') . ': Could not verify transaction',
                    'process_data' => $responseData,
                ];
            }

            $transactionData = $responseData['data'] ?? [];
            $resolvedIntentKey = $transactionData['intent_key'] ?? $identifier ?? $ref ?? $invoiceId;

            if ($request->has('transactionHashKey')) {
                $expectedHash = $this->generateTransactionHashKey($request->all());
                if (!hash_equals($expectedHash, $request->input('transactionHashKey'))) {
                    return [
                        'success' => false,
                        'payment_id' => $resolvedIntentKey,
                        'message' => __('dpsoft::messages.PAYMENT_FAILED') . ': Invalid webhook hash',
                        'process_data' => $request->all(),
                    ];
                }
            } elseif ($request->has('hashKey')) {
                $expectedHash = $this->generateLegacyHashKey($request->all(), $transactionData);
                if (!hash_equals($expectedHash, $request->input('hashKey'))) {
                    return [
                        'success' => false,
                        'payment_id' => $resolvedIntentKey,
                        'message' => __('dpsoft::messages.PAYMENT_FAILED') . ': Invalid webhook hash',
                        'process_data' => $request->all(),
                    ];
                }
            }

            $isPaid = (int) ($transactionData['paid'] ?? 0) === 1;
            $amountValid = true;
            if ($this->amount !== null) {
                $apiTotal = (float) ($transactionData['total'] ?? 0);
                $expectedTotal = (float) $this->amount;
                $amountValid = (abs($apiTotal - $expectedTotal) < 0.01);
            }

            if ($isPaid && $amountValid) {
                return [
                    'success' => true,
                    'payment_id' => $resolvedIntentKey,
                    'message' => __('dpsoft::messages.PAYMENT_DONE'),
                    'process_data' => $transactionData,
                ];
            }

            return [
                'success' => false,
                'payment_id' => $resolvedIntentKey,
                'message' => __('dpsoft::messages.PAYMENT_FAILED'),
                'process_data' => $transactionData,
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'payment_id' => $identifier ?? $ref ?? $invoiceId,
                'message' => __('dpsoft::messages.PAYMENT_FAILED') . ': ' . $e->getMessage(),
                'process_data' => ['error' => $e->getMessage()],
            ];
        }
    }

    private function generateTransactionHashKey(array $data): string
    {
        $transactionId = $data['transaction_id'] ?? '';
        $transactionKey = $data['transaction_key'] ?? '';
        $paymentMethod = $data['payment_method'] ?? '';
        $queryParam = "TransactionId={$transactionId}&TransactionKey={$transactionKey}&PaymentMethod={$paymentMethod}";
        return hash_hmac('sha256', $queryParam, $this->fawaterk_api_key, false);
    }

    private function generateLegacyHashKey(array $data, array $transactionData): string
    {
        $invoiceId = $data['invoice_id'] ?? $data['invoiceId'] ?? $transactionData['invoice_id'] ?? '';
        $invoiceKey = $data['invoice_key'] ?? $data['invoiceKey'] ?? $transactionData['invoice_key'] ?? '';
        $paymentMethod = $data['payment_method'] ?? $data['paymentMethod'] ?? $transactionData['payment_method'] ?? '';
        $queryParam = "InvoiceId={$invoiceId}&InvoiceKey={$invoiceKey}&PaymentMethod={$paymentMethod}";
        return hash_hmac('sha256', $queryParam, $this->fawaterk_api_key, false);
    }

    private function formatAmount($amount, string $currency): string
    {
        $currency = strtoupper($currency);
        $zeroDecimal = ['BIF','CLP','DJF','GNF','JPY','KMF','KRW','MGA','PYG','RWF','UGX','VND','VUV','XAF','XOF','XPF','HUF','TWD'];
        $threeDecimal = ['BHD','JOD','KWD','OMR','TND'];

        if (in_array($currency, $zeroDecimal, true)) {
            return (string) (int) round($amount);
        }

        if (in_array($currency, $threeDecimal, true)) {
            return number_format($amount, 3, '.', '');
        }

        return number_format($amount, 2, '.', '');
    }
}
