<?php

use SilverStripe\Control\Director;
use SilverStripe\Core\Convert;
use SilverStripe\Dev\BuildTask;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\Queries\SQLDelete;
use SilverStripe\ORM\Queries\SQLSelect;
use SilverStripe\ORM\Queries\SQLUpdate;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/*
 * Version-specific entry point for SearchLogMergeTask, declared in this file rather than in a
 * file of its own because this module has no Composer autoload section: its classes are found
 * through Silverstripe's class manifest, which only sees top-level declarations, so a trait
 * declared inside an `if` would never be autoloaded. Declared here, it exists by the time PHP
 * reaches the class declaration below (a class that uses a trait is declared at runtime, in file
 * order).
 *
 * Why a trait at all: BuildTask changed shape between Silverstripe 5 and 6 in ways one class body
 * cannot satisfy - SS5 has an abstract run($request) and untyped $title/$description, SS6 an
 * abstract execute(InputInterface, PolyOutput): int, a typed $title and a static $description.
 * Two task classes guarded by major do not work either: TaskRunner reflects every BuildTask
 * descendant in the manifest, and one that was never declared breaks the whole task list.
 * PolyOutput exists only on Silverstripe 6, so its presence is the version switch. The `use`
 * imports above are inert on SS5: an import never autoloads.
 */
if (class_exists(PolyOutput::class)) {
    /**
     * Silverstripe 6: `sake tasks:SearchLogMergeTask [--dry-run] [--chunk-size=N]`.
     */
    trait SearchLogMergeTaskEntryPoint
    {
        public static function getDescription(): string
        {
            return _t(static::class . '.description', SearchLogMergeTask::DESCRIPTION);
        }

        public function getOptions(): array
        {
            return [
                new InputOption('dry-run', null, InputOption::VALUE_NONE, 'Only report what would change'),
                new InputOption('chunk-size', null, InputOption::VALUE_REQUIRED, 'Rows read per batch', SearchLogMergeTask::DEFAULT_CHUNK_SIZE),
            ];
        }

        protected function execute(InputInterface $input, PolyOutput $output): int
        {
            $this->merge(
                (bool) $input->getOption('dry-run'),
                (int) $input->getOption('chunk-size'),
                function (string $line) use ($output): void {
                    $output->writeln($line);
                }
            );

            return Command::SUCCESS;
        }
    }
} else {
    /**
     * Silverstripe 5: `sake dev/tasks/SearchLogMergeTask [dry-run=1] [chunk-size=N]`.
     */
    trait SearchLogMergeTaskEntryPoint
    {
        /**
         * @return string
         */
        public function getDescription()
        {
            return SearchLogMergeTask::DESCRIPTION;
        }

        /**
         * @param \SilverStripe\Control\HTTPRequest $request
         * @return void
         */
        public function run($request)
        {
            $cli = Director::is_cli();
            $this->merge(
                (bool) $request->getVar('dry-run'),
                (int) ($request->getVar('chunk-size') ?: SearchLogMergeTask::DEFAULT_CHUNK_SIZE),
                function (string $line) use ($cli): void {
                    echo $cli ? $line . PHP_EOL : '<p>' . Convert::raw2xml($line) . "</p>\n";
                }
            );
        }
    }
}

/**
 * One-off upgrade task for 3.5 (#11): fills in SearchLog.QueryHash on rows logged before 3.5,
 * and merges the rows that turn out to be one search term - rows created by concurrent first
 * searches for the same term, and rows from before 3.0 that differ only in (non-ASCII) case. A
 * merged row keeps the sum of the counts, the earliest Created and the latest LastEdited, and its
 * monthly counts (SearchLogMonth) move to the surviving row, summed where both have a month.
 *
 * Idempotent: it only reads rows whose QueryHash is still NULL, and every row it handles either
 * gets its hash or is merged away, so a second run finds nothing to do. It works through the
 * table in ID order, a chunk at a time, so it runs on tables of any size in bounded memory, and
 * can be stopped and run again. Rows that look like noise are kept: removing them is what
 * LogPurgeTask is for.
 */
