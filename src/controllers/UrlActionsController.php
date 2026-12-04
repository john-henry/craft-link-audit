<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\linkaudit\controllers;

use Craft;
use craft\helpers\DateTimeHelper;
use craft\i18n\Locale;
use DateTime;
use Exception;
use johnhenry\linkaudit\enums\UrlStatus;
use johnhenry\linkaudit\LinkAudit;
use Throwable;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * What a reader can do to a URL: check it again, ignore it, or bring an
 * ignored one back, one at a time or for every row ticked in a list.
 *
 * Kept apart from {@see UrlsController} because these change something and those
 * do not. That is not tidiness for its own sake: the read screens are fenced by
 * `viewReports` alone, and every action here asks for more on top of it.
 *
 * Each action answers twice over. A button in a Vue table posts with fetch and
 * wants JSON back; the same action posted from a plain form on the detail page
 * wants a flash message and a redirect. Supporting both is what lets the detail
 * page work with JavaScript switched off.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class UrlActionsController extends BaseController
{
    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Stops reporting one URL.
     *
     * @return Response JSON, or a redirect back to where the button was.
     * @throws BadRequestHttpException If the request is not a POST.
     * @throws ForbiddenHttpException If the user may not manage ignores.
     * @throws NotFoundHttpException If no URL has been seen with that hash, or
     *                               nothing on the user's sites points at it.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionIgnore(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(self::PERMISSION_MANAGE_IGNORES);

        $hash = $this->_requestedHash();
        $this->_url($hash);

        $note = trim((string)($this->request->getBodyParam('note') ?? ''));
        $userId = Craft::$app->getUser()->getId();

        $ignored = LinkAudit::$plugin->getIgnoreService()->ignoreUrl(
            $hash,
            $note !== '' ? $note : null,
            $userId !== null ? (int)$userId : null,
        );

        if (!$ignored) {
            throw new NotFoundHttpException(Craft::t('link-audit', 'No URL has been seen with that address.'));
        }

        return $this->_respond(
            Craft::t('link-audit', 'That URL will not be reported again until somebody restores it.'),
        );
    }

    /**
     * Stops reporting every URL ticked in a list.
     *
     * @return Response JSON, or a redirect back to the list.
     * @throws BadRequestHttpException If the request is not a POST, or names no
     *                                 URLs.
     * @throws ForbiddenHttpException If the user may not manage ignores, or may
     *                                not edit any site.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionIgnoreSelected(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(self::PERMISSION_MANAGE_IGNORES);

        $userId = Craft::$app->getUser()->getId();
        $ignores = LinkAudit::$plugin->getIgnoreService();
        $count = 0;

        foreach ($this->_selectedUrls() as $row) {
            if ($ignores->ignoreUrl($row['urlHash'], null, $userId !== null ? (int)$userId : null)) {
                $count++;
            }
        }

        return $this->_respondToList(Craft::t(
            'link-audit',
            '{count, plural, one{# link} other{# links}} will not be reported again until somebody restores {count, plural, one{it} other{them}}.',
            ['count' => $count],
        ));
    }

    /**
     * Brings every URL ticked on the Ignored list back into the reports, and
     * queues a fresh check of them.
     *
     * Queued rather than checked there and then, unlike the one-URL restore: a
     * page of rows is a page of outbound requests.
     *
     * @return Response JSON, or a redirect back to the list.
     * @throws BadRequestHttpException If the request is not a POST, or names no
     *                                 URLs.
     * @throws ForbiddenHttpException If the user may not manage ignores, or may
     *                                not edit any site.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionRestoreSelected(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(self::PERMISSION_MANAGE_IGNORES);

        $posted = $this->request->getBodyParam('hashes');
        $hashes = is_array($posted) ? array_values(array_filter(array_map('strval', $posted))) : [];

        if ($hashes === []) {
            throw new BadRequestHttpException('No URLs were named.');
        }

        $report = LinkAudit::$plugin->getReportService();
        $ignores = LinkAudit::$plugin->getIgnoreService();
        $urlIds = [];

        foreach ($hashes as $hash) {
            $row = $report->urlByHash($hash);

            if ($row !== null) {
                $urlIds[] = (int)$row['id'];
            }
        }

        $restored = [];

        foreach ($report->readableUrls($urlIds, $this->allowedSiteIds()) as $row) {
            if ($ignores->restoreUrl($row['urlHash'])) {
                $restored[] = $row['id'];
            }
        }

        if ($restored === []) {
            return $this->_respondToList(
                Craft::t('link-audit', 'None of those could be restored.'),
                success: false,
            );
        }

        LinkAudit::$plugin->getScanService()->recheckUrls($restored);

        return $this->_respondToList(Craft::t(
            'link-audit',
            '{count, plural, one{# link is} other{# links are}} back on the lists and queued for a fresh check.',
            ['count' => count($restored)],
        ));
    }

    /**
     * Queues a fresh check of every URL ticked in a list.
     *
     * Queued rather than inline, unlike the one-URL recheck: a page of rows is
     * a page of outbound requests, and that is the queue's job.
     *
     * @return Response JSON, or a redirect back to the list.
     * @throws BadRequestHttpException If the request is not a POST, or names no
     *                                 URLs.
     * @throws ForbiddenHttpException If the user may not run scans, or may not
     *                                edit any site.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionRecheckSelected(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(self::PERMISSION_RUN_SCANS);

        $urlIds = array_map(static fn(array $row): int => $row['id'], $this->_selectedUrls());
        $count = LinkAudit::$plugin->getScanService()->recheckUrls($urlIds);

        if ($count === 0) {
            return $this->_respondToList(
                Craft::t('link-audit', 'None of those can be checked. An ignored link has to be restored first.'),
                success: false,
            );
        }

        return $this->_respondToList(Craft::t(
            'link-audit',
            '{count, plural, one{# link is} other{# links are}} queued for a fresh check. The list catches up once the queue has been through them.',
            ['count' => $count],
        ));
    }

    /**
     * Checks one URL again, there and then.
     *
     * Inline rather than queued: it is one URL and one request, and somebody is
     * sitting there waiting for the answer. It goes through the same code the
     * check phase uses, so an internal link is answered from the database, an
     * external one goes out through the scheduler, and the verdict lands on the
     * row the same way it would during a scan.
     *
     * @return Response JSON, or a redirect back to where the button was.
     * @throws BadRequestHttpException If the request is not a POST.
     * @throws Exception If a time to live setting cannot be turned into an
     *                   interval.
     * @throws ForbiddenHttpException If the user may not run scans.
     * @throws NotFoundHttpException If no URL has been seen with that hash, or
     *                               nothing on the user's sites points at it.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionRecheck(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(self::PERMISSION_RUN_SCANS);

        $report = LinkAudit::$plugin->getReportService();
        $hash = $this->_requestedHash();
        $row = $this->_url($hash);

        if ((string)$row['status'] === UrlStatus::Ignored->value) {
            return $this->_respond(
                Craft::t('link-audit', 'That URL is ignored, so it is not checked. Restore it first.'),
                success: false,
            );
        }

        $checked = LinkAudit::$plugin->getScanService()->checkChunk([$row], inline: true);

        if ($checked === 0) {
            return $this->_respond(
                Craft::t('link-audit', 'The host asked to be left alone for a while, so nothing was checked. Try again shortly.'),
                success: false,
            );
        }

        $fresh = $report->urlByHash($hash) ?? $row;
        $status = UrlStatus::tryFrom((string)$fresh['status']) ?? UrlStatus::Pending;

        return $this->_respond(
            Craft::t('link-audit', 'Checked: {verdict}.', ['verdict' => $status->label()]),
            ['verdict' => $this->_verdictPayload($fresh, $status)],
        );
    }

    /**
     * Rereads one page and queues a fresh check of everything it links to.
     *
     * The links panel's button. Queued rather than inline, unlike the one-URL
     * recheck above: a page can carry dozens of links, and dozens of outbound
     * requests are the queue's job, not a browser request's. The panel says
     * so, and the counts catch up when the queue has been through them.
     *
     * @return Response JSON.
     * @throws BadRequestHttpException If the request is not a POST that accepts
     *                                 JSON, or a required parameter is missing.
     * @throws ForbiddenHttpException If the user may not run scans, or may not
     *                                edit the site.
     * @throws NotFoundHttpException If no element with that id can be seen on
     *                               the site.
     * @throws Throwable If the element's reference rows cannot be rebuilt.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionRecheckElement(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(self::PERMISSION_RUN_SCANS);
        $this->requireAcceptsJson();

        $elementId = (int)$this->request->getRequiredBodyParam('elementId');
        $siteId = (int)$this->request->getRequiredBodyParam('siteId');

        if (!in_array($siteId, $this->allowedSiteIds(), true)) {
            throw new ForbiddenHttpException(
                Craft::t('link-audit', 'You are not allowed to edit that site.'),
            );
        }

        // The element is resolved and checked before any work is done. Taking
        // the id on trust let a posted id that names nothing, or something the
        // reader may not see, still cost a scan row, an orphan prune sweep and
        // a notification run before the miss was noticed.
        $element = Craft::$app->getElements()->getElementById($elementId, null, $siteId);
        $user = Craft::$app->getUser()->getIdentity();

        if ($element === null || $user === null || !$element->canView($user)) {
            throw new NotFoundHttpException(Craft::t('link-audit', 'No such page.'));
        }

        $count = LinkAudit::$plugin->getScanService()->recheckElementLinks($elementId, $siteId);

        if ($count === 0) {
            return $this->asJson([
                'success' => true,
                'count' => 0,
                'message' => Craft::t('link-audit', 'The page was read again and carries no links to check.'),
            ]);
        }

        return $this->asJson([
            'success' => true,
            'count' => $count,
            'message' => Craft::t(
                'link-audit',
                'The page was read again and {count, plural, one{its link is} other{its # links are}} queued for a fresh check. The panel catches up once the queue has been through them.',
                ['count' => $count],
            ),
        ]);
    }

    /**
     * Brings an ignored URL back into the reports and checks it there and then.
     *
     * The check is immediate, and deliberately not gated on the scan permission:
     * it is one request, made as a consequence of an action the reader was
     * entitled to take, and the alternative leaves the URL pending on no list at
     * all until the next scan happens by. The check goes through the same code
     * the check phase uses, so host politeness still applies; a host in a
     * backoff window leaves the URL pending with a plain word about it.
     *
     * @return Response JSON, or a redirect back to where the button was.
     * @throws BadRequestHttpException If the request is not a POST.
     * @throws Exception If a time to live setting cannot be turned into an
     *                   interval.
     * @throws ForbiddenHttpException If the user may not manage ignores.
     * @throws NotFoundHttpException If no URL has been seen with that hash,
     *                               nothing on the user's sites points at it, or
     *                               it was not ignored.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionRestore(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(self::PERMISSION_MANAGE_IGNORES);

        $hash = $this->_requestedHash();
        $this->_url($hash);

        if (!LinkAudit::$plugin->getIgnoreService()->restoreUrl($hash)) {
            throw new NotFoundHttpException(Craft::t('link-audit', 'That URL was not ignored.'));
        }

        $report = LinkAudit::$plugin->getReportService();
        $row = $report->urlByHash($hash);
        $checked = $row !== null ? LinkAudit::$plugin->getScanService()->checkChunk([$row], inline: true) : 0;

        if ($checked === 0) {
            return $this->_respond(
                Craft::t('link-audit', 'Restored. The host asked to be left alone for a while, so it gets its verdict at the next check.'),
            );
        }

        $fresh = $report->urlByHash($hash) ?? $row;
        $status = UrlStatus::tryFrom((string)$fresh['status']) ?? UrlStatus::Pending;

        return $this->_respond(
            Craft::t('link-audit', 'Restored and checked: {verdict}.', ['verdict' => $status->label()]),
            ['verdict' => $this->_verdictPayload($fresh, $status)],
        );
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * A stored date, formatted for the reader.
     *
     * @param mixed $value The stored value.
     * @return string The formatted date, or an empty string when there is none.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _formatDate(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $date = DateTimeHelper::toDateTime((string)$value);

        if (!$date instanceof DateTime) {
            return '';
        }

        return (string)Craft::$app->getFormatter()->asDatetime($date, Locale::LENGTH_SHORT);
    }

    /**
     * The hash the request is asking about.
     *
     * @return string The hash.
     * @throws BadRequestHttpException If the request carries no hash.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _requestedHash(): string
    {
        $hash = trim((string)($this->request->getBodyParam('hash') ?? ''));

        if ($hash === '') {
            throw new BadRequestHttpException('No URL was named.');
        }

        return $hash;
    }

    /**
     * Answers in whichever way the caller asked.
     *
     * @param string $message What happened, in the reader's terms.
     * @param array<string, mixed> $data Anything else the JSON caller wants.
     * @param bool $success Whether it worked.
     * @return Response The response.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _respond(string $message, array $data = [], bool $success = true): Response
    {
        if ($this->request->getAcceptsJson()) {
            return $this->asJson(array_merge([
                'success' => $success,
                'message' => $message,
            ], $success ? $data : ['error' => $message]));
        }

        if ($success) {
            $this->setSuccessFlash($message);
        } else {
            $this->setFailFlash($message);
        }

        return $this->redirectToPostedUrl();
    }

    /**
     * Answers a bulk action posted from a list.
     *
     * The admin table posts its form to the list's own address, so that
     * address, site and filters included, is where the reader goes back to.
     *
     * @param string $message What happened, in the reader's terms.
     * @param bool $success Whether it worked.
     * @return Response The response.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _respondToList(string $message, bool $success = true): Response
    {
        if ($this->request->getAcceptsJson()) {
            return $this->asJson($success
                ? ['success' => true, 'message' => $message]
                : ['success' => false, 'error' => $message]);
        }

        if ($success) {
            $this->setSuccessFlash($message);
        } else {
            $this->setFailFlash($message);
        }

        return $this->redirect($this->request->getUrl());
    }

    /**
     * The ticked URL rows this user is entitled to act on.
     *
     * @return array<int, array{id: int, urlHash: string, status: string}> The
     *                                                                     rows.
     * @throws BadRequestHttpException If the request names no URLs.
     * @throws ForbiddenHttpException If the user may not edit any site.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _selectedUrls(): array
    {
        $posted = $this->request->getBodyParam('ids');
        $ids = is_array($posted)
            ? array_values(array_filter(array_map('intval', $posted), static fn(int $id): bool => $id > 0))
            : [];

        if ($ids === []) {
            throw new BadRequestHttpException('No URLs were named.');
        }

        return LinkAudit::$plugin->getReportService()->readableUrls($ids, $this->allowedSiteIds());
    }

    /**
     * One URL row this user is entitled to act on, or a 404.
     *
     * The hash arrives on a POST body and is fenced by nothing on its own, so
     * every action here resolves it through this rather than handing it straight
     * to a service. A hash for a URL only referenced on somebody else's site
     * gets the same answer as a hash nobody recognises, which is the point: the
     * refusal must not say whether the URL exists.
     *
     * @param string $hash The sha1 of the normalised URL.
     * @return array<string, mixed> The row.
     * @throws ForbiddenHttpException If the user may not edit any site.
     * @throws NotFoundHttpException If no URL has been seen with that hash, or
     *                               nothing on the user's sites points at it.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _url(string $hash): array
    {
        $row = LinkAudit::$plugin->getReportService()->urlByHash($hash);

        if ($row === null) {
            throw new NotFoundHttpException(Craft::t('link-audit', 'No URL has been seen with that address.'));
        }

        $this->requireReadableUrl((int)$row['id']);

        return $row;
    }

    /**
     * The verdict a JSON caller wants back after a check.
     *
     * @param array<string, mixed> $fresh The row as it stands after the check.
     * @param UrlStatus $status The row's status.
     * @return array<string, mixed> The payload.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _verdictPayload(array $fresh, UrlStatus $status): array
    {
        return [
            'status' => $status->value,
            'label' => $status->label(),
            'colour' => $status->colour(),
            'httpStatus' => $fresh['httpStatus'] !== null ? (int)$fresh['httpStatus'] : null,
            'checked' => $this->_formatDate($fresh['dateLastChecked']),
        ];
    }
}
