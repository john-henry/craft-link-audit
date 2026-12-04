<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\linkaudit\migrations;

use Craft;
use craft\db\Migration;
use johnhenry\linkaudit\records\ChangeRecord;
use johnhenry\linkaudit\records\HistoryRecord;

/**
 * Adds the tables that record which addresses joined and left each site's
 * broken list, scan by scan.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class m261203_000000_scan_history extends Migration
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
        Install::createHistoryTables($this);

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
        $this->dropTableIfExists(ChangeRecord::tableName());
        $this->dropTableIfExists(HistoryRecord::tableName());

        return true;
    }
}
