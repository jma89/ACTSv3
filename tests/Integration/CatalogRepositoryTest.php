<?php

declare(strict_types=1);

namespace Acts\Tests\Integration;

use Acts\Persistence\EventRepository;
use Acts\Persistence\OccurrenceRepository;
use Acts\Persistence\ProfileRepository;
use Acts\Persistence\SlotRepository;
use Acts\Tests\Integration\Support\SchemaLoader;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Repository-focused integration tests for the basic-data repositories
 * (Profile, Event, Occurrence): persistence round-trips and the effective
 * deposit rule COALESCE(occurrence.deposit_override, event.deposit_default)
 * (docs/slot-waitlist-payments.md, section 3).
 *
 * Provisions its own fresh acts_v3 database in setUpBeforeClass; fixture
 * names carry a CAT- prefix to stay unique.
 */
final class CatalogRepositoryTest extends TestCase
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

    public function test01_ProfileCreatePersistsNames(): void
    {
        $this->requireDb();
        $repo = new ProfileRepository(self::$pdo);
        $id   = $repo->create('Cat', 'Profile');

        $st = self::$pdo->prepare('SELECT first_name, last_name FROM profiles WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        $this->assertSame('Cat', $row['first_name']);
        $this->assertSame('Profile', $row['last_name']);
    }

    public function test02_LinkSlaveCreatesUnbrokenLink(): void
    {
        $this->requireDb();
        $repo   = new ProfileRepository(self::$pdo);
        $master = $repo->create('Cat', 'Master');
        $slave  = $repo->create('Cat', 'Slave');
        $repo->linkSlave($master, $slave);

        $st = self::$pdo->prepare('SELECT master_profile_id, broken_at FROM profile_links WHERE slave_profile_id = ?');
        $st->execute([$slave]);
        $row = $st->fetch();
        $this->assertSame((string) $master, (string) $row['master_profile_id']);
        $this->assertNull($row['broken_at'], 'a fresh link is unbroken');
    }

    public function test03_EventDepositDefaultPersistsAsCents(): void
    {
        $this->requireDb();
        $repo = new EventRepository(self::$pdo);
        $id   = $repo->create('CAT Deposit Event', 12_345); // $123.45

        $st = self::$pdo->prepare('SELECT deposit_default FROM events WHERE id = ?');
        $st->execute([$id]);
        $this->assertSame(12_345, SlotRepository::cents($st->fetchColumn()));
    }

    public function test04_OccurrenceCreatePersistsPriceCapacityAndDates(): void
    {
        $this->requireDb();
        $events = new EventRepository(self::$pdo);
        $occs   = new OccurrenceRepository(self::$pdo);
        $e      = $events->create('CAT Occ Event', 10_000);
        $o      = $occs->create($e, 'CAT Week', 50_000, 7, '2027-06-01', '2027-06-07');

        $st = self::$pdo->prepare('SELECT price, capacity, start_date, end_date FROM occurrences WHERE id = ?');
        $st->execute([$o]);
        $row = $st->fetch();
        $this->assertSame(50_000, SlotRepository::cents($row['price']));
        $this->assertSame(7, (int) $row['capacity']);
        $this->assertSame('2027-06-01', (string) $row['start_date']);
        $this->assertSame('2027-06-07', (string) $row['end_date']);
    }

    public function test05_EffectiveDepositFallsBackToEventDefault(): void
    {
        $this->requireDb();
        $events = new EventRepository(self::$pdo);
        $occs   = new OccurrenceRepository(self::$pdo);
        $e      = $events->create('CAT Default Deposit', 10_000);
        $o      = $occs->create($e, 'CAT No Override', 40_000, 3, '2027-06-01', '2027-06-07');

        $this->assertSame(10_000, $occs->effectiveDepositCents($o));
    }

    public function test06_EffectiveDepositPrefersOccurrenceOverride(): void
    {
        $this->requireDb();
        $events = new EventRepository(self::$pdo);
        $occs   = new OccurrenceRepository(self::$pdo);
        $e      = $events->create('CAT Override Deposit', 10_000);
        $o      = $occs->create($e, 'CAT With Override', 40_000, 3, '2027-06-01', '2027-06-07', 3_500);

        $this->assertSame(3_500, $occs->effectiveDepositCents($o), 'occurrence override wins over the event default');
    }

    public function test07_PriceOfMissingOccurrenceThrows(): void
    {
        $this->requireDb();
        $this->expectException(\RuntimeException::class);
        (new OccurrenceRepository(self::$pdo))->priceCents(999_999);
    }
}