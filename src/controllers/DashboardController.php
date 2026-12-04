<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\linkaudit\controllers;

use Craft;
use craft\helpers\DateTimeHelper;
use DateTimeInterface;
use johnhenry\linkaudit\enums\BrokenCause;
use johnhenry\linkaudit\enums\ScanMode;
use johnhenry\linkaudit\enums\ScanStatus;
use johnhenry\linkaudit\enums\UrlStatus;
use johnhenry\linkaudit\LinkAudit;
use yii\base\InvalidConfigException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * The overview screen.
 *
 * One page answering the only question anybody opens this plugin with: how bad
 * is it, and what to do about it. The broken count up top, then the pages to fix
 * first, since an editor fixes a page rather than an address, then a few hints
 * about links that share a cause.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class DashboardController extends BaseController
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var int How many broken links one host needs before the Overview
     * suggests dealing with them together.
     */
    private const _HOST_HINT_MINIMUM = 3;

    /**
     * @var int How many pages one broken address must be on before the
     * Overview points out that fixing it once may clear them all.
     */
    private const _SHARED_LINK_MINIMUM = 3;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * The overview.
     *
     * @return Response The rendered page.
     * @throws ForbiddenHttpException If the user may not read the reports, or
     *                                may not edit any site.
     * @throws InvalidConfigException If a service, the site or the action URL
     *                                cannot be resolved.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionIndex(): Response
    {
        $report = LinkAudit::$plugin->getReportService();
        $history = LinkAudit::$plugin->getHistoryService();
        $site = $this->requestedSite();
        $siteId = (int)$site->id;
        $latestScan = $report->latestScan();
        $runningScan = $report->runningScan();
        $canRunScans = Craft::$app->getUser()->checkPermission(self::PERMISSION_RUN_SCANS);
        $counts = $report->verdictCounts($siteId);
        $settings = LinkAudit::$plugin->getSettings();
        $hasBroken = (int)$counts[UrlStatus::Broken->value] > 0;
        $hints = null;

        if ($hasBroken) {
            $topHosts = $report->topHosts($siteId, 1);
            $sharedLink = $report->topBrokenByPlaces($siteId, 1)[0] ?? null;
            $lastScanStarted = $latestScan !== null
                ? DateTimeHelper::toDateTime($latestScan['dateStarted'])
                : false;

            $hints = [
                'internalBroken' => $report->internalBrokenCount($siteId),
                // One address on many pages is usually in shared content, like
                // a footer, where one edit fixes every page at once.
                'sharedLink' => ($sharedLink['pages'] ?? 0) >= self::_SHARED_LINK_MINIMUM
                    ? $sharedLink
                    : null,
                // One host behind several broken links usually means one cause:
                // a site that moved or closed, fixed with one find-and-replace.
                'topHost' => ($topHosts[0]['total'] ?? 0) >= self::_HOST_HINT_MINIMUM
                    ? $topHosts[0]
                    : null,
                'recentlyBroken' => $report->recentlyBrokenCount(
                    $siteId,
                    DateTimeHelper::now()->modify('-7 days'),
                ),
                'firstSeenBroken' => $lastScanStarted instanceof DateTimeInterface
                    ? $report->firstSeenBrokenCount($siteId, $lastScanStarted)
                    : 0,
            ];
        }

        // One read serves both: the table shows the most recent few scans, and
        // the trend line above it reaches further back, oldest first.
        $recentScans = $history->recentScans([$siteId], 20);

        $brokenCauses = [];

        if ($hasBroken) {
            foreach ($report->brokenCauses($siteId) as $cause => $total) {
                $brokenCauses[] = ['cause' => BrokenCause::from($cause), 'total' => $total];
            }
        }

        $this->registerJsTranslations();

        return $this->renderTemplate('link-audit/index', [
            'site' => $site,
            'siteId' => $siteId,
            'siteHandle' => $site->handle,
            'sites' => $this->allowedSites(),
            'canRunScans' => $canRunScans,
            'counts' => $counts,
            'hints' => $hints,
            'pagesToFix' => $hasBroken ? $report->pagesToFix($siteId) : [],
            'brokenPageCount' => $hasBroken ? $report->brokenPageCount($siteId) : 0,
            'brokenCauses' => $brokenCauses,
            'latestScan' => $latestScan,
            'latestScanMode' => $latestScan !== null
                ? (ScanMode::tryFrom((string)$latestScan['mode'])?->label() ?? (string)$latestScan['mode'])
                : null,
            'runningScan' => $runningScan,
            'runningScanStatus' => $runningScan !== null
                ? (ScanStatus::tryFrom((string)$runningScan['status'])?->label() ?? (string)$runningScan['status'])
                : null,
            'brokenRecheckHours' => $settings->brokenRecheckHours,
            'okTtlDays' => $settings->okTtlDays,
            'history' => array_slice($recentScans, 0, 8),
            'trend' => array_reverse($recentScans),
            'recentlyFixed' => $history->recentlyFixed([$siteId]),
        ]);
    }
}
