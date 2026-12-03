<?php

namespace App\Tests\Session;

use App\Session\CheckSessionUpgradeCommand;
use App\Session\StaleDateTimeSessionHandler;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

class CheckSessionUpgradeCommandTest extends TestCase
{
    private Connection $connection;
    private PdoSessionHandler $previousRelease;
    private StaleDateTimeSessionHandler $thisRelease;
    private int $sessions = 0;

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $pdo = $this->connection->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);
        $this->previousRelease = new PdoSessionHandler($pdo);
        $this->previousRelease->createTable();
        $this->thisRelease = new StaleDateTimeSessionHandler($this->previousRelease, new NullLogger());
    }

    public function testCountsEachKindOfSessionAndSaysWhyAnyWouldBeDiscarded(): void
    {
        $withDate = '_sf2_attributes|' . serialize(['at' => new \DateTime('2026-11-30')]);
        $this->store($this->thisRelease, '_sf2_attributes|' . serialize(['at' => new \DateTimeImmutable('2026-11-30')]));
        $this->store($this->previousRelease, $withDate);
        $this->store($this->previousRelease, $withDate);
        $this->store($this->previousRelease, '_sf2_attributes|' . serialize(['csrf' => 'token']));
        $this->store($this->previousRelease, 'garbage');
        $this->store($this->previousRelease, 'k|i:1;b|r:7;');
        $this->store($this->previousRelease, $withDate, expired: true);

        [$status, $output] = $this->runCommand([]);

        self::assertSame(Command::FAILURE, $status);
        self::assertMatchesRegularExpression('/Expired \(skipped\)\s+1\b/', $output);
        self::assertMatchesRegularExpression('/Written by this release \(tagged\): read as they are\s+1\b/', $output);
        self::assertMatchesRegularExpression('/Old, holding no \\\\DateTime: read unchanged\s+1\b/', $output);
        self::assertMatchesRegularExpression('/Old, holding \\\\DateTime: upgraded\s+2\b/', $output);
        self::assertMatchesRegularExpression('/would be DISCARDED \(user logged out\)\s+2\b/', $output);
        self::assertStringContainsString('Not well-formed: Session key without a value', $output);
        self::assertStringContainsString("Doesn't unserialize: ErrorException: unserialize(): Error at offset N of N bytes", $output);
    }

    public function testExpiredSessionsCanBeCheckedToo(): void
    {
        $this->store($this->previousRelease, '_sf2_attributes|' . serialize(['at' => new \DateTime()]), expired: true);

        [$status, $output] = $this->runCommand(['--include-expired' => true]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertMatchesRegularExpression('/Old, holding \\\\DateTime: upgraded\s+1\b/', $output);
        self::assertStringContainsString('No session would be discarded', $output);
    }

    public function testReadsEveryPageAndWritesNothing(): void
    {
        for ($i = 0; $i < 450; $i++) {
            $this->store($this->previousRelease, '_sf2_attributes|' . serialize(['at' => new \DateTime(), 'i' => $i]));
        }
        $before = $this->connection->fetchFirstColumn('SELECT sess_data FROM sessions ORDER BY sess_id');

        [$status, $output] = $this->runCommand([]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertMatchesRegularExpression('/Old, holding \\\\DateTime: upgraded\s+450\b/', $output);
        self::assertSame($before, $this->connection->fetchFirstColumn('SELECT sess_data FROM sessions ORDER BY sess_id'));
    }

    public function testMemoryIsBoundedByOneSessionNotAPageOfThem(): void
    {
        // 1 MiB each: a page of them, or all the expired ones, held at once would use 60+ MiB
        $large = '_sf2_attributes|' . serialize(['at' => new \DateTime('2026-11-30'), 'pad' => str_repeat('x', 1 << 20)]);
        for ($i = 0; $i < 30; $i++) {
            $this->store($this->previousRelease, $large, expired: true);
            $this->store($this->previousRelease, $large);
        }
        unset($large);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        [$status, $output] = $this->runCommand([]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertMatchesRegularExpression('/Expired \(skipped\)\s+30\b/', $output);
        self::assertMatchesRegularExpression('/Old, holding \\\\DateTime: upgraded\s+30\b/', $output);
        self::assertLessThan(16 << 20, memory_get_peak_usage() - $before);
    }

    private function store(\SessionHandlerInterface $handler, string $data, bool $expired = false): void
    {
        $id = sprintf('%032d', ++$this->sessions);
        $handler->open('', 'PHPSESSID');
        $handler->write($id, $data);
        $handler->close();

        if ($expired) {
            $this->connection->executeStatement('UPDATE sessions SET sess_lifetime = 1 WHERE sess_id = ?', [$id]);
        }
    }

    /**
     * @param array<string, mixed> $options
     * @return array{int, string}
     */
    private function runCommand(array $options): array
    {
        $tester = new CommandTester(new CheckSessionUpgradeCommand($this->connection));
        $status = $tester->execute($options);

        return [$status, $tester->getDisplay()];
    }
}
