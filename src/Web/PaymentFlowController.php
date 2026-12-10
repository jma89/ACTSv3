<?php

declare(strict_types=1);

namespace Acts\Web;

use Acts\Application\RegistrationService;
use Acts\Payment\FlowNegotiator;
use Acts\Payment\FlowType;
use Acts\Payment\InitiationResult;
use Acts\Payment\PaymentGateway;
use Acts\Payment\ServerRequest;
use Acts\Persistence\InvoiceRepository;
use Acts\Persistence\SlotRepository;
use Acts\Persistence\SystemPropertyRepository;
use PDOException;
use RuntimeException;

/**
 * The payment HTTP surface that CONSUMES the gateway wiring (roadmap: the
 * HTTP layer). Deliberately framework-agnostic - plain PHP value in/out, no
 * sessions, no new dependencies: the framework edge adapts real requests
 * into ServerRequest and the outcomes into responses (the framework choice
 * itself is the pending ADR at the auth milestone). Money stays integer
 * cents; the slot invariant and the ledger zero-sum rules live in the
 * services this layer delegates to and are never re-implemented here.
 *
 * Three operations:
 *  - startPayment():  flow negotiation via system_properties (docs section
 *    3), our own tracking reference embedded in the processor's continue/
 *    cancel URLs (Accept Hosted docs: embed name-value pairs, URL-encoded),
 *    then RegistrationService::initiatePayment().
 *  - handleReturn():  the redirect return URL. RECORDED 2026-12-10
 *    (Z:\tmp\browser-test\last-return.txt): the processor sends NOTHING
 *    there - the only thing trusted is our own ?inv= reference (plus the
 *    ?cancelled=1 marker we embed); the page shows the CURRENT invoice
 *    state. Settlement arrives out-of-band via the webhook (owner decision),
 *    so "confirming" is the honest normal state right after payment.
 *  - handleWebhook(): THE settle channel (owner decision 2026-12-10).
 *    gateway->handleWebhook() verifies (X-ANET-Signature) and fetches the
 *    authoritative details; the approved result's invoiceNumber (our own
 *    order.invoiceNumber echoed back by the recorded details shape) maps to
 *    the registration; settlement goes through
 *    RegistrationService::settleGatewayPayment() - one transaction, idempotent
 *    on (gateway_name, gateway_tx_id), so duplicate deliveries are no-ops.
 *
 * Sessions are deliberately NOT used: the ?inv= reference makes the return
 * page stateless, and auth sessions belong to the auth milestone.
 */
final class PaymentFlowController
{
    /** system_properties keys (docs section 3: the active gateway comes from payment_gateway). */
    public const PROP_GATEWAY = 'payment_gateway';
    public const PROP_FLOW    = 'payment_flow';

    public function __construct(
        private readonly RegistrationService $registrations,
        private readonly PaymentGateway $gateway,
        private readonly SystemPropertyRepository $properties,
        private readonly InvoiceRepository $invoices,
    ) {
    }

    /**
     * Validate the configuration (gateway name + flow from system_properties,
     * checked against the wired gateway), build the tracked URLs, and
     * initiate the charge for the registration's open invoice.
     *
     * @throws RuntimeException on misconfiguration or a missing open invoice
     */
    public function startPayment(int $registrationId, string $returnBaseUrl, ?string $cancelBaseUrl = null): InitiationResult
    {
        $configured = $this->properties->get(self::PROP_GATEWAY);
        if ($configured === null || $configured === '') {
            throw new RuntimeException('no payment gateway configured (system_properties.' . self::PROP_GATEWAY . ')');
        }
        if ($configured !== $this->gateway->name()) {
            throw new RuntimeException(sprintf(
                'composition mismatch: system_properties.%s is "%s" but the wired gateway is "%s"',
                self::PROP_GATEWAY, $configured, $this->gateway->name(),
            ));
        }

        $flow = FlowNegotiator::negotiate($this->gateway->supportedFlows(), $this->properties->get(self::PROP_FLOW));
        if ($flow !== FlowType::Redirect) {
            // RegistrationService::initiatePayment is Redirect-only; a ServerPost
            // preference must fail here, loudly, before anything is initiated.
            throw new RuntimeException("flow '{$flow->value}' is not implemented end-to-end (initiatePayment is Redirect-only)");
        }

        $invoiceId = $this->invoices->openInvoiceIdFor($registrationId);
        if ($invoiceId === null) {
            throw new RuntimeException("registration {$registrationId} has no open invoice");
        }

        return $this->registrations->initiatePayment(
            $registrationId,
            self::withInvoiceRef($returnBaseUrl, $invoiceId),
            $cancelBaseUrl === null ? null : self::withInvoiceRef($cancelBaseUrl, $invoiceId, cancelled: true),
        );
    }

