<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\helpers\Db;
use johnhenry\linkaudit\enums\BrokenCause;
use johnhenry\linkaudit\enums\ScanMode;
use johnhenry\linkaudit\enums\ScanStatus;
use johnhenry\linkaudit\enums\UrlStatus;
use johnhenry\linkaudit\LinkAudit;
use johnhenry\linkaudit\models\ExtractedLink;
use johnhenry\linkaudit\models\Verdict;
use johnhenry\linkaudit\records\ChangeRecord;
use johnhenry\linkaudit\records\HistoryRecord;
use johnhenry\linkaudit\records\ReferenceRecord;
use johnhenry\linkaudit\records\ScanRecord;
use johnhenry\linkaudit\records\UrlRecord;
use markhuot\craftpest\factories\User as UserFactory;

// ---------------------------------------------------------------------------
// Why broken links broke, and the trend line on History
//
// The Overview counts causes in PHP and the Broken list filters them in SQL.
// Both read the same order out of BrokenCause, and these pin that the two
// agree: a count that links to a list showing a different number is worse
// than no count at all.
//
// Helper names carry a `bc` prefix: Pest loads every test file into one
// process, so a bare helper name would collide with another file's.
// ---------------------------------------------------------------------------

/** Inserts a broken URL row with a reference on the primary site. */
function bcBroken(?int $httpStatus, ?string $reason, int $elementId): int
{
    $url = 'https://bc.example.com/' . uniqid('', true);

    Db::insert(UrlRecord::tableName(), [
        'urlHash' => sha1($url),
        'url' => $url,
        'host' => 'bc.example.com',
        'scheme' => 'https',
        'isInternal' => false,
        'status' => UrlStatus::Broken->value,
        'httpStatus' => $httpStatus,
        'reason' => $reason,
        'dateFirstSeen' => Db::prepareDateForDb(new DateTime()),
    ]);

    $urlId = (int)Craft::$app->getDb()->getLastInsertID(UrlRecord::tableName());

    Db::insert(ReferenceRecord::tableName(), [
        'urlId' => $urlId,
        'elementId' => $elementId,
        'elementType' => craft\elements\User::class,
        'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
        'source' => ExtractedLink::SOURCE_FIELD,
    ]);

    return $urlId;
}

/** A finished scan, so the Overview draws its report rather than first-run steps. */
function bcScan(): int
{
    Db::insert(ScanRecord::tableName(), [
        'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
        'mode' => ScanMode::Full->value,
        'status' => ScanStatus::Complete->value,
        'dateStarted' => Db::prepareDateForDb(new DateTime('-1 minute')),
        'dateFinished' => Db::prepareDateForDb(new DateTime()),
    ]);

    return (int)Craft::$app->getDb()->getLastInsertID(ScanRecord::tableName());
}

/** A history row for one scan with the given broken count. */
function bcHistory(int $broken, string $when): void
{
    Db::insert(HistoryRecord::tableName(), [
        'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
        'scanId' => bcScan(),
        'broken' => $broken,
        'new' => 0,
        'fixed' => 0,
        'dismissed' => 0,
        'dateCreated' => Db::prepareDateForDb(new DateTime($when)),
    ]);
}

beforeEach(function() {
    $this->actingAs(UserFactory::factory()->admin(true)->create());
    $this->siteId = (int)Craft::$app->getSites()->getPrimarySite()->id;
    $this->elementId = (int)UserFactory::factory()->create()->id;

    $db = Craft::$app->getDb();

    foreach ([ChangeRecord::tableName(), HistoryRecord::tableName(), ReferenceRecord::tableName(), UrlRecord::tableName(), ScanRecord::tableName()] as $table) {
        $db->createCommand()->delete($table)->execute();
    }
});

