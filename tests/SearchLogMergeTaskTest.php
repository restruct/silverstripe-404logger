<?php

namespace Restruct\FourOhFourLogger\Tests;

use SearchLog;
use SearchLogMergeTask;
use SilverStripe\Dev\BuildTask;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\Queries\SQLInsert;
use SilverStripe\ORM\Queries\SQLSelect;

/**
 * SearchLogMergeTask (#11): gives rows logged before 3.5 their QueryHash and merges the rows that
 * are one search term (concurrent first searches, and case variants stored before 3.0).
 */
class SearchLogMergeTaskTest extends SapphireTest
{
    protected $usesDatabase = true;

    private function runTask(bool $dryRun = false, int $chunkSize = 1000): array
    {
        $lines = [];
        $stats = SearchLogMergeTask::create()->merge($dryRun, $chunkSize, function (string $line) use (&$lines) {
            $lines[] = $line;
        });
        $this->assertNotEmpty($lines, 'the task reports what it did');

        return $stats;
    }

    /**
     * Raw rows, so the ORM does not touch Created/LastEdited.
     */
    private function rows(): array
    {
        $rows = [];
        $query = SQLSelect::create(
            ['"ID"', '"Query"', '"Count"', '"Created"', '"LastEdited"', '"QueryHash"'],
            '"SearchLog"',
            [],
            ['"ID"' => 'ASC']
        )->execute();
        foreach ($query as $row) {
            $rows[] = $row;
        }

        return $rows;
    }

    private static function insertMonth(int $logId, int $yearMonth, int $count): void
    {
        $table = DataObject::getSchema()->tableName(\SearchLogMonth::class);
        SQLInsert::create("\"$table\"", [
            '"ClassName"' => \SearchLogMonth::class,
            '"Created"' => '2020-01-01 00:00:00',
            '"LastEdited"' => '2020-01-01 00:00:00',
            '"LogID"' => $logId,
            '"YearMonth"' => $yearMonth,
            '"Count"' => $count,
        ])->execute();
    }

    /**
     * @return array<int, array<int, int>> LogID => [YearMonth => Count]
     */
    private function months(): array
    {
        $months = [];
        $query = SQLSelect::create(['"LogID"', '"YearMonth"', '"Count"'], '"SearchLogMonth"', [], ['"LogID"' => 'ASC', '"YearMonth"' => 'ASC'])->execute();
        foreach ($query as $row) {
            $months[(int) $row['LogID']][(int) $row['YearMonth']] = (int) $row['Count'];
        }

        return $months;
    }

    public function testTaskLoadsOnThisMajor()
    {
        $task = SearchLogMergeTask::create();
        $this->assertInstanceOf(BuildTask::class, $task);
        $this->assertNotEmpty($task->getTitle());
    }

    /**
     * The #11 case: duplicate rows for one term become one, with the summed count, the earliest
     * Created and the latest LastEdited.
     */
    public function testDuplicatesAreMergedKeepingCountAndDates()
    {
        SearchLogHashTest::insertLegacyRow('opening hours', 3, '2019-01-01 10:00:00', '2021-03-03 10:00:00');
        SearchLogHashTest::insertLegacyRow('opening hours', 2, '2018-06-01 10:00:00', '2024-02-02 10:00:00');

        $stats = $this->runTask();

        $this->assertSame(['scanned' => 2, 'hashed' => 1, 'merged' => 1], $stats);
        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame('opening hours', $rows[0]['Query']);
        $this->assertSame(5, (int) $rows[0]['Count']);
        $this->assertSame('2018-06-01 10:00:00', $rows[0]['Created']);
        $this->assertSame('2024-02-02 10:00:00', $rows[0]['LastEdited']);
        $this->assertSame(SearchLog::queryHash('opening hours'), $rows[0]['QueryHash']);
    }

    /**
     * Rows from before 3.0 that differ only in (non-ASCII) case are one term now; the survivor
     * holds the lower-cased query, as logHit() stores it.
     */
    public function testCaseVariantsAreMergedAndLowerCased()
    {
        SearchLogHashTest::insertLegacyRow('ÉCOLE', 1);
        SearchLogHashTest::insertLegacyRow('école', 2);

        $this->runTask();

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame('école', $rows[0]['Query']);
        $this->assertSame(3, (int) $rows[0]['Count']);
    }

