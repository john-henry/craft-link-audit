<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\elements\User;
use craft\helpers\Db;
use craft\mcp\attributes\RequiresPermission;
use craft\services\Sites;
use johnhenry\linkaudit\controllers\BaseController;
use johnhenry\linkaudit\enums\ScanMode;
use johnhenry\linkaudit\enums\ScanStatus;
use johnhenry\linkaudit\enums\UrlStatus;
use johnhenry\linkaudit\mcp\Capabilities;
use johnhenry\linkaudit\models\ExtractedLink;
use johnhenry\linkaudit\records\ReferenceRecord;
use johnhenry\linkaudit\records\ScanRecord;
use johnhenry\linkaudit\records\UrlRecord;
use markhuot\craftpest\factories\User as UserFactory;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;

// ---------------------------------------------------------------------------
// The MCP tools
//
// The tools are called directly, as Craft's MCP server calls them once it has
// checked the attributes on each method, so the attributes are pinned on their
// own by reflection. What the calls pin is the fence: an agent reads with the
// signed-in user's sites and nothing more, and a page or address outside them
// gets the same answer as one that doesn't exist.
//
// Helper names carry an `mcp` prefix: Pest loads every test file into one
// process, so a bare helper name would collide with another file's.
// ---------------------------------------------------------------------------

