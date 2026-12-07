<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\helpers\Db;
use johnhenry\linkaudit\enums\ScanMode;
use johnhenry\linkaudit\enums\ScanStatus;
use johnhenry\linkaudit\enums\UrlStatus;
use johnhenry\linkaudit\LinkAudit;
use johnhenry\linkaudit\models\ExtractedLink;
use johnhenry\linkaudit\records\ReferenceRecord;
use johnhenry\linkaudit\records\ScanRecord;
use johnhenry\linkaudit\records\UrlRecord;
use markhuot\craftpest\factories\User as UserFactory;

// ---------------------------------------------------------------------------
// The overview screen and the counts behind it
//
// The counts are the whole point of the page, and they are the thing that goes
// quietly wrong: every one of them is scoped through the references table
// rather than the URL row, because an external URL's row is global and only a
// reference makes it this site's problem.
//
// Helper names carry an `ov` prefix: Pest loads every test file into one
// process, so a bare helper name would collide with another file's.
// ---------------------------------------------------------------------------

/** Inserts a URL row and returns its id. */
function ovUrl(array $attributes = []): int
{
    $url = $attributes['url'] ?? 'https://example.com/' . uniqid('', false);

    Db::insert(UrlRecord::tableName(), array_merge([
        'urlHash' => sha1($url),
        'url' => $url,
        'host' => parse_url($url, PHP_URL_HOST) ?: '',
        'scheme' => 'https',
        'siteId' => null,
        'isInternal' => false,
        'status' => UrlStatus::Broken->value,
        'httpStatus' => 404,
        'dateFirstSeen' => Db::prepareDateForDb(new DateTime()),
    ], $attributes));

    return (int)Craft::$app->getDb()->getLastInsertID(UrlRecord::tableName());
}

/** Points an element at a URL row. */
function ovReference(int $urlId, int $elementId, array $attributes = []): int
{
    Db::insert(ReferenceRecord::tableName(), array_merge([
        'urlId' => $urlId,
        'elementId' => $elementId,
        'elementType' => craft\elements\User::class,
        'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
        'source' => ExtractedLink::SOURCE_FIELD,
    ], $attributes));

    return (int)Craft::$app->getDb()->getLastInsertID(ReferenceRecord::tableName());
}

/** An element id that really exists, so the foreign keys hold. */
function ovElementId(): int
{
    return (int)UserFactory::factory()->create()->id;
}

/** The report service. */
function ovReport(): johnhenry\linkaudit\services\ReportService
{
    return LinkAudit::getInstance()->getReportService();
}

/** Empties the plugin's tables, in foreign key order. */
function ovClearTables(): void
{
    $db = Craft::$app->getDb();

    foreach ([ReferenceRecord::tableName(), UrlRecord::tableName(), ScanRecord::tableName()] as $table) {
        $db->createCommand()->delete($table)->execute();
    }
}

beforeEach(function() {
    $this->actingAs(UserFactory::factory()->admin(true)->create());
    $this->siteId = (int)Craft::$app->getSites()->getPrimarySite()->id;

    // The development database this suite runs against carries whatever the last
    // real scan left behind, and RefreshesDatabase rolls back what a test wrote
    // rather than emptying the tables. Clearing them inside the transaction
    // gives each test a known slate, and the rollback puts the real data back.
    ovClearTables();
});

describe('ReportService::verdictCounts', function() {
    it('counts a URL only once, however many places point at it', function() {
        $urlId = ovUrl();
        ovReference($urlId, ovElementId());
        ovReference($urlId, ovElementId());
        ovReference($urlId, ovElementId());

        expect(ovReport()->verdictCounts($this->siteId)['broken'])->toBe(1);
    });

    it('leaves out a URL nothing on this site points at', function() {
        ovUrl();

        expect(ovReport()->verdictCounts($this->siteId)['broken'])->toBe(0);
    });

    it('counts permanent redirects apart from the rest', function() {
        $permanent = ovUrl([
            'status' => UrlStatus::Redirect->value,
            'httpStatus' => 301,
            'redirectPermanent' => true,
        ]);
        $temporary = ovUrl([
            'status' => UrlStatus::Redirect->value,
            'httpStatus' => 302,
            'redirectPermanent' => false,
        ]);
        ovReference($permanent, ovElementId());
        ovReference($temporary, ovElementId());

        $counts = ovReport()->verdictCounts($this->siteId);

        expect($counts['redirect'])->toBe(2)
            ->and($counts['permanentRedirect'])->toBe(1);
    });

    it('answers zero for every verdict on an empty install', function() {
        $counts = ovReport()->verdictCounts($this->siteId);

        foreach (UrlStatus::cases() as $case) {
            expect($counts[$case->value])->toBe(0);
        }
    });
});

