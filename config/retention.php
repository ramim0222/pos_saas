<?php

/*
 * How long a store that stopped paying is kept (stores:prune). Off until you
 * turn it on; the terms say stores unpaid for 90 days "may" be deleted.
 */

return [
    'prune_enabled' => (bool) env('STORE_PRUNE_ENABLED', false),

    // Days read-only before the store is deleted.
    'delete_after_days' => (int) env('STORE_DELETE_AFTER_DAYS', 90),

    // Days read-only at which the owner is warned by email.
    'warn_at_days' => [60, 83],

    // A store is never deleted sooner than this after the last warning, even
    // when pruning is switched on for stores that are already past 90 days.
    'min_notice_days' => 7,
];
