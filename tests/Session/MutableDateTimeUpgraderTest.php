<?php

namespace App\Tests\Session;

use App\Session\MutableDateTimeUpgrader;
use App\Utility\Notification\NotificationChannel;
use Ghost\GovUkFrontendBundle\Model\Time;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each case builds the same session twice, once with \DateTime and once with \DateTimeImmutable, and expects the
 * upgraded first to be byte for byte what PHP itself serializes for the second.
 */
class MutableDateTimeUpgraderTest extends TestCase
{
    /**
     * @return array<string, array{\Closure(class-string<\DateTime|\DateTimeImmutable>): array<string, mixed>}>
     */
    public static function sessionsWithDates(): array
    {
        return [
            'named timezone (type 3)' => [fn(string $class) => [
                'at' => new $class('2026-11-30 10:00:00.123456', new \DateTimeZone('Europe/London')),
            ]],
            'offset timezone (type 1)' => [fn(string $class) => ['at' => new $class('2026-11-30 10:00 +01:00')]],
            'abbreviated timezone (type 2)' => [fn(string $class) => ['at' => new $class('2026-07-30 10:00 BST')]],
            'object properties, incl. private and protected' => [fn(string $class) => [
                'state' => new SerializationFixture(new $class('2026-11-30'), new $class('2026-12-01')),
            ]],
            'nested serialized string (the security token)' => [fn(string $class) => [
                '_sf2_attributes' => ['_security_main' => serialize(new SerializationFixture(new $class('2026-11-30')))],
            ]],
            'security token for another firewall' => [fn(string $class) => [
                '_sf2_attributes' => ['_security_roro' => serialize(['at' => new $class('2026-11-30')]), 'x' => 1],
            ]],
            'the same date referenced twice' => [function (string $class) {
                $date = new $class('2026-11-30');
                return ['state' => new SerializationFixture($date, $date), 'again' => [$date]];
            }],
            'a PHP reference alongside a date' => [function (string $class) {
                $values = [new $class('2026-11-30'), 'x'];
                $values[2] = &$values[1];
                return ['values' => $values];
            }],
            'multibyte strings around a date' => [fn(string $class) => [
                'note' => 'Dŵr — £5 ✓',
                '_sf2_attributes' => [
                    '_security_main' => serialize(['note' => 'Dŵr — £5 ✓', 'at' => new $class('2026-11-30')]),
                ],
            ]],
            'several session keys' => [fn(string $class) => [
                '_sf2_attributes' => ['wizard' => new SerializationFixture(new $class('2026-11-30'))],
                '_sf2_flashes' => [],
                '_sf2_meta' => ['u' => 1764583200, 'c' => 1764583200, 'l' => 0],
            ]],
        ];
    }

    /**
     * @param \Closure(class-string<\DateTime|\DateTimeImmutable>): array<string, mixed> $session
     */
    #[DataProvider('sessionsWithDates')]
    public function testDateTimesBecomeExactlyWhatPhpSerializesForImmutables(\Closure $session): void
    {
        $upgraded = MutableDateTimeUpgrader::upgradeSession(self::encode($session(\DateTime::class)));

        self::assertNotNull($upgraded);
        self::assertSame(self::encode($session(\DateTimeImmutable::class)), $upgraded['data']);
        self::assertStringNotContainsString(MutableDateTimeUpgrader::MARKER, $upgraded['data']);
    }

    public function testUpgradedDateUnserializesToTheSameMoment(): void
    {
        $date = new \DateTime('2026-11-30 10:00:00.123456', new \DateTimeZone('Europe/London'));
        $upgraded = MutableDateTimeUpgrader::upgradeSession(self::encode(['at' => $date]));
        self::assertNotNull($upgraded);

        $whole = unserialize($upgraded['serializedValues'][0]);
        self::assertIsArray($whole);
        $result = $whole[0];

        self::assertInstanceOf(\DateTimeImmutable::class, $result);
        self::assertSame($date->format('Y-m-d H:i:s.u e'), $result->format('Y-m-d H:i:s.u e'));
    }

    public function testSessionWithoutDateTimesIsUnchanged(): void
    {
        $data = self::encode([
            'scalars' => [null, true, false, 0, -42, PHP_INT_MAX, 1.5, -0.0, 1.5e300, INF, -INF, NAN, '', 'Dŵr'],
            'keys' => [7 => 'int key', '' => 'empty key'],
            'enum' => NotificationChannel::EMAIL,
            'immutable' => new \DateTimeImmutable('2026-11-30'),
            'subclass' => new Time('2026-11-30 10:00'),
            'object' => new SerializationFixture(['nested' => new \stdClass()]),
            'serialized' => serialize(['a' => 1]),
        ]);

        $upgraded = MutableDateTimeUpgrader::upgradeSession($data);

        self::assertNotNull($upgraded);
        self::assertSame($data, $upgraded['data']);
    }

    public function testStringsOtherThanTheSecurityTokenAreLeftAlone(): void
    {
        // e.g. typed into a free-text field, even if it happens to be a valid serialized \DateTime
        $text = 'Dover '.MutableDateTimeUpgrader::MARKER.'3:{';
        $data = self::encode([
            'typed' => $text,
            '_sf2_attributes' => [
                'wizard' => ['typed' => $text, 'serialized' => serialize(new \DateTime('2026-11-30'))],
                '_security_main' => serialize(['typed' => $text]),
            ],
            // Not Symfony's attribute bag, or not directly in it
            '_security_main' => serialize(new \DateTime('2026-11-30')),
            'other' => ['_security_note' => 'Plain text'],
        ]);
        $data .= '_sf2_attributes|' . serialize(['wizard' => ['_security_note' => 'Plain text']]);

        self::assertSame($data, MutableDateTimeUpgrader::upgradeSession($data)['data'] ?? null);
    }

