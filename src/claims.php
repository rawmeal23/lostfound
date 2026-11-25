<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/notifications.php';

// CHANGE: Save claims and review them transactionally with dated item history.
function claim_create(int $item_id, int $claimant_id, string $proof): array
{
    $proof = trim($proof);
    if ($proof === '') {
        return ['ok' => false, 'errors' => ['Describe details that verify your claim.'], 'id' => 0];
    }

    $connection = db();
    $connection->beginTransaction();

    try {
        $item_statement = $connection->prepare(
            'SELECT user_id, status, type, title FROM items WHERE id = :id FOR UPDATE'
        );
        $item_statement->execute(['id' => $item_id]);
        $item = $item_statement->fetch();

        if (!$item || $item['status'] !== 'approved') {
            $connection->rollBack();
            return ['ok' => false, 'errors' => ['This item is not available to claim.'], 'id' => 0];
        }
        // A lost report belongs to the person who lost it, so it cannot be claimed.
        if ($item['type'] !== 'found') {
            $connection->rollBack();
            return ['ok' => false, 'errors' => ['Only found items can be claimed. If you found this item, post it as a found item or bring it to the Lost and Found office.'], 'id' => 0];
        }
        if ((int) $item['user_id'] === $claimant_id) {
            $connection->rollBack();
            return ['ok' => false, 'errors' => ['You cannot claim your own report.'], 'id' => 0];
        }

        $duplicate = $connection->prepare(
            'SELECT id FROM claims WHERE item_id = :item_id AND claimant_id = :claimant_id LIMIT 1'
        );
        $duplicate->execute(['item_id' => $item_id, 'claimant_id' => $claimant_id]);
        if ($duplicate->fetch()) {
            $connection->rollBack();
            return ['ok' => false, 'errors' => ['You have already submitted a claim for this item.'], 'id' => 0];
        }

        $insert = $connection->prepare(
            "INSERT INTO claims (item_id, claimant_id, proof_details, status)
             VALUES (:item_id, :claimant_id, :proof_details, 'pending')"
        );
        $insert->execute([
            'item_id' => $item_id,
            'claimant_id' => $claimant_id,
            'proof_details' => $proof,
        ]);
        $claim_id = (int) $connection->lastInsertId();

        $claim_date_statement = $connection->prepare(
            'SELECT created_at FROM claims WHERE id = :id'
        );
        $claim_date_statement->execute(['id' => $claim_id]);
        $claim_date = $claim_date_statement->fetchColumn();

        $log = $connection->prepare(
            "INSERT INTO item_logs (item_id, claim_id, actor_user_id, event_type, claim_date)
             VALUES (:item_id, :claim_id, :actor_user_id, 'claim_submitted', :claim_date)"
        );
        $log->execute([
            'item_id' => $item_id,
            'claim_id' => $claim_id,
            'actor_user_id' => $claimant_id,
            'claim_date' => $claim_date,
        ]);

        // Tell the person who posted the found item that someone is claiming it.
        notification_add(
            $connection,
            (int) $item['user_id'],
            'Someone submitted a claim for your found item "' . $item['title'] . '". The admin will review it.'
        );
        $connection->commit();

        return ['ok' => true, 'errors' => [], 'id' => $claim_id];
    } finally {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }
    }
}

function claims_pending(): array
{
    $statement = db()->prepare(
        "SELECT c.id, c.item_id, c.proof_details, c.status, c.created_at,
                i.title AS item_title, u.school_id, u.full_name
         FROM claims c
         INNER JOIN items i ON i.id = c.item_id
         INNER JOIN users u ON u.id = c.claimant_id
         WHERE c.status = 'pending'
         ORDER BY c.created_at ASC, c.id ASC"
    );
    $statement->execute();

    return $statement->fetchAll();
}

