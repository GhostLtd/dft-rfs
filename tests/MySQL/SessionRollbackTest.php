<?php

namespace App\Tests\MySQL;

use App\Session\RollbackCleanupCommand;
use App\Session\StaleDateTimeSessionHandler;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

/**
 * After rolling back past StaleDateTimeSessionHandler, its cleanup command deletes the sessions holding its tag,
 * wherever it is, under the app's own session lock: on MySQL, with the sessions table as the migrations build it.
 */
class SessionRollbackTest extends KernelTestCase
{
    use RunsOnMySql;

    private const string WRITTEN_BY_THIS_RELEASE = 'aaaa0000000000000000000000000001';
    private const string ADDED_TO_BY_PREVIOUS_RELEASE = 'aaaa0000000000000000000000000002';
    private const string WRITTEN_BY_PREVIOUS_RELEASE = 'aaaa0000000000000000000000000003';
    private const string PREVIOUS_RELEASE_TYPED_TAG = 'aaaa0000000000000000000000000004';
    private const string OPEN_IN_A_REQUEST = 'aaaa0000000000000000000000000005';

    private Connection $connection;
    private PdoSessionHandler $previousRelease;
    private StaleDateTimeSessionHandler $thisRelease;

    #[\Override]
    protected function setUp(): void
    {
        static::bootKernel();
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        $this->assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->deleteTestSessions();

        $this->previousRelease = $this->appSessionHandler();
        $this->thisRelease = new StaleDateTimeSessionHandler($this->previousRelease, new NullLogger());
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->deleteTestSessions();
        parent::tearDown();
    }

    public function testDeletesSessionsHoldingThisReleasesTag(): void
    {
        $data = '_sf2_attributes|' . serialize(['note' => 'Dŵr — £5']);
        $this->write($this->thisRelease, self::WRITTEN_BY_THIS_RELEASE, $data);
        // After the rollback, the previous release can't read this one's login, but can still add to its session (e.g.
        // a flash message), which PHP writes after the tag
        $this->write($this->previousRelease, self::ADDED_TO_BY_PREVIOUS_RELEASE,
            $data . StaleDateTimeSessionHandler::CURRENT_TAG . '_sf2_flashes|' . serialize(['info' => ['Saved']]));
        $this->write($this->previousRelease, self::WRITTEN_BY_PREVIOUS_RELEASE, $data);
        // Typed text holding the tag can't be told apart in SQL: deleted too, which only logs that user out
        $this->write($this->previousRelease, self::PREVIOUS_RELEASE_TYPED_TAG, '_sf2_attributes|' . serialize([
            'note' => StaleDateTimeSessionHandler::CURRENT_TAG,
        ]));

        [$status, $output] = $this->cleanUp();

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertMatchesRegularExpression('/Deleted\s+3\b/', $output);
        $this->assertSame([self::WRITTEN_BY_PREVIOUS_RELEASE], $this->testSessionIds());
    }

    public function testWaitsForARequestThatHasTheSessionOpenThenDeletesWhatItWrote(): void
    {
        $tagged = '_sf2_attributes|' . serialize(['note' => 'x']) . StaleDateTimeSessionHandler::CURRENT_TAG;
        $this->write($this->previousRelease, self::OPEN_IN_A_REQUEST, $tagged);

        // A request on its own connection, as the app runs it: reading takes the session's lock until it closes
        $request = $this->appSessionHandler();
        $request->open('', 'PHPSESSID');
        $request->read(self::OPEN_IN_A_REQUEST);

        // As the rollback steps' first run: skipping sessions in use rather than waiting for them
        $started = microtime(true);
        [$status, $output] = $this->cleanUp(lockTimeout: 0);
        $this->assertLessThan(5, microtime(true) - $started);
        $this->assertSame(Command::FAILURE, $status);
        $this->assertMatchesRegularExpression('/Still left after \d+ passes\s+1\b/', $output);
        $this->assertSame([self::OPEN_IN_A_REQUEST], $this->testSessionIds());

        // A plain DELETE in the meantime would have been undone by this write
        $request->write(self::OPEN_IN_A_REQUEST, $tagged . '_sf2_flashes|' . serialize(['info' => ['Saved']]));
        $request->close();

        [$status] = $this->cleanUp(lockTimeout: 1);
        $this->assertSame(Command::SUCCESS, $status);
        $this->assertSame([], $this->testSessionIds());
    }