describe('ReportService::topHosts', function() {
    it('puts the worst host first', function() {
        foreach (['https://bad.example/a', 'https://bad.example/b', 'https://ok.example/c'] as $url) {
            ovReference(ovUrl(['url' => $url, 'host' => parse_url($url, PHP_URL_HOST)]), ovElementId());
        }

        $hosts = ovReport()->topHosts($this->siteId);

        expect($hosts[0]['host'])->toBe('bad.example')
            ->and($hosts[0]['total'])->toBe(2)
            ->and($hosts[1]['host'])->toBe('ok.example');
    });
});

describe('ReportService::topPages', function() {
    it('counts a nested link against the page that owns it', function() {
        $owner = ovElementId();
        $block = ovElementId();

        ovReference(ovUrl(), $block, ['ownerElementId' => $owner]);
        ovReference(ovUrl(), $owner);

        $pages = ovReport()->topPages($this->siteId);

        expect($pages)->toHaveCount(1)
            ->and($pages[0]['elementId'])->toBe($owner)
            ->and($pages[0]['total'])->toBe(2);
    });
});

describe('ReportService::brokenPageCount', function() {
    it('counts each page once, however many broken links it holds', function() {
        $owner = ovElementId();
        $block = ovElementId();

        ovReference(ovUrl(), $block, ['ownerElementId' => $owner]);
        ovReference(ovUrl(), $owner);
        ovReference(ovUrl(), ovElementId());
        ovReference(ovUrl(['status' => UrlStatus::Ok->value]), ovElementId());

        expect(ovReport()->brokenPageCount($this->siteId))->toBe(2);
    });
});

describe('ReportService::pagesToFix', function() {
    it('names the first of each page’s broken links, worst page first', function() {
        $worst = ovElementId();
        ovReference(ovUrl(['url' => 'https://bad.example/one']), $worst);
        ovReference(ovUrl(['url' => 'https://bad.example/two']), $worst);
        ovReference(ovUrl(['url' => 'https://fine.example/', 'status' => UrlStatus::Ok->value]), $worst);
        ovReference(ovUrl(['url' => 'https://bad.example/three']), ovElementId());

        $pages = ovReport()->pagesToFix($this->siteId, linksPerPage: 1);

        expect($pages)->toHaveCount(2)
            ->and($pages[0]['elementId'])->toBe($worst)
            ->and($pages[0]['total'])->toBe(2)
            ->and($pages[0]['links'])->toHaveCount(1)
            ->and($pages[0]['links'][0]['url'])->toBe('https://bad.example/one');
    });
});

describe('ReportService::internalBrokenCount', function() {
    it('counts the broken URLs pointing at this installation, and no others', function() {
        ovReference(ovUrl(['isInternal' => true]), ovElementId());
        ovReference(ovUrl(['isInternal' => false]), ovElementId());
        ovUrl(['isInternal' => true]);

        expect(ovReport()->internalBrokenCount($this->siteId))->toBe(1);
    });
});

