<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\linkaudit\migrations;

use Craft;
use craft\db\Migration;
use johnhenry\linkaudit\records\DigestRecord;

/**
 * Adds the table recording when each weekly summary went out.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class m261203_000001_digests extends Migration
{
    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * @return bool Whether the migration applied successfully.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function safeUp(): bool
    {
        Install::createDigestsTable($this);

        Craft::$app->getDb()->getSchema()->refresh();

        return true;
    }

    /**
     * @inheritdoc
     *
     * @return bool Whether the migration was reverted.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function safeDown(): bool
    {
        $this->dropTableIfExists(DigestRecord::tableName());

        return true;
    }
}
