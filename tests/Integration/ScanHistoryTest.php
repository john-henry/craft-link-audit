<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\db\Query;
use craft\helpers\Db;
use johnhenry\linkaudit\enums\ScanMode;
use johnhenry\linkaudit\enums\ScanStatus;
use johnhenry\linkaudit\enums\UrlStatus;
use johnhenry\linkaudit\LinkAudit;
use johnhenry\linkaudit\models\ExtractedLink;
use johnhenry\linkaudit\records\ChangeRecord;
use johnhenry\linkaudit\records\HistoryRecord;
use johnhenry\linkaudit\records\ReferenceRecord;
use johnhenry\linkaudit\records\ScanRecord;
use johnhenry\linkaudit\records\UrlRecord;
use johnhenry\linkaudit\services\ScanService;
use markhuot\craftpest\factories\User as UserFactory;

// ---------------------------------------------------------------------------
// Scan history, the check-everything-again option, and the pages named on the
// list screens.
//
// History is a diff of each site's broken list against the one recorded last
// time, so these tests drive it scan by scan and read back what it wrote.
// Helper names carry an `sh` prefix so they cannot collide with another file's.
// ---------------------------------------------------------------------------

/** Inserts a URL row and returns its id. */
function shUrl(string $url, UrlStatus $status = UrlStatus::Broken): int
{
    Db::insert(UrlRecord::tableName(), [
        'urlHash' => sha1($url),
        'url' => $url,
        'host' => parse_url($url, PHP_URL_HOST) ?: '',
        'scheme' => 'https',
        'isInternal' => false,
        'status' => $status->value,
        'httpStatus' => $status === UrlStatus::Broken ? 404 : 200,
        'dateFirstSeen' => Db::prepareDateForDb(new DateTime()),
        'nextCheckAfter' => Db::prepareDateForDb((new DateTime())->modify('+30 days')),
    ]);

    return (int)Craft::$app->getDb()->getLastInsertID(UrlRecord::tableName());
}

/** Points an element at a URL row on the primary site. */
function shReference(int $urlId, int $elementId): void
{
    Db::insert(ReferenceRecord::tableName(), [
        'urlId' => $urlId,
        'elementId' => $elementId,
        'elementType' => craft\elements\User::class,
        'siteId' => shSiteId(),
        'source' => ExtractedLink::SOURCE_FIELD,
    ]);
}

/** A real element id, so the foreign keys hold. */
function shElementId(): int
{
    return (int)UserFactory::factory()->create()->id;
}

/** The primary site's id. */
function shSiteId(): int
{
    return (int)Craft::$app->getSites()->getPrimarySite()->id;
}

/** A finished scan row. */
function shScan(ScanMode $mode = ScanMode::Full): int
{
    $scan = new ScanRecord([
        'siteId' => shSiteId(),
        'mode' => $mode->value,
        'status' => ScanStatus::Checking->value,
    ]);
    $scan->save(false);

    return (int)$scan->id;
}

/** Records one scan of the primary site and returns its history row. */
function shRecord(): array
{
    $scanId = shScan();
    LinkAudit::getInstance()->getHistoryService()->recordScan($scanId, [shSiteId()]);

    /** @var array<string, mixed> $row */
    $row = (new Query())
        ->from([HistoryRecord::tableName()])
        ->where(['scanId' => $scanId])
        ->one();

    return $row;
}

/** Sets a URL row's status. */
function shSetStatus(int $urlId, UrlStatus $status): void
{
    Db::update(UrlRecord::tableName(), ['status' => $status->value], ['id' => $urlId]);
}

beforeEach(function() {
    $this->actingAs(UserFactory::factory()->admin(true)->create());

    $db = Craft::$app->getDb();

    foreach ([
        ChangeRecord::tableName(),
        HistoryRecord::tableName(),
        ReferenceRecord::tableName(),
        UrlRecord::tableName(),
    ] as $table) {
        $db->createCommand()->delete($table)->execute();
    }
});

// ---------------------------------------------------------------------------
// History
// ---------------------------------------------------------------------------

it('takes the first scan as the starting point rather than reporting everything as new', function() {
    $page = shElementId();
    shReference(shUrl('https://example.com/a'), $page);
    shReference(shUrl('https://example.com/b'), $page);

    $row = shRecord();

    expect((int)$row['broken'])->toBe(2)
        ->and((int)$row['new'])->toBe(0)
        ->and((int)$row['fixed'])->toBe(0);
});