    public function testSerializablePayloadIsCopiedAsItIs(): void
    {
        // Left for the handler's unserialize check to catch, if it held a \DateTime that mattered
        $payload = serialize(['at' => new \DateTime('2026-11-30')]);
        $data = 'k|C:7:"Example":' . strlen($payload) . ':{' . $payload . '}';

        self::assertSame($data, MutableDateTimeUpgrader::upgradeSession($data)['data'] ?? null);
    }

    public function testSerializedValuesAreTheTopLevelValuesAndSecurityTokens(): void
    {
        $token = fn(string $class) => serialize(new SerializationFixture(new $class('2026-11-30')));
        $attributes = fn(string $class) => [
            '_security_main' => $token($class),
            '_security_roro' => serialize(['a' => 1]),
            'other' => serialize(['b' => 2]),
        ];
        $upgraded = MutableDateTimeUpgrader::upgradeSession(self::encode([
            '_sf2_attributes' => $attributes(\DateTime::class),
            'meta' => [1],
        ]));

        self::assertNotNull($upgraded);
        self::assertSame([
            serialize([$attributes(\DateTimeImmutable::class), [1]]),
            $token(\DateTimeImmutable::class),
            serialize(['a' => 1]),
        ], $upgraded['serializedValues']);
    }

    public function testReferencesAcrossSessionKeysSurviveInTheWholeSessionValue(): void
    {
        // As session_encode() writes ['p' => 1, 'a' => $date, 'b' => $date]: references count across keys
        $date = serialize(new \DateTime('2026-11-30'));
        $upgraded = MutableDateTimeUpgrader::upgradeSession("p|i:1;a|{$date}b|r:2;");
        self::assertNotNull($upgraded);
        self::assertSame("p|i:1;a|" . serialize(new \DateTimeImmutable('2026-11-30')) . "b|r:2;", $upgraded['data']);

        $whole = unserialize($upgraded['serializedValues'][0]);
        self::assertIsArray($whole);
        self::assertSame(1, $whole[0]);
        self::assertInstanceOf(\DateTimeImmutable::class, $whole[1]);
        self::assertSame($whole[1], $whole[2]);
    }

    public function testEmptySessionIsEmpty(): void
    {
        self::assertSame(['data' => '', 'serializedValues' => ['a:0:{}']], MutableDateTimeUpgrader::upgradeSession(''));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedSessions(): array
    {
        $valid = self::encode(['at' => new \DateTime('2026-11-30')]);

        return [
            'truncated' => [substr($valid, 0, -5)],
            'string length too long' => [str_replace('s:4:"date"', 's:40:"date"', $valid)],
            'string length too short' => [str_replace('s:4:"date"', 's:3:"date"', $valid)],
            'too few properties' => [str_replace('DateTime":3:', 'DateTime":2:', $valid)],
            'no key' => [serialize(['at' => 1])],
            'trailing data' => [$valid.'garbage'],
            'unknown type' => ['k|x:1;'],
            'unterminated integer' => ['k|i:1'],
            'empty integer' => ['k|i:;'],
            'leading zero length' => ['k|s:01:"a";'],
            'negative length' => ['k|s:-1:"";'],
            'reference to nothing' => ['k|r:0;'],
            'security token not serialized' => [self::encode(['_sf2_attributes' => ['_security_main' => 'not serialized']])],
            'security token with trailing data' => [self::encode(['_sf2_attributes' => ['_security_main' => serialize(1).'x']])],
        ];
    }

    #[DataProvider('malformedSessions')]
    public function testMalformedSessionIsRejected(string $data): void
    {
        self::assertNull(MutableDateTimeUpgrader::upgradeSession($data));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function failuresQuotingTheSession(): array
    {
        $enumCase = 'App\\Utility\\Notification\\NotificationChannel:SECRET_VALUE';

        return [
            // unserialize() names the unknown case in its warning
            'unknown enum case' => ['k|E:' . strlen($enumCase) . ':"' . $enumCase . '";'],
            'wrong string length' => ['k|s:3:"SECRET_VALUE";'],
            'unknown type' => ['k|SECRET_VALUE'],
            'no value' => ['SECRET_VALUE'],
            'property of the wrong type' => [
                'k|O:23:"App\\Entity\\PasscodeUser":1:{s:34:"' . "\0App\\Entity\\PasscodeUser\0" . 'lastLogin";s:12:"SECRET_VALUE";}',
            ],
        ];
    }

    #[DataProvider('failuresQuotingTheSession')]
    public function testReasonForFailingNeverContainsSessionData(string $data): void
    {
        try {
            MutableDateTimeUpgrader::upgradeAndCheck($data);
            self::fail('Expected the session to be rejected');
        } catch (\UnexpectedValueException $e) {
            // Logged, and printed by the preflight check
            self::assertStringNotContainsString('SECRET', $e->getMessage());
        }
    }

    public function testReasonStillNamesAMistypedProperty(): void
    {
        $this->expectExceptionMessage("Doesn't unserialize: TypeError: Cannot assign string to property App\\Entity\\PasscodeUser::\$lastLogin of type ?DateTimeImmutable");

        MutableDateTimeUpgrader::upgradeAndCheck(self::failuresQuotingTheSession()['property of the wrong type'][0]);
    }

    /**
     * Encodes as PHP's "php" session serialize_handler does
     *
     * @param array<string, mixed> $session
     */
    private static function encode(array $session): string
    {
        $data = '';
        foreach ($session as $key => $value) {
            $data .= $key . '|' . serialize($value);
        }

        return $data;
    }
}
