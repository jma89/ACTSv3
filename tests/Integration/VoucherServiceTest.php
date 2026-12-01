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
 * Integration tests for VoucherService::purchase (application layer): the
 * voucher row plus its liability ledger posting (`cash +X / voucher_liability
 * -X`, docs/slot-waitlist-payments.md section 7) in one transaction. A
 * voucher is a liability until redemption or expiration.
 *
 * Provisions its own fresh acts_v3 database in setUpBeforeClass; fixture
 * names carry a VST- prefix to stay unique.
 */
final class VoucherServiceTest extends TestCase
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

    public function test01_PurchasePersistsVoucherAndBooksLiability(): void
    {
        $this->requireDb();
        $e   = (new EventRepository(self::$pdo))->create('VST Purchase', 5_000);
        $v   = (new VoucherService(self::$pdo))->purchase('VST-GIFT-A', 50_000, 15_000, $e);

        $st = self::$pdo->prepare('SELECT * FROM vouchers WHERE id = ?');
        $st->execute([$v]);
        $row = $st->fetch();
        $this->assertSame('VST-GIFT-A', $row['code']);
        $this->assertSame(50_000, SlotRepository::cents($row['face_value']));
        $this->assertSame(50_000, SlotRepository::cents($row['balance']), 'initial balance equals the face value');
        $this->assertSame(15_000, SlotRepository::cents($row['max_per_registration']));
        $this->assertSame((string) $e, (string) $row['event_id']);
        $this->assertSame(1, (int) $row['all_occurrences']);
        $this->assertSame('active', $row['status']);
        $this->assertNull($row['redeemed_at']);

        // Ledger: exactly the two balanced purchase entries, both referencing the voucher.
        $st = self::$pdo->prepare('SELECT entry_type, amount FROM ledger_entries WHERE voucher_id = ? ORDER BY id');
        $st->execute([$v]);
        $this->assertSame(
            [
                ['type' => 'cash', 'cents' => 50_000],
                ['type' => 'voucher_liability', 'cents' => -50_000],
            ],
            array_map(
                static fn (array $r): array => ['type' => $r['entry_type'], 'cents' => SlotRepository::cents($r['amount'])],
                $st->fetchAll(),
            ),
        );

        // Global invariant: liability net equals the negative of outstanding balances.
        $liabilityNet = SlotRepository::cents(
            self::$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM ledger_entries WHERE entry_type = 'voucher_liability'")->fetchColumn(),
        );
        $activeBalances = SlotRepository::cents(
            self::$pdo->query("SELECT COALESCE(SUM(balance), 0) FROM vouchers WHERE status = 'active'")->fetchColumn(),
        );
        $this->assertSame(-$activeBalances, $liabilityNet);
    }

    public function test02_PurchasedVoucherRedeemsThroughRegistrationService(): void
    {
        $this->requireDb();
        $events   = new EventRepository(self::$pdo);
        $occs     = new OccurrenceRepository(self::$pdo);
        $profiles = new ProfileRepository(self::$pdo);

        $e = $events->create('VST Redeem', 5_000); // deposit default $50
        $o = $occs->create($e, 'VST Week', 40_000, 5, '2027-06-01', '2027-06-07');
        $p = $profiles->create('Vst', 'Redeem');

        $r = (new RegistrationService(self::$pdo))->register($p, $o);
        $v = (new VoucherService(self::$pdo))->purchase('VST-GIFT-B', 20_000, null, $e);

        (new RegistrationService(self::$pdo))->redeemVoucher($r, $v, 'VST-VCH-1');

        $st = self::$pdo->prepare('SELECT balance, status, redeemed_at FROM vouchers WHERE id = ?');
        $st->execute([$v]);
        $vou = $st->fetch();
        $this->assertSame(0, SlotRepository::cents($vou['balance']));
        $this->assertSame('redeemed', $vou['status'], 'whole balance redeemed');
        $this->assertNotNull($vou['redeemed_at']);

        $st = self::$pdo->prepare('SELECT status, amount_paid FROM registrations WHERE id = ?');
        $st->execute([$r]);
        $reg = $st->fetch();
        $this->assertSame('deposit_paid', $reg['status'], 'the 200.00 credit covers the 50.00 deposit');
        $this->assertSame(20_000, SlotRepository::cents($reg['amount_paid']));

        // This voucher's liability is fully released: purchase (-20_000) and
        // redemption (+20_000) net to zero. The class-global net also carries
        // test01's unredeemed voucher - the global invariant is checked there.
        $liabilityNet = SlotRepository::cents(
            self::$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM ledger_entries WHERE entry_type = 'voucher_liability' AND voucher_id = $v")->fetchColumn(),
        );
        $this->assertSame(0, $liabilityNet);
    }

    public function test03_ZeroFacePurchaseIsRejected(): void
    {
        $this->requireDb();
        $this->expectException(\InvalidArgumentException::class);
        (new VoucherService(self::$pdo))->purchase('VST-ZERO', 0);
    }
}