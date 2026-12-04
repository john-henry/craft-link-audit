<?php

/**
 * Database fixtures for the Link Audit browser suite.
 *
 * Runs against db_e2e only. CRAFT_E2E=1 is what points the root bootstrap at
 * that database, and the tool checks the connected database and Craft's
 * environment again once Craft is up, before it writes anything.
 *
 * Inside DDEV, from the repo root:
 *
 *   CRAFT_E2E=1 php plugins/craft-link-audit/tests/browser/fixtures/la-fixtures.php prepare
 *   CRAFT_E2E=1 php plugins/craft-link-audit/tests/browser/fixtures/la-fixtures.php seed
 *
 * Every command prints one JSON object on stdout. A refusal or failure prints
 * {"error": "..."} on stderr and exits 1.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */

use craft\db\Query;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Db;
use johnhenry\linkaudit\enums\UrlStatus;
use johnhenry\linkaudit\LinkAudit;
use johnhenry\linkaudit\records\ReferenceRecord;
use johnhenry\linkaudit\records\UrlRecord;

// Only ever executed as a script: anything that loads PHP files from tests/
// must not run it.
if (PHP_SAPI !== 'cli' || realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
    return;
}

const LA_E2E_DATABASE = 'db_e2e';
const LA_E2E_ENVIRONMENT = 'e2e';
const LA_E2E_ADMIN_EMAIL = 'la-e2e@e2e.test';
const LA_E2E_SECTION = 'laFixture';
const LA_E2E_SLUG = 'la-e2e-highlight';