describe('ReportService::recentlyBrokenCount', function() {
    it('counts what was working lately, off when it last worked rather than when it last failed', function() {
        // Broke this week: counted.
        ovReference(ovUrl(['dateLastOk' => Db::prepareDateForDb(new DateTime('-2 days'))]), ovElementId());
        // Broken for a month: not fresh, whatever its recent recheck stamped.
        ovReference(ovUrl([
            'dateLastOk' => Db::prepareDateForDb(new DateTime('-30 days')),
            'dateLastBroken' => Db::prepareDateForDb(new DateTime()),
        ]), ovElementId());
        // Never known to work: old rot, not a regression.
        ovReference(ovUrl(), ovElementId());

        expect(ovReport()->recentlyBrokenCount($this->siteId, new DateTime('-7 days')))->toBe(1);
    });
});

describe('ReportService::firstSeenBrokenCount', function() {
    it('counts what the report only just met, and leaves the old rot out', function() {
        // First seen an hour ago: new to the report.
        ovReference(ovUrl(['dateFirstSeen' => Db::prepareDateForDb(new DateTime('-1 hour'))]), ovElementId());
        // Known for a month: whatever it is, it is not news.
        ovReference(ovUrl(['dateFirstSeen' => Db::prepareDateForDb(new DateTime('-30 days'))]), ovElementId());
        // New but working: nothing to start on.
        ovReference(ovUrl([
            'status' => UrlStatus::Ok->value,
            'dateFirstSeen' => Db::prepareDateForDb(new DateTime('-1 hour')),
        ]), ovElementId());

        expect(ovReport()->firstSeenBrokenCount($this->siteId, new DateTime('-1 day')))->toBe(1);
    });
});

describe('ReportService::topBrokenByPlaces', function() {
    it('puts the URL sitting in the most places first, with its count', function() {
        $everywhere = ovUrl(['url' => 'https://bad.example/everywhere']);
        ovReference($everywhere, ovElementId());
        ovReference($everywhere, ovElementId());
        ovReference($everywhere, ovElementId());
        ovReference(ovUrl(['url' => 'https://bad.example/once']), ovElementId());
        ovReference(ovUrl(['url' => 'https://fine.example/', 'status' => UrlStatus::Ok->value]), ovElementId());

        $top = ovReport()->topBrokenByPlaces($this->siteId);

        expect($top)->toHaveCount(2)
            ->and($top[0]['url'])->toBe('https://bad.example/everywhere')
            ->and($top[0]['label'])->toBe('https://bad.example/everywhere')
            ->and($top[0]['places'])->toBe(3)
            ->and($top[0]['pages'])->toBe(3)
            ->and($top[1]['places'])->toBe(1);
    });

    // Two fields on one page holding the same address are two places but one
    // page, and the Overview's hint about shared content counts pages.
    it('counts the pages an address is on apart from its places', function() {
        $url = ovUrl();
        $page = ovElementId();
        ovReference($url, $page, ['fieldHandle' => 'body']);
        ovReference($url, $page, ['fieldHandle' => 'summary']);

        $top = ovReport()->topBrokenByPlaces($this->siteId);

        expect($top[0]['places'])->toBe(2)
            ->and($top[0]['pages'])->toBe(1);
    });

    it('names a stand-in row by its target element rather than its storage key', function() {
        $target = UserFactory::factory()->create();
        ovReference(ovUrl(['url' => 'element:' . $target->id, 'host' => '']), ovElementId());

        $top = ovReport()->topBrokenByPlaces($this->siteId);
        $expected = Craft::$app->getElements()
            ->getElementById((int)$target->id, null, $this->siteId)
            ?->getUiLabel();

        expect($top[0]['label'])->toBe($expected)
            ->and($top[0]['label'])->not->toContain('element:');
    });

    // A reference tag keeps pointing at an entry after the entry is deleted,
    // and the storage key is all that is left of the target. The raw href
    // still says what kind of element it was.
    it('names a stand-in row whose target is gone by the type its link asked for', function() {
        $url = ovUrl(['url' => 'element:999999999', 'host' => '']);
        ovReference($url, ovElementId(), [
            'rawHref' => '{entry:999999999@1:url||https://example.com/old}',
            'linkText' => 'contact us',
        ]);

        $top = ovReport()->topBrokenByPlaces($this->siteId);

        expect($top[0]['label'])->toBe('Missing entry (ID 999999999)');
    });

    it('names a stand-in row whose target is gone without a type when no reference tag says one', function() {
        $url = ovUrl(['url' => 'relation:999999998', 'host' => '']);
        ovReference($url, ovElementId());

        expect(ovReport()->urlLabel('relation:999999998', $this->siteId))
            ->toBe('Missing element (ID 999999998)');
    });
});

