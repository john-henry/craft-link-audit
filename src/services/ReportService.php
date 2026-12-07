<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\linkaudit\services;

use Craft;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\ContentBlock;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\models\Site;
use DateTimeInterface;
use johnhenry\linkaudit\enums\BrokenCause;
use johnhenry\linkaudit\enums\ScanMode;
use johnhenry\linkaudit\enums\ScanStatus;
use johnhenry\linkaudit\enums\UrlStatus;
use johnhenry\linkaudit\helpers\UrlNormaliser;
use johnhenry\linkaudit\LinkAudit;
use johnhenry\linkaudit\models\ExtractedLink;
use johnhenry\linkaudit\models\Verdict;
use johnhenry\linkaudit\records\ReferenceRecord;
use johnhenry\linkaudit\records\ScanRecord;
use johnhenry\linkaudit\records\UrlRecord;
use Throwable;
use yii\base\Component;
use yii\caching\TagDependency;
use yii\db\Expression;

/**
 * Everything the control panel reads.
 *
 * The report screens are all the same question asked different ways: which URLs
 * hold a given verdict, and what points at them. Keeping that in one service
 * means the counts on the overview and the rows in the lists cannot drift apart,
 * and the controllers stay what they should be, which is a permission check and
 * a template name.
 *
 * Everything here is scoped by site through the references table, never through
 * the URL row. An external URL's verdict is the same answer on every site, so
 * its row is global; what makes it this site's problem is a reference to it from
 * content on this site. Scoping the other way would hide every external URL the
 * moment an install had a second site.
 *
 * Dates go through `DateTimeHelper` rather than Carbon, as they do in
 * {@see UrlStore} and {@see ScanService}: nothing in here is date arithmetic for
 * its own sake, it is all a column on its way out of the database.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class ReportService extends Component
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The cache tag every stored verdict count carries.
     *
     * Anything that can move a count invalidates this tag rather than working
     * out which sites it touched: the counts are two queries to rebuild, and a
     * write that has to reason about site scope to clear a cache is a write
     * waiting to get it wrong.
     */
    public const CACHE_TAG_COUNTS = 'link-audit:verdict-counts';

    /**
     * @var int The most reference rows one URL detail page will list.
     *
     * A footer link on a ten thousand page site has ten thousand references, and
     * nobody reads past the first screenful. The page says how many there are in
     * total either way.
     */
    public const MAX_REFERENCES = 100;

    /**
     * @var int How long a stored set of verdict counts is trusted for.
     *
     * A backstop rather than the mechanism: the writes that move a count clear
     * the tag as they go, and this covers the ones that do not bother, such as a
     * migration or a row pruned as an orphan. Short enough that nobody notices,
     * long enough that a burst of control panel page loads costs one pair of
     * queries between them.
     */
    private const _COUNTS_TTL = 60;

    // =========================================================================
    // Private Properties
    // =========================================================================

    /**
     * @var string[]|null The hosts this installation's sites answer on, memoised
     * for the request. Kept by {@see self::_siteHosts()}.
     */
    private ?array $_siteHostsMemo = null;

    /**
     * @var int How many callers are holding count invalidation back.
     */
    private int $_countsHeld = 0;

    /**
     * @var bool Whether an invalidation was asked for while held.
     */
    private bool $_countsDirty = false;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * The verdict counts for a site, kept in the cache between reads.
     *
     * For the control panel navigation, which asks for them on every single page
     * load, badge or no badge. {@see self::verdictCounts()} is two queries, which
     * is two queries too many to hang off the chrome, so the answer is stored
     * under {@see self::CACHE_TAG_COUNTS} and cleared by the writes that move it:
     * a verdict landing on a URL, an author ignoring or restoring one, and an
     * element being deleted out from under its references. A short time to live
     * covers whatever else touches a row without saying so.
     *
     * @param int $siteId The site being read.
     * @return array<string, int> Verdict value to count, plus
     *                            `permanentRedirect` and `dismissed`, exactly as
     *                            {@see self::verdictCounts()} returns them.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function cachedVerdictCounts(int $siteId): array
    {
        $cache = Craft::$app->getCache();
        $key = ['link-audit', 'verdict-counts', $siteId];
        $cached = $cache->get($key);

        if (is_array($cached)) {
            /** @var array<string, int> $cached */
            return $cached;
        }

        $counts = $this->verdictCounts($siteId);

        $cache->set(
            $key,
            $counts,
            self::_COUNTS_TTL,
            new TagDependency(['tags' => self::CACHE_TAG_COUNTS]),
        );

        return $counts;
    }

    /**
     * What one element's links add up to, for the panel on its edit screen.
     *
     * The element is asked about as an owner as well as in its own right. A link
     * inside a Matrix block belongs to the block, and an author editing the page
     * has no idea the block is an element at all: what they want to be told is
     * that the page they are looking at is carrying a broken link.
     *
     * Counted distinct by URL rather than by reference row, because the same
     * address pasted into three fields on the one page is one thing to fix.
     *
     * @param int $elementId The element being edited.
     * @param int $siteId The site it is being edited on.
     * @param int $limit The most broken URLs to name.
     * @return array{total: int, checked: int, broken: int, lastChecked: DateTimeInterface|null, brokenUrls: array<int, array<string, mixed>>}
     *         The totals, when the last of them was asked about, and the broken
     *         ones worth naming.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function elementSummary(int $elementId, int $siteId, int $limit = 10): array
    {
        $rows = (new Query())
            ->select([
                'status' => 'u.status',
                'total' => 'COUNT(DISTINCT [[r.urlId]])',
                // The panel's header says when this page's links were last
                // asked about, and the answer is the most recent of them.
                'lastChecked' => 'MAX([[u.dateLastChecked]])',
            ])
            ->from(['r' => ReferenceRecord::tableName()])
            ->innerJoin(['u' => UrlRecord::tableName()], '[[u.id]] = [[r.urlId]]')
            ->where($this->_heldByElement($elementId, $siteId))
            ->groupBy(['u.status'])
            ->all();

        $total = 0;
        $pending = 0;
        $broken = 0;
        $lastChecked = null;

        foreach ($rows as $row) {
            $count = (int)$row['total'];
            $total += $count;

            if ((string)$row['status'] === UrlStatus::Pending->value) {
                $pending += $count;
            }

            if ((string)$row['status'] === UrlStatus::Broken->value) {
                $broken += $count;
            }

            $checked = $row['lastChecked'] !== null
                ? DateTimeHelper::toDateTime((string)$row['lastChecked'])
                : false;

            if ($checked instanceof DateTimeInterface && ($lastChecked === null || $checked > $lastChecked)) {
                $lastChecked = $checked;
            }
        }

        $brokenUrls = $broken === 0 ? [] : (new Query())
            ->select(['urlId' => 'u.id', 'url' => 'u.url', 'urlHash' => 'u.urlHash', 'httpStatus' => 'u.httpStatus'])
            ->distinct()
            ->from(['r' => ReferenceRecord::tableName()])
            ->innerJoin(['u' => UrlRecord::tableName()], '[[u.id]] = [[r.urlId]]')
            ->where($this->_heldByElement($elementId, $siteId))
            ->andWhere(['u.status' => UrlStatus::Broken->value])
            ->orderBy(['u.url' => SORT_ASC])
            ->limit($limit)
            ->all();

        $locations = $this->_urlLocationsOnElement($brokenUrls, $elementId, $siteId);

        foreach ($brokenUrls as $i => $brokenUrl) {
            $brokenUrls[$i]['httpStatusLabel'] = Verdict::httpStatusLabel(
                $brokenUrl['httpStatus'] !== null ? (int)$brokenUrl['httpStatus'] : null,
            );
            $brokenUrls[$i]['label'] = $this->urlLabel((string)$brokenUrl['url'], $siteId);
            $brokenUrls[$i]['shortLabel'] = $this->_panelLabel($brokenUrls[$i]['label']);
            $brokenUrls[$i]['blockId'] = $locations[(int)$brokenUrl['urlId']]['blockId'] ?? null;
            $brokenUrls[$i]['fieldHandle'] = $locations[(int)$brokenUrl['urlId']]['fieldHandle'] ?? null;
            $brokenUrls[$i]['rawHref'] = $locations[(int)$brokenUrl['urlId']]['rawHref'] ?? null;
            $brokenUrls[$i]['linkText'] = $locations[(int)$brokenUrl['urlId']]['linkText'] ?? null;
        }

        return [
            'total' => $total,
            // Anything still pending has been found but not yet asked about, so
            // saying it was checked would be a lie an author would catch.
            'checked' => $total - $pending,
            'broken' => $broken,
            'lastChecked' => $lastChecked,
            'brokenUrls' => $brokenUrls,
        ];
    }

    /**
     * What an element class is called on screen.
     *
     * Public because the export reads the same rows the report screens do, and
     * a second copy of this would drift from the labels the reader sees on the
     * list they exported from.
     *
     * @param string $class The stored element class.
     * @return string Its display name, or the class itself when the plugin that
     *                supplied it is no longer installed. A reference outlives
     *                its element type, so this really happens.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function elementTypeLabel(string $class): string
    {
        if (!class_exists($class) || !is_subclass_of($class, ElementInterface::class)) {
            return $class;
        }

        return $class::displayName();
    }

    /**
     * The element types that hold a URL with the given verdict, for the filter
     * menu.
     *
     * @param UrlStatus $status The verdict being listed.
     * @param int $siteId The site being read.
     * @return array<string, string> Element class to display name.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function elementTypeOptions(UrlStatus $status, int $siteId): array
    {
        $types = (new Query())
            ->select(['r.elementType'])
            ->distinct()
            ->from(['r' => ReferenceRecord::tableName()])
            ->innerJoin(['u' => UrlRecord::tableName()], '[[u.id]] = [[r.urlId]]')
            ->where(['r.siteId' => $siteId, 'u.status' => $status->value])
            ->orderBy(['r.elementType' => SORT_ASC])
            ->column();

        $options = [];

        foreach ($types as $type) {
            $options[(string)$type] = $this->elementTypeLabel((string)$type);
        }

        return $options;
    }

    /**
     * The name a content editor knows a reference's field by.
     *
     * The stored handle is developer vocabulary: an editor knows the field as
     * "Rich Text", not `richText`. And the global field name is not enough
     * either, because a field layout can override the label, and the override
     * is what the editor sees on the entry. So the layout of the element the
     * link sits on is asked first; a layout that hides the label altogether
     * answers with the block type's name instead, that being the only name the
     * editor has ever seen; the global field (by stored uid) stands in when
     * the layout cannot answer, the handle stands in when the field has since
     * been deleted, and null means the reference never came from a field at
     * all.
     *
     * Public for the same reason {@see self::elementTypeLabel()} is: the export
     * has to print the name the editor is looking for on screen, and a second
     * copy of this logic would drift from it.
     *
     * @param array<string, mixed> $row The stored reference row.
     * @param ElementInterface|null $element The element the reference sits on,
     *                                       when it could be loaded.
     * @return string|null The label the editor sees, or the best fallback, or
     *                     null when the reference has no field.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function fieldName(array $row, ?ElementInterface $element): ?string
    {
        $handle = $row['fieldHandle'] !== null ? (string)$row['fieldHandle'] : null;

        if ($handle === null) {
            return null;
        }

        if ($element !== null) {
            try {
                foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                    if ($field->handle !== $handle) {
                        continue;
                    }

                    // '__blank__' is Craft's way of saying the layout hides the
                    // label. The editor has never seen a name for this field,
                    // so for a field inside a block the block type's own name
                    // is the nearest thing to what they recognise.
                    if ($field->name !== '' && $field->name !== '__blank__') {
                        return $field->name;
                    }

                    $nested = $row['ownerElementId'] !== null
                        && (int)$row['ownerElementId'] !== (int)$row['elementId'];

                    if ($nested && $element instanceof Entry) {
                        return $element->getType()->name;
                    }

                    break;
                }
            } catch (Throwable) {
                // A layout that cannot be built is no reason to lose the row;
                // the global name below still answers.
            }
        }

        $uid = isset($row['fieldUid']) ? (string)$row['fieldUid'] : '';

        if ($uid !== '') {
            $field = Craft::$app->getFields()->getFieldByUid($uid);

            if ($field !== null) {
                return $field->name;
            }
        }

        return $handle;
    }

    /**
     * The hosts that hold a URL with the given verdict, for the filter menu.
     *
     * Each label carries the number of URLs the filter would leave, so a
     * reader can see where the trouble concentrates before choosing. The
     * count is URLs rather than places, because URLs are what the rows of the
     * filtered table are, and a dropdown should promise exactly what picking
     * it delivers.
     *
     * @param UrlStatus $status The verdict being listed.
     * @param int $siteId The site being read.
     * @return array<string, string> Host to labelled host, alphabetically, in
     *                               the shape Craft's select macro takes.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function hostOptions(UrlStatus $status, int $siteId): array
    {
        $rows = (new Query())
            ->select(['host' => 'u.host', 'total' => 'COUNT(*)'])
            ->from(['u' => UrlRecord::tableName()])
            ->where(['u.status' => $status->value])
            ->andWhere(['exists', $this->_referencedOnSite($siteId)])
            ->andWhere(['not', ['u.host' => '']])
            ->groupBy(['u.host'])
            ->orderBy(['u.host' => SORT_ASC])
            ->all();

        $options = [];

        foreach ($rows as $row) {
            $options[(string)$row['host']] = $row['host'] . ' (' . (int)$row['total'] . ')';
        }

        return $options;
    }

    /**
     * How many broken URLs on a site fall under each cause.
     *
     * Read as one row per response code and reason pair, which is a handful of
     * rows however big the site is, and sorted into causes here so the order
     * {@see BrokenCause::forVerdict()} applies is the only one there is.
     *
     * @param int $siteId The site being read.
     * @return array<string, int> Cause value to URL count, largest first, with
     *                            empty causes left out.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function brokenCauses(int $siteId): array
    {
        $rows = (new Query())
            ->select(['httpStatus' => 'u.httpStatus', 'reason' => 'u.reason', 'total' => 'COUNT(*)'])
            ->from(['u' => UrlRecord::tableName()])
            ->where(['u.status' => UrlStatus::Broken->value])
            ->andWhere(['exists', $this->_referencedOnSite($siteId)])
            ->groupBy(['u.httpStatus', 'u.reason'])
            ->all();

        $totals = [];

        foreach ($rows as $row) {
            $cause = BrokenCause::forVerdict(
                $row['httpStatus'] !== null ? (int)$row['httpStatus'] : null,
                $row['reason'] !== null ? (string)$row['reason'] : null,
            );
            $totals[$cause->value] = ($totals[$cause->value] ?? 0) + (int)$row['total'];
        }

        arsort($totals);

        return $totals;
    }

    /**
     * The causes behind a site's broken URLs, for the filter menu.
     *
     * Labelled with their counts the same way {@see self::hostOptions()} is.
     *
     * @param int $siteId The site being read.
     * @return array<string, string> Cause value to labelled cause, largest
     *                               first.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function causeOptions(int $siteId): array
    {
        $options = [];

        foreach ($this->brokenCauses($siteId) as $cause => $total) {
            $options[$cause] = BrokenCause::from($cause)->label() . ' (' . $total . ')';
        }

        return $options;
    }

    /**
     * Throws away every stored verdict count.
     *
     * Called by the writes that can move one. While a batch holds invalidation
     * back ({@see self::holdCountInvalidation()}), it is recorded and done once
     * when the batch lets go, so the badges' cache isn't kept permanently cold
     * during a scan.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function invalidateCounts(): void
    {
        if ($this->_countsHeld > 0) {
            $this->_countsDirty = true;

            return;
        }

        TagDependency::invalidate(Craft::$app->getCache(), self::CACHE_TAG_COUNTS);
    }

    /**
     * Holds count invalidation back until {@see self::releaseCountInvalidation()}.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0-beta.8
     */
    public function holdCountInvalidation(): void
    {
        $this->_countsHeld++;
    }

    /**
     * Lets go of a hold, invalidating once if anything asked for it meanwhile.
     *
     * @param bool $all Whether to drop every hold, for when a job ended without
     *                  releasing its own.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0-beta.8
     */
    public function releaseCountInvalidation(bool $all = false): void
    {
        $this->_countsHeld = $all ? 0 : max(0, $this->_countsHeld - 1);

        if ($this->_countsHeld === 0 && $this->_countsDirty) {
            $this->_countsDirty = false;
            $this->invalidateCounts();
        }
    }

    /**
     * The last scan to finish, whether it ran to the end or was stopped.
     *
     * A cancelled run counts. Everything it read and checked before it was
     * stopped is on the report, so pretending nothing has been scanned would
     * misdescribe every screen that leans on this answer.
     *
     * @return array<string, mixed>|null The scan row with its duration worked
     *                                   out, or null when nothing has finished
     *                                   yet.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function latestScan(): ?array
    {
        $row = (new Query())
            ->from([ScanRecord::tableName()])
            ->where(['status' => [ScanStatus::Complete->value, ScanStatus::Cancelled->value]])
            // One page reread from the edit screen, or the check that follows
            // it, isn't a scan of the site.
            ->andWhere(['mode' => [ScanMode::Full->value, ScanMode::Incremental->value]])
            ->orderBy(['dateFinished' => SORT_DESC, 'id' => SORT_DESC])
            ->one();

        return is_array($row) ? $this->_withDuration($row) : null;
    }

    /**
     * The sites the signed-in user may read a report for.
     *
     * A report is content, so the fence is the one Craft puts around content:
     * the sites the user may edit. The view permission says whether somebody may
     * read the reports at all, not which sites' content they are entitled to.
     * The control panel and the MCP tools both read the reports, so both ask
     * here.
     *
     * @return Site[] The sites, empty when the user may edit none.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function readableSites(): array
    {
        return array_values(Craft::$app->getSites()->getEditableSites());
    }

    /**
     * How many places point at a URL.
     *
     * @param int $urlId The URL row.
     * @param int[] $siteIds The sites to count references on.
     * @return int The count.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function referenceCount(int $urlId, array $siteIds): int
    {
        return (int)(new Query())
            ->from([ReferenceRecord::tableName()])
            ->where(['urlId' => $urlId, 'siteId' => $siteIds])
            ->count();
    }

    /**
     * How many places point at a URL on each of the given sites.
     *
     * @param int $urlId The URL row.
     * @param int[] $siteIds The sites to count references on.
     * @return array<int, int> Site id to count, with sites that have none left
     *                         out.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function referenceCountsBySite(int $urlId, array $siteIds): array
    {
        $rows = (new Query())
            ->select(['siteId', 'total' => 'COUNT(*)'])
            ->from([ReferenceRecord::tableName()])
            ->where(['urlId' => $urlId, 'siteId' => $siteIds])
            ->groupBy(['siteId'])
            ->all();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int)$row['siteId']] = (int)$row['total'];
        }

        return $counts;
    }

    /**
     * The URL rows among these ids that something on the given sites points at.
     *
     * The fence for a bulk action. An id posted for a URL only referenced on
     * another site drops out here without a word, the same as an id that names
     * nothing.
     *
     * @param int[] $urlIds The URL rows asked about.
     * @param int[] $siteIds The sites the reader may see.
     * @return array<int, array{id: int, urlHash: string, status: string}> The
     *                                                                     rows.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function readableUrls(array $urlIds, array $siteIds): array
    {
        if ($urlIds === [] || $siteIds === []) {
            return [];
        }

        $references = (new Query())
            ->from(['r' => ReferenceRecord::tableName()])
            ->where('[[r.urlId]] = [[u.id]]')
            ->andWhere(['r.siteId' => $siteIds]);

        $rows = (new Query())
            ->select(['u.id', 'u.urlHash', 'u.status'])
            ->from(['u' => UrlRecord::tableName()])
            ->where(['u.id' => $urlIds])
            ->andWhere(['exists', $references])
            ->all();

        return array_map(static fn(array $row): array => [
            'id' => (int)$row['id'],
            'urlHash' => (string)$row['urlHash'],
            'status' => (string)$row['status'],
        ], $rows);
    }

    /**
     * Every place a URL appears, with the element each one belongs to.
     *
     * The element loaded is the owner, not the element the link was found in: a
     * link inside a Matrix block belongs to the block for storage purposes and
     * to the entry for editing purposes, and an author offered an Edit link to a
     * nested entry gets a page they cannot open.
     *
     * @param int $urlId The URL row.
     * @param int[] $siteIds The sites to read references on.
     * @param User|null $user The user the Edit links are for. Nobody gets a link
     *                        to an element they may not view.
     * @param int $limit The most rows to return.
     * @return array<int, array<string, mixed>> The references, each with its
     *                                          `element`, `editUrl` and the
     *                                          stored row's own columns.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function references(int $urlId, array $siteIds, ?User $user = null, int $limit = self::MAX_REFERENCES): array
    {
        $rows = (new Query())
            ->from([ReferenceRecord::tableName()])
            ->where(['urlId' => $urlId, 'siteId' => $siteIds])
            ->orderBy(['siteId' => SORT_ASC, 'id' => SORT_ASC])
            ->limit($limit)
            ->all();

        $elements = Craft::$app->getElements();
        $references = [];

        foreach ($rows as $row) {
            $siteId = (int)$row['siteId'];
            $ownerId = $row['ownerElementId'] !== null
                ? (int)$row['ownerElementId']
                : (int)$row['elementId'];

            // The owner's class is not stored, only the nested element's, so
            // Craft is left to look it up. That costs a query per row, which is
            // what the row limit is for.
            $element = $elements->getElementById($ownerId, null, $siteId);
            // No user means a trusted caller, such as the console export.
            $canView = $element !== null && ($user === null || $element->canView($user));

            // The field label has to come off the element the link actually
            // sits on: a layout can override a field's label, and the override
            // is the only name a content editor has ever seen.
            $fieldElement = (int)$row['elementId'] === $ownerId
                ? $element
                : $elements->getElementById((int)$row['elementId'], null, $siteId);
            $nested = $row['ownerElementId'] !== null
                && (int)$row['ownerElementId'] !== (int)$row['elementId'];

            // The block's own type name, icon and colour, so the screen can say
            // which block on the page to open rather than only that there is
            // one. Its entry type carries what the author sees on the block's
            // header.
            $blockType = null;
            $blockIcon = null;
            $blockColor = null;

            if ($nested && $fieldElement instanceof Entry) {
                try {
                    $type = $fieldElement->getType();
                    $blockType = $type->name;
                    $blockIcon = $type->getIcon();
                    $blockColor = $type->getColor()?->value;
                } catch (Throwable) {
                    // A block whose type is gone still names its page and field.
                }
            }

            // A Content Block has no entry type of its own: the field holding it
            // is the name an author sees around it.
            if ($nested && class_exists(ContentBlock::class) && $fieldElement instanceof ContentBlock) {
                $blockType = $fieldElement->getField()->name;
            }

            // A page this user can't open is said to exist and nothing more: its
            // title, block, field and link text all come from content they
            // aren't allowed to read.
            if ($element !== null && !$canView) {
                $references[] = [
                    'element' => null,
                    'hidden' => true,
                    'elementType' => $this->elementTypeLabel((string)$row['elementType']),
                    'editUrl' => null,
                    'fieldHandle' => null,
                    'fieldName' => null,
                    'blockType' => null,
                    'blockIcon' => null,
                    'blockColor' => null,
                    'linkText' => null,
                    'nested' => false,
                    'rawHref' => null,
                    'site' => Craft::$app->getSites()->getSiteById($siteId),
                    'source' => (string)$row['source'],
                ];

                continue;
            }

            $references[] = [
                'element' => $element,
                'hidden' => false,
                'elementType' => $this->elementTypeLabel((string)$row['elementType']),
                'editUrl' => $canView ? $this->referenceEditUrl($element, $row, $fieldElement, precise: true) : null,
                'fieldHandle' => $row['fieldHandle'] !== null ? (string)$row['fieldHandle'] : null,
                'fieldName' => $this->fieldName($row, $fieldElement),
                'blockType' => $blockType,
                'blockIcon' => $blockIcon,
                'blockColor' => $blockColor,
                'linkText' => $row['linkText'] !== null ? (string)$row['linkText'] : null,
                'nested' => $nested,
                'rawHref' => $row['rawHref'] !== null ? (string)$row['rawHref'] : null,
                'site' => Craft::$app->getSites()->getSiteById($siteId),
                'source' => (string)$row['source'],
            ];
        }

        return $references;
    }

    /**
     * The scan that is running now, if one is.
     *
     * @return array<string, mixed>|null The scan row, or null when nothing is
     *                                   running.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function runningScan(): ?array
    {
        $row = (new Query())
            ->from([ScanRecord::tableName()])
            ->where([
                'status' => [
                    ScanStatus::Queued->value,
                    ScanStatus::Extracting->value,
                    ScanStatus::Checking->value,
                ],
            ])
            // Same staleness rule as the start guard, so a run whose worker
            // died stops being polled.
            ->andWhere(['>', 'dateUpdated', Db::prepareDateForDb(
                DateTimeHelper::now()->modify('-' . ScanService::ABANDONED_AFTER_MINUTES . ' minutes'),
            )])
            ->orderBy(['id' => SORT_DESC])
            ->one();

        return is_array($row) ? $row : null;
    }

    /**
     * What each source of a link is called on screen.
     *
     * One map, read by the filter menus on the list screens and by the export,
     * so a column and the filter above it cannot end up calling the same thing
     * by two different names.
     *
     * @return array<string, string> Source handle to label.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function sourceOptions(): array
    {
        return [
            ExtractedLink::SOURCE_FIELD => Craft::t('link-audit', 'A field'),
            ExtractedLink::SOURCE_NAV => Craft::t('link-audit', 'A navigation'),
            ExtractedLink::SOURCE_RENDERED => Craft::t('link-audit', 'A page template'),
        ];
    }

    /**
     * The hosts with the most broken URLs on a site.
     *
     * @param int $siteId The site being read.
     * @param int $limit How many hosts to return.
     * @return array<int, array{host: string, total: int}> The hosts, worst
     *                                                     first.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function topHosts(int $siteId, int $limit = 5): array
    {
        $rows = (new Query())
            ->select(['host' => 'u.host', 'total' => 'COUNT(*)'])
            ->from(['u' => UrlRecord::tableName()])
            ->where(['u.status' => UrlStatus::Broken->value])
            ->andWhere(['exists', $this->_referencedOnSite($siteId)])
            // Element-link stand-ins carry no host at all, and a hosts table
            // with a nameless row in it reads as a rendering bug. Their
            // brokenness is already on the tiles and the Broken list.
            ->andWhere(['not', ['u.host' => '']])
            ->groupBy(['u.host'])
            ->orderBy(['total' => SORT_DESC, 'host' => SORT_ASC])
            ->limit($limit)
            ->all();

        return array_map(
            static fn(array $row): array => [
                'host' => (string)$row['host'],
                'total' => (int)$row['total'],
            ],
            $rows,
        );
    }

    /**
     * How many broken URLs on a site point at this installation's own sites.
     *
     * For the Where to start pane. An internal broken link is the one kind an
     * editor can always fix without waiting on anybody else, so it is the
     * first suggestion the pane makes.
     *
     * @param int $siteId The site being read.
     * @return int The count.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function internalBrokenCount(int $siteId): int
    {
        return (int)(new Query())
            ->from(['u' => UrlRecord::tableName()])
            ->where(['u.status' => UrlStatus::Broken->value, 'u.isInternal' => true])
            ->andWhere(['exists', $this->_referencedOnSite($siteId)])
            ->count();
    }

    /**
     * How many of a site's broken URLs were still working at a given moment.
     *
     * For the Where to start pane. A link that was answering last week and is
     * broken now is a fresh regression, a much shorter list than everything
     * that has ever broken and the one most worth catching early. Counted off
     * the last time each URL was known to work, not off when it last failed:
     * every recheck of a broken URL stamps the failure date again, so "failed
     * recently" describes the whole backlog and says nothing.
     *
     * @param int $siteId The site being read.
     * @param DateTimeInterface $workedSince Count URLs last known working at or
     *                                       after this moment.
     * @return int The count.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function recentlyBrokenCount(int $siteId, DateTimeInterface $workedSince): int
    {
        return (int)(new Query())
            ->from(['u' => UrlRecord::tableName()])
            ->where(['u.status' => UrlStatus::Broken->value])
            ->andWhere(['>=', 'u.dateLastOk', Db::prepareDateForDb($workedSince)])
            ->andWhere(['exists', $this->_referencedOnSite($siteId)])
            ->count();
    }

    /**
     * How many of a site's broken URLs the report first met after a given
     * moment.
     *
     * For the Where to start pane, and it is the other kind of new to
     * {@see self::recentlyBrokenCount()}: not a link that stopped working, but
     * an address the scanner had never seen before, from content just added or
     * a source just switched on. The two cannot overlap, since a URL first
     * seen after the moment has no earlier working answer to its name.
     *
     * @param int $siteId The site being read.
     * @param DateTimeInterface $since Count URLs first seen at or after this
     *                                 moment.
     * @return int The count.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function firstSeenBrokenCount(int $siteId, DateTimeInterface $since): int
    {
        return (int)(new Query())
            ->from(['u' => UrlRecord::tableName()])
            ->where(['u.status' => UrlStatus::Broken->value])
            ->andWhere(['>=', 'u.dateFirstSeen', Db::prepareDateForDb($since)])
            ->andWhere(['exists', $this->_referencedOnSite($siteId)])
            ->count();
    }

    /**
     * The broken URLs sitting in the most places on a site.
     *
     * For the Where to start pane, and it is the dedupe paying out: one address
     * carried by three hundred entries is one fix, so the handful of URLs at
     * the top of this list clear more of the report than any amount of working
     * down it row by row. Ordered by how many places each appears in, counted
     * in the same site scope everything else on the Overview is.
     *
     * The label is the URL itself, except for a stand-in `element:<id>` or
     * `relation:<id>` row, where it is the target element's own title: the
     * stand-in is a storage key, and a storage key on a pane telling an editor
     * where to start is a row they cannot act on.
     *
     * @param int $siteId The site being read.
     * @param int $limit How many URLs to return.
     * @return array<int, array{url: string, urlHash: string, label: string, places: int, pages: int}>
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function topBrokenByPlaces(int $siteId, int $limit = 5): array
    {
        $rows = (new Query())
            ->select([
                'url' => 'u.url',
                'urlHash' => 'u.urlHash',
                'places' => 'COUNT(r.id)',
                'pages' => 'COUNT(DISTINCT COALESCE([[r.ownerElementId]], [[r.elementId]]))',
            ])
            ->from(['u' => UrlRecord::tableName()])
            ->innerJoin(['r' => ReferenceRecord::tableName()], '[[r.urlId]] = [[u.id]]')
            ->where(['u.status' => UrlStatus::Broken->value, 'r.siteId' => $siteId])
            ->groupBy(['u.id', 'u.url', 'u.urlHash'])
            ->orderBy(['places' => SORT_DESC, 'u.id' => SORT_ASC])
            ->limit($limit)
            ->all();

        return array_map(
            fn(array $row): array => [
                'url' => (string)$row['url'],
                'urlHash' => (string)$row['urlHash'],
                'label' => $this->urlLabel((string)$row['url'], $siteId),
                'places' => (int)$row['places'],
                'pages' => (int)$row['pages'],
            ],
            $rows,
        );
    }

    /**
     * Where one reference sits on its page, for the edit screen to scroll to.
     *
     * The answer behind a `#la-ref-<id>` fragment: the block or field to land
     * on, plus the raw href and link text that let the exact anchor be picked
     * out inside a big field. Carries the reference's site so the caller can
     * fence who is asking before handing any of it over.
     *
     * @param int $referenceId The reference row.
     * @return array{siteId: int, blockId: int|null, fieldHandle: string|null, rawHref: string|null, linkText: string|null}|null
     *         The location, or null when no such reference exists.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function referenceLocation(int $referenceId): ?array
    {
        $row = (new Query())
            ->select(['elementId', 'ownerElementId', 'siteId', 'fieldHandle', 'rawHref', 'linkText'])
            ->from([ReferenceRecord::tableName()])
            ->where(['id' => $referenceId])
            ->one();

        if (!is_array($row)) {
            return null;
        }

        $siteId = (int)$row['siteId'];
        $refElementId = (int)$row['elementId'];

        // Only for someone who can open the page the link sits on.
        $ownerId = $row['ownerElementId'] !== null ? (int)$row['ownerElementId'] : $refElementId;
        $owner = Craft::$app->getElements()->getElementById($ownerId, null, $siteId);
        $user = Craft::$app->getUser()->getIdentity();

        if ($owner === null || $user === null || !$owner->canView($user)) {
            return null;
        }

        $nested = $row['ownerElementId'] !== null && (int)$row['ownerElementId'] !== $refElementId;
        $blockId = null;
        $fieldHandle = $row['fieldHandle'] !== null ? (string)$row['fieldHandle'] : null;

        if ($nested) {
            ['blockId' => $blockId, 'fieldHandle' => $fieldHandle] = $this->_nestedLocation(
                Craft::$app->getElements()->getElementById($refElementId, null, $siteId),
                $refElementId,
            );
        }

        return [
            'siteId' => $siteId,
            'blockId' => $blockId,
            'fieldHandle' => $fieldHandle,
            'rawHref' => $row['rawHref'] !== null ? (string)$row['rawHref'] : null,
            'linkText' => $row['linkText'] !== null ? (string)$row['linkText'] : null,
        ];
    }

    /**
     * What a stand-in row is called once its target can no longer be loaded.
     *
     * The stand-in keeps only the target's ID, so the element type comes from
     * the raw href of one of the row's references: a reference tag such as
     * `{entry:123@1:url}` names its type by ref handle. A Link field or a
     * relation leaves no tag behind, and is named without a type.
     *
     * @param string $url The stand-in URL.
     * @param int $elementId The target element's ID.
     * @return string The label.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.1
     */
    private function _missingTargetLabel(string $url, int $elementId): string
    {
        $rawHref = (new Query())
            ->select(['r.rawHref'])
            ->from(['r' => ReferenceRecord::tableName()])
            ->innerJoin(['u' => UrlRecord::tableName()], '[[u.id]] = [[r.urlId]]')
            ->where(['u.urlHash' => UrlNormaliser::hash($url)])
            ->andWhere(['not', ['r.rawHref' => null]])
            ->scalar();

        $rawHref = is_string($rawHref) ? rawurldecode($rawHref) : '';

        if (preg_match('/^\{(?P<refHandle>\w+):/', $rawHref, $matches) === 1) {
            $elementType = Craft::$app->getElements()->getElementTypeByRefHandle($matches['refHandle']);

            if ($elementType !== null) {
                return Craft::t('link-audit', 'Missing {type} (ID {id})', [
                    'type' => $elementType::lowerDisplayName(),
                    'id' => $elementId,
                ]);
            }
        }

        return Craft::t('link-audit', 'Missing element (ID {id})', ['id' => $elementId]);
    }

    /**
     * A URL label cut down to the width of the links panel.
     *
     * The panel is a narrow column, and cutting a URL's tail off cuts off the
     * part that tells two links apart: the scheme and the host eat the room
     * and every internal link ends up reading the same. So a URL on one of
     * this installation's own sites drops its origin and shows its path, and
     * anything still too long is shortened in the middle, keeping the start
     * and the end, which are the parts a person recognises. An element
     * title passes through with the middle shortening alone.
     *
     * @param string $label The full label.
     * @return string The label for a narrow column.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _panelLabel(string $label): string
    {
        $parts = parse_url($label);
        $host = isset($parts['host']) ? strtolower((string)$parts['host']) : null;

        if ($host !== null && in_array($host, $this->_siteHosts(), true)) {
            $path = (string)($parts['path'] ?? '/');
            $query = isset($parts['query']) ? '?' . (string)$parts['query'] : '';
            $label = ($path === '' ? '/' : $path) . $query;
        }

        if (mb_strlen($label) <= 44) {
            return $label;
        }

        return mb_substr($label, 0, 26) . '…' . mb_substr($label, -17);
    }

    /**
     * The hosts this installation's sites answer on.
     *
     * @return string[] The hosts, lowercased.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _siteHosts(): array
    {
        if ($this->_siteHostsMemo !== null) {
            return $this->_siteHostsMemo;
        }

        $hosts = [];

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $host = parse_url((string)$site->getBaseUrl(), PHP_URL_HOST);

            if (is_string($host) && $host !== '') {
                $hosts[] = strtolower($host);
            }
        }

        return $this->_siteHostsMemo = array_values(array_unique($hosts));
    }

    /**
     * Where on an element each of a set of URLs sits, for scrolling to it.
     *
     * One location per URL, the first reference found: a URL sitting in three
     * fields on the one page still only needs somewhere to start. A link at
     * the top level names its field; a link inside a Matrix block names the
     * block's id and the Matrix field holding it, so the edit screen can fall
     * back to the field when the block cannot be found, a draft's copy of the
     * page for instance.
     *
     * @param array<int, array<string, mixed>> $urlRows Rows carrying a `urlId`.
     * @param int $elementId The element the panel is on.
     * @param int $siteId The site it is being edited on.
     * @return array<int, array{blockId: int|null, fieldHandle: string|null, rawHref: string|null, linkText: string|null}>
     *         URL id to its location. The raw href and link text are what the
     *         edit screen can find the anchor itself by, inside a field too
     *         big for a field-level highlight to say much.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _urlLocationsOnElement(array $urlRows, int $elementId, int $siteId): array
    {
        $urlIds = array_values(array_unique(array_map(
            static fn(array $row): int => (int)$row['urlId'],
            $urlRows,
        )));

        if ($urlIds === []) {
            return [];
        }

        $rows = (new Query())
            ->select([
                'urlId' => 'r.urlId',
                'elementId' => 'r.elementId',
                'fieldHandle' => 'r.fieldHandle',
                'rawHref' => 'r.rawHref',
                'linkText' => 'r.linkText',
            ])
            ->from(['r' => ReferenceRecord::tableName()])
            ->where($this->_heldByElement($elementId, $siteId))
            ->andWhere(['r.urlId' => $urlIds])
            ->orderBy(['r.id' => SORT_ASC])
            ->all();

        $elements = Craft::$app->getElements();
        $locations = [];

        foreach ($rows as $row) {
            $urlId = (int)$row['urlId'];

            if (isset($locations[$urlId])) {
                continue;
            }

            $refElementId = (int)$row['elementId'];
            $location = [
                'blockId' => null,
                'fieldHandle' => $row['fieldHandle'] !== null ? (string)$row['fieldHandle'] : null,
                'rawHref' => $row['rawHref'] !== null ? (string)$row['rawHref'] : null,
                'linkText' => $row['linkText'] !== null ? (string)$row['linkText'] : null,
            ];

            if ($refElementId !== $elementId) {
                $nestedLocation = $this->_nestedLocation(
                    $elements->getElementById($refElementId, null, $siteId),
                    $refElementId,
                );
                $location['blockId'] = $nestedLocation['blockId'];
                $location['fieldHandle'] = $nestedLocation['fieldHandle'];
            }

            $locations[$urlId] = $location;
        }

        return $locations;
    }

    /**
     * Where a link held by a nested element sits on its owner's edit screen.
     *
     * A Matrix entry is drawn as a block of its own, found by its id, with the
     * Matrix field's handle to fall back on. A Content Block is drawn inline in
     * its field with no block around it, so the field is the only target.
     *
     * @param ElementInterface|null $nested The nested element, if it still exists.
     * @param int $nestedId Its id.
     * @return array{blockId: int|null, fieldHandle: string|null} The block to
     *         look for and the field to fall back on.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _nestedLocation(?ElementInterface $nested, int $nestedId): array
    {
        if (class_exists(ContentBlock::class) && $nested instanceof ContentBlock) {
            return ['blockId' => null, 'fieldHandle' => $nested->getField()->handle];
        }

        return [
            'blockId' => $nestedId,
            'fieldHandle' => $nested instanceof Entry && $nested->fieldId !== null
                ? Craft::$app->getFields()->getFieldById((int)$nested->fieldId)?->handle
                : null,
        ];
    }

    /**
     * The Edit link for a reference, aimed at the field where it can be aimed.
     *
     * A link in a top-level field gets a `#la-field-<handle>` fragment, and a
     * link inside a Matrix block a `#la-block-<id>` one; the plugin's own
     * script on the edit screen turns either into a scroll to the spot with a
     * highlight on it. The fragments are the plugin's rather than bare
     * `#fields-...` anchors because Craft's element editor rewrites the URL as
     * it boots, and a native anchor neither survives that reliably nor
     * highlights what it lands on.
     *
     * Best effort by design, both ways: a field on a tab that is not open has
     * no matching id at the top of the page, a block inside a provisional
     * draft can carry a different id than the one the scan recorded, and an
     * unmatched fragment simply leaves the reader at the top, exactly where
     * the link took them before.
     *
     * Public for the same reason {@see self::elementTypeLabel()} is: the CSV
     * export writes the same Edit link the detail screen offers, and a second
     * copy of the fragment logic would drift.
     *
     * A precise link carries `#la-ref-<id>` instead, naming the reference row
     * itself: the script on the edit screen asks the reference-location
     * endpoint where that reference sits, anchor text and raw href included,
     * and lands on the very anchor rather than the field around it. Only the
     * control panel's own screens ask for precision, since following it needs
     * a signed-in reader the endpoint will answer; a CSV opened by anybody
     * keeps the plainer fragment that works without asking the server.
     *
     * @param ElementInterface $element The owner element being edited.
     * @param array<string, mixed> $row The reference row.
     * @param ElementInterface|null $fieldElement The element the link is stored
     *                                            on, when the caller has it.
     *                                            For a nested link it names the
     *                                            Matrix field to fall back to
     *                                            when the block itself cannot
     *                                            be found on the page.
     * @param bool $precise Whether to name the reference row for the edit
     *                      screen to resolve, rather than the field or block.
     * @return string|null The edit URL, or null when the element has none.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function referenceEditUrl(
        ElementInterface $element,
        array $row,
        ?ElementInterface $fieldElement = null,
        bool $precise = false,
    ): ?string {
        $editUrl = $element->getCpEditUrl();

        if ($editUrl === null) {
            return null;
        }

        if ($precise && isset($row['id'])) {
            return $editUrl . '#la-ref-' . (int)$row['id'];
        }

        $fieldHandle = $row['fieldHandle'] !== null ? trim((string)$row['fieldHandle']) : '';
        $nested = $row['ownerElementId'] !== null
            && (int)$row['ownerElementId'] !== (int)$row['elementId'];

        // A Content Block is drawn inside its field on the page rather than as a
        // block of its own, so the field around it is where to land.
        if ($nested && class_exists(ContentBlock::class) && $fieldElement instanceof ContentBlock) {
            return $editUrl . '#la-field-' . $fieldElement->getField()->handle;
        }

        if ($nested) {
            $matrixHandle = $fieldElement instanceof Entry && $fieldElement->fieldId !== null
                ? Craft::$app->getFields()->getFieldById((int)$fieldElement->fieldId)?->handle
                : null;

            return $editUrl . '#la-block-' . (int)$row['elementId']
                . ($matrixHandle !== null ? '--' . $matrixHandle : '');
        }

        if ($fieldHandle === '') {
            return $editUrl;
        }

        // The plugin's own fragment rather than a bare #fields-... anchor, so
        // the scroller on the edit screen handles it: a native anchor scrolls
        // without the highlight, and only when it survives the URL rewrite the
        // element editor makes as it boots.
        return $editUrl . '#la-field-' . $fieldHandle;
    }

    /**
     * What a stored URL is called when it is shown to a person.
     *
     * The URL itself, except for a stand-in `element:<id>` or `relation:<id>`
     * row, which is answered with the target element's own title: the stand-in
     * is a storage key for a link whose target has no URL, and a storage key
     * names nothing an editor recognises. A target that cannot be loaded any
     * more, usually because it was deleted, is named by its ID and by the
     * element type its reference tag asked for, see
     * {@see self::_missingTargetLabel()}.
     *
     * @param string $url The stored URL.
     * @param int $siteId The site being read.
     * @return string The label.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function urlLabel(string $url, int $siteId): string
    {
        $standInScheme = ExtractedLink::standInScheme($url);

        if ($standInScheme === null) {
            return $url;
        }

        $elementId = (int)substr($url, strlen($standInScheme) + 1);
        $element = Craft::$app->getElements()->getElementById($elementId, null, $siteId);

        if ($element !== null) {
            return $element->getUiLabel();
        }

        return $this->_missingTargetLabel($url, $elementId);
    }

    /**
     * The pages carrying the most broken links on a site.
     *
     * Grouped by the owning element rather than the element the link was found
     * in, so five broken links spread across a page's Matrix blocks read as one
     * page with five problems, which is how an author thinks about it.
     *
     * @param int $siteId The site being read.
     * @param int $limit How many pages to return.
     * @return array<int, array{element: ElementInterface|null, hidden: bool, elementId: int, total: int}>
     *         The pages, worst first.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function topPages(int $siteId, int $limit = 5): array
    {
        $owner = 'COALESCE([[r.ownerElementId]], [[r.elementId]])';

        $rows = (new Query())
            ->select(['elementId' => $owner, 'total' => "COUNT(DISTINCT [[r.urlId]])"])
            ->from(['r' => ReferenceRecord::tableName()])
            ->innerJoin(['u' => UrlRecord::tableName()], '[[u.id]] = [[r.urlId]]')
            ->where(['r.siteId' => $siteId, 'u.status' => UrlStatus::Broken->value])
            ->groupBy([$owner])
            ->orderBy(['total' => SORT_DESC])
            ->limit($limit)
            ->all();

        $elements = Craft::$app->getElements();
        $user = Craft::$app->getUser()->getIdentity();
        $pages = [];

        foreach ($rows as $row) {
            $elementId = (int)$row['elementId'];
            $element = $elements->getElementById($elementId, null, $siteId);
            $hidden = $element !== null && $user !== null && !$element->canView($user);

            $pages[] = [
                'element' => $hidden ? null : $element,
                'hidden' => $hidden,
                'elementId' => $elementId,
                'total' => (int)$row['total'],
            ];
        }

        return $pages;
    }

    /**
     * How many pages on a site carry at least one broken link.
     *
     * Counted by the owning page, the same way {@see self::topPages()} groups,
     * so a page with broken links in three Matrix blocks counts once.
     *
     * @param int $siteId The site being read.
     * @return int The count.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function brokenPageCount(int $siteId): int
    {
        return (int)(new Query())
            ->from(['r' => ReferenceRecord::tableName()])
            ->innerJoin(['u' => UrlRecord::tableName()], '[[u.id]] = [[r.urlId]]')
            ->where(['r.siteId' => $siteId, 'u.status' => UrlStatus::Broken->value])
            ->count('DISTINCT COALESCE([[r.ownerElementId]], [[r.elementId]])');
    }

    /**
     * The pages to fix first on a site, each with the first of its broken links.
     *
     * The Overview's fix list. An editor fixes a page, not an address, so the
     * list is the pages with the most broken links, each naming a few of them.
     * A page the reader can't view, or one that no longer exists, keeps its
     * place and count but names no links.
     *
     * @param int $siteId The site being read.
     * @param int $limit How many pages to return.
     * @param int $linksPerPage How many broken links to name on each page.
     * @return array<int, array{element: ElementInterface|null, hidden: bool, elementId: int, total: int, links: array<int, array<string, mixed>>}>
     *         The pages, worst first.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function pagesToFix(int $siteId, int $limit = 5, int $linksPerPage = 3): array
    {
        $pages = [];

        foreach ($this->topPages($siteId, $limit) as $page) {
            $page['links'] = $page['element'] !== null
                ? $this->elementSummary($page['elementId'], $siteId, $linksPerPage)['brokenUrls']
                : [];
            $pages[] = $page;
        }

        return $pages;
    }

    /**
     * The first few pages carrying each of a set of URLs on one site, and how
     * many pages carry each in all.
     *
     * For the list screens, which name the pages next to each address so the
     * reader can go straight to one without opening the address first. A link
     * inside a nested entry is credited to the page that owns it, since that is
     * what an author opens to fix it. A page the reader can't view is counted
     * but not named.
     *
     * @param int[] $urlIds The URL rows on the current page of the list.
     * @param int $siteId The site being read.
     * @param User|null $user The reader, or null to skip the view check.
     * @param int $perUrl How many pages to name per URL.
     * @return array<int, array{pages: int, named: array<int, array{label: string, editUrl: string|null}>, hidden: int}>
     *         Keyed by URL id.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function placeSamples(array $urlIds, int $siteId, ?User $user, int $perUrl = 2): array
    {
        if ($urlIds === []) {
            return [];
        }

        $pairs = (new Query())
            ->select(['urlId' => 'r.urlId', 'pageId' => 'COALESCE([[r.ownerElementId]], [[r.elementId]])'])
            ->distinct()
            ->from(['r' => ReferenceRecord::tableName()])
            ->where(['r.siteId' => $siteId, 'r.urlId' => $urlIds]);

        // Numbered per URL in the database, so an address in a site-wide footer
        // returns two rows rather than one per page of the site.
        $rows = (new Query())
            ->select(['urlId', 'pageId', 'total'])
            ->from([
                'x' => (new Query())
                    ->select([
                        'urlId' => 'p.urlId',
                        'pageId' => 'p.pageId',
                        'rn' => new Expression('ROW_NUMBER() OVER (PARTITION BY [[p.urlId]] ORDER BY [[p.pageId]])'),
                        'total' => new Expression('COUNT(*) OVER (PARTITION BY [[p.urlId]])'),
                    ])
                    ->from(['p' => $pairs]),
            ])
            ->where(['<=', 'rn', $perUrl])
            ->orderBy(['urlId' => SORT_ASC, 'pageId' => SORT_ASC])
            ->all();

        $elements = $this->_elementsById(array_map('intval', array_column($rows, 'pageId')), $siteId);
        $samples = [];

        foreach ($rows as $row) {
            $urlId = (int)$row['urlId'];
            $samples[$urlId] ??= ['pages' => (int)$row['total'], 'named' => [], 'hidden' => 0];
            $element = $elements[(int)$row['pageId']] ?? null;

            if ($element === null || ($user !== null && !$element->canView($user))) {
                $samples[$urlId]['hidden']++;

                continue;
            }

            $samples[$urlId]['named'][] = [
                'label' => $element->getUiLabel(),
                'editUrl' => $element->getCpEditUrl(),
            ];
        }

        return $samples;
    }

    /**
     * One URL row, by the hash the control panel addresses it with.
     *
     * The hash rather than the id, because the id is a per install auto
     * increment and the hash is the URL itself: a link to a report page means
     * the same URL on staging as it does on production.
     *
     * @param string $hash The sha1 of the normalised URL.
     * @return array<string, mixed>|null The row, or null when no such URL has
     *                                   been seen.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function urlByHash(string $hash): ?array
    {
        $row = (new Query())
            ->from([UrlRecord::tableName()])
            ->where(['urlHash' => $hash])
            ->one();

        return is_array($row) ? $row : null;
    }

    /**
     * How many URLs a list screen would hold, without reading any of them.
     *
     * For the screens themselves, which want the number up front so they can
     * offer a proper empty state rather than an empty table with a paginator
     * under it. Asking {@see self::urlTable()} for one row to read its total off
     * would pay for the whole sort, including the correlated reference count,
     * only to throw the row away again.
     *
     * @param UrlStatus $status The verdict to count.
     * @param int $siteId The site being read.
     * @param array<string, mixed> $filters Any of `host`, `elementType`,
     *                                      `source`, `permanent`, `cause`, `internal` and `search`.
     * @return int The count.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function urlCount(UrlStatus $status, int $siteId, array $filters = []): int
    {
        return (int)$this->_urlQuery($status, $siteId, $filters)->count();
    }

    /**
     * A page of URLs holding one verdict, for a list screen.
     *
     * The default sort is the last checked date rather than the reference count,
     * and that is a performance decision rather than an editorial one. The
     * reference count is a correlated subquery: sorting on it runs that subquery
     * for every row the filters match and then sorts the lot in a temporary
     * file, which on a site with tens of thousands of URLs is the difference
     * between a list screen and a timeout. The last checked date is an indexed
     * column. The count is still there to sort by, it is just something the
     * reader asks for rather than something every page load pays for.
     *
     * @param UrlStatus $status The verdict to list.
     * @param int $siteId The site being read.
     * @param array<string, mixed> $filters Any of `host`, `elementType`,
     *                                      `source`, `permanent`, `cause`, `internal` and `search`.
     * @param int $page The page number, from one.
     * @param int $perPage How many rows a page holds.
     * @param string $sort One of `url`, `host`, `httpStatus`, `lastChecked` or
     *                     `refCount`.
     * @param int $direction `SORT_ASC` or `SORT_DESC`.
     * @return array{total: int, rows: array<int, array<string, mixed>>} The page
     *         of rows, and how many there are in total.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function urlTable(
        UrlStatus $status,
        int $siteId,
        array $filters = [],
        int $page = 1,
        int $perPage = 100,
        string $sort = 'lastChecked',
        int $direction = SORT_DESC,
    ): array {
        $query = $this->_urlQuery($status, $siteId, $filters);
        $total = (int)(clone $query)->count();

        $orderBy = match ($sort) {
            'url' => 'u.url',
            'host' => 'u.host',
            'httpStatus' => 'u.httpStatus',
            'refCount' => 'refCount',
            default => 'u.dateLastChecked',
        };

        $rows = $query
            ->select([
                'id' => 'u.id',
                'url' => 'u.url',
                'urlHash' => 'u.urlHash',
                'host' => 'u.host',
                // Carried so the table can tell a URL it may hand out as a link
                // from one it may only print. A URL the plugin never checks is
                // stored exactly as somebody typed it.
                'scheme' => 'u.scheme',
                'status' => 'u.status',
                'httpStatus' => 'u.httpStatus',
                'reason' => 'u.reason',
                'finalUrl' => 'u.finalUrl',
                'redirectCount' => 'u.redirectCount',
                'redirectPermanent' => 'u.redirectPermanent',
                'redirectStatus' => 'u.redirectStatus',
                'dateLastChecked' => 'u.dateLastChecked',
                'refCount' => $this->_referencedOnSite($siteId, $filters)->select(['COUNT(*)']),
            ])
            // The id breaks ties, so a row cannot appear on two pages, or on
            // none, when a dozen URLs share a reference count.
            ->orderBy([$orderBy => $direction, 'u.id' => SORT_ASC])
            ->offset(max(0, ($page - 1) * $perPage))
            ->limit($perPage)
            ->all();

        return [
            'total' => $total,
            'rows' => $rows,
        ];
    }

    /**
     * How many URLs on a site hold each verdict.
     *
     * @param int $siteId The site being read.
     * @return array<string, int> Verdict value to count, plus
     * `permanentRedirect`, the redirects worth acting on, and `dismissed`,
     *                            the count of decisions the Ignored screen lists.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function verdictCounts(int $siteId): array
    {
        return $this->verdictCountsForSites([$siteId]);
    }

    /**
     * How many URLs hold each verdict across a set of sites.
     *
     * For the dashboard widget, which has no site switcher above it and so
     * answers for every site its reader is entitled to. Counted distinct by URL,
     * so one address referenced from three sites is one problem rather than
     * three.
     *
     * @param int[] $siteIds The sites being read.
     * @return array<string, int> Verdict value to count, plus
     * `permanentRedirect`, the redirects worth acting on, and `dismissed`,
     *                            the count of decisions the Ignored screen lists.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function verdictCountsForSites(array $siteIds): array
    {
        $counts = [];

        foreach (UrlStatus::cases() as $case) {
            $counts[$case->value] = 0;
        }

        $counts['permanentRedirect'] = 0;

        if ($siteIds === []) {
            return $counts;
        }

        $rows = (new Query())
            ->select(['status' => 'u.status', 'total' => 'COUNT(*)'])
            ->from(['u' => UrlRecord::tableName()])
            ->where(['exists', $this->_referencedOnSite($siteIds)])
            ->groupBy(['u.status'])
            ->all();

        foreach ($rows as $row) {
            $counts[(string)$row['status']] = (int)$row['total'];
        }

        // Counted apart from the rest of the redirects because it is the only
        // one that is work: a permanent redirect means the content still holds
        // an address the far end has already moved off.
        $counts['permanentRedirect'] = (int)(new Query())
            ->from(['u' => UrlRecord::tableName()])
            ->where(['u.status' => UrlStatus::Redirect->value, 'u.redirectPermanent' => true])
            ->andWhere(['exists', $this->_referencedOnSite($siteIds)])
            ->count();

        // The Ignored screen lists decisions people made, and nothing else:
        // rule-quieted URLs and skipped schemes hold the ignored verdict too,
        // and are deliberately kept off that screen. The badge beside it has
        // to count what the screen shows, or it promises rows that are not
        // there.
        $counts['dismissed'] = LinkAudit::$plugin->getIgnoreService()->ignoredCount($siteIds);

        return $counts;
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Loads elements of any type by id, one query per type.
     *
     * Disabled elements are included: a link on a disabled page still needs
     * fixing before the page goes live.
     *
     * @param int[] $ids The element ids.
     * @param int $siteId The site to load them in.
     * @return array<int, ElementInterface> Keyed by id.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _elementsById(array $ids, int $siteId): array
    {
        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            return [];
        }

        $types = (new Query())
            ->select(['type', 'id'])
            ->from([Table::ELEMENTS])
            ->where(['id' => $ids])
            ->all();

        $byType = [];

        foreach ($types as $row) {
            $byType[(string)$row['type']][] = (int)$row['id'];
        }

        $elements = [];

        foreach ($byType as $type => $typeIds) {
            if (!is_subclass_of($type, ElementInterface::class)) {
                continue;
            }

            foreach ($type::find()->id($typeIds)->siteId($siteId)->status(null)->all() as $element) {
                $elements[(int)$element->id] = $element;
            }
        }

        return $elements;
    }

    /**
     * The reference table condition for everything one element is answerable
     * for on one site.
     *
     * Both columns, because a reference records where a link is stored and where
     * it is edited, and those are the same element only when the link is not in
     * a nested one.
     *
     * @param int $elementId The element being asked about.
     * @param int $siteId The site being read.
     * @return array<int, mixed> The condition, in Yii's array form.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _heldByElement(int $elementId, int $siteId): array
    {
        return [
            'and',
            ['r.siteId' => $siteId],
            [
                'or',
                ['r.elementId' => $elementId],
                ['r.ownerElementId' => $elementId],
            ],
        ];
    }

    /**
     * The correlated subquery that ties a URL row to the site being read.
     *
     * Correlated on purpose: as an `EXISTS` it stops at the first matching
     * reference, and as a `COUNT` in the select list it gives the reference
     * count for the same scope, so both agree without a join that would
     * multiply the URL rows out and need distinguishing again.
     *
     * @param int|int[] $siteIds The site, or sites, being read.
     * @param array<string, mixed> $filters Any of `elementType` and `source`,
     *                                      which are properties of the
     *                                      reference rather than the URL.
     * @return Query The subquery.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _referencedOnSite(int|array $siteIds, array $filters = []): Query
    {
        $query = (new Query())
            ->select(['r.id'])
            ->from(['r' => ReferenceRecord::tableName()])
            ->where('[[r.urlId]] = [[u.id]]')
            ->andWhere(['r.siteId' => $siteIds]);

        $elementType = trim((string)($filters['elementType'] ?? ''));

        if ($elementType !== '') {
            $query->andWhere(Db::parseParam('r.elementType', $elementType));
        }

        $source = trim((string)($filters['source'] ?? ''));

        if ($source !== '') {
            $query->andWhere(Db::parseParam('r.source', $source));
        }

        return $query;
    }

    /**
     * The query behind a list screen, without its select list.
     *
     * Left without one so the caller can count it first and then read a page of
     * it, rather than counting a query that carries a correlated subquery in its
     * select list for every row it is about to throw away.
     *
     * @param UrlStatus $status The verdict to list.
     * @param int $siteId The site being read.
     * @param array<string, mixed> $filters The filters from the request.
     * @return Query The query.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _urlQuery(UrlStatus $status, int $siteId, array $filters): Query
    {
        $query = (new Query())
            ->from(['u' => UrlRecord::tableName()])
            ->where(['u.status' => $status->value])
            ->andWhere(['exists', $this->_referencedOnSite($siteId, $filters)]);

        $host = trim((string)($filters['host'] ?? ''));

        if ($host !== '') {
            $query->andWhere(Db::parseParam('u.host', $host));
        }

        $permanent = trim((string)($filters['permanent'] ?? ''));

        if ($permanent !== '') {
            $query->andWhere(['u.redirectPermanent' => $permanent === '1']);
        }

        $cause = BrokenCause::tryFrom(trim((string)($filters['cause'] ?? '')));

        if ($status === UrlStatus::Broken && $cause !== null) {
            $query->andWhere($cause->condition('u'));
        }

        $internal = trim((string)($filters['internal'] ?? ''));

        if ($internal !== '') {
            $query->andWhere(['u.isInternal' => $internal === '1']);
        }

        $search = trim((string)($filters['search'] ?? ''));

        if ($search !== '') {
            $query->andWhere(Db::parseParam('u.url', '*' . $search . '*'));
        }

        return $query;
    }

    /**
     * Turns a scan row's stored dates into real dates, and works out how long
     * the run took.
     *
     * The dates are handed on as objects rather than as the strings the database
     * gave back, because those strings are UTC with nothing to say so: rendered
     * straight into a template they read as local time and are quietly wrong by
     * the server's offset.
     *
     * @param array<string, mixed> $scan The scan row.
     * @return array<string, mixed> The row, with `durationSeconds` set when both
     *                              ends of the run are known.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _withDuration(array $scan): array
    {
        foreach (['dateStarted', 'dateFinished'] as $column) {
            $date = $scan[$column] !== null
                ? DateTimeHelper::toDateTime((string)$scan[$column])
                : false;
            $scan[$column] = $date instanceof DateTimeInterface ? $date : null;
        }

        $scan['durationSeconds'] = $scan['dateStarted'] !== null && $scan['dateFinished'] !== null
            ? max(0, $scan['dateFinished']->getTimestamp() - $scan['dateStarted']->getTimestamp())
            : null;

        return $scan;
    }
}
