<?php

namespace App\Http\Controllers;

use App\Models\LostFoundItem;
use App\Models\Notification;
use App\Models\RegisteredItem;
use App\Models\SecurityIncident;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | GET NOTIFICATIONS FOR LOGGED-IN USER
    |--------------------------------------------------------------------------
    |
    | Student and PCO notifications are already created directly by the
    | existing workflow controllers.
    |
    | CSU/Security and SysAdmin did not previously receive notification rows.
    | Before returning the feed, QRPass now synchronizes recent system activity
    | into persistent database notifications for those two roles.
    |
    | The synchronization is idempotent because every generated notification
    | uses a deterministic type containing the source record ID and status.
    |
    */

    public function index(Request $request)
    {
        $user =
            $request->user();

        if (!$user) {
            return response()->json([
                'message' =>
                    'Unauthenticated.',
            ], 401);
        }

        /*
        |--------------------------------------------------------------------------
        | SYNCHRONIZE ROLE-SPECIFIC NOTIFICATIONS
        |--------------------------------------------------------------------------
        */

        if ($user->role === 'security') {
            $this->syncSecurityNotifications(
                $user
            );
        }

        if ($user->role === 'sysadmin') {
            $this->syncSysAdminNotifications(
                $user
            );
        }

        /*
        |--------------------------------------------------------------------------
        | RETURN USER NOTIFICATIONS
        |--------------------------------------------------------------------------
        */

        $notificationsQuery =
            Notification::where(
                'user_id',
                $user->id
            );

        // QRPASS_SYSADMIN_AUDIT_FEED_V2
        if ($user->role === 'sysadmin') {
            $notificationsQuery->whereRaw('LEFT(type, ?) = ?', [12, 'admin_audit_']);
        }

        $notifications =
            $notificationsQuery
                ->latest()
                ->get();

        $unreadCount =
            $notifications
                ->where(
                    'is_read',
                    false
                )
                ->count();

        return response()->json([
            'notifications' =>
                $notifications,

            'unread_count' =>
                $unreadCount,
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | MARK ONE NOTIFICATION AS READ
    |--------------------------------------------------------------------------
    */

    public function markRead(
        Request $request,
        $id
    ) {
        $notification =
            Notification::where(
                'user_id',
                $request->user()->id
            )
                ->findOrFail(
                    $id
                );

        if (!$notification->is_read) {
            $notification->is_read =
                true;

            $notification->read_at =
                now();

            $notification->save();
        }

        return response()->json([
            'message' =>
                'Notification marked as read.',

            'notification' =>
                $notification,
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | MARK ALL NOTIFICATIONS AS READ
    |--------------------------------------------------------------------------
    */

    public function markAllRead(
        Request $request
    ) {
        Notification::where(
            'user_id',
            $request->user()->id
        )
            ->where(
                'is_read',
                false
            )
            ->update([
                'is_read' =>
                    true,

                'read_at' =>
                    now(),
            ]);

        return response()->json([
            'message' =>
                'All notifications marked as read.',
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | CSU / SECURITY NOTIFICATION SYNCHRONIZATION
    |--------------------------------------------------------------------------
    */

    private function syncSecurityNotifications(
        User $user
    ): void {
        /*
        |--------------------------------------------------------------------------
        | RECENT APPROVED QR PERMITS
        |--------------------------------------------------------------------------
        |
        | CSU needs to know when a newly-approved QR permit becomes available
        | for gate verification.
        |
        */

        $approvedItems =
            RegisteredItem::where(
                'status',
                'approved'
            )
                ->whereNotNull(
                    'qr_code'
                )
                ->where(
                    'updated_at',
                    '>=',
                    now()->subDays(7)
                )
                ->latest(
                    'updated_at'
                )
                ->limit(30)
                ->get();

        foreach (
            $approvedItems as
            $item
        ) {
            $this->createRoleNotification(
                user:
                    $user,

                type:
                    'security_item_ready_' .
                    $item->id,

                title:
                    'QR Permit Ready for Verification',

                message:
                    'Item "' .
                    $item->item_name .
                    '" with QR ID ' .
                    (
                        $item->qr_code ??
                        'N/A'
                    ) .
                    ' has been approved and is ready for CSU gate verification.'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | SECURITY INCIDENTS
        |--------------------------------------------------------------------------
        */

        $incidents =
            SecurityIncident::where(
                'updated_at',
                '>=',
                now()->subDays(7)
            )
                ->latest(
                    'updated_at'
                )
                ->limit(30)
                ->get();

        foreach (
            $incidents as
            $incident
        ) {
            $status =
                strtolower(
                    trim(
                        (string) (
                            $incident->status ??
                            'open'
                        )
                    )
                );

            $incidentLabel =
                $this->firstNonEmpty([
                    $incident->incident_type ??
                        null,

                    $incident->type ??
                        null,

                    $incident->reason ??
                        null,

                    'Security incident',
                ]);

            $this->createRoleNotification(
                user:
                    $user,

                type:
                    'security_incident_' .
                    $incident->id .
                    '_' .
                    $this->safeTypePart(
                        $status
                    ),

                title:
                    $status ===
                    'resolved'
                        ? 'Security Incident Resolved'
                        : 'Security Incident Update',

                message:
                    $incidentLabel .
                    ' — Status: ' .
                    ucfirst(
                        $status
                    ) .
                    '.'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | LOST & FOUND ACTIVITY
        |--------------------------------------------------------------------------
        */

        $lostFoundItems =
            LostFoundItem::where(
                'updated_at',
                '>=',
                now()->subDays(7)
            )
                ->latest(
                    'updated_at'
                )
                ->limit(30)
                ->get();

        foreach (
            $lostFoundItems as
            $lostFound
        ) {
            $status =
                strtolower(
                    trim(
                        (string) (
                            $lostFound->status ??
                            'open'
                        )
                    )
                );

            $reportType =
                strtolower(
                    trim(
                        (string) (
                            $lostFound->report_type ??
                            'found'
                        )
                    )
                );

            $itemName =
                $this->firstNonEmpty([
                    $lostFound->item_name ??
                        null,

                    'Lost & Found item',
                ]);

            $this->createRoleNotification(
                user:
                    $user,

                type:
                    'security_lost_found_' .
                    $lostFound->id .
                    '_' .
                    $this->safeTypePart(
                        $status
                    ),

                title:
                    'Lost & Found Update',

                message:
                    ucfirst(
                        $reportType
                    ) .
                    ' item "' .
                    $itemName .
                    '" — Status: ' .
                    ucfirst(
                        $status
                    ) .
                    '.'
            );
        }
    }


    /*
    |--------------------------------------------------------------------------
    | SYSTEM ADMINISTRATOR NOTIFICATION SYNCHRONIZATION
    |--------------------------------------------------------------------------
    */

    private function syncSysAdminNotifications(User $user): void
    {
        // Serialize syncs for this administrator to avoid duplicate rows from concurrent polling.
        \Illuminate\Support\Facades\DB::transaction(function () use ($user) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $existing = Notification::where('user_id', $user->id)
                ->whereRaw('LEFT(type, ?) = ?', [12, 'admin_audit_'])
                ->pluck('title', 'type');
            \App\Models\AuditLog::where('created_at', '>=', now()->subDays(7))
                ->chunkById(500, function ($logs) use ($user, $existing) {
                    foreach ($logs as $log) {
                        $type = 'admin_audit_' . $log->id;
                        // QRPASS_ACCOUNT_CREATED_V1
                        $isCreated = strtolower((string) $log->action) === 'create_user' && strtolower((string) $log->status) === 'success';
                        if ($existing->has($type)) {
                            if ($isCreated && $existing->get($type) === 'Data Changes') {
                                Notification::where('user_id', $user->id)->where('type', $type)->update(['title' => 'Created']);
                            }
                            continue;
                        }
                        $text = strtolower((string) $log->event_type . ' ' . (string) $log->action);
                        $status = strtolower((string) $log->status);
                        if (in_array($status, ['error', 'failed', 'warning'], true)) {
                            $title = 'Errors';
                        } elseif ($isCreated) {
                            $title = 'Created';
                        } elseif (str_contains($text, 'logout') || str_contains($text, 'log out') || str_contains($text, 'sign out')) {
                            $title = 'Logout';
                        } elseif (str_contains($text, 'login') || str_contains($text, 'log in') || str_contains($text, 'sign in')) {
                            $title = 'Login';
                        } elseif (str_contains($text, 'create') || str_contains($text, 'update') || str_contains($text, 'delete') || str_contains($text, 'approval') || str_contains($text, 'status_change')) {
                            $title = 'Data Changes';
                        } else {
                            continue;
                        }
                        $description = trim((string) $log->description);
                        $notification = new Notification([
                            'user_id' => $user->id,
                            'type' => $type,
                            'title' => $title,
                            'message' => $description !== '' ? $description : ((string) $log->actor_name . ' - ' . (string) $log->action),
                            'is_read' => false,
                            'read_at' => null,
                        ]);
                        $notification->created_at = $log->created_at;
                        $notification->save();
                    }
                });
        });
    }


    /*
    |--------------------------------------------------------------------------
    | CREATE ONE DEDUPLICATED ROLE NOTIFICATION
    |--------------------------------------------------------------------------
    */

    private function createRoleNotification(
        User $user,
        string $type,
        string $title,
        string $message
    ): void {
        Notification::firstOrCreate(
            [
                'user_id' =>
                    $user->id,

                'type' =>
                    $type,
            ],
            [
                'title' =>
                    $title,

                'message' =>
                    $message,

                'is_read' =>
                    false,

                'read_at' =>
                    null,
            ]
        );
    }


    /*
    |--------------------------------------------------------------------------
    | SAFE TYPE PART
    |--------------------------------------------------------------------------
    */

    private function safeTypePart(
        string $value
    ): string {
        $value =
            strtolower(
                trim(
                    $value
                )
            );

        $value =
            preg_replace(
                '/[^a-z0-9]+/',
                '_',
                $value
            ) ??
            '';

        $value =
            trim(
                $value,
                '_'
            );

        return $value !== ''
            ? $value
            : 'unknown';
    }


    /*
    |--------------------------------------------------------------------------
    | FIRST NON-EMPTY STRING
    |--------------------------------------------------------------------------
    */

    private function firstNonEmpty(
        array $values
    ): string {
        foreach (
            $values as
            $value
        ) {
            if (
                $value ===
                null
            ) {
                continue;
            }

            $string =
                trim(
                    (string) $value
                );

            if (
                $string !==
                ''
            ) {
                return $string;
            }
        }

        return 'QRPass activity';
    }
}
