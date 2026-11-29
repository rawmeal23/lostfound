<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/claims.php';

// CHANGE: Load live reports, claimant details, and persistent item history.
function items_admin_all(): array
{
    $item_statement = db()->prepare(
        'SELECT i.id, i.type, i.title, i.photo_path, i.date_lost, i.date_found, i.status,
        i.description, i.location_note, i.kept_at,
        cat.name AS category, loc.name AS location, i.kept_at,
                cat.name AS category, loc.name AS location,
                poster.full_name AS poster_name, poster.school_id AS poster_school_id,
                poster.contact_no AS poster_contact, poster.email AS poster_email,
                (i.type = \'lost\' AND i.status = \'approved\'
                 AND i.date_lost <= DATE_SUB(CURDATE(), INTERVAL 3 MONTH)) AS outcome_eligible
         FROM items i
         LEFT JOIN categories cat ON cat.id = i.category_id
         LEFT JOIN locations loc ON loc.id = i.location_id
         LEFT JOIN users poster ON poster.id = i.user_id
         ORDER BY i.created_at DESC, i.id DESC'
    );
    $item_statement->execute();
    $items = $item_statement->fetchAll();

    $claim_statement = db()->prepare(
        'SELECT c.id, c.item_id, c.proof_details, c.status, c.created_at,
                u.school_id, u.full_name, u.contact_no, u.email
         FROM claims c
         INNER JOIN users u ON u.id = c.claimant_id
         ORDER BY c.created_at DESC, c.id DESC'
    );
    $claim_statement->execute();
    $claims_by_item = [];

    foreach ($claim_statement->fetchAll() as $claim) {
        $claims_by_item[(int) $claim['item_id']][] = $claim;
    }

    foreach ($items as &$item) {
        $item['claims'] = $claims_by_item[(int) $item['id']] ?? [];
    }
    unset($item);

    return $items;
}

function item_logs_all(): array
{
    $statement = db()->prepare(
        'SELECT il.id, il.item_id, il.claim_id, il.event_type, il.claim_date,
                il.details, il.created_at, i.title AS item_title,
                actor.school_id AS actor_school_id, claimant.school_id AS claimant_school_id
         FROM item_logs il
         INNER JOIN items i ON i.id = il.item_id
         LEFT JOIN users actor ON actor.id = il.actor_user_id
         LEFT JOIN claims c ON c.id = il.claim_id
         LEFT JOIN users claimant ON claimant.id = c.claimant_id
         ORDER BY il.created_at DESC, il.id DESC'
    );
    $statement->execute();

    return $statement->fetchAll();
}

function items_pending(): array
{
    $statement = db()->prepare(
        "SELECT id, user_id, type, title, date_lost, date_found, status
         FROM items
         WHERE status = 'pending'
         ORDER BY created_at ASC, id ASC"
    );
    $statement->execute();

    return $statement->fetchAll();
}

function item_set_status(int $id, string $status, int $admin_id): array
{
    $allowed_transitions = [
        'pending' => ['approved', 'rejected'],
        'claimed' => ['returned'],
    ];

    if (!in_array($status, ['approved', 'rejected', 'returned'], true)) {
        return ['ok' => false, 'errors' => ['Invalid item status.']];
    }

    $connection = db();
    $connection->beginTransaction();

    try {
        $check = $connection->prepare('SELECT status, user_id, title FROM items WHERE id = :id FOR UPDATE');
        $check->execute(['id' => $id]);
        $item = $check->fetch();

        if (!$item || !in_array($status, $allowed_transitions[$item['status']] ?? [], true)) {
            $connection->rollBack();
            return ['ok' => false, 'errors' => ['That item status change is not allowed.']];
        }

        if ($status === 'returned') {
            $update = $connection->prepare(
                "UPDATE items SET status = 'returned', returned_at = CURRENT_TIMESTAMP WHERE id = :id"
            );
        } else {
            $update = $connection->prepare('UPDATE items SET status = :status WHERE id = :id');
        }

        $parameters = ['id' => $id];
        if ($status !== 'returned') {
            $parameters['status'] = $status;
        }
        $update->execute($parameters);

        $event_type = match ($status) {
            'approved' => 'item_approved',
            'rejected' => 'item_rejected',
            'returned' => 'item_returned',
        };
        $log = $connection->prepare(
            'INSERT INTO item_logs (item_id, actor_user_id, event_type, details)
             VALUES (:item_id, :actor_user_id, :event_type, :details)'
        );
        $log->execute([
            'item_id' => $id,
            'actor_user_id' => $admin_id,
            'event_type' => $event_type,
            'details' => 'Item status changed to ' . $status,
        ]);

        // Tell the person who posted the report what happened to it.
        $notice = match ($status) {
            'approved' => 'Your report "' . $item['title'] . '" was approved and is now visible on the Browse page.',
            'rejected' => 'Your report "' . $item['title'] . '" was rejected by the admin.',
            'returned' => 'The item "' . $item['title'] . '" was marked as returned.',
        };
        notification_add($connection, (int) $item['user_id'], $notice);

        $connection->commit();

        return ['ok' => true, 'errors' => []];
    } finally {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }
    }
}

