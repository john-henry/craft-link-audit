<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use johnhenry\linkaudit\enums\ScanMode;
use johnhenry\linkaudit\enums\ScanStatus;
use johnhenry\linkaudit\enums\UrlStatus;
use johnhenry\linkaudit\LinkAudit;
use johnhenry\linkaudit\models\ExtractedLink;
use johnhenry\linkaudit\records\ChangeRecord;
use johnhenry\linkaudit\records\DigestRecord;
use johnhenry\linkaudit\records\HistoryRecord;
use johnhenry\linkaudit\records\ReferenceRecord;
use johnhenry\linkaudit\records\ScanRecord;
use johnhenry\linkaudit\records\UrlRecord;
use markhuot\craftpest\factories\User as UserFactory;

// ---------------------------------------------------------------------------
// The weekly summary
//
// History is recorded scan by scan, the way a finishing scan does it, and the
// summary is read back out of Craft's mailer in file transport. Helper names
// carry a `dg` prefix so they cannot collide with another file's.
// ---------------------------------------------------------------------------

/** Where file transport drops the messages this file sends. */
function dgMailPath(): string
{
    return Craft::$app->getPath()->getTempPath() . '/link-audit-digest-test';
}

/**
 * The messages sent since the folder was last cleared, decoded, since quoted
 * printable wraps long lines partway through a phrase.
 */
function dgSentMessages(): array
{
    return array_map(
        static fn(string $path): string => quoted_printable_decode((string)file_get_contents($path)),
        (array)glob(dgMailPath() . '/*.eml'),
    );
}

/** A broken URL with one reference on the primary site. */
function dgBroken(string $url): int
{
    Db::insert(UrlRecord::tableName(), [
        'urlHash' => sha1($url),
        'url' => $url,
        'host' => parse_url($url, PHP_URL_HOST) ?: '',
        'scheme' => 'https',
        'isInternal' => false,
        'status' => UrlStatus::Broken->value,
        'httpStatus' => 404,
        'dateFirstSeen' => Db::prepareDateForDb(new DateTime()),
        'nextCheckAfter' => Db::prepareDateForDb((new DateTime())->modify('+30 days')),
    ]);

    $urlId = (int)Craft::$app->getDb()->getLastInsertID(UrlRecord::tableName());

    Db::insert(ReferenceRecord::tableName(), [
        'urlId' => $urlId,
        'elementId' => (int)UserFactory::factory()->create()->id,
        'elementType' => craft\elements\User::class,
        'siteId' => dgSiteId(),
        'source' => ExtractedLink::SOURCE_FIELD,
    ]);

    return $urlId;
}

/** The primary site's id. */
function dgSiteId(): int
{
    return (int)Craft::$app->getSites()->getPrimarySite()->id;
}

/** A scan row, still open. */
function dgScan(ScanMode $mode = ScanMode::Full): int
{
    $scan = new ScanRecord([
        'siteId' => dgSiteId(),
        'mode' => $mode->value,
        'status' => ScanStatus::Checking->value,
    ]);
    $scan->save(false);

    return (int)$scan->id;
}

/** Records one scan of the primary site's broken list. */
function dgRecord(): void
{
    LinkAudit::getInstance()->getHistoryService()->recordScan(dgScan(), [dgSiteId()]);
}

/** Moves every history and change row back in time. */
function dgBackdateHistory(string $modifier): void
{
    $date = Db::prepareDateForDb(DateTimeHelper::now()->modify($modifier));

    Db::update(HistoryRecord::tableName(), ['dateCreated' => $date]);
    Db::update(ChangeRecord::tableName(), ['dateCreated' => $date]);
}

/** Turns the summary on, with email recipients and no per-scan messages. */
function dgEnable(): void
{
    $settings = LinkAudit::getInstance()->getSettings();
    $settings->notifyDigestEnabled = true;
    $settings->notifyEmailEnabled = false;
    $settings->notifyEmailRecipients = 'reports@example.com';
}

beforeEach(function() {
    $mailer = Craft::$app->getMailer();
    $mailer->useFileTransport = true;
    $mailer->fileTransportPath = dgMailPath();

    if (is_dir(dgMailPath())) {
        FileHelper::clearDirectory(dgMailPath());
    }

    $db = Craft::$app->getDb();

    foreach ([
        DigestRecord::tableName(),
        ChangeRecord::tableName(),
        HistoryRecord::tableName(),
        ReferenceRecord::tableName(),
        UrlRecord::tableName(),
    ] as $table) {
        $db->createCommand()->delete($table)->execute();
    }
});

afterEach(function() {
    Craft::$app->getMailer()->useFileTransport = false;

    $settings = LinkAudit::getInstance()->getSettings();
    $settings->notifyDigestEnabled = false;
    $settings->notifyEmailRecipients = '';
    $settings->notifySlackWebhookUrl = '';

    LinkAudit::getInstance()->getNotificationService()->setClient(Craft::createGuzzleClient());
});

