<?php

namespace App\Session;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Read-only: runs every stored session written before the move to immutable dates through the upgrade that
 * StaleDateTimeSessionHandler will apply, and reports how many would be upgraded or discarded, and why. It never
 * writes, and never prints session data. Run with this release's code against a database the previous release is
 * still using (e.g. through the Cloud SQL proxy), before deploying.
 *
 * Temporary: remove with StaleDateTimeSessionHandler.
 */
#[AsCommand(
    name: 'app:sessions:check-immutable-dates-upgrade',
    description: 'Read-only: checks which stored sessions the move to immutable dates would upgrade or discard',
)]
class CheckSessionUpgradeCommand extends Command
{
    private const int PAGE_SIZE = 200;

    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addOption('include-expired', null, InputOption::VALUE_NONE,
            'Check expired sessions too (never read again, but more data to test the upgrade on)');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $includeExpired = (bool) $input->getOption('include-expired');
        $counts = [
            'Expired (skipped)' => 0,
            'Written by this release (tagged): read as they are' => 0,
            'Old, holding no \DateTime: read unchanged' => 0,
            'Old, holding \DateTime: upgraded' => 0,
            'Old: would be DISCARDED (user logged out)' => 0,
        ];
        $reasons = [];
        // Expired sessions are left in the table, so are skipped in SQL without fetching them
        $minLifetime = $includeExpired ? 0 : time();
        if (!$includeExpired) {
            $counts['Expired (skipped)'] = (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM sessions WHERE sess_lifetime < ?', [$minLifetime]);
        }
        $lastId = '';

        do {
            // Ids only, paged, and then each payload on its own: sessions can be large, so memory is bounded by the
            // largest one rather than by a page of them
            $ids = $this->connection->fetchFirstColumn(
                'SELECT sess_id FROM sessions WHERE sess_id > ? AND sess_lifetime >= ? ORDER BY sess_id LIMIT ' . self::PAGE_SIZE,
                [$lastId, $minLifetime],
            );

            foreach ($ids as $id) {
                $lastId = $id;
                $data = $this->connection->fetchOne('SELECT sess_data FROM sessions WHERE sess_id = ?', [$id]);
                if ($data === false) {
                    continue; // gone since the page was read
                }
                $data = is_resource($data) ? (string) stream_get_contents($data) : (string) $data;

                if (str_ends_with($data, StaleDateTimeSessionHandler::CURRENT_TAG)) {
                    $counts['Written by this release (tagged): read as they are']++;
                    continue;
                }

                try {
                    $upgraded = MutableDateTimeUpgrader::upgradeAndCheck($data);
                } catch (\UnexpectedValueException $e) {
                    $counts['Old: would be DISCARDED (user logged out)']++;
                    // Offsets and lengths differ per session: group by what went wrong
                    $reason = preg_replace('/\d+/', 'N', $e->getMessage()) ?? $e->getMessage();
                    $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
                    continue;
                }

                $counts[$upgraded === $data ? 'Old, holding no \DateTime: read unchanged' : 'Old, holding \DateTime: upgraded']++;
            }
        } while (count($ids) === self::PAGE_SIZE);

        $io->table(['Sessions', 'Count'], array_map(null, array_keys($counts), array_values($counts)));

        if ($reasons === []) {
            $io->success('No session would be discarded');
            return Command::SUCCESS;
        }

        arsort($reasons);
        $io->table(['Why sessions would be discarded', 'Count'], array_map(null, array_keys($reasons), array_values($reasons)));
        $io->warning('Some sessions would be discarded');

        return Command::FAILURE;
    }
}
