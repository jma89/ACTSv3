<?php

declare(strict_types=1);

namespace Acts\Persistence;

use PDO;

/**
 * Invoice READS for the payment HTTP layer (handover §5: "Invoice repository
 * ... extract when those paths next change" - this is that change; the
 * money-movement SQL stays in RegistrationService, never duplicated here).
 */
final class InvoiceRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * The registration's single non-void invoice id (docs §4 item 11: exactly
     * one per registration); null when there is none.
     */
    public function openInvoiceIdFor(int $registrationId): ?int
    {
        $st = $this->db->prepare("SELECT id FROM invoices WHERE registration_id = ? AND status <> 'void'");
        $st->execute([$registrationId]);
        $id = $st->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * Webhook mapping: initiatePayment puts the invoice's OWN id into the
     * transaction's order.invoiceNumber and the recorded
     * getTransactionDetails shape (2026-12-10) echoes it back - so an
     * approved webhook result maps to its registration through this.
     * Null for a non-numeric or unknown invoice number.
     */
    public function registrationIdForInvoiceNumber(string $invoiceNumber): ?int
    {
        if (preg_match('/^\d+$/', $invoiceNumber) !== 1) {
            return null;
        }
        $st = $this->db->prepare('SELECT registration_id FROM invoices WHERE id = ?');
        $st->execute([(int) $invoiceNumber]);
        $id = $st->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * Return-page context: invoice state + registration/occurrence/profile
     * names. Null for an unknown invoice id.
     *
     * @return array<string, mixed>|null
     */
    public function paymentPageContext(int $invoiceId): ?array
    {
        $st = $this->db->prepare(
            'SELECT i.id         AS invoice_id,
                    i.status     AS invoice_status,
                    i.amount_due,
                    i.amount_paid,
                    r.id         AS registration_id,
                    r.status     AS registration_status,
                    o.name       AS occurrence_name,
                    p.first_name,
                    p.last_name
               FROM invoices i
               JOIN registrations r ON r.id = i.registration_id
               JOIN occurrences   o ON o.id = r.occurrence_id
          LEFT JOIN profiles      p ON p.id = r.profile_id
              WHERE i.id = ?'
        );
        $st->execute([$invoiceId]);
        $row = $st->fetch();

        return $row === false ? null : $row;
    }
}
