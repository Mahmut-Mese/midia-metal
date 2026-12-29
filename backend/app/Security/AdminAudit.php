<?php

namespace App\Security;

use App\Models\AuditLog;
use Illuminate\Support\Arr;

final class AdminAudit
{
    /** Only call with fixed event names and route templates. Never pass input, tokens or buyer details. */
    public static function record(string $event, ?int $adminId, array $context = []): void
    {
        AuditLog::create([
            'admin_user_id' => $adminId,
            'action' => $event,
            'changes' => Arr::only($context, ['route', 'method', 'status', 'order_id', 'job_role', 'target_admin_id']),
        ]);
    }
}
