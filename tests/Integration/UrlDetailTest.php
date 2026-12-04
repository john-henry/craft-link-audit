<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use johnhenry\linkaudit\enums\UrlStatus;
use johnhenry\linkaudit\LinkAudit;
use johnhenry\linkaudit\models\Verdict;
use johnhenry\linkaudit\records\ReferenceRecord;
use johnhenry\linkaudit\records\ScanRecord;
use johnhenry\linkaudit\records\UrlRecord;
use markhuot\craftpest\factories\Entry as EntryFactory;
use markhuot\craftpest\factories\User as UserFactory;
use yii\web\NotFoundHttpException;

// ---------------------------------------------------------------------------
// The URL detail page
//
// The reference list is the part that earns its keep, and the Edit link is the
// part that quietly goes wrong: a link inside a Matrix block belongs to the
// block for storage purposes and to the entry for editing purposes, and an
// author offered a link to the block gets a page they cannot open.
//
// Helper names carry a `detail` prefix: Pest loads every test file into one
// process, so a bare helper name would collide with another file's.
// ---------------------------------------------------------------------------

/**
 * An entry in the dedicated laFixture section.
 *
 * The section and its fields live in project config rather than being made here:
 * creating a section auto-commits the transaction RefreshesDatabase relies on.
 */
function detailEntry(): Entry
{
    $section = Craft::$app->getEntries()->getSectionByHandle('laFixture');

    if ($section === null) {
        throw new RuntimeException(
            'The laFixture test section is missing. Run `ddev craft project-config/apply`.',
        );
    }

    $slug = 'la-detail-' . StringHelper::toLowerCase(StringHelper::randomString(10));

    return EntryFactory::factory()
        ->section($section)
        ->title('LA detail ' . $slug)
        ->slug($slug)
        ->create();
}

/** Empties the plugin's tables, in foreign key order. */
function detailClearTables(): void
{
    $db = Craft::$app->getDb();

    foreach ([ReferenceRecord::tableName(), UrlRecord::tableName(), ScanRecord::tableName()] as $table) {
        $db->createCommand()->delete($table)->execute();
    }
}

/** The detail page URL for a link. */
function detailPath(string $url): string
{
    return 'admin/link-audit/url?hash=' . sha1($url);
}

beforeEach(function() {
    $this->actingAs(UserFactory::factory()->admin(true)->create());
    detailClearTables();
});