function item_record_outcome(int $id, int $admin_id, string $outcome): array
{
    $events = [
        'found' => 'outcome_found',
        'never_found' => 'outcome_never_found',
    ];
    if (!isset($events[$outcome])) {
        return ['ok' => false, 'errors' => ['Choose found or never found.']];
    }

    $connection = db();
    $connection->beginTransaction();

    try {
        $check = $connection->prepare(
            'SELECT type, status FROM items WHERE id = :id AND date_lost <= DATE_SUB(CURDATE(), INTERVAL 3 MONTH) FOR UPDATE'
        );
        $check->execute(['id' => $id]);
        $item = $check->fetch();
        if (!$item || $item['type'] !== 'lost' || $item['status'] !== 'approved') {
            $connection->rollBack();
            return ['ok' => false, 'errors' => ['Only active lost reports at least three months old can be closed.']];
        }

        $update = $connection->prepare(
            "UPDATE items SET status = 'archived' WHERE id = :id AND status = 'approved'"
        );
        $update->execute(['id' => $id]);
        if ($update->rowCount() !== 1) {
            $connection->rollBack();
            return ['ok' => false, 'errors' => ['The report could not be archived. Refresh and try again.']];
        }

        $log = $connection->prepare(
            'INSERT INTO item_logs (item_id, actor_user_id, event_type, details)
             VALUES (:item_id, :actor_user_id, :event_type, :details)'
        );
        $log->execute([
            'item_id' => $id,
            'actor_user_id' => $admin_id,
            'event_type' => $events[$outcome],
            'details' => $outcome === 'found' ? 'Lost item was found' : 'Lost item was not found',
        ]);
        $log->execute([
            'item_id' => $id,
            'actor_user_id' => $admin_id,
            'event_type' => 'item_archived',
            'details' => 'Archived after recording the three-month outcome',
        ]);
        $connection->commit();

        return ['ok' => true, 'errors' => []];
    } finally {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }
    }
}

/*
 * How many items need the admin's attention right now (shown as a red number
 * on the Admin link). It uses the same rule as the "need your action" note
 * on admin.php, and counts each item once even if it matches several rules:
 *   - a report waiting for review (pending)
 *   - an item that has a pending claim
 *   - an item with an approved claim, waiting to be marked returned (claimed)
 *   - a lost report three months old that still needs its outcome
 */
function admin_action_count(): int
{
    $statement = db()->prepare(
        "SELECT COUNT(*)
         FROM items i
         WHERE i.status IN ('pending', 'claimed')
            OR (i.type = 'lost' AND i.status = 'approved'
                AND i.date_lost <= DATE_SUB(CURDATE(), INTERVAL 3 MONTH))
            OR EXISTS (SELECT 1 FROM claims c WHERE c.item_id = i.id AND c.status = 'pending')"
    );
    $statement->execute();

    return (int) $statement->fetchColumn();
}

/*
 * The approved claimant did not come to collect the item.
 * The item goes back to approved (visible and claimable again), the approved
 * claim is closed as rejected, and the claimant is told. It is written to the history.
 */
