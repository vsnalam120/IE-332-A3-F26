<?php
// TX-01: Supplied teaching-scale operations lock. This is infrastructure, not
// a completed purchasing, maintenance, charging, or allocation implementation.
function ops_lock(PDO $pdo): array
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('Begin a transaction before acquiring the operations lock.');
    }
    // Acquire this FIRST in every operational transaction, before individual
    // bicycle, job, part, purchase-order, transfer, or charging-session locks.
    $query = $pdo->prepare('SELECT plan_id,label,move_budget FROM a3_allocation_plans WHERE plan_id=? FOR UPDATE');
    $query->execute([1]);
    $plan = $query->fetch();
    if (!$plan) throw new RuntimeException('Import the supplied database with baseline plan 1 first.');
    return $plan;
}
