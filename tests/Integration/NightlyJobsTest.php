<?php

declare(strict_types=1);

namespace Acts\Tests\Integration;

use Acts\Application\RegistrationService;
use Acts\Application\VoucherService;
use Acts\Persistence\EventRepository;
use Acts\Persistence\OccurrenceRepository;
use Acts\Persistence\ProfileRepository;
use Acts\Persistence\SlotRepository;
use Acts\Tests\Integration\Support\SchemaLoader;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests for the nightly jobs (docs/slot-waitlist-payments.md
 * sections 2 + 4 + 7):
 * - VoucherService::expireOverdue(): active vouchers past expires_at flip to
 *   'expired' and post the liability → revenue movement
 *   (`voucher_liability +B / revenue -B`); idempotent, per-voucher
 *   transaction, and an expired voucher can no longer be redeemed.
 * - SlotRepository::rebalanceAll(): the drift-healing sweep over every
 *   occurrence; heals out-of-band corruption, is a no-op when state is
 *   correct.
 * - bin/nightly.php: the thin console command wiring both together.
 *
 * Provisions its own fresh acts_v3 database; fixture names carry an NJ-
 * prefix to stay unique.
 */
final class NightlyJobsTest extends TestCase
{
    private const DSN = 'mysql:host=127.0.0.1;port=3306;charset=utf8mb4';

    private static ?PDO $pdo = null;