    public function testSaysToRunAgainWhenARequestMayYetSaveASessionUnderANewId(): void
    {
        $tagged = '_sf2_attributes|' . serialize(['note' => 'x']) . StaleDateTimeSessionHandler::CURRENT_TAG;
        $this->write($this->previousRelease, self::OPEN_IN_A_REQUEST, $tagged);

        // A request in another process, with a native PHP session as the app has: it has the session open, then
        // regenerates its id (as logging in does), which deletes the old row and releases its lock at once, but only
        // saves the session under its new id when the request ends
        $request = proc_open([PHP_BINARY, '-r', <<<'PHP'
            require getenv('AUTOLOAD');
            use Doctrine\DBAL\DriverManager;
            use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;
            ob_start();
            ini_set('session.use_cookies', '0');
            ini_set('session.use_strict_mode', '0');
            $pdo = DriverManager::getConnection(json_decode(getenv('DB_PARAMS'), true))->getNativeConnection();
            session_set_save_handler(new PdoSessionHandler($pdo, ['lock_mode' => PdoSessionHandler::LOCK_ADVISORY]));
            session_id(getenv('OLD_ID'));
            session_start();
            fwrite(STDOUT, "open\n");
            usleep(1_000_000);
            session_regenerate_id(true);
            fwrite(STDOUT, session_id() . "\n");
            usleep(1_500_000);
            session_write_close();
            PHP], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [
                'AUTOLOAD' => dirname(__DIR__, 2) . '/vendor/autoload.php',
                'DB_PARAMS' => json_encode($this->connection->getParams(), JSON_THROW_ON_ERROR),
                'OLD_ID' => self::OPEN_IN_A_REQUEST,
            ]);
        $this->assertIsResource($request);
        // Its stderr is only read if this fails: reading it waits for the process to end
        if (fgets($pipes[1]) !== "open\n") {
            $this->fail('The request process failed: ' . stream_get_contents($pipes[2]));
        }

        // Waits for the old lock, then finds the old row gone, and the new one not saved yet
        [$status, $output] = $this->cleanUp(lockTimeout: 10);
        $this->assertSame(Command::FAILURE, $status, $output);
        $this->assertMatchesRegularExpression('/Vanished before their turn \(maybe moved to a new ID\)\s+1\b/', $output);
        $this->assertStringContainsString('run this again once requests have drained', $output);

        // Once the request has ended, the session it saved under its new id is found
        $newId = trim((string) fgets($pipes[1]));
        $this->assertSame(0, proc_close($request));
        $this->assertSame([$newId], $this->connection->fetchFirstColumn(
            'SELECT sess_id FROM sessions WHERE LOCATE(?, sess_data) > 0', [StaleDateTimeSessionHandler::CURRENT_TAG]));

        [$status, $output] = $this->cleanUp(lockTimeout: 10);
        $this->assertSame(Command::SUCCESS, $status, $output);
        $this->assertSame(0, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sessions WHERE LOCATE(?, sess_data) > 0', [StaleDateTimeSessionHandler::CURRENT_TAG]));
    }

    // The app's handler, as configured in services.yaml, on a connection of its own
    private function appSessionHandler(): PdoSessionHandler
    {
        $pdo = DriverManager::getConnection($this->connection->getParams())->getNativeConnection();
        $this->assertInstanceOf(\PDO::class, $pdo);

        return new PdoSessionHandler($pdo, ['lock_mode' => PdoSessionHandler::LOCK_ADVISORY]);
    }

    /**
     * @return array{int, string}
     */
    private function cleanUp(int $lockTimeout = 50): array
    {
        $tester = new CommandTester(new RollbackCleanupCommand($this->connection));
        $status = $tester->execute(['--lock-timeout' => (string) $lockTimeout]);

        return [$status, $tester->getDisplay()];
    }

    private function write(\SessionHandlerInterface $handler, string $id, string $data): void
    {
        $handler->open('', 'PHPSESSID');
        $handler->write($id, $data);
        $handler->close();
    }

    /**
     * @return list<string>
     */
    private function testSessionIds(): array
    {
        /** @var list<string> */
        return $this->connection->fetchFirstColumn("SELECT sess_id FROM sessions WHERE sess_id LIKE 'aaaa%' ORDER BY sess_id");
    }

    private function deleteTestSessions(): void
    {
        $this->connection->executeStatement("DELETE FROM sessions WHERE sess_id LIKE 'aaaa%'");
    }
}