class SearchLogMergeTask extends BuildTask
{
    use SearchLogMergeTaskEntryPoint;

    const DESCRIPTION = 'Upgrade to 404logger 3.5: fills in QueryHash on existing search log rows and merges rows that are one search term (concurrent first searches, case variants). Safe to run more than once.';

    const DEFAULT_CHUNK_SIZE = 1000;

    /**
     * Silverstripe 5 URL segment (dev/tasks/SearchLogMergeTask); inert on Silverstripe 6.
     */
    private static $segment = 'SearchLogMergeTask';

    /**
     * Silverstripe 6 command name (sake tasks:SearchLogMergeTask). A new static on SS5, a
     * compatible redeclaration of PolyCommand::$commandName on SS6.
     */
    protected static string $commandName = 'SearchLogMergeTask';

    public function __construct()
    {
        parent::__construct();
        # Assigned rather than declared: BuildTask::$title is untyped on SS5 and `string` on SS6.
        $this->title = 'Search log: fill in QueryHash and merge duplicate rows';
    }

    /**
     * Version-neutral body of the task.
     *
     * @param bool $dryRun Only count what would change
     * @param int $chunkSize Rows read per batch
     * @param callable $writeln function (string $line): void
     * @return array{scanned: int, hashed: int, merged: int}
     */
    public function merge(bool $dryRun, int $chunkSize, callable $writeln): array
    {
        $chunkSize = $chunkSize > 0 ? $chunkSize : self::DEFAULT_CHUNK_SIZE;
        $table = DataObject::getSchema()->tableName(SearchLog::class);
        $stats = ['scanned' => 0, 'hashed' => 0, 'merged' => 0];
        # Dry run only: hash => true for every row that WOULD have been given that hash in this
        # run, standing in for the writes a real run makes, so later duplicates count as merges.
        $wouldHash = [];
        $lastId = 0;

        if ($dryRun) {
            $writeln('DRY RUN - nothing is written.');
        }

        do {
            # Keyset paging on ID: stable while rows are updated and deleted behind the cursor,
            # and no OFFSET scan on a large table.
            $rows = SQLSelect::create(
                ['"ID"', '"Query"', '"Count"', '"Created"', '"LastEdited"'],
                "\"$table\"",
                ['"QueryHash" IS NULL', '"ID" > ?' => $lastId],
                ['"ID"' => 'ASC'],
                [],
                [],
                $chunkSize
            )->execute();

            $batch = [];
            foreach ($rows as $row) {
                $batch[] = $row;
            }
            if (!$batch) {
                break;
            }

            # One transaction per chunk: far fewer commits than one per row, and a chunk is
            # applied entirely or not at all if the run is interrupted.
            $apply = function () use ($batch, $table, $dryRun, &$wouldHash, &$stats) {
                foreach ($batch as $row) {
                    $stats['scanned']++;
                    $this->mergeRow($row, $table, $dryRun, $wouldHash, $stats);
                }
            };
            if ($dryRun || !DB::get_conn()->supportsTransactions()) {
                $apply();
            } else {
                DB::get_conn()->withTransaction($apply);
            }

            $lastId = (int) end($batch)['ID'];
            $writeln(sprintf(
                'Up to ID %d: %d rows read, %d given a hash, %d merged into another row',
                $lastId,
                $stats['scanned'],
                $stats['hashed'],
                $stats['merged']
            ));
        } while (count($batch) === $chunkSize);

        $writeln(sprintf(
            '%s %d rows: %d %s a hash, %d %s merged into a row for the same search term.',
            $dryRun ? 'Would process' : 'Processed',
            $stats['scanned'],
            $stats['hashed'],
            $dryRun ? 'would get' : 'got',
            $stats['merged'],
            $dryRun ? 'would be' : 'were'
        ));

        return $stats;
    }