    /**
     * Return-URL hit: shows the CURRENT state and trusts nothing from the
     * processor (recorded 2026-12-10: the redirect return URL carries no
     * parameters). Only our own ?inv= (and the ?cancelled=1 marker we embed
     * on the cancel URL) are read.
     *
     * @return array{state: string} & array<string, mixed> view data for the edge's template
     */
    public function handleReturn(ServerRequest $req): array
    {
        $inv = $req->param('inv');
        if ($inv === null || preg_match('/^\d+$/', $inv) !== 1) {
            return ['state' => 'unknown'];
        }
        $ctx = $this->invoices->paymentPageContext((int) $inv);
        if ($ctx === null) {
            return ['state' => 'unknown'];
        }

        $data    = $this->pageData($ctx);
        $state   = 'confirming';
        $paid    = SlotRepository::cents($ctx['amount_paid']);
        $due     = SlotRepository::cents($ctx['amount_due']);
        if ($ctx['invoice_status'] === 'paid' || $paid - $due >= 0) {
            $state = 'paid';
        }
        if ($req->param('cancelled') !== null) {
            $state = 'cancelled'; // the customer clicked cancel before paying
        }

        return ['state' => $state] + $data;
    }

    /**
     * Webhook endpoint (settle channel). Returns the outcome + the HTTP
     * status the edge should answer with (fast 200 ACKs; only our processing
     * failure 5xxes so the processor retries - webhooks docs).
     */
    public function handleWebhook(ServerRequest $req): WebhookOutcome
    {
        // Verification + the authoritative details fetch happen inside the
        // gateway (X-ANET-Signature gate; payload amounts are never trusted).
        $result = $this->gateway->handleWebhook($req);
        if ($result === null) {
            return new WebhookOutcome(WebhookStatus::Ignored, 'not applicable or verification failed');
        }
        if (!$result->approved) {
            return new WebhookOutcome(WebhookStatus::Declined, $result->reason);
        }

        $invoiceNumber = $result->invoiceNumber;
        if ($invoiceNumber === null || $invoiceNumber === '') {
            return new WebhookOutcome(WebhookStatus::Ignored, 'approved result carries no invoice reference - cannot map to a registration');
        }
        $registrationId = $this->invoices->registrationIdForInvoiceNumber($invoiceNumber);
        if ($registrationId === null) {
            return new WebhookOutcome(WebhookStatus::Ignored, "invoice {$invoiceNumber} not found");
        }

        try {
            $this->registrations->settleGatewayPayment($registrationId, $result);
        } catch (PDOException | RuntimeException $e) {
            // Our failure on an actionable notification: 5xx -> the processor
            // retries. Money is never half-recorded: settlement is one
            // transaction, idempotent on the gateway tx id.
            return new WebhookOutcome(WebhookStatus::Error, 'settlement failed: ' . $e->getMessage());
        }

        return new WebhookOutcome(WebhookStatus::Settled, 'verified payment recorded');
    }

    /**
     * Embed our own tracking reference in a processor URL (Accept Hosted
     * docs: "you can embed information specific to the customer into the
     * continue URL ... URL-encode any name-value pairs"). Our reference
     * always wins over a stale one; existing query params are preserved.
     */
    public static function withInvoiceRef(string $baseUrl, int $invoiceId, bool $cancelled = false): string
    {
        $parts = parse_url($baseUrl);
        if ($parts === false || !isset($parts['host'])) {
            throw new \InvalidArgumentException("not a usable URL: '{$baseUrl}'");
        }
        $query = [];
        if (isset($parts['query']) && $parts['query'] !== '') {
            parse_str($parts['query'], $query);
        }
        $query['inv'] = (string) $invoiceId;
        if ($cancelled) {
            $query['cancelled'] = '1';
        }

        $url = ($parts['scheme'] ?? 'https') . '://' . $parts['host'];
        if (isset($parts['port'])) {
            $url .= ':' . $parts['port'];
        }
        $url .= $parts['path'] ?? '';

        return $url . '?' . http_build_query($query);
    }

    /** @return array<string, mixed> */
    private function pageData(array $ctx): array
    {
        return [
            'invoiceNumber'      => (string) $ctx['invoice_id'],
            'occurrenceName'     => (string) $ctx['occurrence_name'],
            'customerName'       => trim(((string) ($ctx['first_name'] ?? '')) . ' ' . ((string) ($ctx['last_name'] ?? ''))),
            'registrationStatus' => (string) $ctx['registration_status'],
            'amountDueCents'     => SlotRepository::cents($ctx['amount_due']),
            'amountPaidCents'    => SlotRepository::cents($ctx['amount_paid']),
        ];
    }
}
