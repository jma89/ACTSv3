<?php

declare(strict_types=1);

namespace Acts\Tests\Payment;

use Acts\Payment\AuthorizeNetGateway;
use Acts\Payment\FlowType;
use Acts\Payment\PaymentIntent;
use Acts\Payment\ServerRequest;
use Acts\Tests\Payment\Support\FakeAuthorizeNetApi;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for AuthorizeNetGateway (Accept Hosted, Redirect flow) - all
 * offline via the injected transport seam and recorded fixtures.
 *
 * Recorded fixture provenance:
 * - Response envelope shapes: Authorize.net API docs (getHostedPaymentPage /
 *   getTransactionDetails JSON examples).
 * - transHashSHA2 algorithm + message format "^login^transId^amount^":
 *   Authorize.net "Transaction hash upgrade guide" (HMAC-SHA512 over the
 *   message keyed by the hex Signature Key, uppercase hex output).
 * - Hash values below were computed with an INDEPENDENT implementation
 *   (Python hmac/hashlib) at fixture-recording time; the RFC 4231 vector
 *   additionally pins PHP's hash_hmac path itself.
 * - Recorded LIVE 2026-12-10 (sandbox, real transaction 80064237303):
 *   getTransactionDetails success shape, the refundTransaction business
 *   rejection (error 54, unsettled original), and the refund requirement of
 *   payment.creditCard last-4 — sources Z:\tmp\anet-details-refund-result.txt,
 *   anet-refund-retry-result.txt, anet-direct-tx-result.txt. Webhook payload
 *   shape + X-ANET-Signature verification: Authorize.net webhooks feature
 *   docs (HMAC-SHA512 over the notification body keyed by the Signature
 *   Key); the vectors below were cross-computed in Python.
 */
final class AuthorizeNetGatewayTest extends TestCase
{
    /** Even-length hex Signature Key used by the recorded vectors. */
    private const SIG_KEY = '00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff';

    /** HMAC-SHA512 of "^ANet123^20987654321^9.99^" (the upgrade guide's example message) under SIG_KEY. */
    private const VENDOR_FORMAT_HASH = '979854A69629480FA518ECF10D6CECF88736BB18E3DC02B869F3C7408921CF69002DA468889AC581D3BCBDDE107E719A5C6B0FD1A9011D2AC538BBD1C53EF4EA';

    /** HMAC-SHA512 of "^acts_sandbox_login^8392017465^400.00^" under SIG_KEY. */
    private const TX_400_HASH = '951351BFCA973DAAC2AFFE5BA223448BF759A80DC8A64E446045401440371EF9209F21C49FF477E3A7D48F37C938B46859D2660A9AF7C335C858BD2998006C7A';

    /** HMAC-SHA512 of "^acts_sandbox_login^80064237303^250.00^" under SIG_KEY (Python, 2026-12-10). */
    private const TX_250_HASH = 'B90925CD599F780EAEA4ADE022BF7B81F42019BAD51B0EA64276CE4134CD25AC3B530B879226563778EF8519545382801CBEA025AACA2CEE40BAD884B0FC6D11';

    /** Exact webhook notification body: the webhooks docs' payment-event payload shape, with the transId/authAmount of our 2026-12-10 live transaction. */
    private const WEBHOOK_BODY = '{"notificationId":"d0e8e7fe-c3e7-4add-a480-27bc5ce28a18","eventType":"net.authorize.payment.authcapture.created","eventDate":"2026-12-10T19:02:55.0080095Z","webhookId":"63d6fea2-aa13-4b1d-a204-f5fbc15942b7","payload":{"responseCode":1,"merchantReferenceId":"19102146534003137356","authCode":"AUU054","avsResponse":"Y","authAmount":250.00,"entityName":"transaction","id":"80064237303"}}';

    /** X-ANET-Signature value for WEBHOOK_BODY under SIG_KEY (Python-computed HMAC-SHA512, uppercase hex as sent on the wire). */
    private const WEBHOOK_SIGNATURE = '6887CD1D56E8B26C71204E8588F31241689AA7CCB9C7901448AF2CF73A1B0AC432854D1251844D87BEF007204B7B6B454CA44DB734EC3FB97F546FABA9B5FA5B';

    /** Standalone verifyWebhookSignature vector pair (Python, 2026-12-10). */
    private const WEBHOOK_VECTOR_BODY = 'acts-webhook-vector';
    private const WEBHOOK_VECTOR_SIGNATURE = 'BF6A904C3CCFC88710A26AA1D9A21DF0B14CB7F6202C9D2EA7310A1A5C76BBCA40AEF1C59EE76353A114A496F948C7EAA18920056C786A0E14382BF444B201E2';