    /**
     * Monthly counts move to the surviving row; a month both rows have is summed into one row
     * (SearchLogMonth is UNIQUE on LogID + YearMonth).
     */
    public function testMonthCountsAreMovedAndSummed()
    {
        $keep = SearchLogHashTest::insertLegacyRow('term', 3);
        $dup = SearchLogHashTest::insertLegacyRow('term', 4);
        static::insertMonth($keep, 202610, 1);
        static::insertMonth($keep, 202611, 2);
        static::insertMonth($dup, 202611, 3);
        static::insertMonth($dup, 202612, 1);

        $this->runTask();

        $this->assertSame([$keep => [202610 => 1, 202611 => 5, 202612 => 1]], $this->months());
    }

    public function testDifferentTermsStaySeparate()
    {
        SearchLogHashTest::insertLegacyRow('one', 1);
        SearchLogHashTest::insertLegacyRow('two', 1);

        $stats = $this->runTask();

        $this->assertSame(['scanned' => 2, 'hashed' => 2, 'merged' => 0], $stats);
        $this->assertCount(2, $this->rows());
    }

    public function testUnhashedRowIsMergedIntoAlreadyHashedRow()
    {
        SearchLog::logHit('fresh term');
        SearchLogHashTest::insertLegacyRow('fresh term', 4);

        $stats = $this->runTask();

        $this->assertSame(['scanned' => 1, 'hashed' => 0, 'merged' => 1], $stats);
        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame(5, (int) $rows[0]['Count']);
    }

    public function testDryRunCountsButChangesNothing()
    {
        $id = SearchLogHashTest::insertLegacyRow('term', 3);
        $dup = SearchLogHashTest::insertLegacyRow('term', 2);
        SearchLogHashTest::insertLegacyRow('other', 1);
        static::insertMonth($id, 202611, 1);
        static::insertMonth($dup, 202611, 1);
        $before = $this->rows();
        $monthsBefore = $this->months();

        $stats = $this->runTask(true);

        $this->assertSame(['scanned' => 3, 'hashed' => 2, 'merged' => 1], $stats);
        $this->assertSame($before, $this->rows());
        $this->assertSame($monthsBefore, $this->months());
    }

    public function testSecondRunFindsNothingToDo()
    {
        SearchLogHashTest::insertLegacyRow('term', 3);
        SearchLogHashTest::insertLegacyRow('term', 2);

        $this->runTask();
        $after = $this->rows();
        $stats = $this->runTask();

        $this->assertSame(['scanned' => 0, 'hashed' => 0, 'merged' => 0], $stats);
        $this->assertSame($after, $this->rows());
    }

    /**
     * Chunks smaller than the table give the same result as one pass, including duplicates
     * whose rows land in different chunks.
     */
    public function testSmallChunksGiveTheSameResult()
    {
        foreach (['a1', 'b1', 'c1'] as $term) {
            SearchLogHashTest::insertLegacyRow($term, 1);
        }
        foreach (['a1', 'b1', 'c1'] as $term) {
            SearchLogHashTest::insertLegacyRow($term, 2);
        }

        $stats = $this->runTask(false, 2);

        $this->assertSame(['scanned' => 6, 'hashed' => 3, 'merged' => 3], $stats);
        $rows = $this->rows();
        $this->assertSame(['a1', 'b1', 'c1'], array_column($rows, 'Query'));
        $this->assertSame([3, 3, 3], array_map('intval', array_column($rows, 'Count')));
    }

    /**
     * After the task, logHit() counts on the merged row through the index.
     */
    public function testLogHitUsesTheMergedRow()
    {
        SearchLogHashTest::insertLegacyRow('term', 3);
        SearchLogHashTest::insertLegacyRow('TERM', 2);
        $this->runTask();

        SearchLog::logHit('Term');

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame(6, (int) $rows[0]['Count']);
    }
}