    public static function setUpBeforeClass(): void
    {
        try {
            self::$pdo = new PDO(self::DSN, 'root', '', [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (\PDOException) {
            self::$pdo = null; // every test will skip
        }

        if (self::$pdo !== null) {
            SchemaLoader::provision(self::$pdo, __DIR__ . '/../../db/schema.sql');
        }
    }

    protected function requireDb(): void
    {
        if (self::$pdo === null) {
            $this->markTestSkipped(
                'MariaDB not reachable at 127.0.0.1:3306 - expected inside the sandbox; '
                . 'on the host start mariadb-host-start.bat first',
            );
        }
    }

    /* ------------------------------------------------------- fixtures */

    private static function cents($v): int
    {
        return (int) round(((float) $v) * 100);
    }

    /** Ledger entries of one voucher, in posting order: [type, cents]. */
    private function voucherLedger(int $voucherId): array
    {
        $st = self::$pdo->prepare('SELECT entry_type, amount FROM ledger_entries WHERE voucher_id = ? ORDER BY id');
        $st->execute([$voucherId]);
        return array_map(
            static fn (array $row): array => ['type' => $row['entry_type'], 'cents' => self::cents($row['amount'])],
            $st->fetchAll(),
        );
    }

    private function voucherRow(int $voucherId): array
    {
        $st = self::$pdo->prepare('SELECT * FROM vouchers WHERE id = ?');
        $st->execute([$voucherId]);
        return $st->fetch();
    }

    /* --------------------------------------------------------- tests */

    public function test01_ExpireOverdueFlipsAndPostsLiabilityToRevenue(): void
    {
        $this->requireDb();
        $vou = new VoucherService(self::$pdo);

        $v = $vou->purchase('NJ-EXPIRED', 25_000, null, null, true, new \DateTimeImmutable('-1 day'));

        $this->assertSame(1, $vou->expireOverdue());

        $row = $this->voucherRow($v);
        $this->assertSame('expired', $row['status']);
        $this->assertSame(25_000, self::cents($row['balance']), 'balance untouched - expiry is a status flip + ledger move');

        $this->assertSame(
            [
                ['type' => 'cash', 'cents' => 25_000],
                ['type' => 'voucher_liability', 'cents' => -25_000],
                ['type' => 'voucher_liability', 'cents' => 25_000],
                ['type' => 'revenue', 'cents' => -25_000],
            ],
            $this->voucherLedger($v),
            'purchase pair, then liability → revenue (docs section 7)',
        );

        // Global invariant (docs section 7): liability net == -active balances.
        $liabilityNet = self::cents(
            self::$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM ledger_entries WHERE entry_type = 'voucher_liability'")->fetchColumn(),
        );
        $activeBalances = self::cents(
            self::$pdo->query("SELECT COALESCE(SUM(balance), 0) FROM vouchers WHERE status = 'active'")->fetchColumn(),
        );
        $this->assertSame(-$activeBalances, $liabilityNet);
    }

    public function test02_FutureAndNullExpiryAreUntouched(): void
    {
        $this->requireDb();
        $vou = new VoucherService(self::$pdo);

        $future = $vou->purchase('NJ-FUTURE', 10_000, null, null, true, new \DateTimeImmutable('+1 day'));
        $noExpiry = $vou->purchase('NJ-NULL', 10_000);

        $this->assertSame(0, $vou->expireOverdue());

        $this->assertSame('active', $this->voucherRow($future)['status']);
        $this->assertSame('active', $this->voucherRow($noExpiry)['status']);
        $this->assertSame(
            [
                ['type' => 'cash', 'cents' => 10_000],
                ['type' => 'voucher_liability', 'cents' => -10_000],
            ],
            $this->voucherLedger($future),
            'only the purchase pair - the job posted nothing',
        );
        $this->assertCount(2, $this->voucherLedger($noExpiry), 'only the purchase pair, nothing from the job');
    }

    public function test03_SecondRunIsIdempotent(): void
    {
        $this->requireDb();
        $vou = new VoucherService(self::$pdo);

        $v = $vou->purchase('NJ-IDEM', 30_000, null, null, true, new \DateTimeImmutable('-1 hour'));

        $this->assertSame(1, $vou->expireOverdue());
        $this->assertSame(0, $vou->expireOverdue(), 'already-expired vouchers are skipped');

        $this->assertCount(4, $this->voucherLedger($v), 'purchase pair + exactly one expiry pair');
        $this->assertSame('expired', $this->voucherRow($v)['status']);
    }

    public function test04_ExpiredVoucherCannotBeRedeemed(): void
    {
        $this->requireDb();
        $vou = new VoucherService(self::$pdo);

        $e = (new EventRepository(self::$pdo))->create('NJ Redeem', 5_000);
        $o = (new OccurrenceRepository(self::$pdo))->create($e, 'NJ Week', 40_000, 5, '2027-06-01', '2027-06-07');
        $p = (new ProfileRepository(self::$pdo))->create('Nj', 'Redeem');
        $r = (new RegistrationService(self::$pdo))->register($p, $o);

        $v = $vou->purchase('NJ-REDEEM', 20_000, null, $e, true, new \DateTimeImmutable('-1 day'));
        $this->assertSame(1, $vou->expireOverdue());

        $thrown = false;
        try {
            (new RegistrationService(self::$pdo))->redeemVoucher($r, $v, 'NJ-VCH-1');
        } catch (\RuntimeException $e) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'the expired voucher is rejected at redemption');

        $this->assertSame(20_000, self::cents($this->voucherRow($v)['balance']), 'balance untouched');
        $st = self::$pdo->prepare('SELECT COUNT(*) AS c FROM payments WHERE gateway_tx_id = ?');
        $st->execute(['NJ-VCH-1']);
        $this->assertSame(0, (int) $st->fetchColumn(), 'no payment row');
    }

    public function test05_SweepHealsDrift(): void
    {
        $this->requireDb();
        $repo = new SlotRepository(self::$pdo);
        $svc = new RegistrationService(self::$pdo);

        $e = (new EventRepository(self::$pdo))->create('NJ Sweep', 10_000);
        $o = (new OccurrenceRepository(self::$pdo))->create($e, 'NJ Sweep Week', 50_000, 2, '2027-06-01', '2027-06-07');
        $r1 = $svc->register((new ProfileRepository(self::$pdo))->create('Nj', 'SweepA'), $o);
        $r2 = $svc->register((new ProfileRepository(self::$pdo))->create('Nj', 'SweepB'), $o);

        $t1 = new \DateTimeImmutable('2026-12-01T10:00:00');
        $t2 = $t1->add(new \DateInterval('PT1S'));
        $svc->pay($r1, 10_000, 'cc', 'NJ-TX-1', null, $t1);
        $svc->pay($r2, 10_000, 'cc', 'NJ-TX-2', null, $t2);
        $this->assertSame([$r1 => 1, $r2 => 2], $repo->slots($o));

        // Drift injection: simulate an out-of-band manual edit. No legitimate
        // code path creates drift - that is exactly what the sweep heals
        // (docs section 2: "manual edits, failed transactions").
        self::$pdo->exec('UPDATE registrations SET slot_number = NULL WHERE id = ' . $r1);
        $this->assertSame([$r2 => 2], $repo->slots($o), 'drift is visible before the sweep');

        $swept = $repo->rebalanceAll();

        $this->assertSame([$r1 => 1, $r2 => 2], $repo->slots($o), 'the sweep healed the drift');
        $this->assertSame([$r1 => 1, $r2 => 2], $swept[$o], 'the sweep reports the healed assignment');
    }

    public function test06_SweepIsNoOpWhenStateIsCorrect(): void
    {
        $this->requireDb();
        $repo = new SlotRepository(self::$pdo);
        $svc = new RegistrationService(self::$pdo);

        $e = (new EventRepository(self::$pdo))->create('NJ Noop', 10_000);
        $o = (new OccurrenceRepository(self::$pdo))->create($e, 'NJ Noop Week', 50_000, 1, '2027-06-01', '2027-06-07');
        $ra = $svc->register((new ProfileRepository(self::$pdo))->create('Nj', 'NoopA'), $o);
        $svc->register((new ProfileRepository(self::$pdo))->create('Nj', 'NoopB'), $o);

        $svc->pay($ra, 10_000, 'cc', 'NJ-TX-3');
        $before = $repo->slots($o);
        $this->assertSame([$ra => 1], $before);

        $repo->rebalanceAll();
        $repo->rebalanceAll();

        $this->assertSame($before, $repo->slots($o), 'repeated sweeps over correct state change nothing');
    }

    public function test07_ConsoleScriptRunsClean(): void
    {
        $this->requireDb();
        $bin = __DIR__ . '/../../bin/nightly.php';
        $this->assertFileExists($bin, 'the console command exists');

        // Runs BOTH jobs against the provisioned DB - idempotent by design
        // (test01-06 already exercised them). Wiring smoke test: catches
        // autoload/DSN/service-construction mistakes php -l cannot.
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($bin) . ' 2>&1';
        exec($cmd, $output, $exitCode);

        $this->assertSame(0, $exitCode, 'script exited non-zero: ' . implode(PHP_EOL, $output));
        $joined = implode(PHP_EOL, $output);
        $this->assertStringContainsString('nightly:', $joined);
        $this->assertStringContainsString('voucher(s)', $joined);
        $this->assertStringContainsString('occurrence(s)', $joined);
    }
}