<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\linkaudit\services;

use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use DateTime;
use johnhenry\linkaudit\enums\ScanMode;
use johnhenry\linkaudit\enums\UrlStatus;
use johnhenry\linkaudit\records\ChangeRecord;
use johnhenry\linkaudit\records\HistoryRecord;
use johnhenry\linkaudit\records\ReferenceRecord;
use johnhenry\linkaudit\records\ScanRecord;
use johnhenry\linkaudit\records\UrlRecord;
use yii\base\Component;
use yii\db\Expression;

/**
 * Keeps a record of how each site's broken list moves from scan to scan: which
 * addresses joined it, which left it, and how long it was at the end.
 *
 * The comparison is made against the open `new` rows rather than the previous
 * history row, so a scan that stopped early or a site that was skipped for a
 * while still compares against the last list actually recorded.
 *
 * Dates go through `DateTimeHelper` throughout: everything here is a row on its
 * way in or out of the database.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class HistoryService extends Component
{
    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Compares each site's broken list with the one recorded last time, and
     * writes down the difference.
     *
     * The first time a site is recorded, its whole list is taken as the starting
     * point rather than reported as new: nothing became broken, the plugin just
     * started keeping count.
     *
     * @param int $scanId The scan that has just finished.
     * @param int[] $siteIds The sites it covered.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function recordScan(int $scanId, array $siteIds): void
    {
        foreach ($siteIds as $siteId) {
            $this->_recordSite($scanId, (int)$siteId);
        }
    }

    /**
     * The most recent history rows for some sites, newest first, with the
     * counts of every site added together per scan.
     *
     * @param int[] $siteIds The sites to read.
     * @param int $limit How many scans to return.
     * @return array<int, array{date: \DateTime, mode: ScanMode|null, broken: int, new: int, fixed: int, dismissed: int}>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function recentScans(array $siteIds, int $limit = 8): array
    {
        if ($siteIds === []) {
            return [];
        }

        // Grouped by scan so an all-sites run reads as one line. Rows whose scan
        // has been pruned fall back to their own id, which keeps them apart, and
        // have no mode to report.
        $rows = (new Query())
            ->select([
                'scanKey' => 'COALESCE([[h.scanId]], -[[h.id]])',
                'date' => 'MAX([[h.dateCreated]])',
                'lastId' => 'MAX([[h.id]])',
                'mode' => 'MAX([[s.mode]])',
                'broken' => 'SUM([[h.broken]])',
                'new' => 'SUM([[h.new]])',
                'fixed' => 'SUM([[h.fixed]])',
                'dismissed' => 'SUM([[h.dismissed]])',
            ])
            ->from(['h' => HistoryRecord::tableName()])
            ->leftJoin(['s' => ScanRecord::tableName()], '[[s.id]] = [[h.scanId]]')
            ->where(['h.siteId' => $siteIds])
            ->groupBy([new Expression('COALESCE([[h.scanId]], -[[h.id]])')])
            ->orderBy(['date' => SORT_DESC, 'lastId' => SORT_DESC])
            ->limit($limit)
            ->all();

        $scans = [];

        foreach ($rows as $row) {
            $date = DateTimeHelper::toDateTime($row['date']);

            if ($date === false) {
                continue;
            }

            $scans[] = [
                'date' => $date,
                'mode' => $row['mode'] !== null ? ScanMode::tryFrom((string)$row['mode']) : null,
                'broken' => (int)$row['broken'],
                'new' => (int)$row['new'],
                'fixed' => (int)$row['fixed'],
                'dismissed' => (int)$row['dismissed'],
            ];
        }

        return $scans;
    }

    /**
     * The addresses most recently found fixed on some sites, newest first.
     *
     * @param int[] $siteIds The sites to read.
     * @param int $limit How many to return.
     * @return array<int, array{url: string, date: \DateTime}>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function recentlyFixed(array $siteIds, int $limit = 5): array
    {
        if ($siteIds === []) {
            return [];
        }

        $rows = (new Query())
            ->select(['url', 'date' => 'MAX([[dateCreated]])', 'lastId' => 'MAX([[id]])'])
            ->from([ChangeRecord::tableName()])
            ->where(['siteId' => $siteIds, 'kind' => ChangeRecord::KIND_FIXED])
            ->groupBy(['urlHash', 'url'])
            ->orderBy(['date' => SORT_DESC, 'lastId' => SORT_DESC])
            ->limit($limit)
            ->all();

        $fixed = [];

        foreach ($rows as $row) {
            $date = DateTimeHelper::toDateTime($row['date']);

            if ($date === false) {
                continue;
            }

            $fixed[] = ['url' => (string)$row['url'], 'date' => $date];
        }

        return $fixed;
    }

    /**
     * Where each site stands, and how far it moved, since a given moment.
     *
     * The broken count is the one recorded by the site's latest scan, whenever
     * that was, so a site with no scan in the window still reports where it was
     * left. Sites never recorded at all are left out.
     *
     * @param DateTime $since The start of the window.
     * @param int[] $siteIds The sites to read.
     * @return array<int, array{broken: int, new: int, fixed: int}> Keyed by site ID.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function siteSummariesSince(DateTime $since, array $siteIds): array
    {
        if ($siteIds === []) {
            return [];
        }

        $latestIds = (new Query())
            ->select(['id' => 'MAX([[id]])'])
            ->from([HistoryRecord::tableName()])
            ->where(['siteId' => $siteIds])
            ->groupBy(['siteId']);

        $summaries = [];

        foreach ((new Query())
            ->select(['siteId', 'broken'])
            ->from([HistoryRecord::tableName()])
            ->where(['id' => $latestIds])
            ->all() as $row) {
            $summaries[(int)$row['siteId']] = ['broken' => (int)$row['broken'], 'new' => 0, 'fixed' => 0];
        }

        foreach ((new Query())
            ->select(['siteId', 'new' => 'SUM([[new]])', 'fixed' => 'SUM([[fixed]])'])
            ->from([HistoryRecord::tableName()])
            ->where(['siteId' => array_keys($summaries)])
            ->andWhere(['>=', 'dateCreated', Db::prepareDateForDb($since)])
            ->groupBy(['siteId'])
            ->all() as $row) {
            $summaries[(int)$row['siteId']]['new'] = (int)$row['new'];
            $summaries[(int)$row['siteId']]['fixed'] = (int)$row['fixed'];
        }

        return $summaries;
    }

    /**
     * The addresses that joined a broken list since a given moment and are
     * still on it, newest first.
     *
     * An address broken on several sites is listed once. The rows a site's first
     * scan wrote are left out: they are the list as it stood when counting
     * began, not links that broke, and they are the only open rows whose scan
     * recorded nothing new for that site.
     *
     * @param DateTime $since The start of the window.
     * @param int[] $siteIds The sites to read.
     * @param int $limit How many to name.
     * @return array{total: int, urls: array<int, array{url: string, urlHash: string, siteId: int}>}
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function stillBrokenSince(DateTime $since, array $siteIds, int $limit): array
    {
        if ($siteIds === []) {
            return ['total' => 0, 'urls' => []];
        }

        $query = (new Query())
            ->from(['c' => ChangeRecord::tableName()])
            ->leftJoin(
                ['h' => HistoryRecord::tableName()],
                '[[h.siteId]] = [[c.siteId]] AND [[h.scanId]] = [[c.scanId]]',
            )
            ->where([
                'c.siteId' => $siteIds,
                'c.kind' => ChangeRecord::KIND_NEW,
                'c.isOpen' => true,
            ])
            ->andWhere(['>=', 'c.dateCreated', Db::prepareDateForDb($since)])
            // A row whose scan has been pruned can no longer be told apart, and
            // is kept rather than dropped.
            ->andWhere(['or', ['c.scanId' => null], ['>', 'h.new', 0]]);

        $total = (int)(clone $query)->select(['c.urlHash'])->distinct()->count();

        $urls = [];

        foreach ((clone $query)
            ->select([
                'urlHash' => 'c.urlHash',
                'url' => 'c.url',
                'siteId' => 'MIN([[c.siteId]])',
                'lastId' => 'MAX([[c.id]])',
            ])
            ->groupBy(['c.urlHash', 'c.url'])
            ->orderBy(['lastId' => SORT_DESC])
            ->limit($limit)
            ->all() as $row) {
            $urls[] = [
                'url' => (string)$row['url'],
                'urlHash' => (string)$row['urlHash'],
                'siteId' => (int)$row['siteId'],
            ];
        }

        return ['total' => $total, 'urls' => $urls];
    }

    /**
     * Deletes history and closed changes older than the retention window.
     *
     * Open `new` rows are kept whatever their age: they are the list the next
     * scan compares against.
     *
     * @param int $days Days to keep. Zero or less keeps everything.
     * @return int How many rows were deleted.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function prune(int $days): int
    {
        if ($days <= 0) {
            return 0;
        }

        $cutoff = Db::prepareDateForDb(DateTimeHelper::now()->modify("-$days days"));

        return Db::delete(HistoryRecord::tableName(), ['<', 'dateCreated', $cutoff])
            + Db::delete(ChangeRecord::tableName(), [
                'and',
                ['<', 'dateCreated', $cutoff],
                ['isOpen' => false],
            ]);
    }

    /**
     * Deletes every history and change row.
     *
     * @return int How many rows were deleted.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function clear(): int
    {
        return Db::delete(ChangeRecord::tableName())
            + Db::delete(HistoryRecord::tableName());
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Records one site's movement for one scan.
     *
     * @param int $scanId The scan that has just finished.
     * @param int $siteId The site to record.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _recordSite(int $scanId, int $siteId): void
    {
        $isFirst = !(new Query())
            ->from([HistoryRecord::tableName()])
            ->where(['siteId' => $siteId])
            ->exists();

        $current = $this->_brokenOnSite($siteId);

        /** @var array<string, array{id: int, url: string}> $open */
        $open = [];

        foreach ((new Query())
            ->select(['id', 'urlHash', 'url'])
            ->from([ChangeRecord::tableName()])
            ->where(['siteId' => $siteId, 'kind' => ChangeRecord::KIND_NEW, 'isOpen' => true])
            ->all() as $row) {
            $open[(string)$row['urlHash']] = ['id' => (int)$row['id'], 'url' => (string)$row['url']];
        }

        $joined = array_diff_key($current, $open);
        $left = array_diff_key($open, $current);

        $rows = [];

        foreach ($joined as $hash => $url) {
            $rows[] = [$siteId, $scanId, $hash, $url, ChangeRecord::KIND_NEW, true];
        }

        $dismissedHashes = $left === [] ? [] : array_flip((new Query())
            ->select(['urlHash'])
            ->from([UrlRecord::tableName()])
            ->where(['urlHash' => array_keys($left), 'status' => UrlStatus::Ignored->value])
            ->column());

        $fixed = 0;
        $dismissed = 0;

        foreach ($left as $hash => $change) {
            $kind = isset($dismissedHashes[$hash]) ? ChangeRecord::KIND_DISMISSED : ChangeRecord::KIND_FIXED;
            $rows[] = [$siteId, $scanId, $hash, $change['url'], $kind, false];

            if ($kind === ChangeRecord::KIND_FIXED) {
                $fixed++;
            } else {
                $dismissed++;
            }
        }

        if ($left !== []) {
            Db::update(
                ChangeRecord::tableName(),
                ['isOpen' => false],
                ['id' => array_column($left, 'id')],
            );
        }

        if ($rows !== []) {
            Db::batchInsert(
                ChangeRecord::tableName(),
                ['siteId', 'scanId', 'urlHash', 'url', 'kind', 'isOpen'],
                $rows,
            );
        }

        Db::insert(HistoryRecord::tableName(), [
            'siteId' => $siteId,
            'scanId' => $scanId,
            'broken' => count($current),
            'new' => $isFirst ? 0 : count($joined),
            'fixed' => $fixed,
            'dismissed' => $dismissed,
        ]);
    }

    /**
     * The broken addresses a site's content links to, keyed by hash.
     *
     * @param int $siteId The site to read.
     * @return array<string, string> URLs keyed by their hash.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _brokenOnSite(int $siteId): array
    {
        $referenced = (new Query())
            ->select(['urlId'])
            ->from([ReferenceRecord::tableName()])
            ->where(['siteId' => $siteId]);

        /** @var array<string, string> $map */
        $map = (new Query())
            ->select(['url', 'urlHash'])
            ->from([UrlRecord::tableName()])
            ->where(['status' => UrlStatus::Broken->value, 'id' => $referenced])
            ->indexBy('urlHash')
            ->column();

        return $map;
    }
}
