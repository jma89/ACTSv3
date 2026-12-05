<?php

declare(strict_types=1);

namespace Acts\Payment;

/**
 * Authorize.net gateway - Accept Hosted (docs/slot-waitlist-payments.md,
 * section 3). The customer enters card data on Authorize.net's hosted page;
 * nothing card-shaped ever enters our process (SAQ-A posture).
 *
 * Flow (Redirect):
 *   initiate()       server-side getHostedPaymentPage API call -> form token
 *                    (valid 15 min); the browser POSTs ['token' => ...] to
 *                    /payment/payment and lands on the hosted form.
 *   handleResponse() the customer returns to our return URL; we fetch
 *                    getTransactionDetails for the returned transaction id
 *                    and verify transHashSHA2 (HMAC-SHA512 over
 *                    "^login^transId^amount^" keyed by the hex Signature Key,
 *                    per Authorize.net's transaction hash upgrade guide)
 *                    BEFORE trusting any of it.
 *
 * refund() uses the modern API's refundTransaction - no card data, no SIM;
 * the earlier "refund requires SIM" assumption is void. ServerPost (SIM)
 * remains unimplemented and OPTIONAL: Accept Hosted covers the payment flow.
 *
 * The HTTP transport is injected (callable(endpoint, request): {status, body})
 * so the whole flow is unit-testable offline with recorded fixtures; the
 * default performs a plain HTTPS POST of JSON. Money is integer cents in this
 * layer; 2-decimal dollar strings only at the gateway boundary.
 */
final class AuthorizeNetGateway implements PaymentGateway
{
    public const NAME = 'authorize_net';

    // The path says "xml" for historical reasons; with Content-Type:
    // application/json the same endpoint accepts/returns JSON (verified live
    // 2026-12-04: the /xml/v1/schema/api.anetcli.service guess 404s).
    private const API_SANDBOX     = 'https://apitest.authorize.net/xml/v1/request.api';
    private const API_PRODUCTION  = 'https://api.authorize.net/xml/v1/request.api';
    private const FORM_SANDBOX    = 'https://test.authorize.net/payment/payment';
    private const FORM_PRODUCTION = 'https://accept.authorize.net/payment/payment';

    /**
     * Parameter carrying the transaction id on our return URL.
     * TODO(sandbox account): confirm the exact name Accept Hosted appends in
     * full-redirect mode - to be verified against a live sandbox run.
     */
    private const RETURN_PARAM_TRANSACTION_ID = 'transactionId';

    /** @var callable(string, array): array{status: int, body: string} */
    private $transport;

