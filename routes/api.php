<?php

use App\Http\Controllers\QrpassPageManageController;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\PerformanceController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\RegisteredItemController;
use App\Http\Controllers\ScanLogController;
use App\Http\Controllers\SecurityIncidentController;
use App\Http\Controllers\LostFoundItemController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\SystemRecordController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\QrpassAccessRevocationController; // QRPASS_PERMANENT_ACCESS_V91
use App\Http\Controllers\SystemSettingController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\ActiveSessionController;
use App\Http\Controllers\RolePermissionController;

/*
|--------------------------------------------------------------------------
| PUBLIC ROUTES
|--------------------------------------------------------------------------
*/

Route::get(
    '/lost-found-photo/{id}',
    [
        LostFoundItemController::class,
        'photo',
    ]
)->whereNumber('id');

Route::get('/test', function () {
    return response()->json([
        'message' =>
            'QRPass API is working!',
    ]);
});


/*
|--------------------------------------------------------------------------
| AUTHENTICATION
|--------------------------------------------------------------------------
*/

Route::post(
    '/login',
    [AuthController::class, 'login']
);

Route::post(
    '/verify-2fa',
    [AuthController::class, 'verifyTwoFactor']
);

Route::post(
    '/register',
    [AuthController::class, 'register']
);


/*
|--------------------------------------------------------------------------
| PASSWORD RESET
|--------------------------------------------------------------------------
*/

Route::post(
    '/forgot-password',
    [
        AuthController::class,
        'requestPasswordReset',
    ]
);

Route::post(
    '/verify-reset-code',
    [
        AuthController::class,
        'verifyPasswordResetCode',
    ]
);

Route::post(
    '/reset-password',
    [
        AuthController::class,
        'resetPassword',
    ]
);


/*
|--------------------------------------------------------------------------
| AUTHENTICATED ROUTES
|--------------------------------------------------------------------------
*/