    /**
     * getTransactionDetails success shape EXACTLY as recorded live 2026-12-10
     * (Z:\tmp\anet-details-refund-result.txt): no resultCode, no amount, no
     * payment.maskedPan - approval is responseCode 1 (INT), money is
     * authAmount/settleAmount in DOLLARS (JSON number), last4 lives in
     * payment.creditCard.cardNumber. No transHashSHA2 key: the account has
     * no Signature Key configured.
     */
    private const DETAILS_RECORDED = [
        'transaction' => [
            'transId' => '80064237303',
            'submitTimeUTC' => '2026-12-10T18:41:15.233Z',
            'transactionType' => 'authCaptureTransaction',
            'transactionStatus' => 'capturedPendingSettlement',
            'responseCode' => 1,
            'responseReasonCode' => 1,
            'responseReasonDescription' => 'Approval',
            'authCode' => 'AUU054',
            'AVSResponse' => 'Y',
            'cardCodeResponse' => 'M',
            'order' => ['invoiceNumber' => 'DIRECT-2EE0F2', 'description' => 'ACTS v3 direct sandbox probe'],
            'authAmount' => 250,
            'settleAmount' => 250,
            'payment' => ['creditCard' => ['cardNumber' => 'XXXX1111', 'expirationDate' => 'XXXX', 'cardType' => 'Visa']],
            'billTo' => ['firstName' => 'Direct', 'lastName' => 'Probe', 'zip' => '49448', 'country' => 'USA'],
        ],
        'transrefId' => 'DIRECT-2EE0F2',
        'messages' => ['resultCode' => 'Ok', 'message' => [['code' => 'I00001', 'text' => 'Successful.']]],
    ];

    /**
     * refundTransaction success EXACTLY as recorded live 2026-12-10
     * (Z:\tmp\anet-refund-retry-result.txt): the overnight-settled original
     * 80064237303 refunded as 80064289325 - responseCode "1" (STRING), the
     * refund's OWN transId, refTransID echoing the original, masked
     * accountNumber. The gateway's flat transactionResponse parsing matched
     * the recording exactly - no change was needed.
     */
    private const REFUND_RECORDED_SUCCESS = [
        'transactionResponse' => [
            'responseCode' => '1',
            'authCode' => '37Y2ZS',
            'avsResultCode' => 'E',
            'cvvResultCode' => 'P',
            'cavvResultCode' => '2',
            'transId' => '80064289325',
            'refTransID' => '80064237303',
            'transHash' => '',
            'testRequest' => '0',
            'accountNumber' => 'XXXX1111',
            'accountType' => 'Visa',
            'messages' => [['code' => '1', 'description' => 'This transaction has been approved.']],
            'transHashSha2' => '',
            'SupplementalDataQualificationIndicator' => 0,
        ],
        'messages' => ['resultCode' => 'Ok', 'message' => [['code' => 'I00001', 'text' => 'Successful.']]],
    ];

    /**
     * refundTransaction business rejection EXACTLY as recorded live 2026-12-10
     * (Z:\tmp\anet-refund-retry-result.txt): refunding an UNSETTLED original
     * (capturedPendingSettlement) -> resultCode Error (E00027) WITH a
     * transactionResponse carrying errors[54]; failed refunds report transId "0".
     */
    private const REFUND_RECORDED_REJECTION = [
        'transactionResponse' => [
            'responseCode' => '3',
            'authCode' => '',
            'avsResultCode' => 'P',
            'cvvResultCode' => '',
            'cavvResultCode' => '',
            'transId' => '0',
            'refTransID' => '80064237303',
            'transHash' => '',
            'testRequest' => '0',
            'accountNumber' => 'XXXX1111',
            'accountType' => 'Visa',
            'errors' => [['errorCode' => '54', 'errorText' => 'The referenced transaction does not meet the criteria for issuing a credit.']],
            'transHashSha2' => '',
            'SupplementalDataQualificationIndicator' => 0,
        ],
        'messages' => ['resultCode' => 'Error', 'message' => [['code' => 'E00027', 'text' => 'The transaction was unsuccessful.']]],
    ];

    /** RFC 4231 test case 2 (HMAC-SHA-512, key = 0x0b x 20, data = "Hi There"). */
    private const RFC4231_TC2 = '87aa7cdea5ef619d4ff0b4241a1d6cb02379f4e2ce4ec2787ad0b30545e17cdedaa833b7d6b8a702038b274eaea3f4e4be9d914eeb61f1702e696c203a126854';

    private const LOGIN = 'acts_sandbox_login';

    /** Recorded getHostedPaymentPage response - FLAT shape, exactly as the
     *  live API returns it (verified 2026-12-04), BOM aside. */
    private const TOKEN_RESPONSE = [
        'messages' => ['resultCode' => 'Ok', 'message' => [['code' => 'I00001', 'text' => 'Successful.']]],
        'token' => 'RECORDED-FORM-TOKEN',
    ];

