<?php

return [
    'administrator' => [
        'loans.view', 'payroll.pay', 'advances.manage', 'advances.view', 'treasury.manage',
        'unlock.view', 'invoices.view', 'workflows.notices',
        'openings.manage', 'openings.view',
        'setup.manage', 'setup.view', 'staff.manage', 'staff.view', 'shifts.manage', 'shifts.view',
        'unlock.request', 'requisitions.manage', 'requisitions.view',
        'expenses.manage', 'invoices.manage', 'loans.manage',
        'payroll.prepare', 'payroll.view', 'reports.view',
    ],
    'director' => [
        'loans.view', 'loans.decide', 'advances.view',
        'unlock.view', 'invoices.view', 'workflows.notices',
        'openings.decide', 'openings.view', 'shifts.notices',
        'setup.view', 'staff.view',
        'shifts.view', 'requisitions.view', 'requisitions.decide',
        'payroll.view', 'payroll.decide', 'reports.view', 'users.email.decide', 'users.email.view',
    ],
    'system_administrator' => [
        'unlock.view', 'workflows.notices',
        'users.manage', 'unlock.decide', 'system.monitor', 'security.view', 'users.email.view',
    ],
];
