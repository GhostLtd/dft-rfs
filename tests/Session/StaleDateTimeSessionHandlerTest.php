<?php

namespace App\Tests\Session;

use App\Entity\Domestic\Survey as DomesticSurvey;
use App\Entity\PasscodeUser;
use App\Session\CheckSessionUpgradeCommand;
use App\Session\MutableDateTimeUpgrader;
use App\Session\RollbackCleanupCommand;
use App\Session\StaleDateTimeSessionHandler;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

class StaleDateTimeSessionHandlerTest extends TestCase
{
    private const string SESSION_ID = 'abcdef0123456789abcdef0123456789';

    private \PDO $pdo;
    private PdoSessionHandler $inner;
    private StaleDateTimeSessionHandler $handler;
    private TestHandler $log;

    #[\Override]
    protected function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->inner = new PdoSessionHandler($this->pdo);
        $this->inner->createTable();

        $this->log = new TestHandler();
        $this->handler = new StaleDateTimeSessionHandler($this->inner, new Logger('test', [$this->log]));
    }

    public function testCurrentSessionRoundTripsWithItsTagStoredButNotReturned(): void
    {
        $data = self::sessionData(serialize(self::token()));
        $this->storeSession($this->handler, $data);

        self::assertSame($data.StaleDateTimeSessionHandler::CURRENT_TAG, $this->storedData());

        $this->startRequest();
        self::assertSame($data, $this->handler->read(self::SESSION_ID));
        self::assertSame([], $this->log->getRecords());
    }

    public function testTaggedSessionStillDecodesWithItsReferencesIntactWithoutThisHandler(): void
    {
        // As session_encode() writes ['a' => $object, 'b' => $object]: 'b' is a reference to the first value
        $this->storeSession($this->handler, 'a|O:8:"stdClass":0:{}b|r:1;');

        // Decoded as PHP would without this handler: as one stream of values, here wrapped in an array
        $stored = MutableDateTimeUpgrader::upgradeSession($this->storedData());
        self::assertNotNull($stored);
        $whole = unserialize($stored['serializedValues'][0]);

        self::assertIsArray($whole);
        self::assertInstanceOf(\stdClass::class, $whole[0]);
        self::assertSame($whole[0], $whole[1]);
        self::assertTrue($whole[2]);
    }

    public function testCurrentSessionIsPassedThroughUnchecked(): void
    {
        $data = 'not|even serialized';
        $this->storeSession($this->handler, $data);

        $this->startRequest();
        self::assertSame($data, $this->handler->read(self::SESSION_ID));
    }

    public function testOldSessionWithMutableDatesInTheTokenIsUpgraded(): void
    {
        $token = serialize(self::token());
        $this->storeSession($this->inner, self::sessionData(self::asWrittenByOldCode($token)));

        $this->startRequest();
        $read = $this->handler->read(self::SESSION_ID);

        self::assertSame(self::sessionData($token), $read);
        self::assertTrue($this->log->hasInfoThatContains('Upgraded'));

        // As the security ContextListener does
        $user = unserialize($token)->getUser();
        self::assertInstanceOf(PasscodeUser::class, $user);
        self::assertEquals(new \DateTimeImmutable('2026-11-30 09:15'), $user->getLastLogin());
        self::assertEquals(new \DateTimeImmutable('2026-11-23'), $user->getDomesticSurvey()?->getSurveyPeriodStart());
    }

    public function testUpgradedSessionIsStoredTaggedEvenIfUnchangedByTheRequest(): void
    {
        $token = serialize(self::token());
        $this->storeSession($this->inner, self::sessionData(self::asWrittenByOldCode($token)));

        $this->startRequest();
        $read = $this->handler->read(self::SESSION_ID);
        self::assertIsString($read);
        // Lazy write: the data is unchanged from what read() returned, so PHP only asks to update the timestamp
        self::assertTrue($this->handler->updateTimestamp(self::SESSION_ID, $read));
        $this->handler->close();

        self::assertSame(self::sessionData($token).StaleDateTimeSessionHandler::CURRENT_TAG, $this->storedData());
    }

    public function testOldSessionWithReferencesAcrossKeysIsUpgraded(): void
    {
        // As session_encode() writes ['p' => 1, 'a' => $date, 'b' => $date]: references count across keys
        $this->storeSession($this->inner, 'p|i:1;a|' . serialize(new \DateTime('2026-11-30')) . 'b|r:2;');

        $this->startRequest();
        self::assertSame('p|i:1;a|' . serialize(new \DateTimeImmutable('2026-11-30')) . 'b|r:2;', $this->handler->read(self::SESSION_ID));
        self::assertFalse($this->log->hasWarningRecords());
    }

    public function testOldSessionWithoutMutableDatesIsReadUnchanged(): void
    {
        $data = self::sessionData(serialize(['_csrf/form' => 'token']));
        $this->storeSession($this->inner, $data);

        $this->startRequest();
        self::assertSame($data, $this->handler->read(self::SESSION_ID));
        self::assertFalse($this->log->hasWarningRecords());
    }

    public function testOldSessionContainingTheMarkerAsTextIsKept(): void
    {
        // e.g. a respondent typing it into a free-text field held in wizard state
        $data = self::sessionData(serialize(['origin' => 'Dover '.MutableDateTimeUpgrader::MARKER]));
        $this->storeSession($this->inner, $data);

        $this->startRequest();
        self::assertSame($data, $this->handler->read(self::SESSION_ID));
        self::assertFalse($this->log->hasWarningRecords());
    }

    public function testOldSessionThatCannotBeParsedIsDiscarded(): void
    {
        $this->storeSession($this->inner, substr(self::sessionData(serialize(self::token())), 0, -10));

        $this->startRequest();
        self::assertSame('', $this->handler->read(self::SESSION_ID));
        self::assertTrue($this->log->hasWarningThatContains('Discarded'));
    }

    public function testOldSessionThatParsesButDoesNotUnserializeIsDiscarded(): void
    {
        // Well-formed, but lastLogin holds a string: a TypeError when unserialized, as anything the upgrader didn't
        // handle would be
        $token = preg_replace('/O:17:"DateTimeImmutable":3:\{[^}]*}/', 's:3:"now";', serialize(self::token()), 1);
        self::assertIsString($token);
        self::assertNotNull(MutableDateTimeUpgrader::upgradeSession(self::sessionData($token)));
        $this->storeSession($this->inner, self::sessionData($token));

        $this->startRequest();
        self::assertSame('', $this->handler->read(self::SESSION_ID));
        self::assertTrue($this->log->hasWarningThatContains('Discarded'));
        self::assertStringStartsWith("Doesn't unserialize: TypeError: ", $this->log->getRecords()[0]->context['reason'] ?? '');
    }

    public function testDiscardedSessionLeftEmptyIsDestroyedRatherThanKeptAlive(): void
    {
        $this->storeSession($this->inner, 'garbage');

        $this->startRequest();
        $this->handler->read(self::SESSION_ID);
        self::assertTrue($this->handler->updateTimestamp(self::SESSION_ID, ''));
        $this->handler->close();

        self::assertSame(0, $this->countSessionRows());
    }

    public function testDiscardedSessionGivenNewDataIsOverwritten(): void
    {
        $this->storeSession($this->inner, 'garbage');
        $newData = self::sessionData(serialize(self::token()));

        $this->startRequest();
        $this->handler->read(self::SESSION_ID);
        $this->handler->write(self::SESSION_ID, $newData);
        $this->handler->close();

        $this->startRequest();
        self::assertSame($newData, $this->handler->read(self::SESSION_ID));
    }

    public function testCurrentSessionTimestampUpdateLeavesDataAlone(): void
    {
        $data = self::sessionData(serialize(self::token()));
        $this->storeSession($this->handler, $data);

        $this->startRequest();
        $this->handler->read(self::SESSION_ID);
        self::assertTrue($this->handler->updateTimestamp(self::SESSION_ID, $data));
        $this->handler->close();

        self::assertSame($data.StaleDateTimeSessionHandler::CURRENT_TAG, $this->storedData());
    }

    public function testEmptySessionIsDestroyedNotStoredAsJustTheTag(): void
    {
        $this->storeSession($this->handler, self::sessionData(serialize(self::token())));

        $this->startRequest();
        $this->handler->read(self::SESSION_ID);
        $this->handler->write(self::SESSION_ID, '');
        $this->handler->close();

        self::assertSame(0, $this->countSessionRows());
    }

    public function testDeprecationsWhileCheckingDoNotDiscardTheSession(): void
    {
        // Unserializing an object with a property its class no longer declares raises a deprecation, not an error
        $data = 'fixture|' . str_replace(
            'SerializationFixture":3:{',
            'SerializationFixture":4:{s:7:"removed";i:1;',
            serialize(new SerializationFixture(new \DateTime('2026-11-30'))),
        );
        $this->storeSession($this->inner, $data);

        $this->startRequest();
        self::assertNotSame('', $this->handler->read(self::SESSION_ID));
        self::assertFalse($this->log->hasRecords(Level::Warning));
    }

    public function testRollbackStepsNameTheCommandsThatExist(): void
    {
        $doc = file_get_contents(__DIR__ . '/../../docs/features/2026-12-immutable-dates.md');

        self::assertIsString($doc);
        self::assertStringContainsString("\n## Rolling back\n", $doc);
        foreach ([RollbackCleanupCommand::class, CheckSessionUpgradeCommand::class] as $command) {
            $name = (new \ReflectionClass($command))->getAttributes(AsCommand::class)[0]->newInstance()->name;
            self::assertStringContainsString("`bin/console {$name}`", $doc);
        }
    }

    private static function token(): UsernamePasswordToken
    {
        $survey = (new DomesticSurvey())->setSurveyPeriodStart(new \DateTimeImmutable('2026-11-23'));
        $user = (new PasscodeUser())
            ->setUsername('12345678')
            ->setLastLogin(new \DateTimeImmutable('2026-11-30 09:15'))
            ->setDomesticSurvey($survey);
        $survey->setPasscodeUser($user);

        return new UsernamePasswordToken($user, 'main', $user->getRoles());
    }

    // The old code's entities held \DateTime, which serializes identically apart from the class name
    private static function asWrittenByOldCode(string $serialized): string
    {
        return str_replace('O:17:"DateTimeImmutable":', MutableDateTimeUpgrader::MARKER, $serialized);
    }

    /**
     * Session data in PHP's "php" serialize_handler format, as Symfony stores it: key|serialized value
     */
    private static function sessionData(string $serializedToken): string
    {
        return '_sf2_attributes|' . serialize(['_security_main' => $serializedToken])
            . '_sf2_meta|' . serialize(['u' => 1764583200, 'c' => 1764583200, 'l' => 0]);
    }

    private function storeSession(\SessionHandlerInterface $handler, string $data): void
    {
        $handler->open('', 'PHPSESSID');
        $handler->write(self::SESSION_ID, $data);
        $handler->close();
    }

    private function startRequest(): void
    {
        $this->handler->open('', 'PHPSESSID');
    }

    private function storedData(): string
    {
        $data = $this->pdo->query('SELECT sess_data FROM sessions')->fetchColumn();
        self::assertIsString($data);

        return $data;
    }

    private function countSessionRows(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn();
    }
}
