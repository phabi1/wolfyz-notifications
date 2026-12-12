<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

final class CreateNotificationsTables extends AbstractMigration
{
    public function change(): void
    {
        $mysql = $this->getAdapter()->getAdapterType() === 'mysql';

        // Publishers (the API...): HMAC-signed requests
        $this->table('notifications_access_key')
            ->addColumn('key_id', 'string', ['limit' => 32])
            ->addColumn('secret', 'string', ['limit' => 128])
            ->addColumn('name', 'string', ['limit' => 255])
            ->addColumn('created_at', 'datetime')
            ->addIndex(['key_id'], ['unique' => true])
            ->addIndex(['name'], ['unique' => true])
            ->create();

        $this->table('notifications_notification')
            ->addColumn('uuid', 'string', ['limit' => 36])
            ->addColumn('access_key_id', 'integer', ['signed' => false])
            // Given by the publisher: the same key publishes only once
            ->addColumn('idempotency_key', 'string', ['limit' => 191, 'null' => true])
            ->addColumn('type', 'string', ['limit' => 100])
            // Subject of the user on the auth server; null: email only
            ->addColumn('user_id', 'string', ['limit' => 191, 'null' => true])
            ->addColumn('title', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('body', 'text', ['null' => true])
            ->addColumn('link', 'string', ['limit' => 2048, 'null' => true])
            // JSON object, free for the publisher and the client
            ->addColumn('data', 'text', ['null' => true])
            ->addColumn('read_at', 'datetime', ['null' => true])
            ->addColumn('created_at', 'datetime')
            ->addIndex(['uuid'], ['unique' => true])
            ->addIndex(['access_key_id', 'idempotency_key'], ['unique' => true])
            ->addIndex(['user_id', 'read_at'])
            ->addIndex(['created_at'])
            ->addForeignKey('access_key_id', 'notifications_access_key', 'id', ['delete' => 'RESTRICT', 'update' => 'NO_ACTION'])
            ->create();

        $longText = $mysql ? ['limit' => MysqlAdapter::TEXT_MEDIUM] : [];

        $this->table('notifications_email')
            ->addColumn('notification_id', 'integer', ['signed' => false])
            ->addColumn('to_email', 'string', ['limit' => 255])
            ->addColumn('to_name', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('subject', 'string', ['limit' => 998])
            ->addColumn('html', 'text', ['null' => true] + $longText)
            ->addColumn('text', 'text', ['null' => true] + $longText)
            // JSON: {"email", "name"}
            ->addColumn('reply_to', 'text', ['null' => true])
            // JSON lists of addresses
            ->addColumn('cc', 'text', ['null' => true])
            ->addColumn('bcc', 'text', ['null' => true])
            // pending, sending, sent, failed
            ->addColumn('status', 'string', ['limit' => 16, 'default' => 'pending'])
            ->addColumn('attempts', 'integer', ['default' => 0])
            ->addColumn('next_attempt_at', 'datetime')
            // A worker sends it until then; after, another one may retry
            ->addColumn('locked_until', 'datetime', ['null' => true])
            ->addColumn('last_error', 'text', ['null' => true])
            ->addColumn('sent_at', 'datetime', ['null' => true])
            ->addColumn('created_at', 'datetime')
            ->addIndex(['status', 'next_attempt_at'])
            ->addIndex(['notification_id'])
            ->addForeignKey('notification_id', 'notifications_notification', 'id', ['delete' => 'CASCADE', 'update' => 'NO_ACTION'])
            ->create();

        // Deleted once the email is sent
        $this->table('notifications_email_attachment')
            ->addColumn('email_id', 'integer', ['signed' => false])
            ->addColumn('filename', 'string', ['limit' => 255])
            ->addColumn('content_type', 'string', ['limit' => 255])
            ->addColumn('content', 'blob', $mysql ? ['limit' => MysqlAdapter::BLOB_LONG] : [])
            ->addIndex(['email_id'])
            ->addForeignKey('email_id', 'notifications_email', 'id', ['delete' => 'CASCADE', 'update' => 'NO_ACTION'])
            ->create();
    }
}
