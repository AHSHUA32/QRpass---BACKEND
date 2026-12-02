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

    // QRPASS_NOTIFICATION_LIFECYCLE_V1
    private function visibleNotifications(User $user)
    {
        $query = Notification::where('user_id', $user->id)->whereNull('dismissed_at');
        if ($user->role === 'sysadmin') {
            $audit = \App\Models\AuditLog::query()->selectRaw("CONCAT('admin_audit_', id)");
            if (\Illuminate\Support\Facades\Schema::hasColumn('audit_logs', 'qrpass_archived_at')) {
                $audit->whereNull('qrpass_archived_at');
            }
            if (\Illuminate\Support\Facades\Schema::hasColumn('audit_logs', 'archived_at')) {
                $audit->whereNull('archived_at');
            }
            $query->whereIn('type', $audit);
        }
        if ($user->role === 'security') {
            $query->where(function ($q) {
                $q->whereNull('type')->orWhereRaw('LEFT(type, ?) <> ?', [20, 'security_item_ready_']);
            });
        }
        return $query;
    }

    private function dismissReadIds(User $user, array $ids): int
    {
        if (!$ids) return 0;
        $query = Notification::where('user_id', $user->id)->where('is_read', true)->whereNull('dismissed_at')->whereIn('id', $ids);
        // Retain compact deduplication markers for events with stable source IDs.
        $stable = function ($q) {
            foreach (['admin_audit_', 'security_incident_', 'security_lost_found_', 'student_lost_found_'] as $prefix) {
                $q->orWhereRaw('LEFT(type, ?) = ?', [strlen($prefix), $prefix]);
            }
        };
        $count = (clone $query)->where($stable)->update(['dismissed_at' => now(), 'message' => '', 'title' => 'Dismissed']);
        $count += (clone $query)->where(function ($q) use ($stable) {
            $q->whereNull('type')->orWhereNot($stable);
        })->delete();
        return $count;
    }

    private function cleanupRead(User $user): void
    {
        $expired = $this->visibleNotifications($user)->where('is_read', true)
            ->where('read_at', '<=', now()->subDays(7))->pluck('id')->all();
        foreach (array_chunk($expired, 500) as $ids) $this->dismissReadIds($user, $ids);
        $excess = max(0, $this->visibleNotifications($user)->count() - 100);
        if ($excess > 0) {
            $ids = $this->visibleNotifications($user)->where('is_read', true)
                ->orderBy('created_at')->orderBy('id')->limit($excess)->pluck('id')->all();
            foreach (array_chunk($ids, 500) as $chunk) $this->dismissReadIds($user, $chunk);
        }
        // Audit synchronization only considers the last seven days. Its older
        // dismissal markers can be deleted without recreating the old alerts.
        Notification::where('user_id', $user->id)->whereNotNull('dismissed_at')
            ->whereRaw('LEFT(type, ?) = ?', [12, 'admin_audit_'])
            ->where('created_at', '<', now()->subDays(7))->delete();
    }

    public function clearRead(Request $request)
    {
        $user = $request->user();
        return \Illuminate\Support\Facades\DB::transaction(function () use ($user) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $ids = $this->visibleNotifications($user)->where('is_read', true)->pluck('id')->all();
            $count = 0;
            foreach (array_chunk($ids, 500) as $chunk) $count += $this->dismissReadIds($user, $chunk);
            return response()->json(['message' => 'Read notifications cleared.', 'cleared' => $count]);
        });
    }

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

        \Illuminate\Support\Facades\DB::transaction(function () use ($user) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->cleanupRead($user);
        });
        $notificationsQuery = $this->visibleNotifications($user);

        $notifications =
            $notificationsQuery
                ->latest()
                ->get();

        // QRPASS_CLAIM_EVIDENCE_V1: legacy self-report notices must not appear or count.
        if ($user->role === 'security') {
            $ownIds = \Illuminate\Support\Facades\DB::table('lost_found_items')->where('reported_by', $user->id)->pluck('id')->map(fn ($id) => (string) $id)->flip();
            $notifications = $notifications->reject(function ($notice) use ($ownIds) {
                return preg_match('/^security_lost_found_([0-9]+)_(found|lost)$/', (string) $notice->type, $match) && $ownIds->has($match[1]);
            })->values();
        }
        // QRPASS_ACTOR_ROLE_BADGE_V1: event-time role, never recipient role.
        if ($user->role === 'sysadmin') {
            $ids = $notifications->map(function ($notice) {
                return preg_match('/^admin_audit_([0-9]+)$/', (string) $notice->type, $m) ? $m[1] : null;
            })->filter()->unique()->values();
            $logs = \App\Models\AuditLog::whereIn('id', $ids)->get(['id', 'metadata'])->keyBy('id');
            foreach ($notifications as $notice) {
                if (!preg_match('/^admin_audit_([0-9]+)$/', (string) $notice->type, $m)) continue;
                $role = data_get($logs->get($m[1]), 'metadata.role');
                if (in_array($role, ['student', 'security', 'csu', 'pco', 'sysadmin', 'admin'], true)) {
                    $notice->setAttribute('actor_role', $role);
                }
            }
        }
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
                ->whereNull('dismissed_at')->findOrFail(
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
        $this->visibleNotifications($request->user())->where('is_read', false)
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
        // CSU verifies permits at the gate; approval notifications are not required.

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

            if (in_array($status, ['found', 'lost'], true) && (int) $lostFound->reported_by === (int) $user->id) continue;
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
        \Illuminate\Support\Facades\DB::transaction(function () use ($user, $type, $title, $message) {
        User::whereKey($user->id)->lockForUpdate()->firstOrFail();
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
        });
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
// QRPASS_CLAIM_INSTALL_COMPLETE_V1
