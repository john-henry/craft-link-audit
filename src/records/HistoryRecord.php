<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\linkaudit\records;

use craft\db\ActiveRecord;

/**
 * Where one site's broken list stood at the end of one scan.
 *
 * @property int $id
 * @property int $siteId
 * @property int|null $scanId
 * @property int $broken
 * @property int $new
 * @property int $fixed
 * @property int $dismissed
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class HistoryRecord extends ActiveRecord
{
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
        return '{{%linkaudit_history}}';
    }
}
