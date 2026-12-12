<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Group given by the publisher ("membership-request-42"): its notifications
 * are deleted together (DELETE /notifications?group=...).
 */
final class AddNotificationGroup extends AbstractMigration
{
    public function change(): void
    {
        $this->table('notifications_notification')
            ->addColumn('group_key', 'string', ['limit' => 191, 'null' => true, 'after' => 'idempotency_key'])
            ->addIndex(['access_key_id', 'group_key'])
            ->update();
    }
}
