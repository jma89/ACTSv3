<?php

declare(strict_types=1);

namespace Acts\Payment;

/**
 * Authorize.net gateway - Accept Hosted (docs/slot-waitlist-payments.md,
 * section 3). The customer enters card data on Authorize.net's hosted page;
 * nothing card-shaped ever enters our process (SAQ-A posture).
 *
 * Flow (Redirect; settle channel = webhook, owner decision 2026-12-10):
 *   initiate()       server-side getHostedPaymentPage API call -> form token
 *                    (valid 15 min); the browser POSTs ['token' => ...] to
 *                    /payment/payment and lands on the hosted form.
 *   handleWebhook()  THE settle channel: Authorize.net webhook notifications,
 *                    authenticated by X-ANET-Signature (HMAC-SHA512 over the
 *                    exact notification body keyed by the Signature Key;
 *                    webhooks cannot even be enrolled without one). Verified
 *                    notifications fetch getTransactionDetails for the
 *                    authoritative data (the payload is minimal, per the
 *                    webhooks docs) and map the recorded 2026-12-10 shape.
 *   handleResponse() the return-URL channel: RECORDED 2026-12-10
 *                    (Z:\tmp\browser-test\last-return.txt - the observed $_GET
 *                    was EMPTY) - Accept Hosted's full-redirect return URL
 *                    carries no transaction data ("No other information about
 *                    the transaction is provided"), so this path conservatively
 *                    refuses; it keeps the transHashSHA2 gate (HMAC-SHA512
 *                    over "^login^transId^amount^" keyed by the hex Signature
 *                    Key, per the transaction hash upgrade guide) for the
 *                    defensive case where an id ever arrives.
 *
 * refund() uses the modern API's refundTransaction - no card data, no SIM;
 * the earlier "refund requires SIM" assumption is void. Recorded 2026-12-10:
 * the refund request must carry payment.creditCard with the original card's
 * LAST4 (business error 33 without it; Authorize.net's own sample code does
 * the same) - derived inside the gateway from an authenticated
 * getTransactionDetails fetch so the docs section 3 contract
 * (refund(gatewayTxId, amount)) is preserved. ServerPost (SIM) remains
 * unimplemented and OPTIONAL: Accept Hosted covers the payment flow.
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
     * RESOLVED (recorded 2026-12-10, Z:\tmp\browser-test\last-return.txt):
     * Accept Hosted's full-redirect return URL carries NO parameters at all
     * - the observed $_GET was empty, and the Accept Hosted docs state "No
     * other information about the transaction is provided". There is no name
     * to confirm. Settle arrives via handleWebhook(); the constant remains
     * only for the defensive handleResponse() path below.
     */
    private const RETURN_PARAM_TRANSACTION_ID = 'transactionId';

    /** Webhook event types that can settle a charge (webhooks feature docs). */
    private const WEBHOOK_APPROVE_EVENTS = [
        'net.authorize.payment.authcapture.created',
        'net.authorize.payment.capture.created',
        'net.authorize.payment.priorAuthCapture.created',
        'net.authorize.payment.fraud.approved',
    ];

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

        $tx = $this->fetchTransaction($transId);

        // Verify BEFORE trusting anything (docs section 3). Gate INTACT: no
        // hash in the response -> refuse. Recorded 2026-12-10: an account
        // without a Signature Key returns details with NO transHashSHA2 key
        // at all, so this correctly refuses until the key is configured.
        // Both spellings are tolerated until a keyed account shows which one
        // Authorize.net emits (the createTransaction response used
        // "transHashSha2").
        $expected  = (string) ($tx['transHashSHA2'] ?? $tx['transHashSha2'] ?? '');
        $amountStr = self::amountString($tx);
        if ($expected === '' || !$this->verifyTransHash($transId, $amountStr, $expected)) {
            return new PaymentResult(false, $transId, 0, null, 'transaction hash verification failed');
        }

        return self::mapTransaction($tx, $transId);
    }

    public function handleWebhook(ServerRequest $req): ?PaymentResult
    {
        // THE settle channel (owner decision 2026-12-10). Trust chain, per the
        // webhooks feature docs:
        //  1. X-ANET-Signature = HMAC-SHA512 over the EXACT notification body
        //     keyed by the merchant Signature Key. ANET sends no notifications
        //     at all without a Signature Key; missing header / mismatch ->
        //     null ("not applicable or verification failed" per the contract).
        //  2. The payload is minimal and a trigger only: entityName must be
        //     'transaction', the eventType must be an approve-set event, and
        //     the authoritative money data comes from getTransactionDetails
        //     (the docs say exactly this) - the payload's own amounts are
        //     never trusted.
        //  3. Defense in depth: if the fetched details carry a transaction
        //     hash, it must verify too.
        if ($this->signatureKey === '') {
            return null;
        }
        $body = $req->body();
        if ($body === null || $body === '') {
            return null;
        }
        $signature = $req->header('x-anet-signature');
        if ($signature === null || $signature === '' || !$this->verifyWebhookSignature($body, $signature)) {
            return null;
        }

        $envelope = json_decode($body, true);
        if (!is_array($envelope)) {
            return null;
        }
        $eventType = (string) ($envelope['eventType'] ?? '');
        $payload   = (array) ($envelope['payload'] ?? []);
        if (($payload['entityName'] ?? '') !== 'transaction') {
            return null; // other entity types are not applicable
        }
        if (!in_array($eventType, self::WEBHOOK_APPROVE_EVENTS, true)) {
            return null;
        }
        $transId      = (string) ($payload['id'] ?? '');
        $responseCode = $payload['responseCode'] ?? null;
        if ($transId === '') {
            return null;
        }
        if (!($responseCode === 1 || $responseCode === '1')) {
            // Applicable but not an approval: report it, fetch nothing.
            return new PaymentResult(
                false, $transId, 0, null,
                'webhook ' . $eventType . ': responseCode ' . (is_scalar($responseCode) ? (string) $responseCode : 'none'),
            );
        }

        $tx = $this->fetchTransaction($transId);

        $hash = (string) ($tx['transHashSHA2'] ?? $tx['transHashSha2'] ?? '');
        if ($hash !== '' && !$this->verifyTransHash($transId, self::amountString($tx), $hash)) {
            return new PaymentResult(false, $transId, 0, null, 'transaction hash verification failed');
        }

        return self::mapTransaction($tx, $transId);
    }

    /**
     * Webhook notification authentication per Authorize.net's webhooks docs:
     * HMAC-SHA512 over the exact notification body keyed by the hex Signature
     * Key, compared against the X-ANET-Signature header (uppercase hex on the
     * wire; comparison case-insensitive and constant-time).
     */
    public function verifyWebhookSignature(string $body, string $expectedSignature): bool
    {
        if ($this->signatureKey === '') {
            throw new \RuntimeException('no signature key configured - refusing to accept unverified webhooks');
        }
        if (strlen($this->signatureKey) % 2 !== 0 || preg_match('/^[0-9a-fA-F]+$/', $this->signatureKey) !== 1) {
            throw new \InvalidArgumentException('signature key must be an even-length hex string');
        }
        $computed = strtoupper(hash_hmac('sha512', $body, hex2bin($this->signatureKey)));

        return hash_equals($computed, strtoupper($expectedSignature));
    }

    /**
     * Refund via the modern API's refundTransaction (no card data, no SIM).
     * $amount is a positive 2-decimal dollar string. Contract per docs
     * section 3: refund(gatewayTxId, amount) - callers never handle card
     * metadata; the original card's LAST4 (required by the API, recorded
     * 2026-12-10: business error 33 "Credit card number is required." without
     * it; Authorize.net's own sample code sends last4 + expirationDate
     * "XXXX") is derived inside the gateway from an authenticated
     * getTransactionDetails fetch (owner decision 2026-12-10).
     *
     * Outcomes: business rejections WITH a transactionResponse (e.g. recorded
     * error 54 "does not meet the criteria for issuing a credit" on an
     * UNSETTLED original) come back as success:false results - never silent
     * successes; bare API-level errors and infrastructure failures THROW - a
     * thrown error never means "refund failed silently". Either way the
     * caller must record nothing when success is false or an exception is
     * raised. On approval the returned gatewayTxId is the refund's OWN
     * transaction id (failed refunds report transId "0" - recorded - and fall
     * back to the original id).
     *
     * NOTE: the success-path shape is RECORDED live 2026-12-10 - the settled
     * original 80064237303 refunded as 80064289325 (responseCode "1", its
     * own transId, refTransID echoing the original, flat transactionResponse;
     * Z:\tmp\anet-refund-retry-result.txt) - and is pinned by the
     * recorded-chain fixture test. The parsing needed no change.
     */
    public function refund(string $gatewayTxId, string $amount): RefundResult
    {
        if ($gatewayTxId === '') {
            throw new \InvalidArgumentException('gateway transaction id is required');
        }
        if (preg_match('/^\d+\.\d{2}$/', $amount) !== 1 || (float) $amount <= 0.0) {
            throw new \InvalidArgumentException("refund amount must be a positive 2-decimal dollar string, got '{$amount}'");
        }

        // Step 1: derive the last4 from an authenticated details fetch.
        $tx     = $this->fetchTransaction($gatewayTxId);
        $masked = (string) ($tx['payment']['creditCard']['cardNumber'] ?? '');
        $digits = preg_replace('/\D/', '', $masked) ?? '';
        if (strlen($digits) < 4) {
            throw new \RuntimeException(
                "cannot derive the original card's last4 from transaction {$gatewayTxId} (masked: '{$masked}') - "
                . 'refundTransaction requires payment.creditCard.cardNumber last4 (recorded 2026-12-10; '
                . 'only card refunds are supported)',
            );
        }
        $last4 = substr($digits, -4);

        // Step 2: the refund. Schema-verified order (recorded 2026-12-10):
        // transactionType, amount, payment, refTransId - the same order-
        // sensitive XSD family as amount-before-refTransId (2026-12-04).
        // Business rejections (resultCode Error WITH a transactionResponse)
        // are returned as results; bare API errors still throw.
        $envelope = $this->callApi([
            'createTransactionRequest' => [
                'merchantAuthentication' => $this->merchantAuth(),
                'transactionRequest' => [
                    'transactionType' => 'refundTransaction',
                    'amount'          => $amount,
                    'payment'         => ['creditCard' => ['cardNumber' => $last4, 'expirationDate' => 'XXXX']],
                    'refTransId'      => $gatewayTxId,
                ],
            ],
        ], tolerateBusinessRejection: true);

        // Step 3: parse the FLAT recorded shape (transactionResponse.*, not
        // createTransactionResponse.transaction.* - recorded 2026-12-10).
        $tr           = (array) ($envelope['transactionResponse'] ?? []);
        $responseCode = $tr['responseCode'] ?? null;
        $approved     = ($responseCode === 1 || $responseCode === '1');
        $refundTxId   = (string) ($tr['transId'] ?? '');
        if ($refundTxId === '' || $refundTxId === '0') {
            $refundTxId = $gatewayTxId; // recorded: failed refunds report transId "0"
        }

        $errorText = '';
        foreach ((array) ($tr['errors'] ?? []) as $e) {
            $errorText .= (string) ($e['errorCode'] ?? '') . ':' . (string) ($e['errorText'] ?? '') . ' ';
        }

        return new RefundResult(
            success: $approved,
            gatewayTxId: $refundTxId,
            reason: $approved
                ? 'refund approved'
                : 'refund not approved (' . trim($errorText !== '' ? $errorText : 'responseCode ' . (is_scalar($responseCode) ? (string) $responseCode : 'none')) . ')',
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
     * Fetch + unwrap getTransactionDetails. Request shape live-verified
     * 2026-12-04 (merchantAuthentication + transId; the docs'
     * 'refTransactionId' is rejected with E00003). Success shape recorded
     * 2026-12-10: nested {transaction: {...}} with responseCode (INT 1 =
     * approved), authAmount/settleAmount in DOLLARS (JSON number),
     * payment.creditCard.cardNumber ("XXXX1111") - and NO resultCode,
     * NO amount, NO payment.maskedPan keys.
     */
    private function fetchTransaction(string $transId): array
    {
        $envelope = $this->callApi([
            'getTransactionDetailsRequest' => [
                'merchantAuthentication' => $this->merchantAuth(),
                'transId'                => $transId,
            ],
        ]);
        // Same flat-vs-nested tolerance as initiate().
        $details = $envelope['getTransactionDetailsResponse'] ?? $envelope;

        return (array) ($details['transaction'] ?? []);
    }

    /**
     * Map the recorded 2026-12-10 details shape to a PaymentResult.
     * NO gate here - callers gate (handleResponse: transHashSHA2 required;
     * handleWebhook: X-ANET-Signature + defense-in-depth hash). Money stays
     * integer cents: dollars -> cents only at this boundary.
     */
    private static function mapTransaction(array $tx, string $transId): PaymentResult
    {
        $responseCode = $tx['responseCode'] ?? null;
        $approved     = ($responseCode === 1 || $responseCode === '1');
        $amountStr    = self::amountString($tx);
        $masked       = (string) ($tx['payment']['creditCard']['cardNumber'] ?? '');
        $digits       = preg_replace('/\D/', '', $masked) ?? '';

        $invoiceNumber = $tx['order']['invoiceNumber'] ?? null;

        return new PaymentResult(
            approved: $approved,
            gatewayTxId: $transId,
            amountCents: $amountStr === '' ? 0 : self::cents($amountStr),
            cardLast4: strlen($digits) >= 4 ? substr($digits, -4) : null,
            reason: $approved
                ? (string) ($tx['responseReasonDescription'] ?? 'approved')
                : 'transaction responseCode ' . (is_scalar($responseCode) ? (string) $responseCode : 'none'),
            invoiceNumber: $invoiceNumber === null || $invoiceNumber === '' ? null : (string) $invoiceNumber,
        );
    }

    /**
     * authAmount/settleAmount (dollars; JSON number or string) -> "250.00"
     * for hash messages and cent conversion. '' when neither is present.
     * NOTE: which field the Signature-Key hash covers (auth vs settle) is
     * unverified until a keyed account is tested - both are identical for
     * authCapture transactions.
     */
    private static function amountString(array $tx): string
    {
        $amount = $tx['authAmount'] ?? $tx['settleAmount'] ?? null;

        return $amount === null ? '' : number_format((float) $amount, 2, '.', '');
    }

    /**
     * POST a JSON request to the Authorize.net API. Infrastructure failures
     * (transport, non-200, non-JSON) and API-level errors THROW - callers
     * must not treat those as "payment declined" (the money may have moved).
     *
     * With $tolerateBusinessRejection, an API-level error that CARRIES a
     * transactionResponse (a business rejection, e.g. recorded error 54 on
     * refunding an unsettled original) is returned as the decoded envelope
     * for the caller to parse into a not-approved result; bare API errors
     * still throw.
     *
     * @return array decoded response envelope
     */
    private function callApi(array $request, bool $tolerateBusinessRejection = false): array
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
                if ($tolerateBusinessRejection && isset($decoded['transactionResponse'])) {
                    return $decoded; // business rejection: the caller parses it
                }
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