describe('The overview screen', function() {
    it('renders with the counts on it', function() {
        $urlId = ovUrl();
        ovReference($urlId, ovElementId());

        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Full->value,
            'status' => ScanStatus::Complete->value,
            'elementsScanned' => 12,
            'urlsTotal' => 4,
            'urlsChecked' => 4,
            'urlsBroken' => 1,
            'dateStarted' => Db::prepareDateForDb(new DateTime('-2 minutes')),
            'dateFinished' => Db::prepareDateForDb(new DateTime()),
        ]);

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertSee('Fix these pages first')
            ->assertSee('2 minutes');
    });

    // The summary's counts belong to the last finished scan, so beside the
    // running scan's own counts they would contradict it until it finishes.
    it('leaves the summary out while a scan is running', function() {
        ovReference(ovUrl(), ovElementId());

        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Full->value,
            'status' => ScanStatus::Complete->value,
            'dateStarted' => Db::prepareDateForDb(new DateTime('-1 day')),
            'dateFinished' => Db::prepareDateForDb(new DateTime('-1 day')),
        ]);
        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Full->value,
            'status' => ScanStatus::Checking->value,
            'dateStarted' => Db::prepareDateForDb(new DateTime()),
        ]);

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertSee('id="link-audit-progress"', false)
            ->assertDontSee('id="link-audit-summary"', false);
    });

    it('leaves the summary out while the first scan is running', function() {
        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Full->value,
            'status' => ScanStatus::Extracting->value,
            'dateStarted' => Db::prepareDateForDb(new DateTime()),
        ]);

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertSee('id="link-audit-progress"', false)
            ->assertDontSee('id="link-audit-summary"', false)
            ->assertDontSee('id="link-audit-first-run"', false);
    });

    // A queued scan has counted nothing yet, and with no worker it can sit
    // queued for up to an hour, so the last finished scan's summary stays.
    it('keeps the summary while a scan is only queued', function() {
        ovReference(ovUrl(), ovElementId());

        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Full->value,
            'status' => ScanStatus::Complete->value,
            'dateStarted' => Db::prepareDateForDb(new DateTime('-1 day')),
            'dateFinished' => Db::prepareDateForDb(new DateTime('-1 day')),
        ]);
        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Full->value,
            'status' => ScanStatus::Queued->value,
        ]);

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertSee('id="link-audit-progress"', false)
            ->assertSee('id="link-audit-summary"', false);
    });

    it('leaves the summary out while the first scan is only queued', function() {
        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Full->value,
            'status' => ScanStatus::Queued->value,
        ]);

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertSee('id="link-audit-progress"', false)
            ->assertDontSee('id="link-audit-summary"', false);
    });

    // An editor fixes a page, so each row names the page, a few of its broken
    // links, and a button that opens it for editing.
    it('lists the pages to fix, each with its broken links and an edit button', function() {
        $page = UserFactory::factory()->create();
        ovReference(ovUrl(['url' => 'https://bad.example/on-the-page']), (int)$page->id);

        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Full->value,
            'status' => ScanStatus::Complete->value,
            'dateStarted' => Db::prepareDateForDb(new DateTime('-1 minute')),
            'dateFinished' => Db::prepareDateForDb(new DateTime()),
        ]);

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertSee('id="link-audit-fix-list"', false)
            ->assertSee('https://bad.example/on-the-page')
            ->assertSee('class="link-audit-fix-title" href="' . $page->getCpEditUrl() . '"', false)
            ->assertDontSee('Edit page')
            ->assertSee('broken link on 1 page')
            ->assertSee('Fix broken links');
    });

    it('points out a broken link shared across many pages', function() {
        $shared = ovUrl(['url' => 'https://bad.example/in-the-footer']);

        foreach (range(1, 3) as $ignored) {
            ovReference($shared, ovElementId());
        }

        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Full->value,
            'status' => ScanStatus::Complete->value,
            'dateStarted' => Db::prepareDateForDb(new DateTime('-1 minute')),
            'dateFinished' => Db::prepareDateForDb(new DateTime()),
        ]);

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertSee('One broken link is on 3 pages');
    });

    it('leaves out the pages list when nothing is broken', function() {
        ovReference(ovUrl(['status' => UrlStatus::Ok->value]), ovElementId());

        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Full->value,
            'status' => ScanStatus::Complete->value,
            'dateStarted' => Db::prepareDateForDb(new DateTime('-1 minute')),
            'dateFinished' => Db::prepareDateForDb(new DateTime()),
        ]);

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertDontSee('id="link-audit-pages"', false)
            ->assertDontSee('Fix broken links');
    });

    it('offers hints while anything is broken, and not otherwise', function() {
        $urlId = ovUrl(['isInternal' => true]);
        ovReference($urlId, ovElementId());

        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Full->value,
            'status' => ScanStatus::Complete->value,
            'dateStarted' => Db::prepareDateForDb(new DateTime('-1 minute')),
            'dateFinished' => Db::prepareDateForDb(new DateTime()),
        ]);

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertSee('id="link-audit-hints"', false)
            ->assertSee('1 broken link points at your own sites')
            ->assertSee('internal=1', false);

        ovClearTables();
        ovReference(ovUrl(['status' => UrlStatus::Ok->value]), ovElementId());

        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Full->value,
            'status' => ScanStatus::Complete->value,
            'dateStarted' => Db::prepareDateForDb(new DateTime('-1 minute')),
            'dateFinished' => Db::prepareDateForDb(new DateTime()),
        ]);

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertDontSee('id="link-audit-hints"', false);
    });

    // A number an editor cannot click is a number they cannot do anything about.
    it('sends the No Answer count to its own list', function() {
        ovReference(ovUrl(['status' => UrlStatus::Unreachable->value]), ovElementId());

        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Full->value,
            'status' => ScanStatus::Complete->value,
            'dateStarted' => Db::prepareDateForDb(new DateTime('-1 minute')),
            'dateFinished' => Db::prepareDateForDb(new DateTime()),
        ]);

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertSee('link-audit/links/no-answer', false)
            ->assertSee('data-figure="unreachable" data-count="1"', false);
    });

    // The broken count is set against everything that got an answer, so a large
    // count on a large site reads in proportion, and an address still waiting for
    // its first check is in neither number.
    it('puts the broken count against every address that has been checked', function() {
        $elementId = ovElementId();
        ovReference(ovUrl(), $elementId);
        ovReference(ovUrl(['status' => UrlStatus::Ok->value]), $elementId);
        ovReference(ovUrl(['status' => UrlStatus::Ok->value]), $elementId);
        ovReference(ovUrl(['status' => UrlStatus::Blocked->value]), $elementId);
        ovReference(ovUrl(['status' => UrlStatus::Pending->value]), $elementId);

        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Full->value,
            'status' => ScanStatus::Complete->value,
            'dateStarted' => Db::prepareDateForDb(new DateTime('-1 minute')),
            'dateFinished' => Db::prepareDateForDb(new DateTime()),
        ]);

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertSee('link-audit-headline-number">1</span>', false)
            ->assertSee('4 links checked')
            ->assertSee('data-figure="blocked" data-count="1"', false)
            ->assertSee('data-figure="pending" data-count="1"', false);
    });

    // Every status keeps its place so the row reads the same scan to scan; an
    // empty one is shown as a zero with nothing to click through to.
    it('shows an empty status as a zero without a link', function() {
        ovReference(ovUrl(), ovElementId());

        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Full->value,
            'status' => ScanStatus::Complete->value,
            'dateStarted' => Db::prepareDateForDb(new DateTime('-1 minute')),
            'dateFinished' => Db::prepareDateForDb(new DateTime()),
        ]);

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertSee('link-audit-headline-number">1</span>', false)
            ->assertSee('data-figure="permanentRedirect" data-count="0"', false)
            ->assertSee('data-figure="unreachable" data-count="0"', false)
            ->assertDontSee('link-audit/links/no-answer', false);
    });

    it('keeps the broken count when nothing is broken, and says so', function() {
        ovReference(ovUrl(['status' => UrlStatus::Ok->value]), ovElementId());

        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Full->value,
            'status' => ScanStatus::Complete->value,
            'dateStarted' => Db::prepareDateForDb(new DateTime('-1 minute')),
            'dateFinished' => Db::prepareDateForDb(new DateTime()),
        ]);

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertSee('class="link-audit-headline link-audit-headline--clear"', false)
            ->assertSee('Nothing broken in this site’s content.');
    });

    // An incremental run reads a handful of entries and can still check
    // thousands of addresses, because every stale verdict on the site comes due
    // whatever content it sits in. Without the line the two numbers read as a
    // fault.
    it('explains why an incremental run checked more than it read', function() {
        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Incremental->value,
            'status' => ScanStatus::Complete->value,
            'elementsScanned' => 510,
            'urlsChecked' => 11397,
            'dateStarted' => Db::prepareDateForDb(new DateTime('-1 minute')),
            'dateFinished' => Db::prepareDateForDb(new DateTime()),
        ]);

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertSee('It read only what was edited since the previous scan')
            ->assertSee('after 24 hours')
            ->assertSee('after 30 days');

        ovClearTables();

        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Full->value,
            'status' => ScanStatus::Complete->value,
            'dateStarted' => Db::prepareDateForDb(new DateTime('-1 minute')),
            'dateFinished' => Db::prepareDateForDb(new DateTime()),
        ]);

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertDontSee('It read only what was edited since the previous scan')
            ->assertSee('It read all the content, then checked only the addresses whose last result was out of date')
            ->assertSee('All content');
    });

    it('explains a full scan that had nothing to check', function() {
        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Full->value,
            'status' => ScanStatus::Complete->value,
            'elementsScanned' => 137,
            'urlsChecked' => 0,
            'dateStarted' => Db::prepareDateForDb(new DateTime('-1 minute')),
            'dateFinished' => Db::prepareDateForDb(new DateTime()),
        ]);

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertSee('Every address had a recent enough result, so none needed checking again.');
    });

    it('says so plainly when nothing has been scanned', function() {
        $this->get('admin/link-audit')
            ->assertOk()
            ->assertSee('Nothing has been scanned yet');
    });

    // Before the first run the two scan buttons would do the same thing, and a
    // newcomer has no way to tell which to press. Only the full scan is offered
    // until a scan exists, beside steps saying what happens after pressing it.
    it('walks a fresh install through its first scan', function() {
        $this->get('admin/link-audit')
            ->assertOk()
            ->assertSee('id="link-audit-first-run"', false)
            ->assertSee('Run full scan')
            ->assertDontSee('value="incremental"', false);
    });

    // Once a scan exists the everyday scan is the cheap one, so Scan what changed
    // leads the scan buttons and the full scans sit in its menu. It stays grey:
    // the one red button on the page is the way into fixing.
    it('drops the first-run steps and leads with Scan what changed once a scan has run', function() {
        Db::insert(ScanRecord::tableName(), [
            'siteId' => $this->siteId,
            'mode' => ScanMode::Full->value,
            'status' => ScanStatus::Complete->value,
            'dateStarted' => Db::prepareDateForDb(new DateTime('-1 minute')),
            'dateFinished' => Db::prepareDateForDb(new DateTime()),
        ]);

        $html = $this->get('admin/link-audit')
            ->assertOk()
            ->assertDontSee('id="link-audit-first-run"', false)
            ->content;

        expect($html)
            ->toContain('class="btn" name="mode" value="incremental" id="link-audit-scan-primary"')
            ->toContain('class="menu-item" form="link-audit-scan-actions" name="mode" value="full"')
            ->toContain('class="menu-item" form="link-audit-scan-actions" name="mode" value="full-recheck"');
    });
});