describe('UrlsController::actionDetail', function() {
    it('offers the parent entry for a link inside a Matrix block', function() {
        $entry = detailEntry();
        $entry->setFieldValue('laBlocks', [
            'new1' => [
                'type' => 'laBlock',
                'fields' => [
                    'laBody' => '<p><a href="https://example.com/in-a-block">Block link</a></p>',
                ],
            ],
        ]);
        Craft::$app->getElements()->saveElement($entry);

        $siteId = (int)$entry->siteId;
        LinkAudit::getInstance()->getScanService()->extractElement((int)$entry->id, Entry::class, $siteId);

        $block = $entry->getFieldValue('laBlocks')->one();

        expect($block)->not->toBeNull()
            ->and($block->id)->not->toBe($entry->id);

        $response = $this->get(detailPath('https://example.com/in-a-block'));

        $response->assertOk()
            ->assertSee('Where it appears')
            ->assertSee('Block link')
            // The Edit link opens the entry the author can actually edit, not
            // the block the link was stored against.
            ->assertSee($entry->getCpEditUrl())
            // The precise fragment: it names the reference row, and the edit
            // screen asks the server where that sits.
            ->assertSee('#la-ref-', false)
            // Named by the block's own type, so the author knows which block
            // on the page to open.
            ->assertSee('class="link-audit-block-type"', false)
            ->assertSee($block->getType()->name . '</span> block)', false);

        // The location behind that fragment: the block, the Matrix field to
        // fall back to, and the raw href and text that pick the anchor out.
        $referenceId = (int)(new craft\db\Query())
            ->select(['r.id'])
            ->from(['r' => johnhenry\linkaudit\records\ReferenceRecord::tableName()])
            ->innerJoin(['u' => johnhenry\linkaudit\records\UrlRecord::tableName()], '[[u.id]] = [[r.urlId]]')
            ->where(['u.urlHash' => sha1('https://example.com/in-a-block'), 'r.siteId' => $siteId])
            ->scalar();
        $location = LinkAudit::getInstance()->getReportService()->referenceLocation($referenceId);

        expect($location)->not->toBeNull()
            ->and($location['blockId'])->toBe((int)$block->id)
            ->and($location['fieldHandle'])->toBe('laBlocks')
            ->and($location['rawHref'])->toBe('https://example.com/in-a-block')
            ->and($location['linkText'])->toBe('Block link');
    });

    // A Content Block is drawn inline in its field with no block of its own,
    // so the edit screen can only land on the field: the location carries no
    // block id for it to look for and miss.
    it('names a Content Block by its field and lands on that field', function() {
        $entry = detailEntry();
        $entry->setFieldValue('laContentBlock', [
            'fields' => [
                'laBody' => '<p><a href="https://example.com/in-a-content-block">Content block link</a></p>',
            ],
        ]);
        Craft::$app->getElements()->saveElement($entry);

        $siteId = (int)$entry->siteId;
        LinkAudit::getInstance()->getScanService()->extractElement((int)$entry->id, Entry::class, $siteId);

        $this->get(detailPath('https://example.com/in-a-content-block'))
            ->assertOk()
            ->assertSee('Content block link')
            ->assertSee($entry->getCpEditUrl())
            ->assertSee('LA Content Block</span> block)', false);

        $referenceId = (int)(new craft\db\Query())
            ->select(['r.id'])
            ->from(['r' => johnhenry\linkaudit\records\ReferenceRecord::tableName()])
            ->innerJoin(['u' => johnhenry\linkaudit\records\UrlRecord::tableName()], '[[u.id]] = [[r.urlId]]')
            ->where(['u.urlHash' => sha1('https://example.com/in-a-content-block'), 'r.siteId' => $siteId])
            ->scalar();
        $location = LinkAudit::getInstance()->getReportService()->referenceLocation($referenceId);

        expect($location)->not->toBeNull()
            ->and($location['blockId'])->toBeNull()
            ->and($location['fieldHandle'])->toBe('laContentBlock')
            ->and($location['rawHref'])->toBe('https://example.com/in-a-content-block');
    });

    it('shows the verdict it holds', function() {
        $entry = detailEntry();
        $entry->setFieldValue('laBody', '<p><a href="https://example.com/plain">Plain</a></p>');
        Craft::$app->getElements()->saveElement($entry);

        LinkAudit::getInstance()->getScanService()
            ->extractElement((int)$entry->id, Entry::class, (int)$entry->siteId);

        $this->get(detailPath('https://example.com/plain'))
            ->assertOk()
            ->assertSee('Not checked yet')
            ->assertSee('https://example.com/plain');
    });

    it('says what to do, then where to do it, before the details', function() {
        $entry = detailEntry();
        $entry->setFieldValue('laBody', '<p><a href="https://example.com/next-step">Next step</a></p>');
        Craft::$app->getElements()->saveElement($entry);

        $scans = LinkAudit::getInstance()->getScanService();
        $scans->extractElement((int)$entry->id, Entry::class, (int)$entry->siteId);

        $store = LinkAudit::getInstance()->getUrlStore();
        $store->recordVerdict(
            $store->upsert('https://example.com/next-step', false),
            new Verdict(status: UrlStatus::Broken, httpStatus: 404),
        );

        $html = $this->get(detailPath('https://example.com/next-step'))
            ->assertOk()
            ->content;

        $nextStep = strpos($html, 'Change the link to where the page lives now');
        $where = strpos($html, 'Where it appears');
        $details = strpos($html, '>Details<');

        expect($nextStep)->toBeInt()
            ->and($where)->toBeGreaterThan($nextStep)
            ->and($details)->toBeGreaterThan($where);
    });

    // What the checker stores is libcurl's own vocabulary, error number and
    // documentation link and all. The row keeps every character of it; the page
    // says the part an editor can act on and puts the rest behind the disclosure.
    it('says a transport failure plainly and keeps the raw string behind the detail', function() {
        $store = LinkAudit::getInstance()->getUrlStore();
        $url = 'https://gone-host.example/curl';
        $urlId = $store->upsert($url, false);

        $store->replaceReferencesFor(
            (int)UserFactory::factory()->create()->id,
            (int)Craft::$app->getSites()->getPrimarySite()->id,
            [['urlId' => $urlId, 'elementType' => craft\elements\User::class]],
        );

        $raw = 'cURL error 6: Could not resolve host: gone-host.example '
            . '(see https://curl.haxx.se/libcurl/c/libcurl-errors.html)';

        Db::update(
            UrlRecord::tableName(),
            ['message' => $raw, 'method' => 'head'],
            ['id' => $urlId],
        );

        $this->get(detailPath($url))
            ->assertOk()
            ->assertSee('Could not resolve host: gone-host.example')
            ->assertSee('Asked with')
            ->assertSee('curl.haxx.se/libcurl/c/libcurl-errors.html')
            // The error number is only ever met inside the disclosure: What Came
            // Back carries the cleaned sentence and nothing else.
            ->assertSeeInOrder([
                'What Came Back',
                'Technical Detail',
                'The message as it arrived',
                'cURL error 6:',
            ]);
    });

    it('leaves a message that is not a transport failure exactly as it is', function() {
        $store = LinkAudit::getInstance()->getUrlStore();
        $url = 'https://plainspoken.example/message';
        $urlId = $store->upsert($url, false);

        $store->replaceReferencesFor(
            (int)UserFactory::factory()->create()->id,
            (int)Craft::$app->getSites()->getPrimarySite()->id,
            [['urlId' => $urlId, 'elementType' => craft\elements\User::class]],
        );

        Db::update(
            UrlRecord::tableName(),
            ['message' => 'The server answered with a 500.'],
            ['id' => $urlId],
        );

        $this->get(detailPath($url))
            ->assertOk()
            ->assertSee('The server answered with a 500.')
            ->assertDontSee('The message as it arrived');
    });

    it('shows the redirect code and the final one side by side', function() {
        $store = LinkAudit::getInstance()->getUrlStore();
        $url = 'https://example.com/detail-redirect';
        $urlId = $store->upsert($url, false);

        $store->replaceReferencesFor(
            (int)UserFactory::factory()->create()->id,
            (int)Craft::$app->getSites()->getPrimarySite()->id,
            [['urlId' => $urlId, 'elementType' => craft\elements\User::class]],
        );

        $store->recordVerdict($urlId, new johnhenry\linkaudit\models\Verdict(
            status: johnhenry\linkaudit\enums\UrlStatus::Redirect,
            httpStatus: 200,
            method: 'head',
            finalUrl: 'https://example.com/detail-new-address',
            redirectCount: 1,
            redirectPermanent: true,
            redirectStatus: 301,
        ));

        $this->get(detailPath($url))
            ->assertOk()
            ->assertSee('link-audit-code--3xx" title="Moved permanently: update the link to the new address">301', false)
            ->assertSee('link-audit-code--2xx" title="Answered normally">200', false)
            ->assertSee('what the address answered with, then where it ended up')
            ->assertDontSee('the code the server answered with');
    });

    // A row checked before the redirect code was kept holds none, and reads
    // exactly as it always did until its next check.
    it('shows the one code when the row holds no redirect code', function() {
        $store = LinkAudit::getInstance()->getUrlStore();
        $url = 'https://example.com/detail-plain-code';
        $urlId = $store->upsert($url, false);

        $store->replaceReferencesFor(
            (int)UserFactory::factory()->create()->id,
            (int)Craft::$app->getSites()->getPrimarySite()->id,
            [['urlId' => $urlId, 'elementType' => craft\elements\User::class]],
        );

        $store->recordVerdict($urlId, new johnhenry\linkaudit\models\Verdict(
            status: johnhenry\linkaudit\enums\UrlStatus::Broken,
            httpStatus: 404,
            method: 'head',
        ));

        $this->get(detailPath($url))
            ->assertOk()
            ->assertSee('link-audit-code--4xx" title="Not found: nothing lives at that address">404', false)
            ->assertSee('the code the server answered with');
    });

    it('answers a hash nobody recognises with a 404', function() {
        expect(fn() => $this->get('admin/link-audit/url?hash=' . str_repeat('a', 40)))
            ->toThrow(NotFoundHttpException::class);
    });

    it('answers a missing hash with a 404 rather than an error', function() {
        expect(fn() => $this->get('admin/link-audit/url'))
            ->toThrow(NotFoundHttpException::class);
    });

    it('prints a URL with a scheme it never follows rather than linking to it', function() {
        // A scheme the plugin does not check is still stored, exactly as the
        // author typed it, so they can see it was met. Drawn as an anchor it
        // would put a `javascript:` value one click away inside the control
        // panel, under whatever privileges the reader holds.
        $store = LinkAudit::getInstance()->getUrlStore();
        $url = 'javascript:alert(document.cookie)';
        $urlId = $store->upsert($url, false, null, johnhenry\linkaudit\enums\UrlStatus::Ignored);

        $store->replaceReferencesFor(
            (int)UserFactory::factory()->create()->id,
            (int)Craft::$app->getSites()->getPrimarySite()->id,
            [['urlId' => $urlId, 'elementType' => craft\elements\User::class]],
        );

        $this->get(detailPath($url))
            ->assertOk()
            ->assertSee('alert(document.cookie)')
            ->assertDontSee('href="javascript:', false);
    });

    it('links to a URL with a scheme it does follow', function() {
        $entry = detailEntry();
        $entry->setFieldValue('laBody', '<p><a href="https://example.com/openable">Openable</a></p>');
        Craft::$app->getElements()->saveElement($entry);

        LinkAudit::getInstance()->getScanService()
            ->extractElement((int)$entry->id, Entry::class, (int)$entry->siteId);

        $this->get(detailPath('https://example.com/openable'))
            ->assertOk()
            ->assertSee('href="https://example.com/openable"', false);
    });

    it('shows a busy state on the buttons that post and wait', function() {
        $entry = detailEntry();
        $entry->setFieldValue('laBody', '<p><a href="https://example.com/busy-buttons">Busy</a></p>');
        Craft::$app->getElements()->saveElement($entry);

        LinkAudit::getInstance()->getScanService()
            ->extractElement((int)$entry->id, Entry::class, (int)$entry->siteId);

        $this->get(detailPath('https://example.com/busy-buttons'))
            ->assertOk()
            ->assertSee('data-link-audit-submit', false)
            ->assertSee('spinner spinner-absolute', false)
            ->assertSee("button.classList.add('loading', 'disabled');", false);
    });

    it('flashes the outcome back onto the page after an ignore posted from a form', function() {
        $entry = detailEntry();
        $entry->setFieldValue('laBody', '<p><a href="https://example.com/flashed">Flashed</a></p>');
        Craft::$app->getElements()->saveElement($entry);

        LinkAudit::getInstance()->getScanService()
            ->extractElement((int)$entry->id, Entry::class, (int)$entry->siteId);

        $hash = sha1('https://example.com/flashed');

        // A plain form post, the way the page works with JavaScript off: the
        // answer is a redirect carrying a flash rather than a JSON body.
        $this->post('actions/link-audit/url-actions/ignore', [
            'hash' => $hash,
            'note' => 'Not worth chasing.',
            'redirect' => Craft::$app->getSecurity()->hashData("link-audit/url?hash=$hash"),
        ])->assertRedirect();

        // Craft stores a control panel success under its own notification key
        // and an ordinary one under `success`, depending on how the request was
        // recognised. Either way there has to be something waiting for the page
        // the redirect lands on, or pressing the button looks like nothing
        // happened.
        $session = Craft::$app->getSession();
        $flash = $session->getFlash('cp-notification-success') ?? $session->getFlash('success');
        $message = is_array($flash) ? (string)$flash[0] : (string)$flash;

        expect($message)->toContain('will not be reported again');
    });

    // The places follow the site switcher. The verdict and an ignore are
    // shared by every site, so the other sites are still named, with a link
    // to each.
    it('lists the selected site\'s places and names the other sites', function() {
        $sites = Craft::$app->getSites()->getAllSites();

        if (count($sites) < 2) {
            test()->markTestSkipped('This install has one site.');
        }

        $primary = Craft::$app->getSites()->getPrimarySite();
        $other = array_values(array_filter(
            $sites,
            static fn(craft\models\Site $site): bool => (int)$site->id !== (int)$primary->id,
        ))[0];

        $url = 'https://example.com/on-two-sites';
        Db::insert(UrlRecord::tableName(), [
            'urlHash' => sha1($url),
            'url' => $url,
            'host' => 'example.com',
            'scheme' => 'https',
            'isInternal' => false,
            'status' => UrlStatus::Broken->value,
            'httpStatus' => 404,
            'dateFirstSeen' => Db::prepareDateForDb(new DateTime()),
        ]);
        $urlId = (int)Craft::$app->getDb()->getLastInsertID(UrlRecord::tableName());
        $elementId = (int)UserFactory::factory()->create()->id;

        foreach ([[$primary, 'Here on the primary'], [$other, 'Over on the other'], [$other, 'Twice over there']] as [$site, $text]) {
            Db::insert(ReferenceRecord::tableName(), [
                'urlId' => $urlId,
                'elementId' => $elementId,
                'elementType' => craft\elements\User::class,
                'siteId' => $site->id,
                'source' => 'field',
                'linkText' => $text,
            ]);
        }

        $this->get(detailPath($url) . '&site=' . $primary->handle)
            ->assertOk()
            ->assertSee('Here on the primary')
            ->assertDontSee('Over on the other')
            ->assertSee('data-other-sites="1"', false)
            ->assertSee('site=' . $other->handle, false)
            ->assertSee('2 places');

        // Craft holds the requested site in a static for the life of the
        // process, which in a real request is one page view.
        $memo = new ReflectionProperty(craft\helpers\Cp::class, '_requestedSite');
        $before = $memo->getValue();
        $memo->setValue(null, null);

        $this->get(detailPath($url) . '&site=' . $other->handle)
            ->assertOk()
            ->assertSee('Over on the other')
            ->assertDontSee('Here on the primary')
            ->assertSee('1 place');

        $memo->setValue(null, $before);
    });

    it('names only that a page exists to somebody who may not view it', function() {
        $entry = detailEntry();
        $entry->setFieldValue('laBody', '<p><a href="https://example.com/fenced">Fenced</a></p>');
        Craft::$app->getElements()->saveElement($entry);

        LinkAudit::getInstance()->getScanService()
            ->extractElement((int)$entry->id, Entry::class, (int)$entry->siteId);

        $reader = UserFactory::factory()->create();
        Craft::$app->getUserPermissions()->saveUserPermissions((int)$reader->id, [
            'accesscp',
            'accessplugin-link-audit',
            'editsite:' . Craft::$app->getSites()->getPrimarySite()->uid,
            'link-audit:view-reports',
        ]);
        $this->actingAs($reader);

        $this->get(detailPath('https://example.com/fenced'))
            ->assertOk()
            // The row is still listed, so the count doesn't lie, but nothing
            // from a page they can't open is shown: no title, link text or
            // Edit link.
            ->assertSee('A page you can’t view')
            ->assertDontSee('>Fenced<')
            ->assertDontSee($entry->getCpEditUrl());
    });
});
