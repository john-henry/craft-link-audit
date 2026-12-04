<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\linkaudit\mcp;

use Craft;
use craft\base\ElementInterface;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use craft\mcp\attributes\RequiresPermission;
use craft\models\Site;
use johnhenry\linkaudit\controllers\BaseController;
use johnhenry\linkaudit\enums\ScanMode;
use johnhenry\linkaudit\enums\ScanStatus;
use johnhenry\linkaudit\enums\UrlStatus;
use johnhenry\linkaudit\helpers\UrlNormaliser;
use johnhenry\linkaudit\LinkAudit;
use johnhenry\linkaudit\models\Verdict;
use johnhenry\linkaudit\services\ReportService;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

/**
 * Link Audit MCP capabilities.
 *
 * The tools Craft's MCP servers offer to agents: the report's headline counts,
 * a list of links by verdict, the links on one page and everything known about
 * one address. Each is read-only and needs the same permission as the report
 * screens, and each is fenced to the sites the user may edit, as the screens
 * are.
 *
 * Only loaded on Craft 5.12 and later, since the attributes it carries come
 * from Craft's MCP SDK.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class Capabilities
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string[] The verdicts the list tool accepts.
     */
    public const LIST_STATUSES = ['broken', 'redirect', 'unreachable', 'blocked', 'pending'];

    /**
     * @var int The most rows the list tool returns.
     */
    public const MAX_LIMIT = 100;

    /**
     * @var string What the site argument accepts, for the tool schemas.
     */
    private const SITE_DESCRIPTION = 'A Craft site handle. Leave out for the primary site, or the first site the user may edit.';

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns the headline counts for a site, the last scan and the hosts with
     * the most broken links.
     *
     * @param string|null $site The site handle, or null for the default.
     * @return array<string, mixed> The summary payload.
     * @throws ToolCallException if the site is unknown or the user may not read it.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    #[McpTool(
        name: 'link_audit_summary',
        description: 'Returns the Link Audit report for one site: how many addresses in its content are broken, permanently redirected, not answering, unverifiable or not checked yet, how many broken links point at the site itself, when the last scan ran, and the hosts with the most broken links. Each address is counted once, however many pages carry it.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission(BaseController::PERMISSION_VIEW_REPORTS)]
    public function summary(
        #[Schema(description: self::SITE_DESCRIPTION)]
        ?string $site = null,
    ): array {
        $resolved = $this->_site($site);
        $siteId = (int)$resolved->id;
        $report = $this->_report();
        $counts = $report->verdictCounts($siteId);
        $scan = $report->latestScan();

        return [
            'site' => $resolved->handle,
            'counts' => [
                'broken' => $counts[UrlStatus::Broken->value],
                'brokenOnOwnSites' => $report->internalBrokenCount($siteId),
                'permanentRedirects' => $counts['permanentRedirect'],
                'noAnswer' => $counts[UrlStatus::Unreachable->value],
                'unverifiable' => $counts[UrlStatus::Blocked->value],
                'notCheckedYet' => $counts[UrlStatus::Pending->value],
                'working' => $counts[UrlStatus::Ok->value],
            ],
            'lastScan' => $scan === null ? null : [
                'finished' => $this->_date($scan['dateFinished'] ?? null),
                'stoppedEarly' => (string)$scan['status'] === ScanStatus::Cancelled->value,
                'kind' => ScanMode::tryFrom((string)$scan['mode'])?->label() ?? (string)$scan['mode'],
                'contentItemsRead' => (int)$scan['elementsScanned'],
                'urlsChecked' => (int)$scan['urlsChecked'],
            ],
            'hostsWithMostBrokenLinks' => $report->topHosts($siteId),
        ];
    }

    /**
     * Returns a page of the addresses holding one verdict on a site.
     *
     * @param string $status The verdict, one of {@see self::LIST_STATUSES}.
     * @param string|null $site The site handle, or null for the default.
     * @param string|null $host Only addresses on this host.
     * @param bool|null $internal Only addresses on this installation's own sites
     *                            (true), or only elsewhere (false).
     * @param string|null $search Only addresses containing this text.
     * @param bool|null $permanent For redirects, only permanent (true) or only
     *                             temporary (false) ones.
     * @param int $limit The most rows to return.
     * @param int $page The page number, from one.
     * @return array<string, mixed> The list payload.
     * @throws ToolCallException if an argument is invalid or the user may not read the site.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    #[McpTool(
        name: 'link_audit_list_links',
        description: 'Lists the addresses on one site that hold a Link Audit verdict, the places that carry each one first. Verdicts: broken, redirect, unreachable (not answering), blocked (refused an automated check, most likely fine in a browser), pending (not checked yet). Use link_audit_url_detail to see the pages carrying an address.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission(BaseController::PERMISSION_VIEW_REPORTS)]
    public function listLinks(
        #[Schema(enum: self::LIST_STATUSES)]
        string $status = 'broken',
        #[Schema(description: self::SITE_DESCRIPTION)]
        ?string $site = null,
        #[Schema(description: 'Only addresses on this host, such as www.example.com.')]
        ?string $host = null,
        #[Schema(description: 'True for only addresses on this installation\'s own sites, false for only addresses elsewhere.')]
        ?bool $internal = null,
        #[Schema(description: 'Only addresses containing this text.')]
        ?string $search = null,
        #[Schema(description: 'For redirects: true for only permanent ones, false for only temporary ones.')]
        ?bool $permanent = null,
        #[Schema(minimum: 1, maximum: self::MAX_LIMIT)]
        int $limit = 25,
        #[Schema(minimum: 1)]
        int $page = 1,
    ): array {
        if (!in_array($status, self::LIST_STATUSES, true)) {
            throw new ToolCallException('Unknown status. Use one of: ' . implode(', ', self::LIST_STATUSES) . '.');
        }

        $resolved = $this->_site($site);
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $page = max(1, $page);
        $filters = array_filter([
            'host' => $host !== null ? strtolower(trim($host)) : null,
            'internal' => $internal !== null ? ($internal ? '1' : '0') : null,
            'search' => $search !== null ? trim($search) : null,
            'permanent' => $permanent !== null ? ($permanent ? '1' : '0') : null,
        ], static fn(?string $value): bool => $value !== null && $value !== '');

        $table = $this->_report()->urlTable(
            UrlStatus::from($status),
            (int)$resolved->id,
            $filters,
            $page,
            $limit,
            'refCount',
            SORT_DESC,
        );

        return [
            'site' => $resolved->handle,
            'status' => $status,
            'total' => $table['total'],
            'page' => $page,
            'limit' => $limit,
            'links' => array_map(fn(array $row): array => [
                'url' => (string)$row['url'],
                'host' => (string)$row['host'],
                'places' => (int)$row['refCount'],
                'httpStatus' => $row['httpStatus'] !== null ? (int)$row['httpStatus'] : null,
                'reason' => Verdict::reasonLabel($row['reason'] !== null ? (string)$row['reason'] : null),
                'finalUrl' => $row['finalUrl'] !== null ? (string)$row['finalUrl'] : null,
                'permanentRedirect' => $row['redirectPermanent'] !== null ? (bool)$row['redirectPermanent'] : null,
                'lastChecked' => $this->_date($row['dateLastChecked'] ?? null),
            ], $table['rows']),
        ];
    }

    /**
     * Returns the links on one page and which of them are broken, with where
     * each broken one sits.
     *
     * @param int $elementId The ID of the entry, or other element, the page belongs to.
     * @param string|null $site The site handle, or null for the default.
     * @return array<string, mixed> The page payload.
     * @throws ToolCallException if the site or element can't be read.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    #[McpTool(
        name: 'link_audit_page_links',
        description: 'Returns how many links one Craft entry (or other element) carries, how many have been checked, and its broken links with the field, block and link text each sits in, as found by the last Link Audit scan.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission(BaseController::PERMISSION_VIEW_REPORTS)]
    public function pageLinks(
        #[Schema(description: 'The ID of the Craft entry, or other element, to report on.')]
        int $elementId,
        #[Schema(description: self::SITE_DESCRIPTION)]
        ?string $site = null,
    ): array {
        $resolved = $this->_site($site);
        $element = $this->_element($elementId, (int)$resolved->id);
        $summary = $this->_report()->elementSummary($elementId, (int)$resolved->id, self::MAX_LIMIT);

        return [
            'site' => $resolved->handle,
            'elementId' => $elementId,
            'title' => (string)$element,
            'editUrl' => $element->getCpEditUrl(),
            'links' => $summary['total'],
            'checked' => $summary['checked'],
            'broken' => $summary['broken'],
            'lastChecked' => $summary['lastChecked']?->format(DATE_ATOM),
            'brokenLinks' => array_map(static fn(array $row): array => [
                'url' => (string)$row['url'],
                'httpStatus' => $row['httpStatus'] !== null ? (int)$row['httpStatus'] : null,
                'meaning' => $row['httpStatusLabel'],
                'fieldHandle' => $row['fieldHandle'],
                'blockId' => $row['blockId'],
                'linkText' => $row['linkText'],
                'rawHref' => $row['rawHref'],
            ], $summary['brokenUrls']),
        ];
    }

    /**
     * Returns everything the report knows about one address, and every place
     * on the user's sites that carries it.
     *
     * @param string $url The address, absolute or as a path on the site.
     * @param string|null $site The site handle, or null for the default.
     * @return array<string, mixed> The address payload.
     * @throws ToolCallException if the address hasn't been seen on a site the user may read.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    #[McpTool(
        name: 'link_audit_url_detail',
        description: 'Returns what Link Audit knows about one address: its verdict, the response code and what it means, why it got that verdict, where a redirect ends up, when it was last checked and last worked, and every page, field and block on the user\'s sites that carries it, with an edit URL for each.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission(BaseController::PERMISSION_VIEW_REPORTS)]
    public function urlDetail(
        #[Schema(description: 'The address, absolute (https://example.com/page) or a path on the site (/page).')]
        string $url,
        #[Schema(description: self::SITE_DESCRIPTION . ' Also the site a path is read against.')]
        ?string $site = null,
    ): array {
        $resolved = $this->_site($site);
        $report = $this->_report();
        $normalised = UrlNormaliser::normalise(
            trim($url),
            $resolved->getBaseUrl(),
            LinkAudit::$plugin->getSettings()->stripTrackingParams,
        );
        $row = $normalised !== null ? $report->urlByHash(UrlNormaliser::hash($normalised)) : null;
        $siteIds = array_map(static fn(Site $readable): int => (int)$readable->id, $report->readableSites());

        // One message for an address never seen and one seen only on sites
        // this user can't read, so the tool doesn't confirm the latter exists.
        if ($row === null || $report->referenceCount((int)$row['id'], $siteIds) === 0) {
            throw new ToolCallException('No link to that address has been found on a site you can read.');
        }

        $status = UrlStatus::tryFrom((string)$row['status']) ?? UrlStatus::Pending;
        $httpStatus = $row['httpStatus'] !== null ? (int)$row['httpStatus'] : null;
        $user = Craft::$app->getUser()->getIdentity();

        return [
            'url' => (string)$row['url'],
            'status' => $status->value,
            'statusLabel' => $status->label(),
            'httpStatus' => $httpStatus,
            'meaning' => Verdict::httpStatusLabel($httpStatus),
            'reason' => Verdict::reasonLabel($row['reason'] !== null ? (string)$row['reason'] : null),
            'whatToDo' => Verdict::nextStep(
                $status,
                $httpStatus,
                $row['redirectPermanent'] !== null ? (bool)$row['redirectPermanent'] : null,
                $row['reason'] !== null ? (string)$row['reason'] : null,
            ),
            'finalUrl' => $row['finalUrl'] !== null ? (string)$row['finalUrl'] : null,
            'redirectCount' => (int)$row['redirectCount'],
            'permanentRedirect' => $row['redirectPermanent'] !== null ? (bool)$row['redirectPermanent'] : null,
            'firstSeen' => $this->_date($row['dateFirstSeen'] ?? null),
            'lastChecked' => $this->_date($row['dateLastChecked'] ?? null),
            'lastWorked' => $this->_date($row['dateLastOk'] ?? null),
            'places' => $report->referenceCount((int)$row['id'], $siteIds),
            'appearsOn' => array_map(
                static fn(array $reference): array => $reference['hidden']
                    ? ['hidden' => true, 'site' => $reference['site']?->handle]
                    : [
                        'title' => $reference['element'] !== null ? (string)$reference['element'] : null,
                        'elementId' => $reference['element']?->id,
                        'site' => $reference['site']?->handle,
                        'field' => $reference['fieldName'],
                        'fieldHandle' => $reference['fieldHandle'],
                        'blockType' => $reference['blockType'],
                        'linkText' => $reference['linkText'],
                        'editUrl' => $reference['editUrl'],
                    ],
                $report->references((int)$row['id'], $siteIds, $user instanceof User ? $user : null, ReportService::MAX_REFERENCES),
            ),
        ];
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Returns the site a tool reads, once it's known to be one the user may
     * read a report for.
     *
     * @param string|null $handle The site handle, or null for the default.
     * @return Site The site.
     * @throws ToolCallException if the handle is unknown, or the user may read
     * no site or not this one.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _site(?string $handle): Site
    {
        $readable = $this->_report()->readableSites();

        if ($readable === []) {
            throw new ToolCallException('You are not allowed to read a Link Audit report for any site.');
        }

        if ($handle === null || $handle === '') {
            $primaryId = (int)Craft::$app->getSites()->getPrimarySite()->id;

            foreach ($readable as $site) {
                if ((int)$site->id === $primaryId) {
                    return $site;
                }
            }

            return $readable[0];
        }

        foreach ($readable as $site) {
            if ($site->handle === $handle) {
                return $site;
            }
        }

        // The same answer for a site that doesn't exist and one the user can't
        // edit, so the tool doesn't confirm a site's handle to someone outside it.
        throw new ToolCallException('Unknown site handle.');
    }

    /**
     * Returns an element the current user may view.
     *
     * @param int $elementId The element ID.
     * @param int $siteId The site to load it on.
     * @return ElementInterface The element.
     * @throws ToolCallException if there's no such element or the user can't view it.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _element(int $elementId, int $siteId): ElementInterface
    {
        $element = Craft::$app->getElements()->getElementById($elementId, null, $siteId);
        $user = Craft::$app->getUser()->getIdentity();

        // One message for both cases, so the tool doesn't confirm that an
        // element the user can't see exists.
        if ($element === null || !$user instanceof User || !$element->canView($user)) {
            throw new ToolCallException('Element not found.');
        }

        return $element;
    }

    /**
     * Formats a stored datetime column for an agent.
     *
     * @param mixed $value The naive UTC column value.
     * @return string|null The ISO 8601 date, or null when there is none.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $date = DateTimeHelper::toDateTime($value);

        return $date !== false ? $date->format(DATE_ATOM) : null;
    }

    /**
     * The report service.
     *
     * @return ReportService The service.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _report(): ReportService
    {
        return LinkAudit::$plugin->getReportService();
    }
}
