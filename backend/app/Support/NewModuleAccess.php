<?php

namespace App\Support;

/**
 * Pembatasan sementara modul baru ke role IT (lihat config/features.php).
 * Selama aktif, permission di bawah ditentukan oleh nama role, mengabaikan
 * isi tabel role_permissions.
 */
class NewModuleAccess
{
    public const IT_ROLES = ['admin_sistem', 'admin_it_ga'];

    public const PERMISSIONS = [
        'fleet-monitoring.view', 'shipment.view',
        'driver-score.view', 'driver-score.review', 'driver-score.configure',
        'dashboard.view', 'camera.live', 'intercom.talk', 'alert.handle',
        'monitoring.manage', 'complaint.manage',
        'pod-account.view', 'pod-account.manage',
        'logistics-report.view', 'stock-history.view', 'notification.resolve',
    ];

    public static function restricted(): bool
    {
        return (bool) config('features.new_modules_it_only');
    }
}
