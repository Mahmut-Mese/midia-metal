<?php

namespace App\Traits;

use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\ContactMessage;
use App\Models\Order;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;

trait Auditable
{
    public static function bootAuditable()
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return;
        }

        static::created(function ($model) {
            self::logAction('created', $model);
        });

        static::updated(function ($model) {
            self::logAction('updated', $model);
        });

        static::deleted(function ($model) {
            self::logAction('deleted', $model);
        });
    }

    protected static function logAction($action, $model)
    {
        $user = Auth::guard('sanctum')->user() ?? Auth::guard('admin_web')->user();

        // Never serialize a model or its loaded relations. New fields are private by default.
        $allowed = match ($model::class) {
            Order::class => ['order_channel', 'fulfilment_owner', 'status', 'payment_status', 'shipping_status', 'tracking_acknowledgement'],
            ContactMessage::class => ['message_type', 'request_type', 'request_status', 'read'],
            default => [],
        };
        $changes = Arr::only($action === 'updated' ? $model->getDirty() : $model->getAttributes(), $allowed);
        if ($action === 'updated' && $changes) {
            $changes = [
                'before' => Arr::only($model->getRawOriginal(), array_keys($changes)),
                'after' => $changes,
            ];
        }

        AuditLog::create([
            'admin_user_id' => $user instanceof AdminUser ? $user->getKey() : null,
            'action' => $action,
            'model_type' => get_class($model),
            'model_id' => $model->id ?? null,
            'changes' => empty($changes) ? null : $changes,
        ]);
    }
}
