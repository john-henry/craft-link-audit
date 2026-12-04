<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\linkaudit\enums;

use Craft;
use johnhenry\linkaudit\models\Verdict;

/**
 * Why a broken link is broken, grouped by what it takes to fix it.
 *
 * A broken URL row carries its last response code and a reason. The causes
 * are read off those two in a fixed order: a reason that names the failure
 * (a missing anchor, a domain that does not resolve) wins over the code, and
 * the code decides the rest. {@see self::forVerdict()} and
 * {@see self::condition()} apply the same order, one in PHP and one in SQL,
 * so a count on the Overview always matches the list its link opens.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
enum BrokenCause: string
{
    // =========================================================================
    // Cases
    // =========================================================================

    /**
     * The server said the page is not there: a 404 or a 410.
     */
    case NotFound = 'not-found';

    /**
     * Any other 4xx, most often a 403.
     */
    case Refused = 'refused';

    /**
     * A 5xx that kept coming back.
     */
    case ServerError = 'server-error';

    /**
     * The page is there but the id after the hash is not.
     */
    case MissingAnchor = 'anchor';

    /**
     * A link to one of your own sites that nothing on it answers to.
     */
    case MissingOnSite = 'not-on-site';

    /**
     * The domain does not resolve.
     */
    case NoSuchDomain = 'domain';

    /**
     * Connecting failed, timed out or hit a certificate problem often enough
     * to be called gone.
     */
    case NoConnection = 'connection';

    /**
     * Anything the other causes do not cover, such as a redirect that never
     * lands.
     */
    case Other = 'other';

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * The cause a broken verdict belongs to.
     *
     * @param int|null $httpStatus The last response code, when there was one.
     * @param string|null $reason The stored reason code.
     * @return self The cause.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function forVerdict(?int $httpStatus, ?string $reason): self
    {
        foreach (self::_reasonCauses() as $cause => $reasons) {
            if (in_array($reason, $reasons, true)) {
                return self::from($cause);
            }
        }

        if ($httpStatus === null) {
            return self::Other;
        }

        if ($httpStatus === 404 || $httpStatus === 410) {
            return self::NotFound;
        }

        if ($httpStatus >= 400 && $httpStatus < 500) {
            return self::Refused;
        }

        if ($httpStatus >= 500) {
            return self::ServerError;
        }

        return self::Other;
    }

    /**
     * The query condition that picks out this cause's URL rows.
     *
     * @param string $alias The alias the URL table has in the query.
     * @return array<int|string, mixed> The condition, in Yii's array format.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function condition(string $alias = 'u'): array
    {
        $reasonColumn = $alias . '.reason';
        $codeColumn = $alias . '.httpStatus';
        $reasonCauses = self::_reasonCauses();

        if (isset($reasonCauses[$this->value])) {
            return [$reasonColumn => $reasonCauses[$this->value]];
        }

        $noNamedReason = [
            'or',
            [$reasonColumn => null],
            ['not', [$reasonColumn => array_merge(...array_values($reasonCauses))]],
        ];

        $byCode = match ($this) {
            self::NotFound => [$codeColumn => [404, 410]],
            self::Refused => ['and', ['between', $codeColumn, 400, 499], ['not', [$codeColumn => [404, 410]]]],
            self::ServerError => ['>=', $codeColumn, 500],
            default => ['or', [$codeColumn => null], ['<', $codeColumn, 400]],
        };

        return ['and', $noNamedReason, $byCode];
    }

    /**
     * What this cause is called on screen.
     *
     * @return string The translated label.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function label(): string
    {
        return match ($this) {
            self::NotFound => Craft::t('link-audit', 'Page not found (404 or 410)'),
            self::Refused => Craft::t('link-audit', 'Refused by the server'),
            self::ServerError => Craft::t('link-audit', 'Server error'),
            self::MissingAnchor => Craft::t('link-audit', 'Missing anchor'),
            self::MissingOnSite => Craft::t('link-audit', 'Missing from your own site'),
            self::NoSuchDomain => Craft::t('link-audit', 'Domain does not exist'),
            self::NoConnection => Craft::t('link-audit', 'Could not connect'),
            self::Other => Craft::t('link-audit', 'Other errors'),
        };
    }

    /**
     * What to do about a link with this cause, in one sentence.
     *
     * @return string The translated sentence.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function nextStep(): string
    {
        return match ($this) {
            self::NotFound => Craft::t('link-audit', 'Put in the page’s new address, or take the link out.'),
            self::Refused => Craft::t('link-audit', 'Often a login page or a firewall. If one opens in a browser, that link is fine.'),
            self::ServerError => Craft::t('link-audit', 'Their server is failing. Check again in a day or two before changing anything.'),
            self::MissingAnchor => Craft::t('link-audit', 'The page is there but the heading it points at is not. Fix the link or put the id back.'),
            self::MissingOnSite => Craft::t('link-audit', 'An entry was deleted, disabled or moved. Link to where it lives now.'),
            self::NoSuchDomain => Craft::t('link-audit', 'The whole website is gone. Find where it moved to, or take the link out.'),
            self::NoConnection => Craft::t('link-audit', 'It failed every time it was tried, so the site may be down for good.'),
            self::Other => Craft::t('link-audit', 'Open one to see what came back.'),
        };
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * The causes decided by the stored reason alone, before the response code
     * is looked at.
     *
     * @return array<string, string[]> Cause value to the reasons that mean it.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _reasonCauses(): array
    {
        return [
            self::MissingAnchor->value => [Verdict::REASON_FRAGMENT],
            self::MissingOnSite->value => [Verdict::REASON_NO_ELEMENT],
            self::NoSuchDomain->value => [Verdict::REASON_DNS],
            self::NoConnection->value => [Verdict::REASON_CONNECT, Verdict::REASON_TIMEOUT, Verdict::REASON_SSL],
        ];
    }
}
