<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\linkaudit\records;

use craft\db\ActiveRecord;

/**
 * One address joining or leaving a site's broken list, as seen at the end of a
 * scan.
 *
 * Keyed by the URL's hash rather than its row, because a fixed address is often
 * pruned from the URLs table once nothing points at it, and its history has to
 * outlive that.
 *
 * @property int $id
 * @property int $siteId
 * @property int|null $scanId
 * @property string $urlHash
 * @property string $url
 * @property string $kind
 * @property bool $isOpen
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class ChangeRecord extends ActiveRecord
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The address became broken on the site.
     */
    public const KIND_NEW = 'new';

    /**
     * @var string The address stopped being broken, or no page carries it any more.
     */
    public const KIND_FIXED = 'fixed';

    /**
     * @var string Somebody chose to ignore the address.
     */
    public const KIND_DISMISSED = 'dismissed';

    // =========================================================================
    // Static Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * @return string The table name.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function tableName(): string
    {
        return '{{%linkaudit_changes}}';
    }
}
