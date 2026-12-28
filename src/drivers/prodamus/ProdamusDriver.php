<?php namespace professionalweb\payment\drivers\prodamus;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use professionalweb\payment\contracts\Form;
use professionalweb\payment\contracts\Receipt;
use professionalweb\payment\contracts\PayService;
use professionalweb\payment\contracts\PayProtocol;
use professionalweb\payment\models\PayServiceOption;
use professionalweb\payment\interfaces\ProdamusService;

class ProdamusDriver implements PayService, ProdamusService
{
    /**
     * Module config
     *
     * @var array
     */
    private $config;

    /**
     * @var array
     */
    private $response = [];

    public const PAYMENT_ID_PARAM = '_param_payment_id';

    private const FORM_HOST = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.payform\.ru';
    private const CURRENCIES = ['rub', 'usd', 'eur', 'kzt', 'byn'];

    public function __construct(array $config = [])
    {
        $this->setConfig($config);
    }

    /**
     * Get name of payment service
     *
     * @return string
     */
    public function getName(): string
    {
        return self::PAYMENT_PRODAMUS;
    }

    /**
     * Pay
     *
     * @param mixed $orderId
     * @param mixed $paymentId
     * @param float $amount
     * @param string $currency
     * @param string $paymentType
     * @param string $successReturnUrl
     * @param string $failReturnUrl
     * @param string $description
     * @param array $extraParams
     * @param Receipt|null $receipt
     *
     * @return string
     * @throws \Exception
     */
    public function getPaymentLink($orderId, $paymentId, float $amount, string $currency = self::CURRENCY_RUR, string $paymentType = self::PAYMENT_TYPE_CARD, string $successReturnUrl = '', string $failReturnUrl = '', string $description = '', array $extraParams = [], ?Receipt $receipt = null): string
    {
        $host = $this->formHost();
        $sys = trim((string)($this->config['sys'] ?? ''));
        $notificationUrl = trim((string)($this->config['notificationUrl'] ?? ''));
        if ($host === '' || ($notificationUrl !== '' && $sys === '')) {
            throw new \InvalidArgumentException('Invalid Prodamus form or missing integration code');
        }
        if ($notificationUrl !== '' && (!filter_var($notificationUrl, FILTER_VALIDATE_URL) || parse_url($notificationUrl, PHP_URL_SCHEME) !== 'https')) {
            throw new \InvalidArgumentException('Invalid Prodamus notification URL');
        }

        $currency = strtolower($currency);
        $currency = $currency === 'rur' ? 'rub' : $currency;
        if (!in_array($currency, self::CURRENCIES, true)) {
            throw new \InvalidArgumentException('Unsupported Prodamus currency');
        }

        $products = $receipt !== null ? $receipt->toArray() : [];
        $total = 0;
        foreach ($products as $product) {
            if ($product['quantity'] < 1 || $product['price'] < 0) {
                throw new \InvalidArgumentException('Invalid Prodamus receipt item');
            }
            $total += (int)round($product['price'] * 100) * $product['quantity'];
        }
        if ($total <= 0 || $total !== (int)round($amount * 100)) {
            throw new \InvalidArgumentException('Prodamus receipt does not match the payment');
        }

        // Only sign fields that will actually be sent in the form body.
        $data = array_filter([
            'do'                   => 'link',
            'order_id'             => (string)$orderId,
            self::PAYMENT_ID_PARAM => (string)$paymentId,
            'payments_limit'       => 1,
            'currency'             => $currency,
            'products'             => $products,
            'customer_phone'       => $extraParams['phone'] ?? '',
            'customer_email'       => $extraParams['email'] ?? '',
            'customer_extra'       => $description,
            'urlReturn'            => $failReturnUrl,
            'urlSuccess'           => $successReturnUrl,
            'sys'                  => $sys,
            'urlNotification'      => $notificationUrl,
        ], static fn ($value) => $value !== '' && $value !== null);

        $data['signature'] = Hmac::create($data, $this->config['secret'] ?? null);
        if ($data['signature'] === false) {
            throw new \InvalidArgumentException('Cannot sign Prodamus payment request');
        }

        $response = Http::asForm()->connectTimeout(5)->timeout(15)->withoutRedirecting()
            ->post('https://' . $host . '/', $data);
        if (!$response->successful()) {
            throw new \RuntimeException('Prodamus payment link request failed with HTTP ' . $response->status());
        }

        $link = trim($response->body());
        if (!filter_var($link, FILTER_VALIDATE_URL) || !preg_match('~\Ahttps://(?:payform\.ru|' . self::FORM_HOST . ')/~i', $link)) {
            throw new \RuntimeException('Invalid payment link returned by Prodamus');
        }

        return $link;
    }

