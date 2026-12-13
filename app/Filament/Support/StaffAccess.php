<?php

namespace App\Filament\Support;

use Filament\Facades\Filament;

/**
 * Permisos del personal de Lunar (guard "staff"): administradores o
 * quien tenga alguno de los permisos indicados.
 */
class StaffAccess
{
    public static function any(string ...$permissions): bool
    {
        $staff = Filament::auth()->user();

        if (! $staff) {
            return false;
        }

        if ($staff->admin) {
            return true;
        }

        foreach ($permissions as $permission) {
            if ($staff->checkPermissionTo($permission, 'staff')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Quien atiende pedidos (puede cotizar y, después, generar guías).
     */
    public static function manageOrders(): bool
    {
        return self::any('sales:manage-orders');
    }
}