/**
 * Prints an error as JSON on stderr and exits 1.
 *
 * @param string $message What went wrong.
 * @return never
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
function laE2eFail(string $message): never
{
    fwrite(STDERR, json_encode(['error' => $message], JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit(1);
}

/**
 * Prints a result as JSON on stdout.
 *
 * @param array<string, mixed> $data The result.
 * @return void
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
function laE2eOut(array $data): void
{
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
}

if (getenv('CRAFT_E2E') !== '1') {
    laE2eFail('Refusing to run: CRAFT_E2E=1 is not set, so this would connect to the development database.');
}

require dirname(__DIR__, 5) . '/bootstrap.php';

/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

$database = Craft::$app->getDb()->createCommand('SELECT DATABASE()')->queryScalar();

if ($database !== LA_E2E_DATABASE || Craft::$app->env !== LA_E2E_ENVIRONMENT) {
    laE2eFail(sprintf(
        'Refusing to run: connected to "%s" in environment "%s", not %s / %s.',
        $database,
        Craft::$app->env,
        LA_E2E_DATABASE,
        LA_E2E_ENVIRONMENT,
    ));
}

if (LinkAudit::getInstance() === null) {
    laE2eFail('The Link Audit plugin is not installed in db_e2e.');
}

/**
 * Empties the plugin's scan data and makes sure the E2E admin exists with a
 * fresh password.
 *
 * @return array{userId: int, email: string, password: string}
 * @throws Throwable
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
function laE2ePrepare(): array
{
    LinkAudit::getInstance()->getScanService()->resetAll();

    $password = Craft::$app->getSecurity()->generateRandomString(32);
    $user = User::find()->email(LA_E2E_ADMIN_EMAIL)->status(null)->one() ?? new User();

    $user->email = LA_E2E_ADMIN_EMAIL;
    $user->username = LA_E2E_ADMIN_EMAIL;
    $user->admin = true;
    $user->active = true;
    $user->pending = false;
    $user->passwordResetRequired = false;
    $user->newPassword = $password;

    if (!Craft::$app->getElements()->saveElement($user)) {
        laE2eFail('Could not save the E2E admin: ' . implode(' ', $user->getFirstErrors()));
    }

    return ['userId' => (int)$user->id, 'email' => LA_E2E_ADMIN_EMAIL, 'password' => $password];
}

/**
 * Rebuilds the fixture entry, reads its links and marks every one broken.
 *
 * The entry carries a broken link in each place the edit screen's scroller
 * has to find: a Link field on the first tab, two anchors in the rich
 * text field on the second tab, and a rich text field inside a Matrix entry.
 *
 * @return array{entryId: int, editPath: string, blockId: int, references: array<int, array<string, mixed>>}
 * @throws Throwable
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
function laE2eSeed(): array
{
    $elements = Craft::$app->getElements();
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;

    foreach (Entry::find()->section(LA_E2E_SECTION)->slug(LA_E2E_SLUG)->status(null)->site('*')->all() as $old) {
        $elements->deleteElement($old, true);
    }

    $section = Craft::$app->getEntries()->getSectionByHandle(LA_E2E_SECTION);

    if ($section === null) {
        laE2eFail('The laFixture section is missing from db_e2e.');
    }

    $entry = new Entry([
        'sectionId' => $section->id,
        'typeId' => $section->getEntryTypes()[0]->id,
        'siteId' => $siteId,
        'title' => 'Link Audit highlight fixture',
        'slug' => LA_E2E_SLUG,
    ]);

    $entry->setFieldValue('laLink', 'https://link.la-e2e.test/field');
    $entry->setFieldValue('laBody', implode('', [
        '<p>Opening paragraph with nothing in it.</p>',
        '<p>Read <a href="https://body.la-e2e.test/first">the first guide</a> before you start.</p>',
        '<p>Then <a href="https://body.la-e2e.test/second">the second guide</a> after.</p>',
    ]));
    $entry->setFieldValue('laBlocks', [
        'new1' => [
            'type' => 'laBlock',
            'title' => 'Block with a link',
            'fields' => [
                'laBody' => '<p>Inside <a href="https://block.la-e2e.test/nested">a nested link</a>.</p>',
            ],
        ],
    ]);

    if (!$elements->saveElement($entry)) {
        laE2eFail('Could not save the fixture entry: ' . implode(' ', $entry->getFirstErrors()));
    }

    $block = $entry->getFieldValue('laBlocks')->status(null)->one();

    if ($block === null) {
        laE2eFail('The fixture entry saved without its Matrix entry.');
    }

    LinkAudit::getInstance()->getScanService()->extractElement((int)$entry->id, Entry::class, $siteId);

    $owner = (int)$entry->id;
    $references = (new Query())
        ->select(['r.id', 'r.elementId', 'r.ownerElementId', 'r.fieldHandle', 'r.urlId', 'u.url'])
        ->from(['r' => ReferenceRecord::tableName()])
        ->innerJoin(['u' => UrlRecord::tableName()], '[[u.id]] = [[r.urlId]]')
        ->where(['or', ['r.elementId' => $owner], ['r.ownerElementId' => $owner]])
        ->andWhere(['r.siteId' => $siteId])
        ->orderBy(['u.url' => SORT_ASC])
        ->all();

    if (count($references) !== 4) {
        laE2eFail(sprintf('Expected 4 links on the fixture entry, found %d.', count($references)));
    }

    Craft::$app->getDb()->createCommand()->update(
        UrlRecord::tableName(),
        [
            'status' => UrlStatus::Broken->value,
            'httpStatus' => 404,
            'dateLastChecked' => Db::prepareDateForDb(new DateTime()),
            'dateLastBroken' => Db::prepareDateForDb(new DateTime()),
        ],
        ['id' => array_map(static fn(array $row): int => (int)$row['urlId'], $references)],
    )->execute();

    LinkAudit::getInstance()->getReportService()->invalidateCounts();

    return [
        'entryId' => $owner,
        'editPath' => (string)parse_url((string)$entry->getCpEditUrl(), PHP_URL_PATH),
        'blockId' => (int)$block->id,
        'references' => array_map(static fn(array $row): array => [
            'id' => (int)$row['id'],
            'url' => (string)$row['url'],
            'fieldHandle' => $row['fieldHandle'],
            'elementId' => (int)$row['elementId'],
        ], $references),
    ];
}

try {
    $command = $argv[1] ?? '';

    match ($command) {
        'prepare' => laE2eOut(laE2ePrepare()),
        'seed' => laE2eOut(laE2eSeed()),
        default => laE2eFail('Usage: la-fixtures.php prepare|seed'),
    };
} catch (Throwable $e) {
    laE2eFail(get_class($e) . ': ' . $e->getMessage());
}
