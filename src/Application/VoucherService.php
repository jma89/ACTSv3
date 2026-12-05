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
     * @param ?\DateTimeImmutable $expiresAt optional expiry; the nightly job
     *        (expireOverdue) flips overdue vouchers to 'expired'
     * @return int new voucher id
     */
    public function purchase(
        string $code,
        int $faceCents,
        ?int $maxPerRegistrationCents = null,
        ?int $eventId = null,
        bool $allOccurrences = true,
        ?\DateTimeImmutable $expiresAt = null,
    ): int {
        if ($faceCents <= 0) {
            throw new \InvalidArgumentException('voucher face value must be positive cents');
        }

        return $this->runInTransaction(function () use ($code, $faceCents, $maxPerRegistrationCents, $eventId, $allOccurrences, $expiresAt): int {
            $db = $this->db;

            $db->prepare(
                'INSERT INTO vouchers (code, face_value, balance, max_per_registration, event_id, all_occurrences, status, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?, "active", ?)'
            )->execute([
                $code,
                SlotRepository::money($faceCents),
                SlotRepository::money($faceCents),
                $maxPerRegistrationCents === null ? null : SlotRepository::money($maxPerRegistrationCents),
                $eventId,
                $allOccurrences ? 1 : 0,
                $expiresAt?->format('Y-m-d H:i:s'),
            ]);
            $voucherId = (int) $db->lastInsertId();

            // Liability until redemption or expiration: cash in, liability booked.
            $ins = $db->prepare('INSERT INTO ledger_entries (entry_type, voucher_id, amount, memo) VALUES (?, ?, ?, ?)');
            $ins->execute(['cash', $voucherId, SlotRepository::money($faceCents), 'voucher purchase']);
            $ins->execute(['voucher_liability', $voucherId, SlotRepository::money(-$faceCents), 'voucher purchase']);

            return $voucherId;
        });
    }

    /**
     * Nightly voucher expiration (docs/slot-waitlist-payments.md, section 4):
     * every active voucher whose expires_at is in the past flips to 'expired'
     * and posts the liability → revenue movement (`voucher_liability +B /
     * revenue -B`, docs section 7) where B is the remaining balance.
     *
     * One transaction per voucher (a crash mid-run leaves the rest for the
     * next night); each flip re-checks the status under a row lock, so a
     * concurrent redemption wins and the voucher is skipped. Already-expired
     * vouchers are excluded by the status filter → the job is idempotent.
     *
     * @param ?\DateTimeImmutable $asOf comparison point; null = now (deterministic tests)
     * @return int number of vouchers expired
     */
    public function expireOverdue(?\DateTimeImmutable $asOf = null): int
    {
        $now = ($asOf ?? new \DateTimeImmutable())->format('Y-m-d H:i:s');

        $st = $this->db->prepare(
            'SELECT id, balance FROM vouchers
              WHERE status = "active" AND expires_at IS NOT NULL AND expires_at < ?
              ORDER BY id'
        );
        $st->execute([$now]);
        $overdue = $st->fetchAll();

        $expired = 0;
        foreach ($overdue as $vou) {
            $voucherId    = (int) $vou['id'];
            $balanceCents = SlotRepository::cents($vou['balance']);

            $flipped = $this->runInTransaction(function () use ($voucherId, $balanceCents): bool {
                // Re-check under lock: a concurrent redemption may have moved it.
                $st = $this->db->prepare('SELECT status FROM vouchers WHERE id = ? FOR UPDATE');
                $st->execute([$voucherId]);
                if ($st->fetchColumn() !== 'active') {
                    return false;
                }

                $this->db->prepare('UPDATE vouchers SET status = "expired" WHERE id = ?')
                    ->execute([$voucherId]);

                // Liability → revenue (docs section 7): the outstanding balance
                // leaves the liability and is recognized as revenue.
                $ins = $this->db->prepare('INSERT INTO ledger_entries (entry_type, voucher_id, amount, memo) VALUES (?, ?, ?, ?)');
                $ins->execute(['voucher_liability', $voucherId, SlotRepository::money($balanceCents), 'voucher expiration']);
                $ins->execute(['revenue', $voucherId, SlotRepository::money(-$balanceCents), 'voucher expiration']);

                return true;
            });

            if ($flipped) {
                $expired++;
            }
        }

        return $expired;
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