<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Notifications of membership requests published before groups existed
 * (types membership.request.*, data.request_id): put in the group
 * "membership-request-{id}" the API now deletes once the request is processed.
 */
final class GroupMembershipRequestNotifications extends AbstractMigration
{
    public function up(): void
    {
        $rows = $this->fetchAll(
            "SELECT id, data FROM notifications_notification
             WHERE group_key IS NULL AND type IN ('membership.request.new', 'membership.request.updated')"
        );
        foreach ($rows as $row) {
            $data = json_decode((string) ($row['data'] ?? ''), true);
            $requestId = is_array($data) ? ($data['request_id'] ?? null) : null;
            if (!is_int($requestId) && !(is_string($requestId) && ctype_digit($requestId))) {
                continue;
            }
            $this->getQueryBuilder('update')
                ->update('notifications_notification')
                ->set('group_key', sprintf('membership-request-%d', $requestId))
                ->where(['id' => (int) $row['id']])
                ->execute();
        }
    }

    public function down(): void
    {
        // Groups kept: they are what the API publishes now
    }
}