function claim_review(int $claim_id, int $admin_id, string $decision): array
{
    if (!in_array($decision, ['approved', 'rejected'], true)) {
        return ['ok' => false, 'errors' => ['Invalid claim decision.']];
    }

    $connection = db();
    $connection->beginTransaction();

    try {
        $claim_statement = $connection->prepare(
            'SELECT item_id, claimant_id, status, created_at FROM claims WHERE id = :id FOR UPDATE'
        );
        $claim_statement->execute(['id' => $claim_id]);
        $claim = $claim_statement->fetch();

        if (!$claim || $claim['status'] !== 'pending') {
            $connection->rollBack();
            return ['ok' => false, 'errors' => ['This claim is no longer pending.']];
        }

        $item_statement = $connection->prepare(
            'SELECT status, title FROM items WHERE id = :id FOR UPDATE'
        );
        $item_statement->execute(['id' => (int) $claim['item_id']]);
        $item = $item_statement->fetch();

        if (!$item || ($decision === 'approved' && $item['status'] !== 'approved')) {
            $connection->rollBack();
            return ['ok' => false, 'errors' => ['Only claims for approved items can be approved.']];
        }

        $review = $connection->prepare(
            'UPDATE claims
             SET status = :status, reviewed_by = :admin_id, reviewed_at = CURRENT_TIMESTAMP
             WHERE id = :id AND status = \'pending\''
        );
        $review->execute([
            'status' => $decision,
            'admin_id' => $admin_id,
            'id' => $claim_id,
        ]);

        if ($decision === 'approved') {
            $mark_claimed = $connection->prepare(
                "UPDATE items SET status = 'claimed' WHERE id = :id AND status = 'approved'"
            );
            $mark_claimed->execute(['id' => (int) $claim['item_id']]);

            if ($mark_claimed->rowCount() !== 1) {
                $connection->rollBack();
                return ['ok' => false, 'errors' => ['The item is no longer available for a claim.']];
            }
        }

        // When one claim is approved, the other pending claims for the same item
        // can no longer be approved. Close them now, so they do not stay pending forever.
        if ($decision === 'approved') {
            $others = $connection->prepare(
                "SELECT id, claimant_id, created_at FROM claims
                 WHERE item_id = :item_id AND status = 'pending' AND id <> :id FOR UPDATE"
            );
            $others->execute(['item_id' => (int) $claim['item_id'], 'id' => $claim_id]);
            foreach ($others->fetchAll() as $other) {
                $close = $connection->prepare(
                    "UPDATE claims SET status = 'rejected', reviewed_by = :admin_id, reviewed_at = CURRENT_TIMESTAMP
                     WHERE id = :id AND status = 'pending'"
                );
                $close->execute(['admin_id' => $admin_id, 'id' => (int) $other['id']]);
                $other_log = $connection->prepare(
                    "INSERT INTO item_logs (item_id, claim_id, actor_user_id, event_type, claim_date, details)
                     VALUES (:item_id, :claim_id, :actor_user_id, 'claim_rejected', :claim_date, :details)"
                );
                $other_log->execute([
                    'item_id' => (int) $claim['item_id'],
                    'claim_id' => (int) $other['id'],
                    'actor_user_id' => $admin_id,
                    'claim_date' => $other['created_at'],
                    'details' => 'Closed automatically: another claim for this item was approved',
                ]);
                notification_add(
                    $connection,
                    (int) $other['claimant_id'],
                    'Your claim for "' . $item['title'] . '" was not approved because another claim was approved first.'
                );
            }
        }

        $event_type = $decision === 'approved' ? 'claim_approved' : 'claim_rejected';
        $log = $connection->prepare(
            'INSERT INTO item_logs
                (item_id, claim_id, actor_user_id, event_type, claim_date, details)
             VALUES
                (:item_id, :claim_id, :actor_user_id, :event_type, :claim_date, :details)'
        );
        $log->execute([
            'item_id' => (int) $claim['item_id'],
            'claim_id' => $claim_id,
            'actor_user_id' => $admin_id,
            'event_type' => $event_type,
            'claim_date' => $claim['created_at'],
            'details' => 'Claim ' . $decision,
        ]);

        // Tell the claimant what happened to their claim.
        notification_add(
            $connection,
            (int) $claim['claimant_id'],
            $decision === 'approved'
                ? 'Your claim for "' . $item['title'] . '" was approved. Visit the Lost and Found office with your school ID to collect it.'
                : 'Your claim for "' . $item['title'] . '" was not approved.'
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
 * All claims made by one user, newest first, with the item title and status.
 */
function claims_by_user(int $user_id): array
{
    $statement = db()->prepare(
        'SELECT cl.id, cl.status AS claim_status, cl.created_at, cl.reviewed_at,
                i.id AS item_id, i.title, i.type, i.status AS item_status
         FROM claims cl
         JOIN items i ON i.id = cl.item_id
         WHERE cl.claimant_id = :user_id
         ORDER BY cl.created_at DESC, cl.id DESC'
    );
    $statement->execute(['user_id' => $user_id]);

    return $statement->fetchAll();
}

/*
 * Close every pending claim of one item (the item was removed or withdrawn).
 * Runs inside the caller's transaction. Each claim becomes rejected, the history
 * gets a claim_rejected line, and the claimant gets $notice.
 * $reviewer_id is the admin who did it, or null when the finder did it.
 * Returns how many claims were closed.
 */
function claims_close_pending(PDO $connection, int $item_id, int $actor_id, ?int $reviewer_id, string $details, string $notice): int
{
    $pending = $connection->prepare(
        "SELECT id, claimant_id, created_at FROM claims
         WHERE item_id = :item_id AND status = 'pending' FOR UPDATE"
    );
    $pending->execute(['item_id' => $item_id]);
    $rows = $pending->fetchAll();

    foreach ($rows as $row) {
        $close = $connection->prepare(
            "UPDATE claims SET status = 'rejected', reviewed_by = :reviewed_by, reviewed_at = CURRENT_TIMESTAMP
             WHERE id = :id AND status = 'pending'"
        );
        $close->execute(['reviewed_by' => $reviewer_id, 'id' => (int) $row['id']]);

        $log = $connection->prepare(
            "INSERT INTO item_logs (item_id, claim_id, actor_user_id, event_type, claim_date, details)
             VALUES (:item_id, :claim_id, :actor_user_id, 'claim_rejected', :claim_date, :details)"
        );
        $log->execute([
            'item_id' => $item_id,
            'claim_id' => (int) $row['id'],
            'actor_user_id' => $actor_id,
            'claim_date' => $row['created_at'],
            'details' => $details,
        ]);
        notification_add($connection, (int) $row['claimant_id'], $notice);
    }

    return count($rows);
}