/** Inserts a URL row and returns its id. */
function mcpUrl(string $url, array $attributes = []): int
{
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

/** Points an element at a URL row on a site. */
function mcpReference(int $urlId, int $elementId, ?int $siteId = null, array $attributes = []): void
{
    Db::insert(ReferenceRecord::tableName(), array_merge([
        'urlId' => $urlId,
        'elementId' => $elementId,
        'elementType' => User::class,
        'siteId' => $siteId ?? (int)Craft::$app->getSites()->getPrimarySite()->id,
        'source' => ExtractedLink::SOURCE_FIELD,
    ], $attributes));
}

/** An element id that really exists, so the foreign keys hold. */
function mcpElementId(): int
{
    return (int)UserFactory::factory()->create()->id;
}

/** A site other than the primary one. */
function mcpOtherSite(): craft\models\Site
{
    $primaryId = (int)Craft::$app->getSites()->getPrimarySite()->id;

    foreach (Craft::$app->getSites()->getAllSites() as $site) {
        if ((int)$site->id !== $primaryId) {
            return $site;
        }
    }

    throw new RuntimeException('The MCP fence tests need a second site. Run `ddev craft project-config/apply`.');
}

/**
 * Signs a user in and forgets which sites the last one could edit, which Craft
 * otherwise keeps for the rest of the request.
 */
function mcpActingAs(User $user): void
{
    test()->actingAs($user);

    (new ReflectionProperty(Sites::class, '_editableSiteIds'))->setValue(Craft::$app->getSites(), null);
}

/** A reader entitled to the primary site and nothing else. */
function mcpReader(): User
{
    $user = UserFactory::factory()->create();

    Craft::$app->getUserPermissions()->saveUserPermissions((int)$user->id, [
        'accesscp',
        'accessplugin-link-audit',
        'editsite:' . Craft::$app->getSites()->getPrimarySite()->uid,
        BaseController::PERMISSION_VIEW_REPORTS,
    ]);

    return $user;
}

beforeEach(function() {
    mcpActingAs(UserFactory::factory()->admin(true)->create());

    // The development database carries whatever the last real scan left
    // behind. Clearing inside the transaction gives each test a known slate,
    // and the rollback puts the real data back.
    foreach ([ReferenceRecord::tableName(), UrlRecord::tableName(), ScanRecord::tableName()] as $table) {
        Craft::$app->getDb()->createCommand()->delete($table)->execute();
    }
});

// ---------------------------------------------------------------------------
// Registration and access
// ---------------------------------------------------------------------------

describe('MCP capability registration', function() {
    it('offers the four tools to Craft\'s capability registry', function() {
        $registry = Craft::$app->get('mcp')->getCapabilityRegistry();

        expect($registry->types())->toContain(Capabilities::class);

        $names = array_map(static fn($reference) => $reference->tool->name, $registry->definitions()->getTools());

        expect(array_values($names))->toContain(
            'link_audit_summary',
            'link_audit_list_links',
            'link_audit_page_links',
            'link_audit_url_detail',
        );
    });

    it('marks every tool read-only and behind the view permission', function() {
        foreach (['summary', 'listLinks', 'pageLinks', 'urlDetail'] as $method) {
            $reflection = new ReflectionMethod(Capabilities::class, $method);
            $tool = $reflection->getAttributes(McpTool::class)[0]->newInstance();
            $permissions = array_map(
                static fn(ReflectionAttribute $attribute) => $attribute->newInstance()->permission,
                $reflection->getAttributes(RequiresPermission::class),
            );

            expect($tool->annotations?->readOnlyHint)->toBeTrue()
                ->and($tool->name)->toStartWith('link_audit_')
                ->and($permissions)->toBe([BaseController::PERMISSION_VIEW_REPORTS]);
        }
    });
});

// ---------------------------------------------------------------------------
// Sites
// ---------------------------------------------------------------------------

describe('The site argument', function() {
    it('defaults to the primary site', function() {
        expect((new Capabilities())->summary()['site'])
            ->toBe(Craft::$app->getSites()->getPrimarySite()->handle);
    });

    it('refuses a handle that does not exist', function() {
        (new Capabilities())->summary('no-such-site');
    })->throws(ToolCallException::class, 'Unknown site handle');

    it('refuses a real site the user may not edit with the same message', function() {
        mcpActingAs(mcpReader());

        (new Capabilities())->summary(mcpOtherSite()->handle);
    })->throws(ToolCallException::class, 'Unknown site handle');

    it('refuses a user who may edit no site at all', function() {
        $user = UserFactory::factory()->create();
        Craft::$app->getUserPermissions()->saveUserPermissions((int)$user->id, [
            BaseController::PERMISSION_VIEW_REPORTS,
        ]);
        mcpActingAs($user);

        (new Capabilities())->summary();
    })->throws(ToolCallException::class, 'not allowed to read a Link Audit report for any site');
});

// ---------------------------------------------------------------------------
// Summary
// ---------------------------------------------------------------------------

describe('link_audit_summary', function() {
    it('counts each address once and names the last scan', function() {
        $broken = mcpUrl('https://example.com/gone');
        mcpReference($broken, mcpElementId());
        mcpReference($broken, mcpElementId());
        mcpReference(mcpUrl('https://example.com/moved', [
            'status' => UrlStatus::Redirect->value,
            'httpStatus' => 301,
            'redirectPermanent' => true,
        ]), mcpElementId());
        mcpReference(mcpUrl('https://example.com/quiet', [
            'status' => UrlStatus::Unreachable->value,
            'httpStatus' => null,
        ]), mcpElementId());

        Db::insert(ScanRecord::tableName(), [
            'siteId' => (int)Craft::$app->getSites()->getPrimarySite()->id,
            'mode' => ScanMode::Incremental->value,
            'status' => ScanStatus::Complete->value,
            'elementsScanned' => 12,
            'urlsTotal' => 3,
            'urlsChecked' => 3,
            'urlsBroken' => 1,
            'dateStarted' => Db::prepareDateForDb(new DateTime('-2 minutes')),
            'dateFinished' => Db::prepareDateForDb(new DateTime()),
        ]);

        $result = (new Capabilities())->summary();

        expect($result['counts']['broken'])->toBe(1)
            ->and($result['counts']['permanentRedirects'])->toBe(1)
            ->and($result['counts']['noAnswer'])->toBe(1)
            ->and($result['hostsWithMostBrokenLinks'])->toBe([['host' => 'example.com', 'total' => 1]])
            ->and($result['lastScan']['kind'])->toBe('What changed')
            ->and($result['lastScan']['contentItemsRead'])->toBe(12)
            ->and($result['lastScan']['stoppedEarly'])->toBeFalse()
            ->and($result['lastScan']['finished'])->toBeString();
    });

    it('leaves out an address only another site carries', function() {
        mcpReference(mcpUrl('https://example.com/elsewhere'), mcpElementId(), (int)mcpOtherSite()->id);

        expect((new Capabilities())->summary()['counts']['broken'])->toBe(0);
    });
});

// ---------------------------------------------------------------------------
// List
// ---------------------------------------------------------------------------

describe('link_audit_list_links', function() {
    it('lists the most widely carried addresses first', function() {
        mcpReference(mcpUrl('https://example.com/once'), mcpElementId());
        $twice = mcpUrl('https://example.com/twice');
        mcpReference($twice, mcpElementId());
        mcpReference($twice, mcpElementId());

        $result = (new Capabilities())->listLinks();

        expect($result['total'])->toBe(2)
            ->and($result['links'][0]['url'])->toBe('https://example.com/twice')
            ->and($result['links'][0]['places'])->toBe(2)
            ->and($result['links'][0]['httpStatus'])->toBe(404);
    });

    it('filters to permanent redirects', function() {
        foreach (['permanent' => true, 'temporary' => false] as $name => $permanent) {
            mcpReference(mcpUrl('https://example.com/redirect-' . $name, [
                'status' => UrlStatus::Redirect->value,
                'httpStatus' => $permanent ? 301 : 302,
                'redirectPermanent' => $permanent,
                'finalUrl' => 'https://example.com/new',
            ]), mcpElementId());
        }

        $result = (new Capabilities())->listLinks(status: 'redirect', permanent: true);

        expect($result['total'])->toBe(1)
            ->and($result['links'][0]['permanentRedirect'])->toBeTrue()
            ->and($result['links'][0]['finalUrl'])->toBe('https://example.com/new');
    });

    it('caps the page size', function() {
        expect((new Capabilities())->listLinks(limit: 5000)['limit'])->toBe(Capabilities::MAX_LIMIT);
    });

    it('refuses a verdict it does not list, ignored included', function() {
        (new Capabilities())->listLinks(status: 'ignored');
    })->throws(ToolCallException::class, 'Unknown status');
});

// ---------------------------------------------------------------------------
// One page
// ---------------------------------------------------------------------------

describe('link_audit_page_links', function() {
    it('names the broken links on a page and where each sits', function() {
        $elementId = mcpElementId();
        mcpReference(mcpUrl('https://example.com/page-gone'), $elementId, null, [
            'fieldHandle' => 'body',
            'linkText' => 'Our old report',
        ]);
        mcpReference(mcpUrl('https://example.com/page-fine', [
            'status' => UrlStatus::Ok->value,
            'httpStatus' => 200,
        ]), $elementId);

        $result = (new Capabilities())->pageLinks($elementId);

        expect($result['links'])->toBe(2)
            ->and($result['broken'])->toBe(1)
            ->and($result['brokenLinks'][0]['url'])->toBe('https://example.com/page-gone')
            ->and($result['brokenLinks'][0]['fieldHandle'])->toBe('body')
            ->and($result['brokenLinks'][0]['linkText'])->toBe('Our old report');
    });

    it('reads an element that does not exist as not found', function() {
        (new Capabilities())->pageLinks(999999999);
    })->throws(ToolCallException::class, 'Element not found');

    it('reads an element the user may not view as not found', function() {
        $elementId = mcpElementId();
        mcpActingAs(mcpReader());

        (new Capabilities())->pageLinks($elementId);
    })->throws(ToolCallException::class, 'Element not found');
});

// ---------------------------------------------------------------------------
// One address
// ---------------------------------------------------------------------------

describe('link_audit_url_detail', function() {
    it('returns the verdict and the pages carrying the address', function() {
        $elementId = mcpElementId();
        mcpReference(mcpUrl('https://example.com/detail'), $elementId, null, ['linkText' => 'Read more']);

        $result = (new Capabilities())->urlDetail('https://example.com/detail');

        expect($result['status'])->toBe('broken')
            ->and($result['httpStatus'])->toBe(404)
            ->and($result['meaning'])->toBeString()
            ->and($result['whatToDo'])->toStartWith('Change the link to where the page lives now')
            ->and($result['places'])->toBe(1)
            ->and($result['appearsOn'][0]['elementId'])->toBe($elementId)
            ->and($result['appearsOn'][0]['linkText'])->toBe('Read more');
    });

    it('reads an address nobody has linked to as not found', function() {
        (new Capabilities())->urlDetail('https://example.com/never-seen');
    })->throws(ToolCallException::class, 'No link to that address');

    it('reads an address only another site carries as not found', function() {
        mcpReference(mcpUrl('https://example.com/detail-elsewhere'), mcpElementId(), (int)mcpOtherSite()->id);
        mcpActingAs(mcpReader());

        (new Capabilities())->urlDetail('https://example.com/detail-elsewhere');
    })->throws(ToolCallException::class, 'No link to that address');

    it('says a page the user may not view carries it, and nothing more', function() {
        mcpReference(mcpUrl('https://example.com/detail-hidden'), mcpElementId(), null, ['linkText' => 'Secret text']);
        mcpActingAs(mcpReader());

        $result = (new Capabilities())->urlDetail('https://example.com/detail-hidden');

        expect($result['appearsOn'])->toBe([[
            'hidden' => true,
            'site' => Craft::$app->getSites()->getPrimarySite()->handle,
        ]]);
    });
});
