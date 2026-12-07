<?php

/*
 * What each role may do. Abilities are registered as Gates in AppServiceProvider
 * and checked with the `can:` route middleware. Keep this in step with the
 * "Roles & permissions" panel on the Staff page.
 */

return [
    'roles' => ['owner', 'manager', 'cashier', 'inventory_staff'],

    'abilities' => [
        'dashboard.view' => ['owner', 'manager'],
        'reports.view' => ['owner', 'manager'],

        'products.view' => ['owner', 'manager', 'inventory_staff'],
        'products.manage' => ['owner', 'manager', 'inventory_staff'],

        'inventory.view' => ['owner', 'manager', 'inventory_staff'],
        'inventory.manage' => ['owner', 'manager', 'inventory_staff'],

        'purchases.view' => ['owner', 'manager', 'inventory_staff'],
        'purchases.manage' => ['owner', 'manager'],
        'purchases.receive' => ['owner', 'manager', 'inventory_staff'],

        'pos.use' => ['owner', 'manager', 'cashier'],
        'shifts.view' => ['owner', 'manager'],
        'shifts.manage' => ['owner', 'manager'],

        'sales.view' => ['owner', 'manager', 'cashier'],
        'sales.export' => ['owner', 'manager'],
        'sales.refund' => ['owner', 'manager'],

        'customers.view' => ['owner', 'manager', 'cashier'],
        'customers.manage' => ['owner', 'manager', 'cashier'],
        'customers.points' => ['owner', 'manager'],
        'customers.groups' => ['owner', 'manager'],

        'staff.view' => ['owner', 'manager'],
        'staff.manage' => ['owner'],

        'branches.view' => ['owner', 'manager'],
        'branches.manage' => ['owner'],
        'transfers.decide' => ['owner', 'manager'],

        'billing.manage' => ['owner'],
        'settings.manage' => ['owner'],
    ],

    // Where each role lands after signing in, in order of preference.
    'home' => [
        'dashboard.view' => 'admin.dashboard',
        'pos.use' => 'admin.pos.index',
        'sales.view' => 'admin.sales.index',
        'inventory.view' => 'admin.inventory.index',
    ],
];