    /** @return array{0: AuthorizeNetGateway, 1: FakeAuthorizeNetApi} */
    private function gateway(array $apiResponses, string $login = self::LOGIN, bool $sandbox = true): array
    {
        $fake = new FakeAuthorizeNetApi($apiResponses);
        $gateway = new AuthorizeNetGateway($login, 'recorded-txn-key', self::SIG_KEY, $sandbox, $fake->handler());
        return [$gateway, $fake];
    }

    private function intent(): PaymentIntent
    {
        return new PaymentIntent(
            amountCents: 123_45,
            orderDescription: 'Camp Week 1 - Alice Anderson',
            invoiceNumber: 'INV-9',
            returnUrl: 'https://camp.example/pay/return',
            cancelUrl: 'https://camp.example/pay/cancel',
            customer: ['firstName' => 'Alice', 'lastName' => 'Anderson', 'email' => 'alice@example.com'],
        );
    }

    /* ------------------------------------------------------ contract */

    public function testNameAndSupportedFlows(): void
    {
        [$gateway] = $this->gateway([]);

        $this->assertSame('authorize_net', $gateway->name());
        $this->assertSame([FlowType::Redirect], $gateway->supportedFlows(), 'Accept Hosted first; SIM/ServerPost is a follow-up');
    }

    /* ------------------------------------------------------ initiate */

    public function testInitiateBuildsHostedPaymentPageRequestAndReturnsFormTarget(): void
    {
        [$gateway, $fake] = $this->gateway([self::TOKEN_RESPONSE]);

        $result = $gateway->initiate($this->intent(), FlowType::Redirect);

        $this->assertSame(FlowType::Redirect, $result->flow);
        $this->assertSame('https://test.authorize.net/payment/payment', $result->target);
        $this->assertSame(['token' => 'RECORDED-FORM-TOKEN'], $result->fields);

        // The API call: sandbox endpoint, full documented request shape.
        $this->assertCount(1, $fake->calls);
        $call = $fake->calls[0];
        $this->assertSame('https://apitest.authorize.net/xml/v1/request.api', $call['endpoint']);
        $req = $call['request'];

        // The API demands a single root property (live-verified requirement).
        $this->assertSame(['getHostedPaymentPageRequest'], array_keys($req));
        $root = $req['getHostedPaymentPageRequest'];

        $this->assertSame(self::LOGIN, $root['merchantAuthentication']['name']);
        $this->assertSame('recorded-txn-key', $root['merchantAuthentication']['transactionKey']);
        $this->assertSame('authCaptureTransaction', $root['transactionRequest']['transactionType']);
        $this->assertSame('123.45', $root['transactionRequest']['amount'], 'cents -> 2-decimal dollars at the gateway boundary');
        $this->assertSame('INV-9', $root['transactionRequest']['order']['invoiceNumber']);
        $this->assertSame('Alice', $root['transactionRequest']['billTo']['firstName']);
        $this->assertSame('alice@example.com', $root['transactionRequest']['customer']['email']);

        $settings = $root['hostedPaymentSettings']['setting'];
        $return = null;
        foreach ($settings as $s) {
            if ($s['settingName'] === 'hostedPaymentReturnOptions') {
                $return = json_decode($s['settingValue'], true);
            }
        }
        $this->assertNotNull($return, 'return options setting present');
        $this->assertSame('https://camp.example/pay/return', $return['url']);
        $this->assertFalse($return['showReceipt'], 'we render our own result page from the verified response');

        // Card data never enters our process: nothing card-shaped in the payload.
        $json = json_encode($req);
        foreach (['cardNumber', 'cardCode', 'bankAccount'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, (string) $json, "payload must not contain {$forbidden}");
        }
    }

    public function testInitiateToleratesBomPrefixedResponses(): void
    {
        // Authorize.net's JSON responses carry a UTF-8 BOM (live-verified).
        $fake = new FakeAuthorizeNetApi([]);
        $fake->queueRaw("\xEF\xBB\xBF" . json_encode(self::TOKEN_RESPONSE));
        $gateway = new AuthorizeNetGateway(self::LOGIN, 'recorded-txn-key', self::SIG_KEY, true, $fake->handler());

        $result = $gateway->initiate($this->intent(), FlowType::Redirect);

        $this->assertSame('RECORDED-FORM-TOKEN', $result->fields['token']);
    }

    public function testInitiateUsesProductionEndpointsWhenConfigured(): void
    {
        [$gateway, $fake] = $this->gateway([self::TOKEN_RESPONSE], sandbox: false);

        $result = $gateway->initiate($this->intent(), FlowType::Redirect);

        $this->assertSame('https://accept.authorize.net/payment/payment', $result->target);
        $this->assertSame('https://api.authorize.net/xml/v1/request.api', $fake->calls[0]['endpoint']);
    }

