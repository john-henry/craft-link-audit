<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\linkaudit\services;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Category;
use craft\elements\Entry;
use craft\helpers\ArrayHelper;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Queue as QueueHelper;
use DateTimeInterface;
use Exception;
use johnhenry\linkaudit\enums\ScanMode;
use johnhenry\linkaudit\enums\ScanStatus;
use johnhenry\linkaudit\enums\UrlStatus;
use johnhenry\linkaudit\exceptions\ScanInProgressException;
use johnhenry\linkaudit\helpers\QueueJobs;
use johnhenry\linkaudit\jobs\CheckUrls;
use johnhenry\linkaudit\jobs\CrawlPages;
use johnhenry\linkaudit\jobs\ExtractLinks;
use johnhenry\linkaudit\LinkAudit;
use johnhenry\linkaudit\models\ExtractedLink;
use johnhenry\linkaudit\models\SettingsModel;
use johnhenry\linkaudit\models\Verdict;
use johnhenry\linkaudit\records\HostRecord;
use johnhenry\linkaudit\records\ReferenceRecord;
use johnhenry\linkaudit\records\ScanRecord;
use johnhenry\linkaudit\records\UrlRecord;
use Throwable;
use yii\base\Component;
use yii\base\InvalidConfigException;
use yii\db\Expression;