    private function formHost(): string
    {
        $domain = trim((string)($this->config['domain'] ?? ''));

        return preg_match('~\A(?:https://)?(' . self::FORM_HOST . ')/?\z~i', $domain, $matches)
            ? strtolower($matches[1]) : '';
    }

    /**
     * Payment system need form
     * You can not get url for redirect
     *
     * @return bool
     */
    public function needForm(): bool
    {
        return false;
    }

    /**
     * Generate payment form
     *
     * @param mixed $orderId
     * @param mixed $paymentId
     * @param float $amount
     * @param string $currency
     * @param string $paymentType
     * @param string $successReturnUrl
     * @param string $failReturnUrl
     * @param string $description
     * @param array $extraParams
     * @param Receipt|null $receipt
     *
     * @return Form
     * @throws \Exception
     */
    public function getPaymentForm($orderId, $paymentId, float $amount, string $currency = self::CURRENCY_RUR, string $paymentType = self::PAYMENT_TYPE_CARD, string $successReturnUrl = '', string $failReturnUrl = '', string $description = '', array $extraParams = [], ?Receipt $receipt = null): Form
    {
        throw new \Exception();
    }

    /**
     * The signature covers the POST body before TrimStrings and ConvertEmptyStringsToNull.
     * Never merge query parameters into a signed notification.
     */
    public static function notificationData(Request $request): array
    {
        if (!$request->isMethod('POST')) {
            return [];
        }

        $body = $request->getContent();
        if ($request->isJson()) {
            $data = json_decode($body, true);

            return is_array($data) ? $data : [];
        }
        if ($body !== '' && stripos($request->header('Content-Type', ''), 'application/x-www-form-urlencoded') === 0) {
            parse_str($body, $data);

            return $data;
        }

        return $request->request->all();
    }

    /**
     * Validate request
     *
     * @param array $data
     *
     * @return bool
     */
    public function validate(array $data): bool
    {
        $sign = app(Request::class)->header('Sign');
        if (!is_string($sign) || !Hmac::verify($data, $this->config['secret'] ?? null, $sign)) {
            return false;
        }

        $domain = $data['domain'] ?? null;
        $host = $this->formHost();
        $sum = $data['sum'] ?? null;
        $transaction = $data['order_id'] ?? null;
        $currency = array_key_exists('currency', $data) ? $data['currency'] : 'rub';

        return $host !== '' && is_string($domain) && strtolower($domain) === $host
            && is_string($data['order_num'] ?? null) && $data['order_num'] !== ''
            && (is_int($transaction) || is_string($transaction)) && preg_match('/^[1-9][0-9]*$/D', (string)$transaction)
            && is_scalar($sum) && !is_bool($sum) && preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D', (string)$sum) && (float)$sum > 0
            && is_string($currency) && in_array(strtolower($currency), self::CURRENCIES, true)
            && in_array($data['payment_status'] ?? null, ['success', 'order_canceled', 'order_denied'], true)
            && (!array_key_exists('demo_mode', $data) || in_array($data['demo_mode'], ['0', 0], true))
            && !array_key_exists('subscription', $data);
    }

    /**
     * Parse notification
     *
     * @param array $data
     *
     * @return $this
     */
    public function setResponse(array $data): PayService
    {
        $this->response = $data;

        return $this;
    }

    /**
     * Get order ID
     *
     * @return string
     */
    public function getOrderId(): string
    {
        return is_string($this->response['order_num'] ?? null) ? $this->response['order_num'] : '';
    }

    /**
     * Get payment id
     *
     * @return string
     */
    public function getPaymentId(): string
    {
        $id = $this->response[self::PAYMENT_ID_PARAM] ?? null;

        return is_string($id) ? $id : '';
    }