it('counts what broke and what was fixed since the scan before', function() {
    $page = shElementId();
    $staying = shUrl('https://example.com/staying');
    $mended = shUrl('https://example.com/mended');
    shReference($staying, $page);
    shReference($mended, $page);
    shRecord();

    shSetStatus($mended, UrlStatus::Ok);
    shReference(shUrl('https://example.com/fresh'), $page);

    $row = shRecord();

    expect((int)$row['broken'])->toBe(2)
        ->and((int)$row['new'])->toBe(1)
        ->and((int)$row['fixed'])->toBe(1)
        ->and(LinkAudit::getInstance()->getHistoryService()->recentlyFixed([shSiteId()]))
        ->sequence(fn($item) => $item->url->toBe('https://example.com/mended'));
});

it('counts a link taken out of the content as fixed', function() {
    $page = shElementId();
    shReference(shUrl('https://example.com/removed'), $page);
    shRecord();

    Craft::$app->getDb()->createCommand()->delete(ReferenceRecord::tableName())->execute();

    expect((int)shRecord()['fixed'])->toBe(1);
});

it('counts an ignored link as dismissed, not fixed', function() {
    $page = shElementId();
    $urlId = shUrl('https://example.com/shrugged');
    shReference($urlId, $page);
    shRecord();

    shSetStatus($urlId, UrlStatus::Ignored);
    $row = shRecord();

    expect((int)$row['dismissed'])->toBe(1)
        ->and((int)$row['fixed'])->toBe(0)
        ->and(LinkAudit::getInstance()->getHistoryService()->recentlyFixed([shSiteId()]))->toBe([]);
});

it('reports a link that breaks again after a fix as new', function() {
    $page = shElementId();
    $urlId = shUrl('https://example.com/flaky');
    shReference($urlId, $page);
    shRecord();

    shSetStatus($urlId, UrlStatus::Ok);
    shRecord();
    shSetStatus($urlId, UrlStatus::Broken);

    expect((int)shRecord()['new'])->toBe(1);
});

it('records history when a full or incremental scan finishes, and not for a single entry', function() {
    $service = LinkAudit::getInstance()->getScanService();
    LinkAudit::getInstance()->getSettings()->pruneOrphanUrls = false;

    $service->finalise(shScan(ScanMode::Full), false);
    $service->finalise(shScan(ScanMode::Incremental), false);
    $service->finalise(shScan(ScanMode::Single), false);

    expect((int)(new Query())->from([HistoryRecord::tableName()])->count())->toBe(2);
});

it('shows the history on the overview once a scan has been recorded', function() {
    $page = shElementId();
    $urlId = shUrl('https://example.com/overview-fixed');
    shReference($urlId, $page);
    shReference(shUrl('https://example.com/overview-still'), $page);

    $scan = new ScanRecord([
        'siteId' => shSiteId(),
        'mode' => ScanMode::Full->value,
        'status' => ScanStatus::Complete->value,
        'dateStarted' => Db::prepareDateForDb(new DateTime()),
        'dateFinished' => Db::prepareDateForDb(new DateTime()),
    ]);
    $scan->save(false);

    shRecord();
    shSetStatus($urlId, UrlStatus::Ok);
    shRecord();

    $this->get('admin/link-audit')
        ->assertOk()
        ->assertSee('id="link-audit-history"', false)
        ->assertSee('nothing new broke')
        ->assertSee('1 was fixed')
        ->assertSee('Recently fixed')
        ->assertSee('https://example.com/overview-fixed');
});

