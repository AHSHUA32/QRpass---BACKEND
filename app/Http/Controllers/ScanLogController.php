<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use App\Models\RegisteredItem;
use App\Models\ScanLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class ScanLogController extends Controller
{
    // Security - save an IN or OUT scan
    public function store(Request $request)
    {
        $request->validate([
            'registered_item_id' => 'required|exists:registered_items,id',
            'gate' => 'required|in:Gate 2,Gate 3,Gate 4',
            'direction' => 'required|in:IN,OUT',
        ]);

        // QRPASS_TIME_ENTRY_EXIT_V1
        abort_unless($request->user()->role === 'security', 403);
        return \Illuminate\Support\Facades\DB::transaction(function () use ($request) {
        $item = RegisteredItem::lockForUpdate()->findOrFail($request->registered_item_id);

        $owner = \App\Models\User::whereKey($item->user_id)->lockForUpdate()->first();
        abort_if(!$owner || $owner->qrpass_revoked_at !== null, 403, 'The owner account is revoked or unavailable.');

        if ($item->status !== 'approved') {
            return response()->json([
                'message' => 'Only approved items can be logged.',
            ], 403);
        }

        if (empty($item->qr_code) || ($item->qr_expires_at && now()->greaterThanOrEqualTo($item->qr_expires_at)) || \App\Models\SecurityIncident::where('registered_item_id', $item->id)->where('status', 'Flagged')->exists()) {
            return response()->json(['message' => 'This QR permit is not active or is flagged.'], 403);
        }
        $log = ScanLog::create([
            'registered_item_id' => $item->id,
            'scanned_by' => $request->user()->id,
            'qr_code' => $item->qr_code,
            'gate' => $request->gate,
            'direction' => $request->direction,
            'result' => 'Verified',
            'scanned_at' => now(),
        ]);

                        /*
            |--------------------------------------------------------------------------
            | Audit Log - QR Scan
            |--------------------------------------------------------------------------
            */

            AuditLogger::log(
                action: 'scan_item',
                description: $request->user()->name .
                    ' scanned "' .
                    $item->item_name .
                    '" at ' .
                    $request->gate .
                    ' (' .
                    $request->direction .
                    ').',
                eventType: 'qr_scan',
                module: 'QR Verification',
                status: 'success',
                metadata: [
                    'scan_log_id' => $log->id,
                    'item_id' => $item->id,
                    'item_name' => $item->item_name,
                    'item_type' => $item->item_type,
                    'serial_number' => $item->serial_number,
                    'qr_code' => $item->qr_code,
                    'gate' => $request->gate,
                    'direction' => $request->direction,
                    'result' => 'Verified',
                ],
                user: $request->user()
            );

        if (\App\Models\User::whereKey($item->user_id)->where('role', 'student')->where('status', 'approved')->exists()) {
            $direction = $log->direction;
            \App\Models\Notification::firstOrCreate([
                'user_id' => $item->user_id,
                'type' => 'student_scan_' . $log->id . '_' . strtolower($direction),
            ], [
                'title' => $direction === 'IN' ? 'Item Entry Recorded' : 'Item Exit Recorded',
                'message' => 'Your item "' . $item->item_name . '" (' . $item->qr_code . ') was recorded as ' . $direction . ' at ' . $log->gate . '.',
                'is_read' => false,
                'read_at' => null,
            ]);
        }
        return response()->json([
            'message' => 'Scan logged successfully.',
            'log' => $log,
        ], 201);
        });
    }

    // Security - view scan logs
    public function index(Request $request)
    {
        $logs = ScanLog::with([
            'item.user',
            'scanner',
        ])
            ->when($request->user()->role === 'security', function ($query) {
                $query->whereHas('scanner', fn ($scanner) => $scanner->where('role', 'security'));
                if (Schema::hasColumn('scan_logs', OperationalLogController::ARCHIVED_AT)) {
                    $query->whereNull(OperationalLogController::ARCHIVED_AT);
                }
            })
            ->latest('scanned_at')
            ->get();

        return response()->json([
            'logs' => $logs,
        ]);
    }
}