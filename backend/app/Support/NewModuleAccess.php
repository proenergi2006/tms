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

    /** Izin yang boleh dibuka lewat percontohan (config features.pilot_shipment). */
    private const PILOT_PERMISSIONS = ['shipment.view'];

    /** Role + cabang yang masuk percontohan, mis. fleet_operations di cabang SMD. */
    public static function pilotAllows(\App\Models\User $user, string $permission): bool
    {
        if (! in_array($permission, self::PILOT_PERMISSIONS, true) || $user->branch_id === null) {
            return false;
        }

        return in_array(($user->role?->name ?? '').'@'.($user->branch?->code ?? ''), (array) config('features.pilot_shipment'), true);
    }

    public static function restricted(): bool
    {
        return (bool) config('features.new_modules_it_only');
    }
}