    public function testInitiateRejectsUnsupportedFlow(): void
    {
        [$gateway] = $this->gateway([]);

        $this->expectException(\InvalidArgumentException::class);
        $gateway->initiate($this->intent(), FlowType::ServerPost);
    }

    public function testInitiateRejectsNonPositiveAmount(): void
    {
        [$gateway] = $this->gateway([]);

        $this->expectException(\InvalidArgumentException::class);
        $gateway->initiate(new PaymentIntent(0, 'x', 'INV-0', 'https://camp.example/return'), FlowType::Redirect);
    }

    public function testInitiateThrowsWhenApiReportsError(): void
    {
        [$gateway] = $this->gateway([
            // Flat error shape, exactly as the live API returns it.
            ['messages' => ['resultCode' => 'Error', 'message' => [['code' => 'E00010', 'text' => 'Invalid API Login ID.']]]],
        ]);

        try {
            $gateway->initiate($this->intent(), FlowType::Redirect);
            $this->fail('expected the API error to be thrown');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Invalid API Login ID', $e->getMessage());
        }
    }

    /* ------------------------------------------- transHashSHA2 verify */

    public function testVerifyTransHashAcceptsRecordedVendorFormatFixture(): void
    {
        [$gateway] = $this->gateway([], login: 'ANet123');

        // The upgrade guide's exact example message: ^ANet123^20987654321^9.99^
        $this->assertTrue($gateway->verifyTransHash('20987654321', '9.99', self::VENDOR_FORMAT_HASH));
        // Authorize.net emits uppercase hex; comparison must be case-insensitive.
        $this->assertTrue($gateway->verifyTransHash('20987654321', '9.99', strtolower(self::VENDOR_FORMAT_HASH)));
    }

    public function testVerifyTransHashRejectsTamperedAmount(): void
    {
        [$gateway] = $this->gateway([]);

        $this->assertFalse(
            $gateway->verifyTransHash('8392017465', '400.01', self::TX_400_HASH),
            'a one-cent change to the amount must fail verification',
        );
    }

    public function testVerifyTransHashRejectsWrongKey(): void
    {
        $fake = new FakeAuthorizeNetApi([]);
        $gateway = new AuthorizeNetGateway(self::LOGIN, 'k', str_repeat('cd', 32), true, $fake->handler());

        $this->assertFalse($gateway->verifyTransHash('8392017465', '400.00', self::TX_400_HASH));
    }

    public function testHmacSha512PathMatchesRfc4231Vector(): void
    {
        // Independent anchor for the hash_hmac path verifyTransHash() relies on.
        $this->assertSame(
            self::RFC4231_TC2,
            hash_hmac('sha512', 'Hi There', hex2bin(str_repeat('0b', 20))),
        );
    }

    public function testVerifyTransHashRejectsOddLengthSignatureKey(): void
    {
        $fake = new FakeAuthorizeNetApi([]);
        $gateway = new AuthorizeNetGateway(self::LOGIN, 'k', 'abc', true, $fake->handler());

        $this->expectException(\InvalidArgumentException::class);
        $gateway->verifyTransHash('1', '9.99', 'X');
    }

    public function testVerifyTransHashRefusesWithoutSignatureKey(): void
    {
        $fake = new FakeAuthorizeNetApi([]);
        $gateway = new AuthorizeNetGateway(self::LOGIN, 'k', '', true, $fake->handler());

        $this->expectException(\RuntimeException::class);
        $gateway->verifyTransHash('1', '9.99', 'X');
    }

    /* ------------------------------------------------ handleResponse */

    public function testHandleResponseVerifiesAndMapsApprovedTransaction(): void
    {
        [$gateway, $fake] = $this->gateway([
            [
                'messages' => ['resultCode' => 'Ok'],
                'transaction' => [
                    // Recorded live 2026-12-10: no resultCode/amount/maskedPan keys.
                    'transId' => '8392017465',
                    'responseCode' => 1,
                    'responseReasonDescription' => 'Approval',
                    'authAmount' => 400,
                    'settleAmount' => 400,
                    'payment' => ['creditCard' => ['cardNumber' => 'XXXX1111', 'expirationDate' => 'XXXX', 'cardType' => 'Visa']],
                    'transHashSHA2' => self::TX_400_HASH, // covers ^login^8392017465^400.00^
                ],
            ],
        ]);

        $result = $gateway->handleResponse(new ServerRequest(query: ['transactionId' => '8392017465']));

        $this->assertTrue($result->approved);
        $this->assertSame('8392017465', $result->gatewayTxId);
        $this->assertSame(40_000, $result->amountCents, 'authAmount 400 (dollars) -> 40000 cents');
        $this->assertSame('1111', $result->cardLast4, 'metadata only - masked PAN last4 as returned');

        // Verification path: the gateway fetched the transaction by id -
        // live-verified shape (merchantAuthentication + transId; the docs'
        // refTransactionId is rejected by the schema with E00003).
        $this->assertCount(1, $fake->calls);
        $gtd = $fake->calls[0]['request']['getTransactionDetailsRequest'];
        $this->assertSame(['merchantAuthentication', 'transId'], array_keys($gtd));
        $this->assertSame(self::LOGIN, $gtd['merchantAuthentication']['name']);
        $this->assertSame('8392017465', $gtd['transId']);
    }

