<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Notifications for every user having a permission (claim "permissions" of
 * their access token), each with their own read / removed state.
 */
final class AddNotificationAudience extends AbstractMigration
{
    public function change(): void
    {
        $this->table('notifications_notification')
            ->addColumn('permission', 'string', ['limit' => 191, 'null' => true, 'after' => 'user_id'])
            ->addIndex(['permission'])
            ->update();

        $this->table('notifications_receipt')
            ->addColumn('notification_id', 'integer', ['signed' => false])
            ->addColumn('user_id', 'string', ['limit' => 191])
            ->addColumn('read_at', 'datetime', ['null' => true])
            ->addColumn('removed', 'boolean', ['default' => false])
            ->addIndex(['notification_id', 'user_id'], ['unique' => true])
            ->addIndex(['user_id'])
            ->addForeignKey('notification_id', 'notifications_notification', 'id', ['delete' => 'CASCADE', 'update' => 'NO_ACTION'])
            ->create();
    }
}