    public function __construct(
        private readonly string $apiLoginId,
        private readonly string $transactionKey,
        private readonly string $signatureKey,
        private readonly bool $sandbox = true,
        ?callable $transport = null,
    ) {
        $this->transport = $transport ?? self::defaultTransport();
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function supportedFlows(): array
    {
        // Accept Hosted first (roadmap); SIM-style ServerPost is a follow-up.
        return [FlowType::Redirect];
    }

    public function initiate(PaymentIntent $intent, FlowType $flow): InitiationResult
    {
        if ($flow !== FlowType::Redirect) {
            throw new \InvalidArgumentException(
                'Authorize.net Accept Hosted supports the Redirect flow only (SIM/ServerPost is not implemented yet)',
            );
        }
        if ($intent->amountCents <= 0) {
            throw new \InvalidArgumentException('payment amount must be positive cents');
        }

        $transactionRequest = [
            'transactionType' => 'authCaptureTransaction',
            'amount'          => self::money($intent->amountCents),
            'order'           => [
                'invoiceNumber' => $intent->invoiceNumber,
                'description'   => $intent->orderDescription,
            ],
        ];
        // Prefill names/email only - never card data.
        $billTo = array_filter([
            'firstName' => $intent->customer['firstName'] ?? null,
            'lastName'  => $intent->customer['lastName'] ?? null,
        ]);
        if ($billTo !== []) {
            $transactionRequest['billTo'] = $billTo;
        }
        if (!empty($intent->customer['email'])) {
            $transactionRequest['customer'] = ['email' => $intent->customer['email']];
        }

        // Note (live-verified 2026-12-04): the API validates that the return
        // URL points at a real, resolvable domain - reserved/unresolvable
        // hosts (e.g. .example) are rejected with a misleading E00013
        // "must begin with http:// or https://".
        $returnOptions = ['showReceipt' => false, 'url' => $intent->returnUrl];
        if ($intent->cancelUrl !== null) {
            $returnOptions['cancelUrl'] = $intent->cancelUrl;
        }

        // The API requires a SINGLE root property (verified live 2026-12-04:
        // an unwrapped body is rejected with "JSON root object has multiple
        // properties") - same shape as the vendor docs example.
        $request = [
            'getHostedPaymentPageRequest' => [
                'merchantAuthentication' => $this->merchantAuth(),
                'transactionRequest'    => $transactionRequest,
                'hostedPaymentSettings' => [
                    'setting' => [
                        [
                            'settingName'  => 'hostedPaymentReturnOptions',
                            'settingValue' => json_encode($returnOptions),
                        ],
                    ],
                ],
            ],
        ];

        $envelope = $this->callApi($request);
        // Flat JSON response in reality ({"token": ..., "messages": ...});
        // the nested envelope name is tolerated as a fallback.
        $token = (string) ($envelope['token'] ?? $envelope['getHostedPaymentPageResponse']['token'] ?? '');
        if ($token === '') {
            throw new \RuntimeException('Authorize.net returned no form token');
        }

        return new InitiationResult(
            FlowType::Redirect,
            $this->sandbox ? self::FORM_SANDBOX : self::FORM_PRODUCTION,
            ['token' => $token],
        );
    }

    public function handleResponse(ServerRequest $req): PaymentResult
    {
        $transId = $req->param(self::RETURN_PARAM_TRANSACTION_ID);
        if ($transId === null || $transId === '') {
            return new PaymentResult(false, '', 0, null, 'no transaction id in the return request');
        }

        // Live-verified (2026-12-04): the schema accepts merchantAuthentication
        // + 'transId' (E00040 for an unknown id); the docs' 'refTransactionId'
        // is rejected with E00003 (valid children: clientId, refId, transId,
        // transrefId).
        $envelope = $this->callApi([
            'getTransactionDetailsRequest' => [
                'merchantAuthentication' => $this->merchantAuth(),
                'transId'                => $transId,
            ],
        ]);
        // Same flat-vs-nested tolerance as initiate(); the details shape has
        // not been live-verified yet (needs a real transaction).
        $details = $envelope['getTransactionDetailsResponse'] ?? $envelope;
        $tx = (array) ($details['transaction'] ?? []);

        // Verify BEFORE trusting anything (docs section 3).
        $amountStr = (string) ($tx['amount'] ?? '');
        $expected  = (string) ($tx['transHashSHA2'] ?? '');
        if ($expected === '' || !$this->verifyTransHash($transId, $amountStr, $expected)) {
            return new PaymentResult(false, $transId, 0, null, 'transaction hash verification failed');
        }

        $maskedPan = (string) ($tx['payment']['maskedPan'] ?? '');
        $digits    = preg_replace('/\D/', '', $maskedPan) ?? '';

        return new PaymentResult(
            approved: (($tx['resultCode'] ?? '') === 'Ok'),
            gatewayTxId: $transId,
            amountCents: self::cents($amountStr),
            cardLast4: strlen($digits) >= 4 ? substr($digits, -4) : null,
            reason: (string) ($tx['resultCode'] ?? 'unknown'),
        );
    }

    public function handleWebhook(ServerRequest $req): ?PaymentResult
    {
        // Accept Hosted has no async notification in this flow; the return URL
        // (handleResponse) is the only response channel.
        return null;
    }

    /**
     * Refund via the modern API's refundTransaction (no card data, no SIM).
     * $amount is a positive 2-decimal dollar string; the API validates the
     * original transaction ($gatewayTxId). On success the returned
     * gatewayTxId is the refund's OWN transaction id when the API reports
     * one. API-level errors throw (callApi) - a thrown error never means
     * "refund failed silently"; the caller must not record anything.
     *
     * NOTE: the success-path response shape (transaction.responseCode === 1)
     * is per the API docs and unit-tested, but not yet live-verified - that
     * needs a real transaction (the browser round-trip).
     */
    public function refund(string $gatewayTxId, string $amount): RefundResult
    {
        if ($gatewayTxId === '') {
            throw new \InvalidArgumentException('gateway transaction id is required');
        }
        if (preg_match('/^\d+\.\d{2}$/', $amount) !== 1 || (float) $amount <= 0.0) {
            throw new \InvalidArgumentException("refund amount must be a positive 2-decimal dollar string, got '{$amount}'");
        }

        $envelope = $this->callApi([
            'createTransactionRequest' => [
                'merchantAuthentication' => $this->merchantAuth(),
                'transactionRequest' => [
                    'transactionType' => 'refundTransaction',
                    // Live-verified quirk (2026-12-04): this XSD is ORDER-
                    // sensitive - 'amount' must precede 'refTransId' or the
                    // schema rejects the body (E00003).
                    'amount'     => $amount,
                    'refTransId' => $gatewayTxId,
                ],
            ],
        ]);

        // callApi() threw on any API-level error, so reaching here means the
        // original transaction was found; the transaction-level outcome is
        // responseCode (1 = approved) per the API docs.
        $details = $envelope['createTransactionResponse'] ?? $envelope;
        $tx      = (array) ($details['transaction'] ?? []);

        $responseCode = $tx['responseCode'] ?? null;
        $approved     = ($responseCode === 1 || $responseCode === '1');
        $refundTxId   = (string) ($tx['id'] ?? $tx['transId'] ?? '');

        return new RefundResult(
            success: $approved,
            gatewayTxId: $refundTxId !== '' ? $refundTxId : $gatewayTxId,
            reason: $approved
                ? 'refund approved'
                : 'refund not approved (responseCode ' . (is_scalar($responseCode) ? (string) $responseCode : 'none') . ')',
        );
    }

    /**
     * Verify a transaction hash per Authorize.net's transaction hash upgrade
     * guide: HMAC-SHA512 over "^<apiLoginId>^<transId>^<amount>^" keyed by the
     * hex Signature Key. Authorize.net emits uppercase hex and uses ISO 8859-1
     * throughout; comparison is case-insensitive and constant-time.
     */
    public function verifyTransHash(string $transId, string $amount, string $expectedHash): bool
    {
        if ($this->signatureKey === '') {
            throw new \RuntimeException('no signature key configured - refusing to skip transaction hash verification');
        }
        if (strlen($this->signatureKey) % 2 !== 0 || preg_match('/^[0-9a-fA-F]+$/', $this->signatureKey) !== 1) {
            throw new \InvalidArgumentException('signature key must be an even-length hex string');
        }

        $message = '^' . $this->apiLoginId . '^' . $transId . '^' . $amount . '^';
        $computed = strtoupper(hash_hmac('sha512', $message, hex2bin($this->signatureKey)));

        return hash_equals($computed, strtoupper($expectedHash));
    }

    /* ------------------------------------------------------ internals */

    /** @return array{name: string, transactionKey: string} */
    private function merchantAuth(): array
    {
        return ['name' => $this->apiLoginId, 'transactionKey' => $this->transactionKey];
    }

    /**
     * POST a JSON request to the Authorize.net API. Infrastructure failures
     * (transport, non-200, non-JSON) and API-level errors THROW - callers
     * must not treat those as "payment declined" (the money may have moved).
     *
     * @return array decoded response envelope
     */
    private function callApi(array $request): array
    {
        $endpoint = $this->sandbox ? self::API_SANDBOX : self::API_PRODUCTION;
        $raw      = ($this->transport)($endpoint, $request);

        $status = (int) ($raw['status'] ?? 0);
        if ($status !== 200) {
            throw new \RuntimeException("Authorize.net API transport failure (HTTP {$status})");
        }
        // Authorize.net's JSON responses carry a UTF-8 BOM; json_decode
        // rejects it, so strip it before decoding.
        $body = (string) ($raw['body'] ?? '');
        $decoded = json_decode((string) preg_replace('/^\xEF\xBB\xBF/', '', $body), true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Authorize.net API returned a non-JSON body: ' . substr($body, 0, 200));
        }

        // The JSON API answers FLAT ({"token": ..., "messages": ...} - live-
        // verified 2026-12-04); the XML-style nested envelope
        // ({"getHostedPaymentPageResponse": {...}}) is tolerated too.
        $roots = [];
        if (isset($decoded['messages'])) {
            $roots[] = $decoded;
        }
        foreach ($decoded as $value) {
            if (is_array($value) && isset($value['messages'])) {
                $roots[] = $value;
            }
        }
        foreach ($roots as $root) {
            $resultCode = (string) ($root['messages']['resultCode'] ?? 'Ok');
            if ($resultCode !== 'Ok') {
                $text = '';
                foreach ((array) ($root['messages']['message'] ?? []) as $m) {
                    $text .= (string) ($m['text'] ?? '');
                }
                throw new \RuntimeException('Authorize.net API error: ' . trim($text));
            }
        }

        return $decoded;
    }

    /** Default HTTPS JSON POST (tests inject recorded fixtures instead). */
    private static function defaultTransport(): callable
    {
        return static function (string $endpoint, array $request): array {
            $context = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'header'        => "Content-Type: application/json\r\n",
                    'content'       => json_encode($request),
                    'ignore_errors' => true,
                    'timeout'       => 30,
                ],
            ]);
            $body = file_get_contents($endpoint, false, $context);

            // PHP 8.4+ has http_get_last_response_headers(); the legacy
            // $http_response_header variable is deprecated in 8.6.
            $headers = function_exists('http_get_last_response_headers')
                ? http_get_last_response_headers()
                : ($http_response_header ?? null);

            $status = 0;
            if (is_array($headers) && preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $headers[0], $m)) {
                $status = (int) $m[1];
            }

            return ['status' => $status, 'body' => (string) $body];
        };
    }

    /** 2-decimal dollar string -> integer cents (gateway-boundary conversion). */
    private static function cents(mixed $v): int
    {
        return (int) round(((float) $v) * 100);
    }

    /** Integer cents -> 2-decimal dollar string for the gateway boundary. */
    private static function money(int $cents): string
    {
        return sprintf('%.2F', $cents / 100);
    }
}