    public function testHandleResponseMapsDeclinedTransaction(): void
    {
        [$gateway] = $this->gateway([
            [
                'messages' => ['resultCode' => 'Ok'],
                'transaction' => [
                    'transId' => '8392017465',
                    'responseCode' => 3,
                    'responseReasonDescription' => 'Declined',
                    'authAmount' => 400,
                    'transHashSHA2' => self::TX_400_HASH, // hash covers login^id^amount, not the outcome
                ],
            ],
        ]);

        $result = $gateway->handleResponse(new ServerRequest(query: ['transactionId' => '8392017465']));

        $this->assertFalse($result->approved);
        $this->assertSame('8392017465', $result->gatewayTxId);
        $this->assertNull($result->cardLast4, 'no card metadata for a declined transaction');
        $this->assertStringContainsString('responseCode 3', $result->reason);
    }

    public function testHandleResponseRejectsWhenHashDoesNotVerify(): void
    {
        // Response claims 400.01 but carries the hash of 400.00: never trusted.
        [$gateway] = $this->gateway([
            [
                'messages' => ['resultCode' => 'Ok'],
                'transaction' => [
                    'transId' => '8392017465',
                    'responseCode' => 1,
                    'authAmount' => 400.01, // claims 400.01; hash is of 400.00
                    'transHashSHA2' => self::TX_400_HASH,
                ],
            ],
        ]);

        $result = $gateway->handleResponse(new ServerRequest(query: ['transactionId' => '8392017465']));

        $this->assertFalse($result->approved, 'hash mismatch must yield a non-approved result');
        $this->assertStringContainsString('verification failed', $result->reason);
    }

    public function testHandleResponseRefusesWhenTransactionHashAbsent(): void
    {
        // Recorded reality (2026-12-10): an account WITHOUT a Signature Key
        // returns details with NO transHashSHA2 key at all. The gate stays
        // intact: refuse rather than trust. Adding a Signature Key to the
        // credentials file later is what enables full settle.
        [$gateway] = $this->gateway([self::DETAILS_RECORDED]);

        $result = $gateway->handleResponse(new ServerRequest(query: ['transactionId' => '80064237303']));

        $this->assertFalse($result->approved);
        $this->assertStringContainsString('verification failed', $result->reason);
        $this->assertSame(0, $result->amountCents, 'a refused result carries no money data');
        $this->assertNull($result->cardLast4);
    }