describe('BrokenCause::forVerdict', function() {
    it('sorts a verdict into its cause', function(?int $code, ?string $reason, BrokenCause $expected) {
        expect(BrokenCause::forVerdict($code, $reason))->toBe($expected);
    })->with([
        '404' => [404, Verdict::REASON_HTTP, BrokenCause::NotFound],
        '410' => [410, Verdict::REASON_HTTP, BrokenCause::NotFound],
        '403' => [403, Verdict::REASON_HTTP, BrokenCause::Refused],
        '503' => [503, Verdict::REASON_HTTP, BrokenCause::ServerError],
        'missing anchor on a 200' => [200, Verdict::REASON_FRAGMENT, BrokenCause::MissingAnchor],
        'nothing on your site' => [404, Verdict::REASON_NO_ELEMENT, BrokenCause::MissingOnSite],
        'no such domain' => [null, Verdict::REASON_DNS, BrokenCause::NoSuchDomain],
        'timed out' => [null, Verdict::REASON_TIMEOUT, BrokenCause::NoConnection],
        'certificate' => [null, Verdict::REASON_SSL, BrokenCause::NoConnection],
        'redirect loop' => [301, Verdict::REASON_HTTP, BrokenCause::Other],
        'nothing at all' => [null, null, BrokenCause::Other],
    ]);
});

describe('Counting and filtering by cause', function() {
    it('lists exactly as many links under a cause as the Overview counts', function() {
        bcBroken(404, Verdict::REASON_HTTP, $this->elementId);
        bcBroken(410, Verdict::REASON_HTTP, $this->elementId);
        bcBroken(403, Verdict::REASON_HTTP, $this->elementId);
        bcBroken(502, Verdict::REASON_HTTP, $this->elementId);
        bcBroken(200, Verdict::REASON_FRAGMENT, $this->elementId);
        bcBroken(404, Verdict::REASON_NO_ELEMENT, $this->elementId);
        bcBroken(null, Verdict::REASON_DNS, $this->elementId);
        bcBroken(null, Verdict::REASON_CONNECT, $this->elementId);
        bcBroken(301, Verdict::REASON_HTTP, $this->elementId);
        bcBroken(null, null, $this->elementId);

        $report = LinkAudit::getInstance()->getReportService();
        $counts = $report->brokenCauses($this->siteId);

        expect(array_sum($counts))->toBe(10)
            ->and($counts[BrokenCause::NotFound->value])->toBe(2)
            ->and($counts[BrokenCause::Other->value])->toBe(2);

        foreach (BrokenCause::cases() as $cause) {
            expect($report->urlCount(UrlStatus::Broken, $this->siteId, ['cause' => $cause->value]))
                ->toBe($counts[$cause->value] ?? 0, $cause->value);
        }
    });

    it('leaves the other lists alone when a cause is asked for', function() {
        bcBroken(404, Verdict::REASON_HTTP, $this->elementId);

        $report = LinkAudit::getInstance()->getReportService();

        expect($report->urlCount(UrlStatus::Broken, $this->siteId, ['cause' => 'nonsense']))->toBe(1)
            ->and($report->urlCount(UrlStatus::Redirect, $this->siteId, ['cause' => BrokenCause::NotFound->value]))->toBe(0);
    });

    it('offers each cause in the Filter menu with its count', function() {
        bcBroken(404, Verdict::REASON_HTTP, $this->elementId);
        bcBroken(null, Verdict::REASON_DNS, $this->elementId);
        bcScan();

        $this->get('admin/link-audit/links/broken')
            ->assertOk()
            ->assertSee('id="link-audit-filter-cause"', false)
            ->assertSee('Page not found (404 or 410) (1)')
            ->assertSee('Domain does not exist (1)');
    });
});

describe('The Overview', function() {
    it('says why the links broke, each cause opening its list', function() {
        bcBroken(404, Verdict::REASON_HTTP, $this->elementId);
        bcBroken(404, Verdict::REASON_HTTP, $this->elementId);
        bcBroken(null, Verdict::REASON_DNS, $this->elementId);
        bcScan();

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertSee('Why they broke')
            ->assertSee('data-cause="not-found" data-count="2"', false)
            ->assertSee('data-cause="domain" data-count="1"', false)
            ->assertSee('cause=not-found', false);
    });

    it('draws the trend once the broken count has moved', function() {
        bcHistory(3, '-3 days');
        bcHistory(2, '-2 days');
        bcHistory(1, '-1 day');

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertSee('class="link-audit-trend-line"', false)
            ->assertSee('Broken links over the last 3 scans, from 3 to 1.');
    });

    it('says so in words when the count has not moved', function() {
        bcHistory(2, '-3 days');
        bcHistory(2, '-2 days');
        bcHistory(2, '-1 day');

        $this->get('admin/link-audit')
            ->assertOk()
            ->assertDontSee('class="link-audit-trend-line"', false)
            ->assertSee('Broken links have stayed at 2 over the last 3 scans.');
    });
});