it('sends nothing while it is switched off', function() {
    dgBroken('https://example.com/off-gone');
    dgRecord();

    expect(LinkAudit::getInstance()->getNotificationService()->sendDigestIfDue())->toBeFalse()
        ->and(dgSentMessages())->toBeEmpty();
});

it('emails the week to the recipients even with per-scan email off', function() {
    dgEnable();

    dgBroken('https://example.com/old-gone');
    dgRecord();
    $fixed = dgBroken('https://example.com/fixed-now');
    dgBroken('https://example.com/new-gone');
    dgRecord();
    Db::update(UrlRecord::tableName(), ['status' => UrlStatus::Ok->value], ['id' => $fixed]);
    dgRecord();

    expect(LinkAudit::getInstance()->getNotificationService()->sendDigestIfDue())->toBeTrue();

    $messages = dgSentMessages();

    expect($messages)->toHaveCount(1)
        ->and($messages[0])->toContain('reports@example.com')
        ->and($messages[0])->toContain('2 broken links now')
        ->and($messages[0])->toContain('2 broke and one was fixed')
        ->and($messages[0])->toContain('new-gone')
        ->and($messages[0])->not->toContain('fixed-now')
        ->and($messages[0])->not->toContain('old-gone')
        ->and((int)(new Query())->from([DigestRecord::tableName()])->count())->toBe(1);
});

it('names only addresses that broke in the period and are still broken', function() {
    dgEnable();

    dgBroken('https://example.com/baseline-gone');
    dgRecord();
    dgBroken('https://example.com/last-month-gone');
    dgRecord();
    dgBackdateHistory('-30 days');
    dgBroken('https://example.com/this-week-gone');
    dgRecord();

    LinkAudit::getInstance()->getNotificationService()->sendDigestIfDue();

    $messages = dgSentMessages();

    expect($messages)->toHaveCount(1)
        ->and($messages[0])->toContain('this-week-gone')
        ->and($messages[0])->not->toContain('last-month-gone')
        ->and($messages[0])->toContain('3 broken links now')
        ->and($messages[0])->toContain('One broke and none were fixed');
});

it('waits the best part of a week before sending another', function() {
    dgEnable();
    dgBroken('https://example.com/weekly-gone');
    dgRecord();

    $notifications = LinkAudit::getInstance()->getNotificationService();

    expect($notifications->sendDigestIfDue())->toBeTrue()
        ->and($notifications->sendDigestIfDue())->toBeFalse();

    Db::update(DigestRecord::tableName(), [
        'dateSent' => Db::prepareDateForDb(DateTimeHelper::now()->modify('-7 days')),
    ]);

    expect($notifications->sendDigestIfDue())->toBeTrue()
        ->and(dgSentMessages())->toHaveCount(2);
});

it('sends nothing before any scan has recorded history', function() {
    dgEnable();

    expect(LinkAudit::getInstance()->getNotificationService()->sendDigestIfDue())->toBeFalse()
        ->and(dgSentMessages())->toBeEmpty()
        ->and((new Query())->from([DigestRecord::tableName()])->exists())->toBeFalse();
});

it('sends nothing, and writes nothing down, when there is nowhere to send it', function() {
    LinkAudit::getInstance()->getSettings()->notifyDigestEnabled = true;
    dgBroken('https://example.com/nowhere-gone');
    dgRecord();

    expect(LinkAudit::getInstance()->getNotificationService()->sendDigestIfDue())->toBeFalse()
        ->and((new Query())->from([DigestRecord::tableName()])->exists())->toBeFalse();
});

it('posts to Slack when only the webhook is filled in', function() {
    $settings = LinkAudit::getInstance()->getSettings();
    $settings->notifyDigestEnabled = true;
    $settings->notifySlackEnabled = false;

    $host = parse_url((string)Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), PHP_URL_HOST);
    $settings->notifySlackWebhookUrl = "https://$host/link-audit-test-webhook/T000/B000/digest";

    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200)]));
    $stack->push(Middleware::history($history));
    LinkAudit::getInstance()->getNotificationService()->setClient(new Client(['handler' => $stack]));

    dgBroken('https://example.com/slack-gone');
    dgRecord();

    expect(LinkAudit::getInstance()->getNotificationService()->sendDigestIfDue())->toBeTrue()
        ->and($history)->toHaveCount(1)
        ->and((string)$history[0]['request']->getBody())->toContain('Weekly link summary')
        ->and(dgSentMessages())->toBeEmpty();
});

it('goes out when a full scan finishes, and not after a check-only run', function() {
    dgEnable();
    dgBroken('https://example.com/finalise-gone');
    dgRecord();

    LinkAudit::getInstance()->getScanService()->finalise(dgScan(ScanMode::CheckOnly));

    expect(dgSentMessages())->toBeEmpty();

    LinkAudit::getInstance()->getScanService()->finalise(dgScan(ScanMode::Full));

    expect(dgSentMessages())->toHaveCount(1);
});
