<?php

declare(strict_types=1);

namespace Acts\Application;

use Acts\Persistence\SlotRepository;
use PDO;

/**
 * Application service for voucher purchases (docs/slot-waitlist-payments.md,
 * section 4). The purchase is a financial event: cash comes in and the full
 * face value is booked as voucher_liability until redemption or expiration
 * (ledger zero-sum rule, section 7). The voucher row insert and its balanced
 * posting happen in one transaction. Money is integer cents in this layer.
 */
final class VoucherService
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Purchase a voucher: create the active voucher row and post its
     * liability (`cash +X / voucher_liability -X`).
     *
     * @param int $faceCents face value = initial balance, integer cents (> 0)
     * @return int new voucher id
     */
    public function purchase(
        string $code,
        int $faceCents,
        ?int $maxPerRegistrationCents = null,
        ?int $eventId = null,
        bool $allOccurrences = true,
    ): int {
        if ($faceCents <= 0) {
            throw new \InvalidArgumentException('voucher face value must be positive cents');
        }

        return $this->runInTransaction(function () use ($code, $faceCents, $maxPerRegistrationCents, $eventId, $allOccurrences): int {
            $db = $this->db;

            $db->prepare(
                'INSERT INTO vouchers (code, face_value, balance, max_per_registration, event_id, all_occurrences, status)
                 VALUES (?, ?, ?, ?, ?, ?, "active")'
            )->execute([
                $code,
                SlotRepository::money($faceCents),
                SlotRepository::money($faceCents),
                $maxPerRegistrationCents === null ? null : SlotRepository::money($maxPerRegistrationCents),
                $eventId,
                $allOccurrences ? 1 : 0,
            ]);
            $voucherId = (int) $db->lastInsertId();

            // Liability until redemption or expiration: cash in, liability booked.
            $ins = $db->prepare('INSERT INTO ledger_entries (entry_type, voucher_id, amount, memo) VALUES (?, ?, ?, ?)');
            $ins->execute(['cash', $voucherId, SlotRepository::money($faceCents), 'voucher purchase']);
            $ins->execute(['voucher_liability', $voucherId, SlotRepository::money(-$faceCents), 'voucher purchase']);

            return $voucherId;
        });
    }

    /** @template T @param callable(): T $work @return T */
    private function runInTransaction(callable $work): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}