// Two rows say no more than the sentence above them does, so the table waits
// for a third scan.
it('keeps the scan table back until there are three scans', function() {
    $scan = new ScanRecord([
        'siteId' => shSiteId(),
        'mode' => ScanMode::Full->value,
        'status' => ScanStatus::Complete->value,
        'dateStarted' => Db::prepareDateForDb(new DateTime()),
        'dateFinished' => Db::prepareDateForDb(new DateTime()),
    ]);
    $scan->save(false);

    $addRow = function(string $when): void {
        Db::insert(HistoryRecord::tableName(), [
            'siteId' => shSiteId(),
            'broken' => 3,
            'dateCreated' => Db::prepareDateForDb(new DateTime($when)),
        ]);
    };

    $addRow('-2 hours');
    $addRow('-1 hour');

    $this->get('admin/link-audit')
        ->assertOk()
        ->assertSee('id="link-audit-history"', false)
        ->assertDontSee('<th scope="col">Kind</th>', false);

    $addRow('-10 minutes');

    $this->get('admin/link-audit')
        ->assertOk()
        ->assertSee('<th scope="col">Kind</th>', false)
        ->assertSee('Broken links have stayed at 3 over the last 3 scans.');
});

// Several scans in the same minute read as one row repeated unless each says
// what kind of scan it was.
it('names the kind of scan on each history row, and nothing when the scan is gone', function() {
    $full = shScan(ScanMode::Full);
    $changed = shScan(ScanMode::Incremental);

    foreach ([$full, $changed, null] as $scanId) {
        Db::insert(HistoryRecord::tableName(), [
            'siteId' => shSiteId(),
            'scanId' => $scanId,
            'broken' => 1,
        ]);
    }

    $modes = array_column(
        LinkAudit::getInstance()->getHistoryService()->recentScans([shSiteId()]),
        'mode',
    );

    expect($modes)->toHaveCount(3)
        ->and($modes)->toContain(ScanMode::Full)
        ->and($modes)->toContain(ScanMode::Incremental)
        ->and($modes)->toContain(null);
});

it('clears the history with everything else on a reset', function() {
    shReference(shUrl('https://example.com/reset'), shElementId());
    shRecord();

    LinkAudit::getInstance()->getScanService()->resetAll();

    expect((int)(new Query())->from([HistoryRecord::tableName()])->count())->toBe(0)
        ->and((int)(new Query())->from([ChangeRecord::tableName()])->count())->toBe(0);
});

// ---------------------------------------------------------------------------
// Check every link again
// ---------------------------------------------------------------------------

it('makes every address on the site due for a check when asked to check everything again', function() {
    $page = shElementId();
    $working = shUrl('https://example.com/trusted', UrlStatus::Ok);
    $ignored = shUrl('https://example.com/left-alone', UrlStatus::Ignored);
    $elsewhere = shUrl('https://example.com/not-on-this-site', UrlStatus::Ok);
    shReference($working, $page);
    shReference($ignored, $page);

    $method = new ReflectionMethod(ScanService::class, '_bringForwardSiteUrls');
    $method->invoke(LinkAudit::getInstance()->getScanService(), [shSiteId()]);

    $due = static fn(int $id): bool => (new Query())
        ->from([UrlRecord::tableName()])
        ->where(['id' => $id])
        ->andWhere(['<=', 'nextCheckAfter', Db::prepareDateForDb(new DateTime())])
        ->exists();

    expect($due($working))->toBeTrue()
        ->and($due($ignored))->toBeFalse()
        ->and($due($elsewhere))->toBeFalse();
});

// ---------------------------------------------------------------------------
// Pages named on the lists
// ---------------------------------------------------------------------------

it('names the first pages carrying an address and counts the rest', function() {
    $urlId = shUrl('https://example.com/everywhere');

    foreach ([shElementId(), shElementId(), shElementId()] as $page) {
        shReference($urlId, $page);
    }

    $samples = LinkAudit::getInstance()->getReportService()->placeSamples([$urlId], shSiteId(), null);

    expect($samples[$urlId]['pages'])->toBe(3)
        ->and($samples[$urlId]['named'])->toHaveCount(2)
        ->and($samples[$urlId]['named'][0]['label'])->not->toBe('');
});

it('sends the named pages with each row of the list', function() {
    $urlId = shUrl('https://example.com/listed');
    shReference($urlId, shElementId());

    $json = (array)test()->http('get', 'actions/link-audit/urls/table?verdict=broken&siteId=' . shSiteId())
        ->addHeader('Accept', 'application/json')
        ->send()
        ->getJsonContent()
        ->json();

    $refs = $json['data'][0]['refs'];

    expect($refs['count'])->toBe(1)
        ->and($refs['named'])->toHaveCount(1)
        ->and($refs['more'])->toBe(0);
});
