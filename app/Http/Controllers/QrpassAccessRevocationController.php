<?php
namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// QRPASS_PERMANENT_ACCESS_V91 — no user deletion; stores revocation history.
class QrpassAccessRevocationController extends Controller
{
    public function updateStatus(Request $request, $id)
    {
        $request->validate(['status' => 'required|in:approved,inactive']);
        $actor = $request->user();
        return DB::transaction(function () use ($request, $id, $actor) {
            $user = User::whereKey($id)->lockForUpdate()->firstOrFail();
            if ((int)$actor->id === (int)$user->id && $request->status === 'inactive') {
                return response()->json(['message' => 'You cannot disable your own administrator account.'], 422);
            }
            abort_if($user->qrpass_permanently_revoked_at !== null, 422, 'Permanently revoked accounts cannot be enabled.');
            abort_if($user->qrpass_revoked_at !== null, 422, 'Restore revoked accounts using Restore.');
            $previous = (string)$user->status;
            $user->status = $request->status;
            $user->save();
            if ($user->status === 'inactive') $user->tokens()->delete();
            AuditLogger::log(
                action: $user->status === 'inactive' ? 'deactivate_user' : 'activate_user',
                description: $actor->name . ($user->status === 'inactive' ? ' disabled ' : ' enabled ') . $user->name . ' QRPass account.',
                eventType: 'status_change', module: 'User Management', status: 'success',
                metadata: ['target_user_id' => $user->id, 'username' => $user->username,
                    'previous_status' => $previous, 'new_status' => $user->status], user: $actor
            );
            return response()->json(['message' => $user->status === 'inactive'
                ? 'Account disabled; active sessions terminated. You can enable it later.'
                : 'Account enabled successfully.', 'user' => $user]);
        });
    }

    // QRPASS_OFFICE_RESTORE_V1: retain the account and all linked records.
    public function revoke(Request $request, $id)
    {
        abort_unless($request->user()->role === 'sysadmin', 403);
        $data = $request->validate(['reason' => 'required|string|min:5|max:500']);
        $actor = $request->user();
        return DB::transaction(function () use ($id, $actor, $data) {
            // Serialize administrator revocations to preserve an active administrator.
            User::where('role', 'sysadmin')->orderBy('id')->lockForUpdate()->get();
            $target = User::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if((int)$actor->id === (int)$target->id, 422, 'Cannot revoke your own account.');
            abort_if($target->qrpass_revoked_at !== null, 422, 'Account already revoked.');
            abort_if($target->role === 'sysadmin' && $target->status === 'approved' && User::where('role','sysadmin')->where('status','approved')->whereNull('qrpass_revoked_at')->count() <= 1, 422, 'Cannot revoke the last active administrator.');
            $target->qrpass_revoked_at = now();
            $target->qrpass_revocation_reason = trim($data['reason']);
            $target->status = 'inactive';
            $target->save();
            $target->tokens()->delete();
            AuditLogger::log(action: 'revoke_user', description: 'Account access revoked; records retained.', eventType: 'status_change', module: 'User Management', status: 'success', metadata: ['target_user_id'=>$target->id,'reason'=>$data['reason']], user: $actor);
            foreach (User::whereIn('role',['security','pco'])->where('status','approved')->get() as $staff) {
                \App\Models\Notification::create(['user_id'=>$staff->id,'type'=>'account_revoked_'.$target->id,'title'=>'QRPass Account Revoked','message'=>'Account with ID '.$target->username.' has been revoked. Do not accept its QR permits while revoked.','is_read'=>false]);
            }
            return response()->json(['message'=>'Revoke Successfully']);
        }, 3);
    }

    // QRPASS_PERMANENT_REVOKE_OFFICE_V3: permanent access restriction, not deletion.
    public function permanentRevoke(Request $request, $id)
    {
        abort_unless($request->user()->role === 'sysadmin', 403);
        $data = $request->validate(['reason' => 'required|string|min:5|max:500']);
        $data['reason'] = trim($data['reason']);
        abort_if(mb_strlen($data['reason']) < 5, 422, 'Enter a reason of at least 5 characters.');
        $actor = $request->user();
        return DB::transaction(function () use ($id, $actor, $data) {
            $target = User::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if((int)$actor->id === (int)$target->id, 422, 'Cannot permanently revoke your own account.');
            abort_unless($target->qrpass_revoked_at !== null && $target->status === 'inactive', 422, 'Revoke the account before permanently revoking it.');
            abort_if($target->qrpass_permanently_revoked_at !== null, 422, 'Account already permanently revoked.');
            $previousReason = $target->qrpass_revocation_reason;
            $target->qrpass_permanently_revoked_at = now();
            $target->qrpass_revocation_reason = $data['reason'];
            $target->status = 'inactive';
            $target->save();
            $target->tokens()->delete();
            AuditLogger::log(action:'permanent_revoke_user', description:'Account access permanently revoked; historical records retained.', eventType:'status_change', module:'User Management', status:'success', metadata:['target_user_id'=>$target->id,'reason'=>$data['reason'],'previous_reason'=>$previousReason], user:$actor);
            foreach (User::whereIn('role',['security','pco'])->where('status','approved')->get() as $staff) {
                \App\Models\Notification::create(['user_id'=>$staff->id,'type'=>'account_permanently_revoked_'.$target->id,'title'=>'QRPass Account Permanently Revoked','message'=>'Account with ID '.$target->username.' has been permanently revoked. Do not accept its QR permits.','is_read'=>false]);
            }
            return response()->json(['message'=>'Account permanently revoked. Historical records retained.']);
        }, 3);
    }

    public function restore(Request $request, $id)
    {
        abort_unless($request->user()->role === 'sysadmin', 403);
        $actor = $request->user();
        return DB::transaction(function () use ($id, $actor) {
            $target = User::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if($target->qrpass_permanently_revoked_at !== null, 422, 'Permanently revoked accounts cannot be restored.');
            abort_unless($target->qrpass_revoked_at !== null, 422, 'Account is not revoked.');
            foreach (['id'=>trim((string)$target->username),'email'=>strtolower(trim((string)$target->email))] as $kind=>$value) {
                abort_if(DB::table('qrpass_blocked_identifiers')->where('kind',$kind)->where('identifier_hash',hash('sha256',$value))->exists(), 409, 'Legacy identifier block requires administrator review.');
            }
            $reason = $target->qrpass_revocation_reason;
            $target->tokens()->delete();
            $target->qrpass_revoked_at = null;
            $target->qrpass_revocation_reason = null;
            $target->status = 'approved';
            $target->save();
            AuditLogger::log(action:'restore_user', description:'Revoked account access restored.', eventType:'status_change', module:'User Management', status:'success', metadata:['target_user_id'=>$target->id,'previous_reason'=>$reason], user:$actor);
            foreach (User::whereIn('role',['security','pco'])->where('status','approved')->get() as $staff) {
                \App\Models\Notification::create(['user_id'=>$staff->id,'type'=>'account_restored_'.$target->id,'title'=>'QRPass Account Restored','message'=>'Account with ID '.$target->username.' has been restored. Standard QR permit checks apply.','is_read'=>false]);
            }
            return response()->json(['message'=>'Account restored successfully.']);
        }, 3);
    }
}