    public function testHandleResponseApiErrorThrows(): void
    {
        // EXACTLY the response the live probe recorded for an unknown id
        // (2026-12-04): a structured API error, never a silent result.
        [$gateway] = $this->gateway([
            ['messages' => ['resultCode' => 'Error', 'message' => [['code' => 'E00040', 'text' => 'The record cannot be found.']]]],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('record cannot be found');
        $gateway->handleResponse(new ServerRequest(query: ['transactionId' => '999999999999']));
    }

    public function testHandleResponseWithoutTransactionIdIsRejected(): void
    {
        [$gateway, $fake] = $this->gateway([]);

        $result = $gateway->handleResponse(new ServerRequest());

        $this->assertFalse($result->approved);
        $this->assertStringContainsString('no transaction id', $result->reason);
        $this->assertCount(0, $fake->calls, 'nothing is fetched (or trusted) without a transaction id');
    }

    /* ------------------------------------------------- other methods */

    /* --------------------------------------------------------- refund */

    public function testRefundDerivesLast4AndBuildsRefundTransactionRequest(): void
    {
        // The FULLY RECORDED chain: step 1 = the recorded
        // getTransactionDetails success (2026-12-10), step 2 = the recorded
        // refundTransaction success (settled original 80064237303 -> refund
        // 80064289325).
        [$gateway, $fake] = $this->gateway([self::DETAILS_RECORDED, self::REFUND_RECORDED_SUCCESS]);

        $result = $gateway->refund('80064237303', '250.00');

        $this->assertTrue($result->success);
        $this->assertSame('80064289325', $result->gatewayTxId, "the refund's own transaction id (recorded)");

        // Step 1 call: the details fetch (owner decision 2026-12-10: last4 is
        // derived INSIDE the gateway - the docs section 3 contract stays
        // refund(gatewayTxId, amount); callers never handle card metadata).
        $gtd = $fake->calls[0]['request']['getTransactionDetailsRequest'];
        $this->assertSame('80064237303', $gtd['transId']);

        // Step 2 call: schema-verified order (recorded 2026-12-10):
        // transactionType, amount, payment, refTransId - and payment.creditCard
        // carries the original card's LAST4 (error 33 "Credit card number is
        // required." without it; Authorize.net's own sample does the same).
        $req = $fake->calls[1]['request'];
        $this->assertSame(['createTransactionRequest'], array_keys($req), 'single root property');
        $root = $req['createTransactionRequest'];
        $this->assertSame(self::LOGIN, $root['merchantAuthentication']['name']);
        $tr = $root['transactionRequest'];
        $this->assertSame('refundTransaction', $tr['transactionType']);
        $this->assertSame(['transactionType', 'amount', 'payment', 'refTransId'], array_keys($tr), 'XSD order-sensitivity (live-verified 2026-12-10)');
        $this->assertSame('250.00', $tr['amount']);
        $this->assertSame('1111', $tr['payment']['creditCard']['cardNumber'], 'last4 only - never a PAN');
        $this->assertSame('XXXX', $tr['payment']['creditCard']['expirationDate']);
        $this->assertSame('80064237303', $tr['refTransId']);
    }

    public function testRefundApiErrorThrows(): void
    {
        // EXACTLY the response the live probe recorded for a nonexistent
        // original transaction (2026-12-04): a structured API error, never
        // a silent success.
        [$gateway] = $this->gateway([
            ['messages' => ['resultCode' => 'Error', 'message' => [['code' => 'E00027', 'text' => 'The transaction was unsuccessful.']]]],
        ]);

        try {
            $gateway->refund('999999999999', '1.00');
            $this->fail('expected the API error to be thrown');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('unsuccessful', $e->getMessage());
        }
    }

    public function testRefundBusinessRejectionIsAResultNotAnException(): void
    {
        // Recorded live 2026-12-10: refunding an UNSETTLED original ->
        // resultCode Error (E00027) WITH transactionResponse.errors[54].
        // Business rejections are results (success: false) - never silent
        // successes; the caller must record no refund row.
        [$gateway, $fake] = $this->gateway([
            [
                'messages' => ['resultCode' => 'Ok'],
                'transaction' => [
                    'transId' => '80064237303',
                    'responseCode' => 1,
                    'authAmount' => 250,
                    'payment' => ['creditCard' => ['cardNumber' => 'XXXX1111', 'expirationDate' => 'XXXX', 'cardType' => 'Visa']],
                ],
            ],
            self::REFUND_RECORDED_REJECTION,
        ]);

        $result = $gateway->refund('80064237303', '250.00');

        $this->assertFalse($result->success);
        $this->assertStringContainsString('54', $result->reason);
        $this->assertStringContainsString('criteria', $result->reason);
        $this->assertSame('80064237303', $result->gatewayTxId, 'recorded transId "0" on rejection -> fall back to the original id');
        $this->assertCount(2, $fake->calls, 'details fetch + refund attempt');
    }

    public function testRefundStepTwoBareApiErrorStillThrows(): void
    {
        // The business-rejection tolerance requires a transactionResponse;
        // a bare API error at step 2 still throws (caller records nothing).
        [$gateway] = $this->gateway([
            [
                'messages' => ['resultCode' => 'Ok'],
                'transaction' => [
                    'transId' => '8392017465',
                    'responseCode' => 1,
                    'authAmount' => 400,
                    'payment' => ['creditCard' => ['cardNumber' => 'XXXX1111', 'expirationDate' => 'XXXX', 'cardType' => 'Visa']],
                ],
            ],
            ['messages' => ['resultCode' => 'Error', 'message' => [['code' => 'E00003', 'text' => 'Schema problem.']]]],
        ]);

        $this->expectException(\RuntimeException::class);
        $gateway->refund('8392017465', '400.00');
    }

    public function testRefundWithoutDerivableLast4Throws(): void
    {
        // refundTransaction requires the original card's last4 (recorded
        // 2026-12-10). When it cannot be derived (non-card original, missing
        // mask) fail loudly - never guess, never send a blind refund.
        [$gateway, $fake] = $this->gateway([
            [
                'messages' => ['resultCode' => 'Ok'],
                'transaction' => [
                    'transId' => '8392017465',
                    'responseCode' => 1,
                    'authAmount' => 400,
                ],
            ],
        ]);

        try {
            $gateway->refund('8392017465', '400.00');
            $this->fail('expected a loud failure when last4 cannot be derived');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('last4', $e->getMessage());
        }
        $this->assertCount(1, $fake->calls, 'the refund itself is never sent');
    }

    public function testRefundRejectsInvalidInput(): void
    {
        [$gateway, $fake] = $this->gateway([]);

        foreach ([['', '400.00'], ['8392017465', '0.00'], ['8392017465', '-5.00'], ['8392017465', 'abc'], ['8392017465', '10']] as [$txId, $amount]) {
            try {
                $gateway->refund($txId, $amount);
                $this->fail("expected InvalidArgumentException for tx='{$txId}' amount='{$amount}'");
            } catch (\InvalidArgumentException) {
                // expected
            }
        }
        $this->assertCount(0, $fake->calls, 'invalid input never reaches the API');
    }

    /* ------------------------------------------------- handleWebhook */

    /**
     * A ServerRequest carrying $body with an X-ANET-Signature header. The
     * signature for flow tests is computed with PHP's hash_hmac - the
     * algorithm itself is pinned independently by the Python-computed
     * vector test below (project fixture convention).
     */
    private function webhookRequest(string $body, ?string $signature = null): ServerRequest
    {
        $sig = $signature ?? strtoupper(hash_hmac('sha512', $body, hex2bin(self::SIG_KEY)));
        return new ServerRequest(headers: ['x-anet-signature' => $sig], rawBody: $body);
    }

    public function testVerifyWebhookSignatureMatchesPythonComputedVector(): void
    {
        [$gateway] = $this->gateway([]);

        $this->assertTrue($gateway->verifyWebhookSignature(self::WEBHOOK_VECTOR_BODY, self::WEBHOOK_VECTOR_SIGNATURE));
        $this->assertTrue(
            $gateway->verifyWebhookSignature(self::WEBHOOK_VECTOR_BODY, strtolower(self::WEBHOOK_VECTOR_SIGNATURE)),
            'comparison is case-insensitive (wire format is uppercase hex)',
        );
        $this->assertFalse(
            $gateway->verifyWebhookSignature(self::WEBHOOK_VECTOR_BODY . ' ', self::WEBHOOK_VECTOR_SIGNATURE),
            'any single-byte change to the body must fail',
        );
    }

    public function testHandleWebhookAcceptsSignedNotificationAndFetchesDetails(): void
    {
        [$gateway, $fake] = $this->gateway([self::DETAILS_RECORDED]);

        $result = $gateway->handleWebhook($this->webhookRequest(self::WEBHOOK_BODY, self::WEBHOOK_SIGNATURE));

        $this->assertNotNull($result, 'a valid signed authcapture notification is applicable');
        $this->assertTrue($result->approved);
        $this->assertSame('80064237303', $result->gatewayTxId);
        $this->assertSame(25_000, $result->amountCents);
        $this->assertSame('1111', $result->cardLast4);
        $this->assertSame('Approval', $result->reason, 'responseReasonDescription from the fetched details');
        $this->assertSame(
            'DIRECT-2EE0F2',
            $result->invoiceNumber,
            'order.invoiceNumber from the recorded details - the webhook layer maps it to a registration',
        );

        // Docs: the payload is minimal - authoritative data comes from
        // getTransactionDetails for payload.id.
        $this->assertCount(1, $fake->calls);
        $gtd = $fake->calls[0]['request']['getTransactionDetailsRequest'];
        $this->assertSame('80064237303', $gtd['transId']);
    }

    public function testHandleWebhookMapsNullInvoiceNumberWhenDetailsCarryNoOrder(): void
    {
        // A details response without an order block carries no invoice
        // reference; the webhook layer must be able to tell (it reports the
        // notification as unmappable rather than guessing).
        $noOrder = self::DETAILS_RECORDED;
        unset($noOrder['transaction']['order']);
        [$gateway] = $this->gateway([$noOrder]);

        $result = $gateway->handleWebhook($this->webhookRequest(self::WEBHOOK_BODY, self::WEBHOOK_SIGNATURE));

        $this->assertNotNull($result);
        $this->assertTrue($result->approved);
        $this->assertNull($result->invoiceNumber);
    }

    public function testHandleWebhookPayloadAmountIsNotTrusted(): void
    {
        // The payload claims authAmount 999.00; the fetched details say 250.
        // Details are authoritative - the payload is only a trigger.
        $body = '{"eventType":"net.authorize.payment.authcapture.created","payload":{"responseCode":1,"authAmount":999.00,"entityName":"transaction","id":"80064237303"}}';
        [$gateway] = $this->gateway([self::DETAILS_RECORDED]);

        $result = $gateway->handleWebhook($this->webhookRequest($body));

        $this->assertNotNull($result);
        $this->assertSame(25_000, $result->amountCents);
    }

    public function testHandleWebhookRefusesWithoutSignatureKey(): void
    {
        $fake = new FakeAuthorizeNetApi([]);
        $gateway = new AuthorizeNetGateway(self::LOGIN, 'k', '', true, $fake->handler());

        // Docs: ANET sends NO notifications without a Signature Key; and the
        // gateway refuses anything it cannot verify.
        $this->assertNull($gateway->handleWebhook(new ServerRequest(
            headers: ['x-anet-signature' => 'whatever'],
            rawBody: self::WEBHOOK_BODY,
        )));
        $this->assertCount(0, $fake->calls);
    }

    public function testHandleWebhookRefusesMissingSignature(): void
    {
        [$gateway, $fake] = $this->gateway([]);

        $this->assertNull($gateway->handleWebhook(new ServerRequest(rawBody: self::WEBHOOK_BODY)));
        $this->assertCount(0, $fake->calls, 'an unverifiable notification never reaches the API');
    }

    public function testHandleWebhookRefusesTamperedBody(): void
    {
        [$gateway, $fake] = $this->gateway([]);

        // Signature is valid for WEBHOOK_BODY but the body was altered in transit.
        $tampered = str_replace('80064237303', '99999999999', self::WEBHOOK_BODY);
        $this->assertNull($gateway->handleWebhook(new ServerRequest(
            headers: ['x-anet-signature' => self::WEBHOOK_SIGNATURE],
            rawBody: $tampered,
        )));
        $this->assertCount(0, $fake->calls);
    }

    public function testHandleWebhookRefusesMalformedJsonWithValidSignature(): void
    {
        [$gateway, $fake] = $this->gateway([]);

        $this->assertNull($gateway->handleWebhook($this->webhookRequest('{not json')));
        $this->assertCount(0, $fake->calls);
    }

    public function testHandleWebhookIgnoresOtherEntityTypes(): void
    {
        [$gateway, $fake] = $this->gateway([]);
        $body = '{"eventType":"net.authorize.payment.authcapture.created","payload":{"entityName":"customerProfile","id":"394"}}';

        $this->assertNull($gateway->handleWebhook($this->webhookRequest($body)), 'not applicable -> null per the contract');
        $this->assertCount(0, $fake->calls);
    }

    public function testHandleWebhookIgnoresNonApproveEventTypes(): void
    {
        [$gateway, $fake] = $this->gateway([]);
        $body = '{"eventType":"net.authorize.payment.refund.created","payload":{"responseCode":1,"entityName":"transaction","id":"80064237303"}}';

        $this->assertNull($gateway->handleWebhook($this->webhookRequest($body)));
        $this->assertCount(0, $fake->calls);
    }

    public function testHandleWebhookReportsDeclinedOutcomeWithoutFetching(): void
    {
        [$gateway, $fake] = $this->gateway([]);
        $body = '{"eventType":"net.authorize.payment.authcapture.created","payload":{"responseCode":3,"entityName":"transaction","id":"80064237303"}}';

        $result = $gateway->handleWebhook($this->webhookRequest($body));

        $this->assertNotNull($result, 'a signed transaction event is applicable even when declined');
        $this->assertFalse($result->approved);
        $this->assertStringContainsString('responseCode 3', $result->reason);
        $this->assertCount(0, $fake->calls, 'a declined payload needs no fetch');
    }

    public function testHandleWebhookVerifiesHashWhenPresent(): void
    {
        // Defense in depth: IF the fetched details carry a transaction hash,
        // it must verify (the X-ANET-Signature header is this channel's
        // anchor; a hash in the details adds a second, transaction-bound
        // check). Recorded reality today: the key is absent (no Signature
        // Key on the account) and the webhook path proceeds.
        $withValidHash = self::DETAILS_RECORDED;
        $withValidHash['transaction']['transHashSHA2'] = self::TX_250_HASH; // ^login^80064237303^250.00^
        [$gateway] = $this->gateway([$withValidHash]);

        $result = $gateway->handleWebhook($this->webhookRequest(self::WEBHOOK_BODY, self::WEBHOOK_SIGNATURE));
        $this->assertNotNull($result);
        $this->assertTrue($result->approved);

        $withBadHash = self::DETAILS_RECORDED;
        $withBadHash['transaction']['transHashSHA2'] = self::TX_400_HASH; // different id+amount
        [$gateway2] = $this->gateway([$withBadHash]);

        $result2 = $gateway2->handleWebhook($this->webhookRequest(self::WEBHOOK_BODY, self::WEBHOOK_SIGNATURE));
        $this->assertNotNull($result2);
        $this->assertFalse($result2->approved);
        $this->assertStringContainsString('verification failed', $result2->reason);
    }
}