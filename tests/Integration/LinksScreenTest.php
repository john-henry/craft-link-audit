<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\db\Query;
use johnhenry\linkaudit\enums\UrlStatus;
use johnhenry\linkaudit\helpers\UrlNormaliser;
use johnhenry\linkaudit\LinkAudit;
use johnhenry\linkaudit\models\Verdict;
use johnhenry\linkaudit\records\UrlRecord;
use markhuot\craftpest\factories\User as UserFactory;

// ---------------------------------------------------------------------------
// The Links screen
//
// Five lists under one nav entry, picked from a sidebar. The old addresses
// are in bookmarks and in notification emails already sent, so they have to
// keep landing on the right list. The bulk actions act on whatever was ticked,
// fenced to the reader's own sites the same as the one-row actions.
//
// Helper names carry a `links` prefix: Pest loads every test file into one
// process, so a bare helper name would collide with another file's.
// ---------------------------------------------------------------------------

/** Stores one URL with the given verdict, referenced once on the primary site. */
function linksSeed(string $url, Verdict $verdict): int
{
    $store = LinkAudit::getInstance()->getUrlStore();
    $urlId = $store->upsert($url, false);

    $store->recordVerdict($urlId, $verdict);
    $store->replaceReferencesFor(
        (int)UserFactory::factory()->create()->id,
        (int)Craft::$app->getSites()->getPrimarySite()->id,
        [['urlId' => $urlId, 'elementType' => craft\elements\User::class]],
    );

    return $urlId;
}

/** The stored status of one URL row. */
function linksStatus(int $urlId): string
{
    return (string)(new Query())
        ->select(['status'])
        ->from([UrlRecord::tableName()])
        ->where(['id' => $urlId])
        ->scalar();
}

beforeEach(function() {
    $this->actingAs(UserFactory::factory()->admin(true)->create());
});

// ---------------------------------------------------------------------------
// Getting there
// ---------------------------------------------------------------------------

it('sends an old list address to its place on the Links screen, query and all', function() {
    $response = $this->get('admin/link-audit/broken?host=example.com')->assertRedirect();

    $location = (string)$response->headers->get('Location');

    expect($response->getStatusCode())->toBe(301)
        ->and($location)->toContain('link-audit/links/broken')
        ->and($location)->toContain('host=example.com');
});

it('opens on the Broken list when no list is named', function() {
    $this->get('admin/link-audit/links')
        ->assertOk()
        ->assertSee('the codes for a page that is not there any more');
});

it('marks the list being read in the sidebar and no other', function(string $list) {
    $body = (string)$this->get("admin/link-audit/links/$list")->assertOk()->content;

    // Craft's own nav marks the Links entry too, so only the screen's sidebar
    // is read.
    preg_match('#<nav aria-label="Lists of links">(.*?)</nav>#s', $body, $sidebar);
    preg_match_all('/<a[^>]*aria-current="page"[^>]*>/', $sidebar[1] ?? '', $current);

    expect($current[0])->toHaveCount(1)
        ->and($current[0][0])->toContain("links/$list");
})->with(['broken', 'redirects', 'blocked', 'no-answer', 'ignored']);

// ---------------------------------------------------------------------------
// Acting on what was ticked
// ---------------------------------------------------------------------------

it('ignores every ticked link', function() {
    $first = linksSeed('https://example.com/links-bulk-one', new Verdict(status: UrlStatus::Broken, httpStatus: 404));
    $second = linksSeed('https://example.com/links-bulk-two', new Verdict(status: UrlStatus::Broken, httpStatus: 410));

    $this->post('actions/link-audit/url-actions/ignore-selected', ['ids' => [$first, $second]])
        ->assertRedirect();

    expect(linksStatus($first))->toBe(UrlStatus::Ignored->value)
        ->and(linksStatus($second))->toBe(UrlStatus::Ignored->value);
});

it('queues a fresh check of every ticked link and leaves an ignored one alone', function() {
    $broken = linksSeed('https://example.com/links-bulk-again', new Verdict(status: UrlStatus::Broken, httpStatus: 404));
    $quiet = 'https://example.com/links-bulk-quiet';
    $ignored = linksSeed($quiet, new Verdict(status: UrlStatus::Broken, httpStatus: 404));

    LinkAudit::getInstance()->getIgnoreService()->ignoreUrl(UrlNormaliser::hash($quiet));

    expect(LinkAudit::getInstance()->getScanService()->recheckUrls([$broken, $ignored]))->toBe(1);
});

it('restores every ticked link on the Ignored list', function() {
    $urls = ['https://example.com/links-bulk-back-one', 'https://example.com/links-bulk-back-two'];
    $ids = [];

    foreach ($urls as $url) {
        $ids[] = linksSeed($url, new Verdict(status: UrlStatus::Broken, httpStatus: 404));
        LinkAudit::getInstance()->getIgnoreService()->ignoreUrl(UrlNormaliser::hash($url));
    }

    $this->post('actions/link-audit/url-actions/restore-selected', [
        'hashes' => array_map(UrlNormaliser::hash(...), $urls),
    ])->assertRedirect();

    foreach ($ids as $id) {
        expect(linksStatus($id))->not->toBe(UrlStatus::Ignored->value);
    }

    expect(LinkAudit::getInstance()->getIgnoreService()->isHashIgnored(UrlNormaliser::hash($urls[0])))->toBeFalse();
});

it('drops a ticked link nothing on the reader\'s sites points at', function() {
    $urlId = linksSeed('https://example.com/links-bulk-elsewhere', new Verdict(status: UrlStatus::Broken, httpStatus: 404));
    $report = LinkAudit::getInstance()->getReportService();

    expect($report->readableUrls([$urlId], [(int)Craft::$app->getSites()->getPrimarySite()->id]))->toHaveCount(1)
        ->and($report->readableUrls([$urlId], [999999]))->toBe([]);
});