function item_release_claim(int $item_id, int $admin_id): array
{
    $connection = db();
    $connection->beginTransaction();

    try {
        $item_statement = $connection->prepare('SELECT status, title FROM items WHERE id = :id FOR UPDATE');
        $item_statement->execute(['id' => $item_id]);
        $item = $item_statement->fetch();
        if (!$item || $item['status'] !== 'claimed') {
            $connection->rollBack();
            return ['ok' => false, 'errors' => ['Only items waiting to be returned can be reopened.']];
        }

        $claim_statement = $connection->prepare(
            "SELECT id, claimant_id, created_at FROM claims
             WHERE item_id = :item_id AND status = 'approved' LIMIT 1 FOR UPDATE"
        );
        $claim_statement->execute(['item_id' => $item_id]);
        $claim = $claim_statement->fetch();
        if (!$claim) {
            $connection->rollBack();
            return ['ok' => false, 'errors' => ['No approved claim was found for this item.']];
        }

        $connection->prepare("UPDATE claims SET status = 'rejected' WHERE id = :id")
            ->execute(['id' => (int) $claim['id']]);
        $connection->prepare("UPDATE items SET status = 'approved' WHERE id = :id AND status = 'claimed'")
            ->execute(['id' => $item_id]);

        $log = $connection->prepare(
            "INSERT INTO item_logs (item_id, claim_id, actor_user_id, event_type, claim_date, details)
             VALUES (:item_id, :claim_id, :actor_user_id, 'claim_rejected', :claim_date, :details)"
        );
        $log->execute([
            'item_id' => $item_id,
            'claim_id' => (int) $claim['id'],
            'actor_user_id' => $admin_id,
            'claim_date' => $claim['created_at'],
            'details' => 'Item was not collected; it is available again',
        ]);
        notification_add(
            $connection,
            (int) $claim['claimant_id'],
            'The item "' . $item['title'] . '" was not collected, so your claim was closed and the item is available again.'
        );
        $connection->commit();

        return ['ok' => true, 'errors' => []];
    } finally {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }
    }
}

/*
 * Counts for the home page and the admin: ['lost' => ['approved' => 3, ...], 'found' => [...]]
 * Every type and status is always present (0 when there are none).
 */
function dashboard_counts(): array
{
    $counts = [];
    foreach (['lost', 'found'] as $type) {
        foreach (['pending', 'approved', 'claimed', 'returned', 'rejected', 'archived'] as $status) {
            $counts[$type][$status] = 0;
        }
    }

    $statement = db()->query('SELECT type, status, COUNT(*) AS total FROM items GROUP BY type, status');
    foreach ($statement->fetchAll() as $row) {
        if (isset($counts[$row['type']][$row['status']])) {
            $counts[$row['type']][$row['status']] = (int) $row['total'];
        }
    }

    return $counts;
}

/*
 * The admin removes an APPROVED post (spam, wrong information, not allowed).
 * The post is archived (not deleted), so the history stays complete, and it
 * disappears from the site. Pending claims on it are closed and the claimants told.
 * The person who posted it receives the reason. Written to the history (item_archived).
 */
function item_admin_remove(int $item_id, int $admin_id, string $reason): array
{
    $reason = trim($reason);
    if (mb_strlen($reason) < 3 || mb_strlen($reason) > 150) {
        return ['ok' => false, 'errors' => ['Write a short reason (3 to 150 characters).']];
    }

    $connection = db();
    $connection->beginTransaction();

    try {
        $check = $connection->prepare('SELECT status, user_id, title FROM items WHERE id = :id FOR UPDATE');
        $check->execute(['id' => $item_id]);
        $item = $check->fetch();
        if (!$item || $item['status'] !== 'approved') {
            $connection->rollBack();
            return ['ok' => false, 'errors' => ['Only approved posts can be removed.']];
        }

        $connection->prepare("UPDATE items SET status = 'archived' WHERE id = :id AND status = 'approved'")
            ->execute(['id' => $item_id]);

        claims_close_pending(
            $connection,
            $item_id,
            $admin_id,
            $admin_id,
            'Closed automatically: the post was removed by the admin',
            'The item "' . $item['title'] . '" was removed by the admin, so your claim was closed.'
        );

        $log = $connection->prepare(
            "INSERT INTO item_logs (item_id, actor_user_id, event_type, details)
             VALUES (:item_id, :actor_user_id, 'item_archived', :details)"
        );
        $log->execute([
            'item_id' => $item_id,
            'actor_user_id' => $admin_id,
            'details' => 'Removed by admin: ' . $reason,
        ]);
        notification_add(
            $connection,
            (int) $item['user_id'],
            'Your post "' . $item['title'] . '" was removed by the admin. Reason: ' . $reason
        );
        $connection->commit();

        return ['ok' => true, 'errors' => []];
    } finally {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }
    }
}