Route::middleware([
    'session.timeout',
    'auth:sanctum',
])->group(function () {


    /*
    |--------------------------------------------------------------------------
    | ACCOUNT SETTINGS
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/account',
        [
            AccountController::class,
            'show',
        ]
    );

    Route::put(
        '/account/profile',
        [
            AccountController::class,
            'updateProfile',
        ]
    );

    Route::put(
        '/account/password',
        [
            AccountController::class,
            'updatePassword',
        ]
    );

    Route::post(
        '/account/profile-photo',
        [
            AccountController::class,
            'uploadProfilePhoto',
        ]
    );

    Route::delete(
        '/account/profile-photo',
        [
            AccountController::class,
            'removeProfilePhoto',
        ]
    );


    /*
    |--------------------------------------------------------------------------
    | SESSION POLICY
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/session-policy',
        [
            SystemSettingController::class,
            'sessionPolicy',
        ]
    );


    /*
    |--------------------------------------------------------------------------
    | LOGOUT
    |--------------------------------------------------------------------------
    */

    Route::post(
        '/logout',
        [
            AuthController::class,
            'logout',
        ]
    );


    /*
    |--------------------------------------------------------------------------
    | STUDENT ROUTES
    |--------------------------------------------------------------------------
    */

    Route::middleware(
        'role:student'
    )->group(function () {


        /*
        |--------------------------------------------------------------------------
        | Item Registration
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/items',
            [
                RegisteredItemController::class,
                'index',
            ]
        );

        Route::get(
            '/items/qr-codes',
            [
                RegisteredItemController::class,
                'qrCodes',
            ]
        )->middleware(
            'permission:view_qr_codes'
        );

        Route::post(
            '/items',
            [
                RegisteredItemController::class,
                'store',
            ]
        )->middleware(
            'permission:register_items'
        );


        /*
        |--------------------------------------------------------------------------
        | DELETE OWN PENDING / EXPIRED PERMIT
        |--------------------------------------------------------------------------
        */

        Route::delete(
            '/items/{id}',
            [
                RegisteredItemController::class,
                'destroy',
            ]
        );


        /*
        |--------------------------------------------------------------------------
        | Claim Found Item
        |--------------------------------------------------------------------------
        */

        // QRPASS_CLAIM_PROOF_IMAGES_V1: multipart uploads use POST; keep existing PUT clients working.
        Route::post('/lost-found/{id}/claim', [LostFoundItemController::class, 'claim']);
        Route::put(
            '/lost-found/{id}/claim',
            [
                LostFoundItemController::class,
                'claim',
            ]
        );
    });


    /*
    |--------------------------------------------------------------------------
    | PCO STAFF ROUTES
    |--------------------------------------------------------------------------
    */

    Route::middleware(
        'role:pco'
    )->group(function () {


        /*
        |--------------------------------------------------------------------------
        | Pending Item Registration Requests
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/items/pending',
            [
                RegisteredItemController::class,
                'pending',
            ]
        )->middleware(
            'permission:approve_requests'
        );


        /*
        |--------------------------------------------------------------------------
        | Approve Item Registration / Issue QR
        |--------------------------------------------------------------------------
        */

        Route::put(
            '/items/{id}/approve',
            [
                RegisteredItemController::class,
                'approve',
            ]
        )->middleware(
            'permission:approve_requests'
        );
    });


    /*
    |--------------------------------------------------------------------------
    | PCO + SYSTEM ADMIN ITEM REGISTRY
    |--------------------------------------------------------------------------
    */

    Route::middleware(
        'role:pco,sysadmin'
    )->group(function () {

        Route::get(
            '/items/all',
            [
                RegisteredItemController::class,
                'allItems',
            ]
        );
    });


    /*
    |--------------------------------------------------------------------------
    | SECURITY PERSONNEL / CSU ROUTES
    |--------------------------------------------------------------------------
    */

    Route::middleware(
        'role:security'
    )->group(function () {


        /*
        |--------------------------------------------------------------------------
        | EDIT LOST & FOUND REPORT
        |--------------------------------------------------------------------------
        */

        // QRPASS_EDIT_PHOTO_V1
        Route::post('/lost-found/{id}/photo', [LostFoundItemController::class, 'updatePhoto'])->whereNumber('id');
        Route::put(
            '/lost-found/{id}',
            [
                LostFoundItemController::class,
                'update',
            ]
        );


        /*
        |--------------------------------------------------------------------------
        | DELETE LOST & FOUND REPORT
        |--------------------------------------------------------------------------
        */

        Route::delete(
            '/lost-found/{id}',
            [
                LostFoundItemController::class,
                'destroy',
            ]
        );


        /*
        |--------------------------------------------------------------------------
        | QR Verification
        |--------------------------------------------------------------------------
        */

        Route::post(
            '/items/verify',
            [
                RegisteredItemController::class,
                'verify',
            ]
        )->middleware(
            'permission:scan_verify'
        );


        /*
        |--------------------------------------------------------------------------
        | Create Scan Log
        |--------------------------------------------------------------------------
        */

        Route::post(
            '/scan-logs',
            [
                ScanLogController::class,
                'store',
            ]
        )->middleware(
            'permission:scan_verify'
        );


        /*
        |--------------------------------------------------------------------------
        | Security Incidents
        |--------------------------------------------------------------------------
        */

        Route::post(
            '/security-incidents',
            [
                SecurityIncidentController::class,
                'store',
            ]
        );

        Route::put(
            '/security-incidents/{id}/resolve',
            [
                SecurityIncidentController::class,
                'resolve',
            ]
        );


        /*
        |--------------------------------------------------------------------------
        | Create Lost & Found Record
        |--------------------------------------------------------------------------
        */

        Route::post(
            '/lost-found',
            [
                LostFoundItemController::class,
                'store',
            ]
        );


        /*
        |--------------------------------------------------------------------------
        | Mark Lost & Found Item as Recovered
        |--------------------------------------------------------------------------
        */

        Route::put(
            '/lost-found/{id}/recovered',
            [
                LostFoundItemController::class,
                'markRecovered',
            ]
        );
    });


    /*
    |--------------------------------------------------------------------------
    | SECURITY REPORTS
    |--------------------------------------------------------------------------
    */

    Route::middleware([
        'role:security',
        'permission:view_reports',
    ])->group(function () {

        Route::get(
            '/security-reports',
            [
                ReportController::class,
                'security',
            ]
        );
    });


    /*
    |--------------------------------------------------------------------------
    | SECURITY + SYSTEM ADMIN ROUTES
    |--------------------------------------------------------------------------
    */

    Route::middleware(
        'role:security,sysadmin'
    )->group(function () {


        /*
        |--------------------------------------------------------------------------
        | Scan Logs
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/scan-logs',
            [
                ScanLogController::class,
                'index',
            ]
        );


        /*
        |--------------------------------------------------------------------------
        | Security Incidents
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/security-incidents',
            [
                SecurityIncidentController::class,
                'index',
            ]
        );
    });


    /*
    |--------------------------------------------------------------------------
    | LOST & FOUND REGISTRY
    |--------------------------------------------------------------------------
    */

    Route::middleware(
        'role:student,security'
    )->group(function () {

        Route::get('/lost-found/{id}/claim-proof/{position}', [LostFoundItemController::class, 'claimProofImage'])->whereNumber('id')->whereNumber('position');
        Route::get(
            '/lost-found',
            [
                LostFoundItemController::class,
                'index',
            ]
        );
    });


    /*
    |--------------------------------------------------------------------------
    | NOTIFICATIONS
    |--------------------------------------------------------------------------
    */

    Route::middleware(
        'role:student,security,pco,sysadmin'
    )->group(function () {

        Route::get(
            '/notifications',
            [
                NotificationController::class,
                'index',
            ]
        );

        // QRPASS_NOTIFICATION_LIFECYCLE_V1
        Route::delete('/notifications/read', [NotificationController::class, 'clearRead']);

        Route::put(
            '/notifications/read-all',
            [
                NotificationController::class,
                'markAllRead',
            ]
        );

        Route::put(
            '/notifications/{id}/read',
            [
                NotificationController::class,
                'markRead',
            ]
        );
    });


    /*
    |--------------------------------------------------------------------------
    | SYSTEM ADMINISTRATOR ROUTES
    |--------------------------------------------------------------------------
    */

    Route::middleware(
        'role:sysadmin'
    )->group(function () {


        
        // QRPass page-specific manage: protected by existing sysadmin role middleware.
        Route::get('/sysadmin/page-manage/{module}', [QrpassPageManageController::class, 'index']);
        Route::post('/sysadmin/page-manage/{module}', [QrpassPageManageController::class, 'action']);
        Route::get('/sysadmin/page-manage/{module}/export', [QrpassPageManageController::class, 'export']);

        /*
        |--------------------------------------------------------------------------
        | Overview Dashboard
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/dashboard',
            [
                DashboardController::class,
                'index',
            ]
        );


        /*
        |--------------------------------------------------------------------------
        | System Settings
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/system-settings',
            [
                SystemSettingController::class,
                'show',
            ]
        );

        Route::put(
            '/system-settings',
            [
                SystemSettingController::class,
                'update',
            ]
        )->middleware(\App\Http\Middleware\QrpassMonthsOnlyValidity::class);


        /*
        |--------------------------------------------------------------------------
        | System Records
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/system-records',
            [
                SystemRecordController::class,
                'index',
            ]
        );


        /*
        |--------------------------------------------------------------------------
        | Reports & Analytics
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/reports',
            [
                ReportController::class,
                'index',
            ]
        );


        /*
        |--------------------------------------------------------------------------
        | User Accounts
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/users',
            [
                UserController::class,
                'index',
            ]
        )->middleware(
            'permission:manage_users'
        );

        Route::post(
            '/users',
            [
                UserController::class,
                'store',
            ]
        )->middleware(
            'permission:manage_users'
        );

        Route::put(
            '/users/{id}',
            [
                UserController::class,
                'update',
            ]
        )->middleware(
            'permission:manage_users'
        );

        // QRPASS_PERMANENT_REVOKE_V34
        Route::put('/users/{id}/revoke', [QrpassAccessRevocationController::class, 'revoke'])
            ->middleware('permission:manage_users');

        Route::put('/users/{id}/restore', [QrpassAccessRevocationController::class, 'restore'])->middleware('permission:manage_users');
        Route::put('/users/{id}/permanent-revoke', [QrpassAccessRevocationController::class, 'permanentRevoke'])->middleware('permission:manage_users');

        Route::put('/users/{id}/status', [QrpassAccessRevocationController::class, 'updateStatus'])->middleware(
            'permission:manage_users'
        );


        /*
        |--------------------------------------------------------------------------
        | Audit Logs
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/audit-logs',
            [
                AuditLogController::class,
                'index',
            ]
        );


        /*
        |--------------------------------------------------------------------------
        | Active Sessions
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/active-sessions',
            [
                ActiveSessionController::class,
                'index',
            ]
        );

        Route::delete(
            '/active-sessions/{id}',
            [
                ActiveSessionController::class,
                'destroy',
            ]
        );


        /*
        |--------------------------------------------------------------------------
        | PERFORMANCE MONITORING
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/performance',
            [
                PerformanceController::class,
                'index',
            ]
        );


        /*
        |--------------------------------------------------------------------------
        | SECURITY CONFIGURATION / RBAC
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/role-permissions',
            [
                RolePermissionController::class,
                'index',
            ]
        );

        Route::put(
            '/role-permissions/{role}',
            [
                RolePermissionController::class,
                'update',
            ]
        );
    });
});

// QRPass Manage Logs functional v1
foreach ([
    'scans' => ['role:security', 'permission:scan_verify'],
    'resolved-incidents' => ['role:security', 'permission:scan_verify'],
    'requests' => ['role:pco', 'permission:approve_requests'],
    'items' => ['role:pco'],
] as $module => $middleware) {
    Route::middleware(['auth:sanctum', ...$middleware])->prefix('operational-logs')->group(function () use ($module) {
        Route::get($module, [\App\Http\Controllers\OperationalLogController::class, 'index'])->defaults('module', $module);
        Route::post($module, [\App\Http\Controllers\OperationalLogController::class, 'action'])->defaults('module', $module);
    });
}

require __DIR__ . "/qrpass_log_management.php";
