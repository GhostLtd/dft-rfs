<?php

namespace App\Session;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * After rolling back to a release before StaleDateTimeSessionHandler: deletes the sessions holding its tag, which the
 * previous release can't read. Run it in maintenance mode: see the rollback steps in
 * docs/features/2026-12-immutable-dates.md.
 *
 * Each session is deleted under the same lock as the app's PdoSessionHandler (LOCK_ADVISORY: MySQL's GET_LOCK on the
 * session id), so a request that has the session open finishes writing it first, and is then deleted with it. A plain
 * DELETE could run between such a request's read and its write, which would then put the session back.
 *
 * The previous release doesn't have this command: run it from a checkout of this one, through the Cloud SQL proxy.
 * Temporary: remove with StaleDateTimeSessionHandler.
 */
#[AsCommand(
    name: 'app:sessions:rollback-cleanup',
    description: 'After rolling back past the move to immutable dates: deletes the sessions the previous release can\'t read',
)]
class RollbackCleanupCommand extends Command
{
    private const int MAX_PASSES = 5;

    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addOption('lock-timeout', null, InputOption::VALUE_REQUIRED,
            'Seconds to wait for each session\'s lock (the app\'s own wait is 50)', '50');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $io->error('This needs MySQL: it takes the same GET_LOCK as the app\'s session handler');
            return Command::FAILURE;
        }

        $lockTimeout = (int) $input->getOption('lock-timeout');
        // SQL can't tell the tag as a session key from the same text inside a value: a session whose typed text holds
        // it is deleted too, logging that user out. Anywhere, not just at the end: after the rollback, the previous
        // release can still add to a session whose login it can't read (e.g. a flash message), after the tag.
        $tagged = 'LOCATE(?, sess_data) > 0';
        $findTagged = fn(): array => $this->connection->fetchFirstColumn(
            "SELECT sess_id FROM sessions WHERE {$tagged}", [StaleDateTimeSessionHandler::CURRENT_TAG]);

        $deleted = $gone = $locked = 0;
        // Passes until one finds nothing tagged. A session can vanish while this waits for its lock: a request that has
        // it open may regenerate its id (e.g. logging in). PHP deletes the old row and releases its lock straight away,
        // but only saves the session under its new id when the request ends, so no search can find it before then.
        for ($pass = 1, $ids = $findTagged(); $ids !== [] && $pass <= self::MAX_PASSES; $pass++, $ids = $findTagged()) {
            foreach ($ids as $id) {
                // As PdoSessionHandler names its lock
                $lockName = substr($id, 0, 64);
                if ((int) $this->connection->fetchOne('SELECT GET_LOCK(?, ?)', [$lockName, $lockTimeout]) !== 1) {
                    $locked++;
                    continue;
                }

                try {
                    // Checked again under the lock: a request may have changed it since
                    $rows = $this->connection->executeStatement(
                        "DELETE FROM sessions WHERE sess_id = ? AND {$tagged}", [$id, StaleDateTimeSessionHandler::CURRENT_TAG]);
                    $rows > 0 ? $deleted++ : $gone++;
                } finally {
                    $this->connection->executeStatement('DO RELEASE_LOCK(?)', [$lockName]);
                }
            }
        }

        $io->table(['Sessions holding the tag', 'Count'], [
            ['Deleted', $deleted],
            ['Vanished before their turn (maybe moved to a new ID)', $gone],
            ['Skipped while a request held them', $locked],
            ['Still left after ' . self::MAX_PASSES . ' passes', count($ids)],
        ]);

        if ($ids !== []) {
            $io->warning('Sessions holding the tag are left (e.g. still in use by a request): run this again once requests have drained');
            return Command::FAILURE;
        }

        if ($gone > 0) {
            $io->warning('A request may yet save a vanished session under a new ID when it ends: run this again once requests have drained');
            return Command::FAILURE;
        }

        // Only true of now: a request still running on the newer release could yet write one (see the rollback steps)
        $io->success('No session holding the tag is left');
        return Command::SUCCESS;
    }
}
