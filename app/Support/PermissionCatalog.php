<?php
namespace App\Support;

final class PermissionCatalog
{
    /** Keep route/service authorization names centralized; unknown permissions grant nothing. */
    public const SLUGS = [
        'accounting.manage',
        'accounting.view',
        'ai.chat',
        'ai.manage',
        'assets.manage',
        'assets.post',
        'assets.view',
        'auth.manage',
        'banking.import',
        'banking.manage',
        'banking.reconcile',
        'banking.view',
        'contacts.manage',
        'contacts.view',
        'dashboard.view',
        'documents.create',
        'documents.post',
        'documents.view',
        'journals.post',
        'migration.create',
        'migration.map',
        'migration.post',
        'migration.view',
        'payments.post',
        'payments.view',
        'periods.lock',
        'periods.manage',
        'projects.manage',
        'projects.view',
        'reports.export',
        'reports.view',
        'settings.manage',
        'tax.view',
        'transactions.post',
        'transactions.view',
        'users.manage',
    ];
}
