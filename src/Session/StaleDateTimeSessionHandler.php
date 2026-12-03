<?php

namespace App\Session;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

/**
 * Upgrades sessions written before the move to immutable dates (DBAL 4.6, December 2026), discarding any it can't.
 *
 * Those sessions hold serialized entities (the security token's user and its survey, and form wizard state) whose
 * date properties were \DateTime. They are now typed \DateTimeImmutable, so unserializing them as they are throws a
 * TypeError: a 500 on every request until the session expires.
 *
 * Sessions written by this code are tagged, and the tag is stripped again on read, so they are passed through as they
 * are. The tag goes at the end: PHP numbers references (r:/R:) across the whole session, so anything in front of a
 * value would shift them, breaking sessions read without this handler. An untagged session was written by the old
 * code: MutableDateTimeUpgrader rewrites its \DateTimes (including those in the nested, serialized security token),
 * and the result is checked by unserializing it. If that fails for
 * any reason, the session is discarded instead (the user is logged out once, and any unfinished wizard step is lost).
 * Either way the stored session is replaced at the end of the request, tagged, so this happens once per session.
 *
 * Temporary: remove once a release has gone out after the one that introduced it (sessions expire after an hour idle).
 * Sessions still carrying the tag then just decode it as an unused "_immutable_dates" key.
 *
 * Rolling back to a release before this one breaks the other way: the previous code can't unserialize the immutable
 * dates in sessions written by this one. RollbackCleanupCommand deletes them: see the rollback steps in
 * docs/features/2026-12-immutable-dates.md.
 */
#[AsDecorator(decorates: PdoSessionHandler::class)]
class StaleDateTimeSessionHandler implements \SessionHandlerInterface, \SessionUpdateTimestampHandlerInterface
{
    // A key/value pair in PHP's "php" session serialization format, so it decodes harmlessly without this handler
    public const string CURRENT_TAG = '_immutable_dates|b:1;';

    // A session whose stored data differs from what read() returned, so must be written back even if unchanged
    private ?string $replaceId = null;

    public function __construct(
        #[AutowireDecorated]
        private readonly \SessionHandlerInterface&\SessionUpdateTimestampHandlerInterface $inner,
        private readonly LoggerInterface $logger,
    ) {}

    #[\Override]
    public function read(#[\SensitiveParameter] string $id): string|false
    {
        $this->replaceId = null;
        $data = $this->inner->read($id);

        if (!is_string($data) || $data === '') {
            return $data;
        }

        if (str_ends_with($data, self::CURRENT_TAG)) {
            return substr($data, 0, -strlen(self::CURRENT_TAG));
        }

        $this->replaceId = $id;

        try {
            $upgraded = MutableDateTimeUpgrader::upgradeAndCheck($data);
        } catch (\UnexpectedValueException $e) {
            $this->logger->warning('Discarded a session written before the move to immutable dates, as it could not be upgraded', [
                'reason' => $e->getMessage(),
            ]);
            return '';
        }

        if ($upgraded !== $data) {
            $this->logger->info('Upgraded a session written before the move to immutable dates');
        }

        return $upgraded;
    }

    #[\Override]
    public function write(#[\SensitiveParameter] string $id, string $data): bool
    {
        return $this->inner->write($id, self::tag($data));
    }

    #[\Override]
    public function updateTimestamp(#[\SensitiveParameter] string $id, string $data): bool
    {
        // With lazy writes, PHP only touches the timestamp when the data is unchanged from what read() returned. For an
        // upgraded or discarded session that would keep the old row (and any personal data in it) alive: write
        // instead, which replaces it, or destroys it if the session is empty.
        if ($id === $this->replaceId) {
            return $this->write($id, $data);
        }

        return $this->inner->updateTimestamp($id, self::tag($data));
    }

    #[\Override]
    public function open(string $path, string $name): bool
    {
        return $this->inner->open($path, $name);
    }

    #[\Override]
    public function close(): bool
    {
        return $this->inner->close();
    }

    #[\Override]
    public function destroy(#[\SensitiveParameter] string $id): bool
    {
        return $this->inner->destroy($id);
    }

    #[\Override]
    public function gc(int $max_lifetime): int|false
    {
        return $this->inner->gc($max_lifetime);
    }

    #[\Override]
    public function validateId(#[\SensitiveParameter] string $id): bool
    {
        return $this->inner->validateId($id);
    }

    // Empty data is left empty: the PDO handler destroys the session for it, rather than storing just the tag
    private static function tag(string $data): string
    {
        return $data === '' ? '' : $data.self::CURRENT_TAG;
    }
}