    /**
     * Give one unhashed row its hash (and the lower-cased query logHit() stores), or merge it
     * into the row that already has that hash. Written with SQL rather than
     * DataObject::write(), which would set LastEdited to now and so destroy the "last searched"
     * date this task is meant to keep.
     *
     * @param array $row
     * @param string $table
     * @param bool $dryRun
     * @param array $wouldHash
     * @param array $stats
     */
    protected function mergeRow(array $row, string $table, bool $dryRun, array &$wouldHash, array &$stats): void
    {
        # Same normalisation as SearchLog::logHit(), so the hash is the one a new search finds.
        $query = mb_strtolower(trim((string) $row['Query']));
        $size = (int) SearchLog::singleton()->dbObject('Query')->getSize();
        if ($size > 0) {
            $query = mb_substr($query, 0, $size);
        }
        $hash = SearchLog::queryHash($query);

        $target = SQLSelect::create(
            ['"ID"', '"Created"', '"LastEdited"'],
            "\"$table\"",
            ['"QueryHash"' => $hash]
        )->execute()->record();

        if ($dryRun) {
            if ($target || isset($wouldHash[$hash])) {
                $stats['merged']++;
            } else {
                $wouldHash[$hash] = true;
                $stats['hashed']++;
            }
            return;
        }

        if ($target) {
            SQLUpdate::create(
                "\"$table\"",
                [
                    '"Count"' => ['"Count" + ?' => [(int) $row['Count']]],
                    '"Created"' => $this->earliest($target['Created'], $row['Created']),
                    '"LastEdited"' => $this->latest($target['LastEdited'], $row['LastEdited']),
                ],
                ['"ID"' => (int) $target['ID']]
            )->execute();
            $this->moveMonths((int) $row['ID'], (int) $target['ID']);
            SQLDelete::create("\"$table\"", ['"ID"' => (int) $row['ID']])->execute();
            $stats['merged']++;
            return;
        }

        SQLUpdate::create(
            "\"$table\"",
            [
                '"Query"' => $query,
                '"QueryHash"' => $hash,
            ],
            ['"ID"' => (int) $row['ID']]
        )->execute();
        $stats['hashed']++;
    }

    /**
     * Move the monthly counts of a merged row to the row it was merged into. SearchLogMonth is
     * UNIQUE on (LogID, YearMonth), so a month both rows have is added to the target's month row
     * and the merged row's is deleted; any other month row is re-pointed.
     *
     * @param int $fromId The row merged away
     * @param int $toId The surviving row
     */
    protected function moveMonths(int $fromId, int $toId): void
    {
        $monthTable = DataObject::getSchema()->tableName(SearchLogMonth::class);
        $months = SQLSelect::create(
            ['"ID"', '"YearMonth"', '"Count"'],
            "\"$monthTable\"",
            ['"LogID"' => $fromId]
        )->execute();

        foreach ($months as $month) {
            $existing = SQLSelect::create(
                ['"ID"'],
                "\"$monthTable\"",
                ['"LogID"' => $toId, '"YearMonth"' => (int) $month['YearMonth']]
            )->execute()->record();

            if ($existing) {
                SQLUpdate::create(
                    "\"$monthTable\"",
                    ['"Count"' => ['"Count" + ?' => [(int) $month['Count']]]],
                    ['"ID"' => (int) $existing['ID']]
                )->execute();
                SQLDelete::create("\"$monthTable\"", ['"ID"' => (int) $month['ID']])->execute();
            } else {
                SQLUpdate::create(
                    "\"$monthTable\"",
                    ['"LogID"' => $toId],
                    ['"ID"' => (int) $month['ID']]
                )->execute();
            }
        }
    }

    /**
     * The earlier of two DB datetimes ('Y-m-d H:i:s' sorts as a string); null-safe.
     */
    protected function earliest(?string $a, ?string $b): ?string
    {
        if ($a === null || $a === '') {
            return $b;
        }
        if ($b === null || $b === '') {
            return $a;
        }
        return strcmp($a, $b) <= 0 ? $a : $b;
    }

    /**
     * The later of two DB datetimes; null-safe.
     */
    protected function latest(?string $a, ?string $b): ?string
    {
        if ($a === null || $a === '') {
            return $b;
        }
        if ($b === null || $b === '') {
            return $a;
        }
        return strcmp($a, $b) >= 0 ? $a : $b;
    }
}