    /**
     * Get operation status
     *
     * @return string
     */
    public function getStatus(): string
    {
        return is_string($this->response['payment_status'] ?? null) ? $this->response['payment_status'] : '';
    }

    /**
     * Is payment succeed
     *
     * @return bool
     */
    public function isSuccess(): bool
    {
        return $this->getStatus() === 'success';
    }

    /**
     * Get transaction ID
     *
     * @return string
     */
    public function getTransactionId(): string
    {
        $id = $this->response['order_id'] ?? null;

        return is_int($id) || is_string($id) ? (string)$id : '';
    }

    /**
     * Get transaction amount
     *
     * @return float
     */
    public function getAmount(): float
    {
        return (float)($this->response['sum'] ?? 0);
    }

    /**
     * Get error code
     *
     * @return string
     */
    public function getErrorCode(): string
    {
        return '';
    }

    /**
     * Get payment provider
     *
     * @return string
     */
    public function getProvider(): string
    {
        return self::PAYMENT_PRODAMUS;
    }

    /**
     * Get PAN
     *
     * @return string
     */
    public function getPan(): string
    {
        return $this->response['card_number'] ?? '';
    }

    /**
     * Get payment datetime
     *
     * @return string
     */
    public function getDateTime(): string
    {
        return $this->response['date'] ?? '';
    }

    /**
     * Get payment currency
     *
     * @return string
     */
    public function getCurrency(): string
    {
        // Some older form notifications omit the currency for ruble payments.
        return strtoupper($this->response['currency'] ?? 'rub');
    }

    /**
     * Get card type. Visa, MC etc
     *
     * @return string
     */
    public function getCardType(): string
    {
        return '';
    }

    /**
     * Get card expiration date
     *
     * @return string
     */
    public function getCardExpDate(): string
    {
        return $this->response['card_expiry'] ?? '';
    }

    /**
     * Get cardholder name
     *
     * @return string
     */
    public function getCardUserName(): string
    {
        return $this->response['card_holder'] ?? '';
    }

    /**
     * Get card issuer
     *
     * @return string
     */
    public function getIssuer(): string
    {
        return $this->response['bank_id'] ?? '';
    }

    /**
     * Get e-mail
     *
     * @return string
     */
    public function getEmail(): string
    {
        return $this->response['customer_email'] ?? '';
    }

    /**
     * Get payment type. 'GooglePay' for example
     *
     * @return string
     */
    public function getPaymentType(): string
    {
        return '';
    }

    /**
     * Set transport/protocol wrapper
     *
     * @param PayProtocol $protocol
     *
     * @return $this
     */
    public function setTransport(PayProtocol $protocol): PayService
    {
        return $this;
    }

    /**
     * Prepare response on notification request
     *
     * @param int $errorCode
     *
     * @return Response
     */
    public function getNotificationResponse(?int $errorCode = null): Response
    {
        $result = new Response();

        if ($errorCode === self::RESPONSE_SUCCESS) {
            $result->setContent('OK ');
        } else {
            $result->setContent('NOT OK')->setStatusCode(400);
        }

        return $result;
    }

    /**
     * Prepare response on check request
     *
     * @param int|null $errorCode
     *
     * @return Response
     */
    public function getCheckResponse(?int $errorCode = null): Response
    {
        return $this->getNotificationResponse($errorCode);
    }

    /**
     * Get last error code
     *
     * @return int
     */
    public function getLastError(): int
    {
        return 0;
    }

    /**
     * Get param by name
     *
     * @param string $name
     *
     * @return mixed
     */
    public function getParam(string $name)
    {
        return $this->response[$name] ?? null;
    }

    /**
     * Get pay service options
     *
     * @return array
     */
    public static function getOptions(): array
    {
        return [
            (new PayServiceOption())->setType(PayServiceOption::TYPE_STRING)->setLabel('Адрес платёжной формы')->setAlias('domain'),
//            (new PayServiceOption())->setType(PayServiceOption::TYPE_STRING)->setLabel('Код')->setAlias('sys'),
            (new PayServiceOption())->setType(PayServiceOption::TYPE_STRING)->setLabel('Секретный код')->setAlias('secret'),
        ];
    }

    /**
     * Set driver configuration
     *
     * @param array $config
     *
     * @return $this
     */
    public function setConfig(array $config): self
    {
        $this->config = $config;

        return $this;
    }
}
