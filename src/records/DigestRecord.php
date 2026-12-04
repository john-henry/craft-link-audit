<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\linkaudit\records;

use craft\db\ActiveRecord;

/**
 * One weekly summary that went out.
 *
 * @property int $id
 * @property string $dateSent
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class DigestRecord extends ActiveRecord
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
        return '{{%linkaudit_digests}}';
    }
}