/**
 * Runs a scan from end to end: which elements get read, what the counters say
 * while it is going, and what gets tidied away when it stops.
 *
 * The jobs are deliberately thin. Everything a scan actually does lives here, so
 * the console commands, the queue and the on-save hook all go through the same
 * code rather than three near-copies of it.
 *
 * A scan is three phases, chained rather than nested: extract the links out of
 * the content, ask the unique URLs whether they still work, then recount and
 * tidy. Each phase pushes the next when it finishes, which keeps every step
 * inside its own time to run instead of one job trying to hold the lot.
 *
 * Dates go through `DateTimeHelper` rather than Carbon, for the same reason
 * {@see UrlStore} does: nothing in here is date arithmetic for its own sake, it
 * is all a column on its way in or out of the database.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class ScanService extends Component
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var int How long a run may go untouched before another may be started
     * over the top of it. Every phase writes to the scan row as it works, so a
     * row that has gone quiet for this long belongs to a worker that died, and
     * one of those should not lock the plugin out for good.
     */
    public const ABANDONED_AFTER_MINUTES = 60;

    /**
     * @var int How many orphaned URL rows are deleted at a time.
     *
     * A site that has just had a section emptied can orphan tens of thousands of
     * rows at once, and one delete over the lot of them holds a lock on the URL
     * table for as long as it takes. Bounded like this it is a series of short
     * writes that a scan running alongside can get in between.
     */
    private const _ORPHAN_BATCH_SIZE = 500;

    /**
     * @var int How long a URL row nothing points at is left alone before it
     * counts as an orphan, so a row waiting on its reference rows is not deleted
     * out from under the insert that is about to point at it.
     */
    private const _ORPHAN_GRACE_MINUTES = 60;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Calls off the run that is going, if one is.
     *
     * The queued jobs go first. A run marked cancelled whose jobs are still in
     * the queue is not cancelled at all: the next worker picks up where it left
     * off and carries on writing to a row that says it stopped. The same sweep
     * the uninstall uses, so there is one answer to "which of these jobs are
     * ours".
     *
     * Everything already checked keeps its verdict. A verdict belongs to the URL
     * row and not to the run that happened to find it: the address was asked and
     * it answered, and calling the run off says nothing about what came back.
     * What a cancelled run costs is the rest of the content it had not reached
     * yet, which the next scan reads as a matter of course.
     *
     * Every scan still marked as running is called off, including one whose
     * worker died, so the start guard frees the moment this returns.
     *
     * @return ScanRecord|null The newest scan that was called off, or null when
     *                         nothing was running.
     * @throws InvalidConfigException If the queue component cannot be resolved.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function cancelScan(): ?ScanRecord
    {
        // Every row still marked as running, however long it has been quiet:
        // Stop has to clear an abandoned run too, and a check-only run started
        // over a full one leaves two.
        $ids = (new Query())
            ->select(['id'])
            ->from([ScanRecord::tableName()])
            ->where(['status' => self::_runningStatuses()])
            ->orderBy(['id' => SORT_DESC])
            ->column();

        if ($ids === []) {
            return null;
        }

        $released = QueueJobs::release();

        Db::update(ScanRecord::tableName(), [
            'status' => ScanStatus::Cancelled->value,
            'dateFinished' => Db::prepareDateForDb(DateTimeHelper::now()),
        ], ['id' => $ids]);

        // The badges read a cached set of counts, and a run stopping part way
        // through is exactly when somebody goes looking at them.
        LinkAudit::$plugin->getReportService()->invalidateCounts();

        Craft::info(
            'Cancelled scan(s) ' . implode(', ', $ids) . ": released $released queued job(s).",
            'link-audit',
        );

        return ScanRecord::findOne(['id' => (int)$ids[0]]);
    }

    /**
     * Marks a scan failed, if it is still marked as running.
     *
     * Called when one of the scan's jobs errors and the queue won't retry it,
     * so the Overview stops waiting on a run that will never finish.
     *
     * @param int $scanId The scan.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0-beta.8
     */
    public function markFailed(int $scanId): void
    {
        $updated = Db::update(ScanRecord::tableName(), [
            'status' => ScanStatus::Failed->value,
            'dateFinished' => Db::prepareDateForDb(DateTimeHelper::now()),
        ], ['id' => $scanId, 'status' => self::_runningStatuses()]);

        if ($updated > 0) {
            LinkAudit::$plugin->getReportService()->invalidateCounts();
        }
    }

    /**
     * The newest scan still running, or null.
     *
     * A run whose row hasn't been touched for
     * {@see self::ABANDONED_AFTER_MINUTES} doesn't count: every phase writes to
     * the row as it goes, so a quiet one belongs to a worker that died. The one
     * rule the start guard, the schedule and the Overview all use.
     *
     * @return int|null The scan id.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0-beta.8
     */
    public function activeScanId(): ?int
    {
        return $this->_runningScanId(
            DateTimeHelper::now()->modify('-' . self::ABANDONED_AFTER_MINUTES . ' minutes'),
        );
    }

    /**
     * Checks one chunk of URL rows and writes what came back.
     *
     * An internal row the database can answer for is answered from the database
     * rather than over HTTP, and it is answered: its verdict has a time to live
     * like any other, and a row nobody settles would be offered on every pass
     * for ever. An internal row no element and no route accounts for is handed
     * back as null by {@see InternalResolver::resolveUrl()}, and joins the
     * external URLs in this chunk's HTTP batch instead, its own host's
     * throttling applying automatically since the scheduler treats every host
     * alike.
     *
     * A deferral is not written as a verdict: the host asked to be left alone,
     * so the row keeps whatever it already knew and is simply offered again on a
     * later pass. Everything else lands on the row and moves the scan's
     * counters.
     *
     * The ignore rules are consulted here rather than in the query behind this,
     * so a rule added to the settings today applies to URLs stored long before
     * it: each one comes past the gate on its next due check and settles as
     * ignored without a request being made.
     *
     * @param array<int, array<string, mixed>> $rows The URL rows to check, as
     *                                               {@see UrlStore::pendingQuery()}
     *                                               returns them.
     * @param int|null $scanId The scan to count the results against.
     * @param bool $inline Whether someone is waiting on the answer in a web
     *                     request, in which case nothing is retried, so the
     *                     request can't run past PHP's time limit.
     * @return int How many rows got a verdict, which is not the same as how many
     *             were offered.
     * @throws Exception If a time to live setting cannot be turned into an
     *                   interval.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function checkChunk(array $rows, ?int $scanId = null, bool $inline = false): int
    {
        $store = LinkAudit::$plugin->getUrlStore();
        $ignores = LinkAudit::$plugin->getIgnoreService();
        $checked = 0;
        $broken = 0;
        $external = [];

        foreach ($rows as $row) {
            // Asked here rather than in the query behind this, so a rule added
            // today quiets URLs that were stored months ago: every one of them
            // comes past this line the next time it is due, and settles as
            // ignored instead of being requested.
            $ignored = $ignores->verdictFor(
                (string)$row['url'],
                isset($row['urlHash']) ? (string)$row['urlHash'] : null,
            );

            if ($ignored !== null) {
                $store->recordVerdict((int)$row['id'], $ignored);
                $checked++;

                continue;
            }

            if (!(bool)($row['isInternal'] ?? false)) {
                $external[(string)$row['url']] = (int)$row['id'];

                continue;
            }

            $verdict = $this->_resolveStored($row);

            if ($verdict === null) {
                // An internal URL the database cannot answer for: it has
                // nothing more to say, so the row is judged the same way an
                // external URL is, own-host throttling included, since the
                // scheduler treats every host alike. A stand-in row swaps in
                // its target's real address first, because a server cannot be
                // asked about `element:<id>`.
                $external[$this->_fetchUrlFor($row)] = (int)$row['id'];

                continue;
            }

            $store->recordVerdict((int)$row['id'], $verdict);
            $checked++;

            if ($verdict->status === UrlStatus::Broken) {
                $broken++;
            }
        }

        // The rows answered without a request are counted before the HTTP
        // batch starts, and each request is counted as it settles, because the
        // progress pane reads these counters while the chunk is still running.
        if ($scanId !== null) {
            $this->recordCheckProgress($scanId, $checked, $broken);
        }

        if ($external !== []) {
            $written = [];

            // Written as each request settles rather than once the chunk is
            // done, so a worker killed part way through keeps what it learned.
            $write = function(string $url, Verdict $verdict) use (
                $external,
                $store,
                $scanId,
                &$written,
                &$checked,
                &$broken,
            ): void {
                $urlId = $external[$url] ?? null;

                if ($urlId === null || isset($written[$url])) {
                    return;
                }

                $written[$url] = true;

                if ($verdict->isDeferred()) {
                    $store->defer($urlId, $verdict->retryAfterSeconds);

                    return;
                }

                $store->recordVerdict($urlId, $verdict);
                $checked++;
                $isBroken = $verdict->status === UrlStatus::Broken;

                if ($isBroken) {
                    $broken++;
                }

                if ($scanId !== null) {
                    $this->recordCheckProgress($scanId, 1, $isBroken ? 1 : 0);
                }
            };

            $verdicts = LinkAudit::$plugin->getRequestScheduler()->run(
                array_keys($external),
                $write,
                $inline ? 0 : null,
            );

            foreach ($verdicts as $url => $verdict) {
                $write((string)$url, $verdict);
            }
        }

        return $checked;
    }

    /**
     * Queues whatever comes after the content phases.
     *
     * The crawl is a phase the scan only has when it has been asked for, so the
     * decision lives here rather than in the job that has to make it: the chain
     * is the same shape either way, and one method knows what the next link in
     * it is.
     *
     * @param int $scanId The scan being carried on.
     * @param int[] $siteIds The sites it covers.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function continueAfterExtraction(int $scanId, array $siteIds): void
    {
        if ($this->_settings()->renderedCrawlEnabled) {
            QueueHelper::push(new CrawlPages(['scanId' => $scanId, 'siteIds' => $siteIds]));

            return;
        }

        QueueHelper::push(new CheckUrls(['scanId' => $scanId]));
    }

    /**
     * The query behind the extract phase: every element a scan should read.
     *
     * Three things it deliberately does not do. It does not require a URI, since
     * an entry with no public page still has fields full of links. It does not
     * return nested elements in their own right, because the walker already
     * reaches them through whatever owns them, and processing them twice would
     * have two batches rebuilding the same reference rows. And it does not apply
     * the excluded URI patterns, which are author-written PCRE and belong in
     * PHP rather than in a regular expression operator that differs between
     * MySQL and Postgres; {@see self::isUriExcluded()} is the gate for those.
     *
     * @param int[] $siteIds The sites to read.
     * @param DateTimeInterface|null $since Only elements edited since this
     *                                      moment, for an incremental run.
     * @param int[]|null $elementIds Only these elements, for a rescan of a known
     *                               set.
     * @return Query The query, ordered so that paging cannot skip a row.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function elementQuery(
        array $siteIds,
        ?DateTimeInterface $since = null,
        ?array $elementIds = null,
    ): Query {
        $query = (new Query())
            ->select([
                'elementId' => 'es.elementId',
                'siteId' => 'es.siteId',
                'uri' => 'es.uri',
                'elementType' => 'e.type',
            ])
            ->from(['es' => Table::ELEMENTS_SITES])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[es.elementId]]')
            ->leftJoin(['eo' => Table::ELEMENTS_OWNERS], '[[eo.elementId]] = [[es.elementId]]')
            ->where([
                'es.siteId' => $siteIds,
                'es.enabled' => true,
                'e.enabled' => true,
                'e.archived' => false,
                'e.draftId' => null,
                'e.revisionId' => null,
                'e.dateDeleted' => null,
                'eo.elementId' => null,
            ])
            ->andWhere(['e.type' => $this->_settings()->resolvedScannedElementTypes()])
            // The extract job pages on (siteId, elementId), so this order is
            // load-bearing. Site and element together are unique in this
            // table, so it is a total order.
            ->orderBy(['es.siteId' => SORT_ASC, 'es.elementId' => SORT_ASC]);

        if ($since !== null) {
            $stamp = Db::prepareDateForDb($since);

            // Either date moving means the content on this site may have
            // changed: the element row carries edits to the element, the site
            // row carries edits to its content on this particular site.
            $query->andWhere([
                'or',
                ['>', 'e.dateUpdated', $stamp],
                ['>', 'es.dateUpdated', $stamp],
            ]);
        }

        if ($elementIds !== null) {
            $query->andWhere(['es.elementId' => $elementIds]);
        }

        $excludedSectionIds = $this->_settings()->excludedSectionIds();

        if ($excludedSectionIds !== []) {
            $query
                ->leftJoin(['en' => Table::ENTRIES], '[[en.id]] = [[es.elementId]]')
                ->andWhere(['or', ['en.sectionId' => null], ['not', ['en.sectionId' => $excludedSectionIds]]]);
        }

        $excludedGroupIds = $this->_settings()->excludedCategoryGroupIds();

        if ($excludedGroupIds !== []) {
            $query
                ->leftJoin(['cat' => Table::CATEGORIES], '[[cat.id]] = [[es.elementId]]')
                ->andWhere(['or', ['cat.groupId' => null], ['not', ['cat.groupId' => $excludedGroupIds]]]);
        }

        return $query;
    }

    /**
     * Reads one element, stores every link it holds, and rebuilds its reference
     * rows.
     *
     * Internal links are answered here rather than left for the check phase:
     * the answer is already in the database, and asking your own server about a
     * page it just rendered is a request paid for twice.
     *
     * @param int $elementId The element to read.
     * @param string|null $elementType Its class, when the caller knows it.
     *                                 Without it Craft has to look the type up
     *                                 first, which costs a query.
     * @param int $siteId The site to read it on.
     * @param int|null $scanId The scan to stamp the reference rows with.
     * @param string|null $uri The element's URI, when the caller already has it,
     *                         so the exclusion check costs nothing.
     * @return int|null How many links were found, or null when the element was
     *                  skipped.
     * @throws Throwable If the reference rows cannot be rebuilt.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function extractElement(
        int $elementId,
        ?string $elementType,
        int $siteId,
        ?int $scanId = null,
        ?string $uri = null,
    ): ?int {
        $element = Craft::$app->getElements()->getElementById($elementId, $elementType, $siteId);

        if ($element === null) {
            return null;
        }

        if ($this->isUriExcluded($uri ?? $element->uri, $siteId)) {
            return null;
        }

        if ($this->isContainerExcluded($element)) {
            return null;
        }

        $store = LinkAudit::$plugin->getUrlStore();
        $resolver = LinkAudit::$plugin->getInternalResolver();
        $ignores = LinkAudit::$plugin->getIgnoreService();

        try {
            $links = LinkAudit::$plugin->getLinkExtractor()->extract($element);
        } catch (Throwable $e) {
            Craft::warning("Skipped element $elementId on site $siteId: {$e->getMessage()}", 'link-audit');

            return null;
        }

        // The element itself always gets an entry, even when nothing was found,
        // so that removing the last link from a page clears its references
        // rather than leaving the old ones standing.
        $refs = ["$elementId:$siteId" => []];

        foreach ($links as $link) {
            // One link that will not store is one link, not one element and not
            // one scan. A href nobody has ever seen before can carry anything at
            // all, and the batched job behind this dies on an uncaught database
            // error, taking the rest of the batch with it and dying again on the
            // same element on every rescan after that.
            try {
                $urlId = $store->upsert($link->url, $link->isInternal(), $link->siteId, $link->initialStatus());
                // Grouped under the site being extracted, never the link's own
                // site: a reference tag pinned to another site (`{entry:29@1:url}`
                // met while reading site 2) still sits on the page being read,
                // and filing it under site 1 would hand the whole of site 1's
                // reference set to a replace call carrying one row.
                $refs["$link->elementId:$siteId"][] = $link->toReference($urlId, $scanId);
                // An ignore rule is asked first, so a URL nobody wants checked
                // is settled as it is stored and never reaches the check phase
                // at all.
                $verdict = $ignores->verdictFor($link->url) ?? $resolver->resolve($link);

                if ($verdict !== null) {
                    $store->recordVerdict($urlId, $verdict);
                }
            } catch (Throwable $e) {
                Craft::warning(
                    "Skipped a link on element $elementId, site $siteId: {$e->getMessage()}",
                    'link-audit',
                );
            }
        }

        $byElement = [];

        foreach ($refs as $key => $rows) {
            [$refElementId] = explode(':', (string)$key);
            $byElement[(int)$refElementId] = $rows;
        }

        // Replaced by owner, so a block whose last link was removed is cleared
        // too. Field rows only: what a template hard-codes onto this page is
        // the rendered crawl's to say.
        $store->replaceOwnedReferences($elementId, $siteId, $byElement, [ExtractedLink::SOURCE_FIELD]);

        return count($links);
    }

    /**
     * Reads every navigation node on the given sites.
     *
     * Its own phase because nothing in the field walker ever sees a navigation:
     * the URL lives on the node, not in anybody's content, which is exactly why
     * navigations are such a reliable source of links nobody has checked in
     * years.
     *
     * @param int[] $siteIds The sites to read.
     * @param int|null $scanId The scan to stamp the reference rows with.
     * @return int How many links were found.
     * @throws Throwable If the reference rows cannot be rebuilt.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function extractNavigation(array $siteIds, ?int $scanId = null): int
    {
        if (!$this->_settings()->scanNavigationNodes) {
            return 0;
        }

        $store = LinkAudit::$plugin->getUrlStore();
        $resolver = LinkAudit::$plugin->getInternalResolver();
        $ignores = LinkAudit::$plugin->getIgnoreService();
        $extractor = LinkAudit::$plugin->getLinkExtractor();
        $found = 0;

        foreach ($siteIds as $siteId) {
            $refs = [];

            foreach ($extractor->extractNavigationNodes($siteId) as $link) {
                // One node that will not store is one node: see the same guard
                // in {@see self::extractElement()}.
                try {
                    $urlId = $store->upsert(
                        $link->url,
                        $link->isInternal(),
                        $link->siteId,
                        $link->initialStatus(),
                    );
                    // Grouped under the site being read, never the link's own
                    // site, for the same reason as {@see self::extractElement()}:
                    // a node link pinned at another site must not carry this
                    // replace call over to that site's rows.
                    $refs["$link->elementId:$siteId"][] = $link->toReference($urlId, $scanId);
                    $verdict = $ignores->verdictFor($link->url) ?? $resolver->resolve($link);

                    if ($verdict !== null) {
                        $store->recordVerdict($urlId, $verdict);
                    }
                } catch (Throwable $e) {
                    Craft::warning(
                        "Skipped a navigation link on site $siteId: {$e->getMessage()}",
                        'link-audit',
                    );

                    continue;
                }

                $found++;
            }

            $byElement = [];

            foreach ($refs as $key => $rows) {
                [$elementId] = explode(':', (string)$key);
                $byElement[(int)$elementId] = $rows;
            }

            // The whole site's navigation is read at once, so its rows are
            // replaced as a set: a node whose link was removed goes too.
            $store->replaceSiteReferences($siteId, $byElement, [ExtractedLink::SOURCE_NAV]);
        }

        return $found;
    }

    /**
     * Closes a scan out: recount, tidy up, and mark it done.
     *
     * The pruning is the part worth being careful about. Reference rows are
     * rebuilt per element as each one is read, so a link an author deleted is
     * already gone by the time this runs. What is left is rows belonging to
     * elements this run never visited, and only a full run is entitled to
     * conclude that those are stale.
     *
     * A single-element read skips the table-wide orphan sweep: it is one page
     * read from the edit screen, and the next scan tidies up after it.
     *
     * @param int $scanId The scan to close.
     * @param bool $notify Whether to send the scan-complete notifications.
     * @return void
     * @throws Throwable If the tidy up cannot be completed.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function finalise(int $scanId, bool $notify = true): void
    {
        $scan = $this->getScan($scanId);

        if ($scan === null) {
            Craft::warning("Tried to finish scan $scanId, which is gone.", 'link-audit');

            return;
        }

        $mode = ScanMode::tryFrom((string)$scan['mode']) ?? ScanMode::Full;
        $siteId = $scan['siteId'] !== null ? (int)$scan['siteId'] : null;

        if ($mode->prunesStaleReferences()) {
            $this->pruneStaleReferences($scanId, $siteId);
            $this->_pruneRenderedReferences();
        }

        if ($this->_settings()->pruneOrphanUrls && $mode !== ScanMode::Single) {
            $this->pruneOrphanUrls();
        }

        Db::update(ScanRecord::tableName(), [
            'status' => ScanStatus::Complete->value,
            'urlsTotal' => $this->_scannedUrlCount($scanId),
            // Recounted rather than left as whatever the check phase added up,
            // so the finished number is what the site is still carrying rather
            // than what this run happened to look at.
            'urlsBroken' => $this->_referencedBrokenCount($siteId),
            'dateFinished' => Db::prepareDateForDb(DateTimeHelper::now()),
        ], ['id' => $scanId]);

        // A single-entry or check-only run sees too little of a site to say what
        // left its broken list.
        if ($mode === ScanMode::Full || $mode === ScanMode::Incremental) {
            LinkAudit::$plugin->getHistoryService()->recordScan($scanId, $this->siteIds($siteId));
        }

        // Pruning changes what the badges count without a single verdict being
        // recorded, and a scan finishing is exactly when somebody looks at them.
        LinkAudit::$plugin->getReportService()->invalidateCounts();

        Craft::info("Scan $scanId finished.", 'link-audit');

        if ($notify) {
            $this->_notify($scan);
        }
    }

    /**
     * Deletes scan history past the retention window, and throttling state for
     * hosts no stored URL points at any more.
     *
     * @param int|null $days Days of history to keep, or null for the setting.
     *                       Zero or less keeps every scan.
     * @return int How many scans were deleted.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0-beta.8
     */
    public function pruneHistory(?int $days = null): int
    {
        $days ??= $this->_settings()->retainDays;
        $scans = 0;

        if ($days > 0) {
            $scans = Db::delete(ScanRecord::tableName(), [
                'and',
                ['<', 'dateCreated', Db::prepareDateForDb(DateTimeHelper::now()->modify("-$days days"))],
                ['not', ['status' => self::_runningStatuses()]],
            ]);

            LinkAudit::$plugin->getHistoryService()->prune($days);
        }

        Db::delete(HostRecord::tableName(), [
            'not in',
            'host',
            (new Query())->select(['host'])->distinct()->from([UrlRecord::tableName()]),
        ]);

        return $scans;
    }

    /**
     * One scan row.
     *
     * @param int $scanId The scan to read.
     * @return array<string, mixed>|null The row, or null when there is no such
     *                                   scan.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getScan(int $scanId): ?array
    {
        $row = (new Query())
            ->from([ScanRecord::tableName()])
            ->where(['id' => $scanId])
            ->one();

        return is_array($row) ? $row : null;
    }

    /**
     * Rereads one element and brings every URL it carries forward for a check.
     *
     * For the button on the edit screen's links panel: an editor who has just
     * fixed a link wants the report to catch up while they are looking at it,
     * not on the next scan's schedule. The element is read again first, so the
     * fix itself is what gets asked about, then everything the page points at
     * has its next check dragged into the past and a check-only run is queued
     * for those URLs alone. That run sends no notifications. Ignored URLs stay
     * ignored: a decision somebody recorded is not undone by a refresh button.
     *
     * @param int $elementId The element to reread.
     * @param int $siteId The site it is being edited on.
     * @return int How many URLs will be asked again.
     * @throws Throwable If the element's reference rows cannot be rebuilt.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function recheckElementLinks(int $elementId, int $siteId): int
    {
        $this->scanElement($elementId, $siteId);

        $urlIds = (new Query())
            ->select(['u.id'])
            ->distinct()
            ->from(['r' => ReferenceRecord::tableName()])
            ->innerJoin(['u' => UrlRecord::tableName()], '[[u.id]] = [[r.urlId]]')
            ->where(['r.siteId' => $siteId])
            ->andWhere(['or', ['r.elementId' => $elementId], ['r.ownerElementId' => $elementId]])
            ->column();

        return $this->recheckUrls(array_map('intval', $urlIds));
    }

    /**
     * Queues a fresh check of the given URLs, outside any scan's schedule.
     *
     * Their next check is dragged into the past, which is what puts them back
     * in front of the check phase, and a check-only run is queued for those
     * rows alone. That run sends no notifications. Ignored URLs are left out:
     * a decision somebody recorded is not undone by a recheck.
     *
     * @param int[] $urlIds The URL rows.
     * @return int How many URLs will be asked again.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function recheckUrls(array $urlIds): int
    {
        if ($urlIds === []) {
            return 0;
        }

        $urlIds = array_map('intval', (new Query())
            ->select(['id'])
            ->from([UrlRecord::tableName()])
            ->where(['id' => $urlIds])
            ->andWhere(['not', ['status' => UrlStatus::Ignored->value]])
            ->column());

        if ($urlIds === []) {
            return 0;
        }

        Db::update(
            UrlRecord::tableName(),
            ['nextCheckAfter' => Db::prepareDateForDb(DateTimeHelper::now()->modify('-1 minute'))],
            ['id' => $urlIds],
            updateTimestamp: false,
        );

        $this->startScan(ScanMode::CheckOnly, urlIds: $urlIds, notify: false);

        return count($urlIds);
    }

    /**
     * Whether an element sits in a section or category group the settings
     * exclude outright.
     *
     * This is the fence the Excluded URI Patterns setting cannot be: a section
     * or group whose entries have no URLs offers no URI to match, and this one
     * asks the container itself. Anything that is neither an entry nor a
     * category has no container to be excluded by.
     *
     * @param ElementInterface $element The element about to be read, or the
     *                                  target of a link about to be judged.
     * @return bool Whether it is excluded.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function isContainerExcluded(ElementInterface $element): bool
    {
        if ($element instanceof Entry && $element->sectionId !== null) {
            return in_array((int)$element->sectionId, $this->_settings()->excludedSectionIds(), true);
        }

        if ($element instanceof Category) {
            return in_array((int)$element->groupId, $this->_settings()->excludedCategoryGroupIds(), true);
        }

        return false;
    }

    /**
     * Whether a URI is excluded from scanning by the settings.
     *
     * Each row is a regular expression tested against the URI, optionally
     * scoped to one site; an empty pattern matches the homepage. The single gate
     * every extraction path consults, so an element excluded here is skipped by
     * a full scan, an incremental one and the on-save hook alike.
     *
     * @param string|null $uri The element's URI. Null or the homepage token both
     *                         mean the homepage.
     * @param int $siteId The site the URI belongs to.
     * @return bool Whether the element is excluded.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function isUriExcluded(?string $uri, int $siteId): bool
    {
        $patterns = $this->_settings()->excludedUriPatterns;

        if ($patterns === []) {
            return false;
        }

        $siteIdsByUid = ArrayHelper::map(Craft::$app->getSites()->getAllSites(true), 'uid', 'id');

        // Normalise to what the patterns are written against: no leading slash,
        // and the homepage as an empty string, so matching the homepage is an
        // empty pattern.
        $subject = ($uri === null || $uri === Element::HOMEPAGE_URI) ? '' : ltrim($uri, '/');

        foreach ($patterns as $row) {
            if (!(bool)($row['enabled'] ?? true)) {
                continue;
            }

            // Rows saved before 1.0.0-beta.8 carry a numeric site ID instead.
            $rowSiteUid = (string)($row['siteUid'] ?? '');
            $rowSiteId = $rowSiteUid !== ''
                ? ($siteIdsByUid[$rowSiteUid] ?? null)
                : (($row['siteId'] ?? '') !== '' ? (int)$row['siteId'] : null);

            if (($rowSiteUid !== '' || ($row['siteId'] ?? '') !== '') && $rowSiteId !== $siteId) {
                continue;
            }

            $pattern = trim((string)($row['uriPattern'] ?? ''));

            if ($pattern === '') {
                if ($subject === '') {
                    return true;
                }

                continue;
            }

            if ($this->_matchesPattern($pattern, $subject)) {
                return true;
            }
        }

        return false;
    }

    /**
     * When the last completed run that covered every one of the given sites
     * started.
     *
     * The reference point for an incremental scan, and it is the start rather
     * than the finish on purpose: an element edited while the last scan was
     * running may well have been read before the edit landed, so counting from
     * the finish would miss it.
     *
     * A run of one site only counts for that site. Across several sites the
     * earliest of their cut-offs wins, so no site's edits are skipped; the cost
     * is re-reading a few elements on the sites scanned more recently.
     *
     * @param int[]|null $siteIds The sites the next run covers, or null for all.
     * @return DateTimeInterface|null The moment, or null when one of the sites
     *                                has no completed run yet.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function lastCompletedScanStart(?array $siteIds = null): ?DateTimeInterface
    {
        $earliest = null;

        foreach ($siteIds ?? $this->siteIds(null) as $siteId) {
            $started = (new Query())
                ->select(['dateStarted'])
                ->from([ScanRecord::tableName()])
                ->where([
                    'status' => ScanStatus::Complete->value,
                    'mode' => [ScanMode::Full->value, ScanMode::Incremental->value],
                ])
                ->andWhere(['or', ['siteId' => null], ['siteId' => (int)$siteId]])
                ->andWhere(['not', ['dateStarted' => null]])
                ->orderBy(['dateStarted' => SORT_DESC])
                ->scalar();

            if ($started === false || $started === null) {
                return null;
            }

            // Stored dates are UTC, so they are read back as UTC: assuming the
            // system time zone here would shift the cut-off by the server's
            // offset and quietly rescan, or miss, an hour's worth of edits.
            $date = DateTimeHelper::toDateTime((string)$started);

            if ($date === false) {
                return null;
            }

            if ($earliest === null || $date < $earliest) {
                $earliest = $date;
            }
        }

        return $earliest;
    }

    /**
     * Moves a scan on to its next phase.
     *
     * @param int $scanId The scan to move.
     * @param ScanStatus $status The phase it is entering.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function markStatus(int $scanId, ScanStatus $status): void
    {
        Db::update(ScanRecord::tableName(), ['status' => $status->value], ['id' => $scanId]);

        if ($status === ScanStatus::Queued) {
            return;
        }

        // A queued scan has not started, however long it has been waiting, so
        // the clock only starts when a worker actually picks the work up. The
        // null condition is what keeps a later phase from resetting it.
        Db::update(ScanRecord::tableName(), [
            'dateStarted' => Db::prepareDateForDb(DateTimeHelper::now()),
        ], ['id' => $scanId, 'dateStarted' => null]);
    }

    /**
     * Deletes URL rows nothing points at any more.
     *
     * Rows first seen in the last hour are left where they are, however
     * unreferenced they look. Extraction stores a URL and writes the reference
     * rows pointing at it a moment later, so there is a window in which a
     * perfectly good row has nothing pointing at it yet. A scan finishing during
     * another one's window would delete it out from under the insert, and the
     * foreign key error that follows takes the extracting job down with it. An
     * hour is far longer than that window and far shorter than the gap between
     * scans, so a genuine orphan waits at most until the next run.
     *
     * Done a batch at a time, and found with a join rather than a NOT IN over a
     * subquery. Emptying a section orphans every URL that only appeared in it,
     * which on a big site is tens of thousands of rows, and one delete over the
     * lot holds a lock on the URL table for the whole of it while the same
     * table is what every check phase is writing to.
     *
     * @return int How many rows went.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function pruneOrphanUrls(): int
    {
        $cutOff = DateTimeHelper::now()->modify('-' . self::_ORPHAN_GRACE_MINUTES . ' minutes');
        $db = Craft::$app->getDb();
        $deleted = 0;

        while (true) {
            // A left join with nothing on the far side of it is the same set as
            // a NOT IN over every referenced id, without the subquery being
            // rebuilt for every candidate row, and it cannot go wrong the way
            // NOT IN does when the subquery has a null in it.
            $ids = (new Query())
                ->select(['u.id'])
                ->from(['u' => UrlRecord::tableName()])
                ->leftJoin(['r' => ReferenceRecord::tableName()], '[[r.urlId]] = [[u.id]]')
                ->where(['r.id' => null])
                ->andWhere(['<', 'u.dateFirstSeen', Db::prepareDateForDb($cutOff)])
                ->limit(self::_ORPHAN_BATCH_SIZE)
                ->column();

            if ($ids === []) {
                break;
            }

            $deleted += $db->createCommand()
                ->delete(UrlRecord::tableName(), ['id' => $ids])
                ->execute();

            // A short batch is the last one, so the next read is not worth the
            // round trip.
            if (count($ids) < self::_ORPHAN_BATCH_SIZE) {
                break;
            }
        }

        // Invalidated here rather than at the call sites. The scan path already
        // does it for reasons of its own, but the prune command is a caller
        // too, and somebody who runs it to tidy up and then looks at the report
        // should not be shown the numbers it was run to correct.
        if ($deleted > 0) {
            LinkAudit::$plugin->getReportService()->invalidateCounts();
        }

        return $deleted;
    }

    /**
     * Deletes reference rows this run did not touch.
     *
     * Only ever called for a full run: anything else has looked at a fraction of
     * the content, and would be pruning rows it simply never asked about.
     *
     * Rendered rows are left alone, whatever scan stamped them. A crawl is
     * capped, so a full run of a five thousand page site has looked at five
     * hundred of them and knows nothing at all about the rest; treating page
     * five hundred and one's findings as stale because this run never reached it
     * would empty the report a page at a time. Every page the crawl did reach
     * had its rows rebuilt as it went, so there is nothing of theirs left to
     * prune. {@see self::_pruneRenderedReferences()} is what clears them when
     * the crawl is switched off altogether.
     *
     * @param int $scanId The run that has just finished.
     * @param int|null $siteId The site it covered, or null when it covered them
     *                         all.
     * @return int How many rows went.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function pruneStaleReferences(int $scanId, ?int $siteId = null): int
    {
        $condition = [
            'and',
            ['or', ['scanId' => null], ['<', 'scanId', $scanId]],
            ['not', ['source' => ExtractedLink::SOURCE_RENDERED]],
        ];

        // Rows are rewritten every time a page is read, so a row written after
        // this run started (by an editor saving a page while it ran) is newer
        // than anything the run could have seen, whatever scan it carries.
        $started = (new Query())
            ->select(['dateStarted'])
            ->from([ScanRecord::tableName()])
            ->where(['id' => $scanId])
            ->scalar();

        if (is_string($started) && $started !== '') {
            $condition[] = ['<', 'dateCreated', $started];
        }

        if ($siteId !== null) {
            $condition[] = ['siteId' => $siteId];
        }

        return Craft::$app->getDb()->createCommand()
            ->delete(ReferenceRecord::tableName(), $condition)
            ->execute();
    }

    /**
     * Adds a chunk's results to a scan's counters.
     *
     * @param int $scanId The scan to count against.
     * @param int $checked How many URLs got a verdict.
     * @param int $broken How many of them turned out to be broken.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function recordCheckProgress(int $scanId, int $checked, int $broken): void
    {
        $this->_increment($scanId, ['urlsChecked' => $checked, 'urlsBroken' => $broken]);
    }

    /**
     * Adds a batch's elements to a scan's counter.
     *
     * @param int $scanId The scan to count against.
     * @param int $count How many elements were read.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function recordElementsScanned(int $scanId, int $count): void
    {
        $this->_increment($scanId, ['elementsScanned' => $count]);
    }

    /**
     * Adds a batch's pages to a scan's crawl counter.
     *
     * @param int $scanId The scan to count against.
     * @param int $count How many pages were fetched and read.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function recordPagesCrawled(int $scanId, int $count): void
    {
        $this->_increment($scanId, ['pagesCrawled' => $count]);
    }

    /**
     * Rereads one element on every site it lives on, without opening a scan.
     *
     * What the on-save job runs. The sites come from the scan query rather than
     * from a list handed in, so an element gets exactly the treatment a full
     * scan would give it: the same enabled, draft, nested and element type
     * conditions, decided in one place.
     *
     * A site the element is no longer readable on has its references cleared
     * rather than left standing. Disabling an entry for one site should take its
     * links off the report there and then, not at the next full scan, and an
     * empty rebuild is how {@see UrlStore::replaceReferencesFor()} says that.
     *
     * @param int $elementId The element to reread.
     * @param int|null $scanId The scan to stamp the reference rows with, when
     *                         this is part of one.
     * @return int How many links were found across every site.
     * @throws Throwable If the reference rows cannot be rebuilt.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function refreshElement(int $elementId, ?int $scanId = null): int
    {
        $siteIds = $this->siteIds();
        $rows = [];

        foreach ($this->elementQuery($siteIds, null, [$elementId])->all() as $row) {
            $rows[(int)$row['siteId']] = $row;
        }

        $found = 0;

        foreach ($siteIds as $siteId) {
            $row = $rows[$siteId] ?? null;

            if ($row === null) {
                // Every source, not just the fields: an element that is no
                // longer readable on this site has no page here either, so
                // whatever a crawl found on it goes with the rest.
                // Owned rows too, so links in its nested blocks go with it.
                LinkAudit::$plugin->getUrlStore()->replaceOwnedReferences(
                    $elementId,
                    $siteId,
                    [],
                    [ExtractedLink::SOURCE_FIELD, ExtractedLink::SOURCE_RENDERED],
                );

                continue;
            }

            $found += (int)$this->extractElement(
                elementId: $elementId,
                elementType: ((string)$row['elementType']) ?: null,
                siteId: $siteId,
                scanId: $scanId,
                uri: $row['uri'] !== null ? (string)$row['uri'] : null,
            );
        }

        return $found;
    }

    /**
     * Throws away every scan result and starts the plugin over.
     *
     * For an install whose settings have changed enough that the stored findings
     * are answering a question nobody is asking any more: a different scan set,
     * a different normalisation, a rewritten set of exclusions. Rebuilding from
     * an empty table is honest, and cheaper to reason about than a report that
     * is half one set of rules and half another.
     *
     * The ignores table is left standing, and that is the whole point of doing
     * this here rather than by dropping the tables. An ignore is an editorial
     * decision about an address, not a scan result, and it survives the URL row
     * it was made about: {@see UrlStore::upsert()} asks the ignores table
     * whenever it inserts a row it has never seen before, so a rediscovered
     * address that somebody dismissed months ago is born ignored and is never
     * requested.
     *
     * Anything running is called off first, jobs and all, so a worker cannot
     * come back with a verdict for a table that has just been emptied.
     *
     * Deleted in foreign key order: the references table points at both the URLs
     * and the scans tables, so it goes first.
     *
     * @return array<string, int> How many rows went, per table.
     * @throws InvalidConfigException If the queue component cannot be resolved.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function resetAll(): array
    {
        $this->cancelScan();

        $db = Craft::$app->getDb();
        $removed = [];

        foreach ([
            'references' => ReferenceRecord::tableName(),
            'urls' => UrlRecord::tableName(),
            'scans' => ScanRecord::tableName(),
            'hosts' => HostRecord::tableName(),
        ] as $label => $table) {
            $removed[$label] = $db->createCommand()->delete($table)->execute();
        }

        LinkAudit::$plugin->getHistoryService()->clear();

        LinkAudit::$plugin->getReportService()->invalidateCounts();

        Craft::info(sprintf(
            'Reset: removed %d reference(s), %d URL(s), %d scan(s) and %d host record(s). '
            . 'The ignores were left alone.',
            $removed['references'],
            $removed['urls'],
            $removed['scans'],
            $removed['hosts'],
        ), 'link-audit');

        return $removed;
    }

    /**
     * Queues an incremental scan if one is due, for installs with no cron.
     *
     * Called from Craft's garbage collection, which is the only thing in Craft
     * that runs on a rough schedule without anybody setting one up. That makes
     * this a backstop rather than a schedule: garbage collection runs when it
     * runs, so an install that cares about the timing wants the cron entry on
     * the Schedule settings screen instead.
     *
     * Because it can be called often, the gates are as important as the scan.
     * The interval is measured from when the last run *started* rather than from
     * when it finished, so a scan that takes three hours cannot have a second
     * one queued on top of it, and a run that is still going stops another being
     * queued at all. A run that has not been touched in longer than the interval
     * is treated as abandoned, so a worker that died mid scan does not stop the
     * schedule for good.
     *
     * @return ScanRecord|null The scan queued, or null when none was due.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function runScheduledScan(): ?ScanRecord
    {
        $settings = $this->_settings();

        if (!$settings->scheduledScanEnabled) {
            return null;
        }

        $hours = max(1, $settings->scheduledScanIntervalHours);
        $cutOff = DateTimeHelper::now()->modify("-$hours hours");

        if ($this->activeScanId() !== null) {
            return null;
        }

        $last = $this->_lastScanStart();

        if ($last !== null && $last > $cutOff) {
            return null;
        }

        try {
            $scan = $this->startScan(ScanMode::Incremental);
        } catch (ScanInProgressException $e) {
            // The gate above uses a window at least as wide as the one inside
            // startScan(), so this should not be reachable. It is caught anyway:
            // the schedule runs inside garbage collection, and throwing into
            // that would take a lot more than a scan down with it.
            Craft::warning($e->getMessage(), 'link-audit');

            return null;
        }

        Craft::info("Queued scan $scan->id: nothing has run in $hours hours.", 'link-audit');

        return $scan;
    }

    /**
     * Reads one element and closes the scan out in the same breath.
     *
     * Synchronous by design: this is what a console command and the on-save hook
     * want, and one element is not worth three queue jobs.
     *
     * Null and zero are different answers. Zero is a page that was read and
     * carries no links; null is a page that was not read at all, because no
     * element with that id lives on the sites asked about, or because every one
     * of them is excluded from the audit. A caller that cannot tell those apart
     * reports an element nobody looked at as an element with nothing on it.
     *
     * @param int $elementId The element to read.
     * @param int|null $siteId The site to read it on, or null for every site the
     *                         element lives on.
     * @return int|null How many links were found, or null where the element was
     *                  read on no site at all.
     * @throws Throwable If the reference rows cannot be rebuilt.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function scanElement(int $elementId, ?int $siteId = null): ?int
    {
        $scan = $this->_createScan(ScanMode::Single, $siteId);
        $scanId = (int)$scan->id;
        $this->markStatus($scanId, ScanStatus::Extracting);

        $found = 0;
        $scanned = 0;

        foreach ($this->siteIds($siteId) as $id) {
            $links = $this->extractElement($elementId, null, $id, $scanId);

            if ($links === null) {
                continue;
            }

            $found += $links;
            $scanned++;
        }

        $this->recordElementsScanned($scanId, $scanned);
        $this->finalise($scanId);

        return $scanned === 0 ? null : $found;
    }

    /**
     * The sites a scan covers.
     *
     * @param int|null $siteId One site, or null for every site.
     * @return int[] The site ids.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function siteIds(?int $siteId = null): array
    {
        if ($siteId !== null) {
            return [$siteId];
        }

        return array_map(
            static fn($site): int => (int)$site->id,
            Craft::$app->getSites()->getAllSites(),
        );
    }

    /**
     * Opens a scan and pushes the first job of its chain.
     *
     * A run that reads content is refused while another one is going. Two of
     * them at once rebuild the same reference rows, prune each other's findings
     * and take rows out of the pending set the other is paging through, and the
     * report that comes out the far side is nobody's. Check only and single
     * element runs are narrow enough to be harmless and are always allowed:
     * they are what the recheck buttons push.
     *
     * @param ScanMode $mode What the run is for.
     * @param int|null $siteId The site to cover, or null for every site.
     * @param int[]|null $urlIds For a check-only run, only these URL rows.
     * @param bool $notify Whether finishing the run sends notifications.
     * @param bool $recheckAll For a full run, ask about every address on the
     *                         run's sites again, however recent its last answer.
     * @return ScanRecord The scan row.
     * @throws ScanInProgressException If a run that reads content was asked for
     *                                 while one is already going.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function startScan(
        ScanMode $mode,
        ?int $siteId = null,
        ?array $urlIds = null,
        bool $notify = true,
        bool $recheckAll = false,
    ): ScanRecord {
        if ($mode === ScanMode::Full || $mode === ScanMode::Incremental) {
            $running = $this->activeScanId();

            if ($running !== null) {
                throw new ScanInProgressException($running);
            }
        }

        if ($recheckAll && $mode === ScanMode::Full) {
            $this->_bringForwardSiteUrls($this->siteIds($siteId));
        }

        $scan = $this->_createScan($mode, $siteId);
        $scanId = (int)$scan->id;

        if ($mode === ScanMode::CheckOnly) {
            QueueHelper::push(new CheckUrls([
                'scanId' => $scanId,
                'urlIds' => $urlIds,
                'notify' => $notify,
            ]));

            return $scan;
        }

        $siteIds = $this->siteIds($siteId);
        $since = $mode === ScanMode::Incremental ? $this->lastCompletedScanStart($siteIds) : null;

        QueueHelper::push(new ExtractLinks([
            'scanId' => $scanId,
            'siteIds' => $siteIds,
            'since' => $since?->format(DATE_ATOM),
        ]));

        return $scan;
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Makes every address on the given sites due for a check now.
     *
     * The check phase only offers a row whose next check date has passed, so
     * moving that date into the past is what makes a full run ask about an
     * address it would otherwise have trusted. Ignored and unsafe rows keep
     * their dates: one is a person's decision and the other is never requested.
     *
     * @param int[] $siteIds The sites whose addresses are brought forward.
     * @return int How many rows were brought forward.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _bringForwardSiteUrls(array $siteIds): int
    {
        if ($siteIds === []) {
            return 0;
        }

        return Db::update(UrlRecord::tableName(), [
            'nextCheckAfter' => Db::prepareDateForDb(DateTimeHelper::now()->modify('-1 minute')),
        ], [
            'and',
            ['not', ['status' => [UrlStatus::Ignored->value, UrlStatus::Unsafe->value]]],
            ['in', 'id', (new Query())->select(['urlId'])->distinct()->from([ReferenceRecord::tableName()])->where(['siteId' => $siteIds])],
        ]);
    }

    /**
     * Inserts a scan row.
     *
     * @param ScanMode $mode What the run is for.
     * @param int|null $siteId The site it covers.
     * @return ScanRecord The saved row.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _createScan(ScanMode $mode, ?int $siteId): ScanRecord
    {
        $scan = new ScanRecord([
            'siteId' => $siteId,
            'mode' => $mode->value,
            'status' => ScanStatus::Queued->value,
        ]);
        $scan->save(false);

        return $scan;
    }

    /**
     * Adds to a scan's counters without reading them first.
     *
     * Several workers can be part way through the same scan, so the counters are
     * moved with an expression rather than a read followed by a write, which
     * would lose whatever the other worker did in between.
     *
     * @param int $scanId The scan to move.
     * @param array<string, int> $columns The columns to add to, and by how much.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _increment(int $scanId, array $columns): void
    {
        $values = [];

        foreach ($columns as $column => $by) {
            if ($by === 0) {
                continue;
            }

            $values[$column] = new Expression("[[$column]] + " . (int)$by);
        }

        if ($values === []) {
            return;
        }

        $values['dateUpdated'] = Db::prepareDateForDb(DateTimeHelper::now());

        Craft::$app->getDb()->createCommand()
            ->update(ScanRecord::tableName(), $values, ['id' => $scanId])
            ->execute();
    }

    /**
     * When the most recent run that reads content began, whatever became of it.
     *
     * Not the same question as {@see self::lastCompletedScanStart()}, which is
     * the incremental cut-off and only counts runs that finished. This one is
     * the schedule's clock, so a run that failed or is still going counts: it
     * still means work was started, and starting another on top of it would be
     * the stampede this is here to prevent.
     *
     * Check only runs are left out. They read no content, so they say nothing
     * about when the content was last looked at.
     *
     * @return DateTimeInterface|null The moment, or null when nothing has ever
     *                                run.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _lastScanStart(): ?DateTimeInterface
    {
        $row = (new Query())
            ->select(['dateStarted', 'dateCreated'])
            ->from([ScanRecord::tableName()])
            ->where(['mode' => [ScanMode::Full->value, ScanMode::Incremental->value]])
            ->orderBy(['id' => SORT_DESC])
            ->limit(1)
            ->one();

        if (!is_array($row)) {
            return null;
        }

        // A scan waiting in the queue has no start date yet, and the moment it
        // was asked for is the honest answer for scheduling purposes.
        $started = $row['dateStarted'] ?? $row['dateCreated'];
        $date = DateTimeHelper::toDateTime((string)$started);

        return $date !== false ? $date : null;
    }

    /**
     * Tests a URI against one pattern as a regular expression.
     *
     * The tilde delimiter means slashes in the pattern need no escaping; a
     * literal tilde is escaped instead. A malformed pattern makes preg_match
     * return false rather than 1, so it simply does not match, and the scoped
     * error handler swallows the warning without reaching for the @ operator.
     *
     * @param string $pattern The pattern from the settings.
     * @param string $subject The normalised URI.
     * @return bool Whether it matches.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _matchesPattern(string $pattern, string $subject): bool
    {
        $delimited = '~' . str_replace('~', '\~', $pattern) . '~';
        set_error_handler(static fn(): bool => true);

        try {
            return preg_match($delimited, $subject) === 1;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Reports a finished scan to whoever asked to hear about it.
     *
     * Last thing, once the scan is closed and its totals are final, so what goes
     * out matches what the screen says. Nothing here is allowed to fail a scan:
     * the notification service swallows and logs its own delivery problems, and
     * anything else it might throw is caught for the same reason.
     *
     * A scan that records history is also when a weekly summary falls due, so
     * the summary carries numbers that were counted moments before.
     *
     * @param array<string, mixed> $scan The scan that just finished.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _notify(array $scan): void
    {
        $mode = ScanMode::tryFrom((string)$scan['mode']);

        // A single-element read is not a moment to mail the content team: it is
        // one page re-read from the edit screen or a console command, not a
        // sweep of the site. The scans that broadcast are the ones that looked
        // at more than one thing, full, incremental and the check phases the
        // console runs.
        if ($mode === ScanMode::Single) {
            return;
        }

        $notifications = LinkAudit::$plugin->getNotificationService();

        try {
            $notifications->notifyScanComplete($scan);
        } catch (Throwable $e) {
            Craft::error("Could not report scan {$scan['id']}: {$e->getMessage()}", 'link-audit');
        }

        if ($mode !== ScanMode::Full && $mode !== ScanMode::Incremental) {
            return;
        }

        try {
            $notifications->sendDigestIfDue();
        } catch (Throwable $e) {
            Craft::error("Could not send the weekly link summary: {$e->getMessage()}", 'link-audit');
        }
    }

    /**
     * Clears everything the rendered crawl ever found, once it has been switched
     * off.
     *
     * Turning the crawl off has to take its findings off the report, or an
     * install that tried it and thought better of it would be left carrying a
     * list of template links that nothing will ever check or refresh again.
     * Nothing happens at all while the crawl is on, which is the usual case.
     *
     * @return int How many rows went.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _pruneRenderedReferences(): int
    {
        if ($this->_settings()->renderedCrawlEnabled) {
            return 0;
        }

        return Craft::$app->getDb()->createCommand()
            ->delete(ReferenceRecord::tableName(), ['source' => ExtractedLink::SOURCE_RENDERED])
            ->execute();
    }

    /**
     * How many broken URLs something still points at.
     *
     * Orphans are left out: a URL nothing links to any more is not a broken link
     * on anybody's page, whether or not it has been pruned yet.
     *
     * Scoped to the scan's own site when it had one, which is the number the
     * scan is entitled to claim. Counting the whole installation would have a
     * single site's run reporting every other site's broken links as its own,
     * with nothing on the finished scan to say so.
     *
     * @param int|null $siteId The site the scan covered, or null for a run that
     *                         covered every site.
     * @return int The count.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _referencedBrokenCount(?int $siteId): int
    {
        $referenced = (new Query())
            ->select(['urlId'])
            ->from([ReferenceRecord::tableName()]);

        if ($siteId !== null) {
            $referenced->where(['siteId' => $siteId]);
        }

        return (int)(new Query())
            ->from([UrlRecord::tableName()])
            ->where(['status' => UrlStatus::Broken->value])
            ->andWhere(['id' => $referenced])
            ->count();
    }

    /**
     * Answers a stored internal URL row out of the database.
     *
     * An element link is stored under a stand-in `element:<id>` URL, and a
     * relation under `relation:<id>`, when its target has no URL of its own, so
     * the row is taken apart rather than fed through the URL resolver, which
     * would make nothing of it. The two stand-in schemes are kept apart on
     * purpose: a relation and a Link field pointing at the same URL-less element
     * are answered by different rules, and this is the branch that has to keep
     * asking each one its own question every time a row's verdict goes stale and
     * comes back through here for a recheck.
     *
     * Which scheme a row carries is read off the URL itself, via
     * {@see ExtractedLink::standInScheme()}, rather than off the row's own
     * `scheme` column: that column is written by a URL parser that is not being
     * asked a question it can safely answer here, see that method for why, so the
     * column may hold nothing usable on a stand-in row. The URL always carries
     * the scheme, so it is the one source that can be trusted on every row.
     *
     * @param array<string, mixed> $row The URL row.
     * @return Verdict|null The verdict, or null when the row is an internal URL
     *                      the database cannot answer for, so it belongs to the
     *                      HTTP check phase rather than a database lookup.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _resolveStored(array $row): ?Verdict
    {
        $resolver = LinkAudit::$plugin->getInternalResolver();
        $url = (string)$row['url'];
        $siteId = isset($row['siteId'])
            ? (int)$row['siteId']
            : Craft::$app->getSites()->getPrimarySite()->id;
        $standInScheme = ExtractedLink::standInScheme($url);

        if ($standInScheme === ExtractedLink::RELATION_SYNTHETIC_SCHEME) {
            $elementId = (int)substr($url, strlen(ExtractedLink::RELATION_SYNTHETIC_SCHEME) + 1);

            return $resolver->resolveElement($elementId, null, $siteId, isRelation: true);
        }

        if ($standInScheme === ExtractedLink::SYNTHETIC_SCHEME) {
            $elementId = (int)substr($url, strlen(ExtractedLink::SYNTHETIC_SCHEME) + 1);

            return $resolver->resolveElement($elementId, null, $siteId);
        }

        return $resolver->resolveUrl($url, $siteId);
    }

    /**
     * The address the check phase should request for a row it is sending out.
     *
     * Almost always the row's own URL. The one exception is a stand-in
     * `element:<id>` row whose target has picked up a URL of its own since the
     * row was keyed: when the resolver leaves such a row to the server, the
     * server has to be asked about the target's real address, since a stand-in
     * is not a fetchable URL. The next extraction stores the link under the
     * real address anyway, and the orphan sweep retires the stand-in row.
     *
     * @param array<string, mixed> $row The URL row.
     * @return string The URL to request.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _fetchUrlFor(array $row): string
    {
        $url = (string)$row['url'];
        $standInScheme = ExtractedLink::standInScheme($url);

        if ($standInScheme === null) {
            return $url;
        }

        $siteId = isset($row['siteId'])
            ? (int)$row['siteId']
            : Craft::$app->getSites()->getPrimarySite()->id;
        $elementId = (int)substr($url, strlen($standInScheme) + 1);
        $element = Craft::$app->getElements()->getElementById($elementId, null, $siteId);

        return $element?->getUrl() ?? $url;
    }

    /**
     * The most recent run that is still going, if there is one.
     *
     * Anything queued, extracting or checking counts, of any mode: they all mean
     * the queue already has this plugin's work in it.
     *
     * A run that has not been touched since the cut-off does not count. Every
     * phase writes to the row as it goes, so a row that has gone quiet for
     * longer than the cut-off belongs to a worker that died, and one of those
     * should not stop the schedule, or lock the buttons, for ever.
     *
     * @param DateTimeInterface $cutOff The moment before which a running scan is
     *                                  treated as abandoned.
     * @return int|null The scan id, or null when nothing is running.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _runningScanId(DateTimeInterface $cutOff): ?int
    {
        $id = (new Query())
            ->select(['id'])
            ->from([ScanRecord::tableName()])
            ->where(['status' => self::_runningStatuses()])
            ->andWhere(['>', 'dateUpdated', Db::prepareDateForDb($cutOff)])
            ->orderBy(['id' => SORT_DESC])
            ->scalar();

        return $id !== false && $id !== null ? (int)$id : null;
    }

    /**
     * The statuses a scan holds while it is still going.
     *
     * @return string[] The status values.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0-beta.8
     */
    private static function _runningStatuses(): array
    {
        return [
            ScanStatus::Queued->value,
            ScanStatus::Extracting->value,
            ScanStatus::Checking->value,
        ];
    }

    /**
     * How many distinct URLs a scan recorded a reference to.
     *
     * @param int $scanId The scan.
     * @return int The count.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _scannedUrlCount(int $scanId): int
    {
        return (int)(new Query())
            ->select(['urlId'])
            ->distinct()
            ->from([ReferenceRecord::tableName()])
            ->where(['scanId' => $scanId])
            ->count('[[urlId]]');
    }

    /**
     * The plugin's settings.
     *
     * @return SettingsModel The settings.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _settings(): SettingsModel
    {
        return LinkAudit::$plugin->getSettings();
    }
}
