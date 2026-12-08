<?php
// QRPASS_DIGITS_ONLY_ID_V178: IDs are numeric strings; existing records are not changed.

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | GET ALL USERS
    |--------------------------------------------------------------------------
    */

    public function index()
    {
        $users = User::orderByDesc('created_at')->get();

        return response()->json([
            'users' => $users,
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | CREATE NEW USER
    |--------------------------------------------------------------------------
    */

    public function store(Request $request)
    {
        // QRPASS_ATOMIC_REVOKE_DENYLIST_V180
        $idNumber = trim((string) $request->input('username', ''));
        $emailAddress = strtolower(trim((string) $request->input('email', '')));
        if (
            \Illuminate\Support\Facades\DB::table('qrpass_blocked_identifiers')
                ->where('kind', 'id')->where('identifier_hash', hash('sha256', $idNumber))->exists()
            || \Illuminate\Support\Facades\DB::table('qrpass_blocked_identifiers')
                ->where('kind', 'email')->where('identifier_hash', hash('sha256', $emailAddress))->exists()
        ) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'username' => 'This ID number or email address is not eligible for registration.'
            ]);
        }

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
            ],

            'email' => [
                'required',
                'email',
                'max:255',
                'unique:users,email',
            ],

            'username' => [
                'required',
                'string',
                'max:20',
                'regex:/^[0-9]+$/',
                'unique:users,username',
            ],

            'role' => [
                'required',
                'in:student,security,pco,sysadmin',
            ],

            // QRPASS_ACCOUNT_CREATED_V1
            'contact_number' => ['nullable', 'string', 'regex:/\A09[0-9]{9}\z/'],
            'password' => [
                'required',
                'string',
                'min:6',
            ],
        ], [
            'contact_number.regex' => 'Enter an 11-digit mobile number in 09XXXXXXXXX format.',
            'username.unique' => 'This ID number has already been taken.',
        ]);


        /*
        |--------------------------------------------------------------------------
        | Create User
        |--------------------------------------------------------------------------
        */


        // QRPASS_STUDENT_ACADEMIC_V105: validate student fields provided by System Administrator.
        $academic = $request->validate([
            'college' => ['nullable', 'string', Rule::in([
                'College of Allied Engineering',
                'College of Arts and Sciences',
                'College of Business and Accountancy',
                'College of Computer Studies',
                'College of Criminal Justice',
                'College of Customs Administration',
                'College of Hospitality Management',
                'College of Nursing',
                'College of Social Work',
                'College of Teacher Education',
            ])],
            'year_level' => ['nullable', 'string', Rule::in([
                'Senior High School', '1st Year', '2nd Year', '3rd Year', '4th Year'
            ])],
        ]);

        if ($validated['role'] === 'student') {
            if (empty($academic['year_level'])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'year_level' => 'Year level is required for student accounts.'
                ]);
            }
            if ($academic['year_level'] !== 'Senior High School' && empty($academic['college'])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'college' => 'Department is required for college students.'
                ]);
            }
        }

        $user = User::create([
            'contact_number' => $validated['contact_number'] ?? null,
            'name' =>
                $validated['name'],

            'email' =>
                $validated['email'],

            'username' =>
                $validated['username'],

            'role' =>
                $validated['role'],
            'college' => $validated['role'] === 'student' && $academic['year_level'] !== 'Senior High School'
                ? $academic['college'] : null,
            'year_level' => $validated['role'] === 'student'
                ? $academic['year_level'] : null,

            'status' =>
                'approved',

            'password' =>
                Hash::make(
                    $validated['password']
                ),
        ]);


        /*
        |--------------------------------------------------------------------------
        | Audit Log - User Created
        |--------------------------------------------------------------------------
        */

        AuditLogger::log(
            action:
                'create_user',

            description:
                $request->user()->name .
                ' created user account "' .
                $user->name .
                '".',

            eventType:
                'create',

            module:
                'User Management',

            status:
                'success',

            metadata: [
                'created_user_id' =>
                    $user->id,

                'name' =>
                    $user->name,

                'username' =>
                    $user->username,

                'email' =>
                    $user->email,

                'role' =>
                    $user->role,

                'account_status' =>
                    $user->status,
            ],

            user:
                $request->user()
        );


        return response()->json([
            'message' =>
                'User account created successfully.',

            'user' =>
                $user,
        ], 201);
    }


    /*
    |--------------------------------------------------------------------------
    | UPDATE USER DETAILS AND ROLE
    |--------------------------------------------------------------------------
    */

    public function update(
        Request $request,
        $id
    ) {
        $user =
            User::findOrFail($id);
        abort_if($user->qrpass_revoked_at !== null, 422, 'Restore account before editing.');


        /*
        |--------------------------------------------------------------------------
        | Validation
        |--------------------------------------------------------------------------
        */

        $validated =
            $request->validate([
                'name' => [
                    'required',
                    'string',
                    'max:255',
                ],

                'email' => [
                    'required',
                    'email',
                    'max:255',

                    Rule::unique(
                        'users',
                        'email'
                    )->ignore(
                        $user->id
                    ),
                ],

                'contact_number' => [
                    'sometimes',
                    'nullable',
                    'string',
                    'regex:/\A09[0-9]{9}\z/',
                ],

                'username' => [
                    'required',
                    'string',
                    'max:20',
                    'regex:/^[0-9]+$/',

                    Rule::unique(
                        'users',
                        'username'
                    )->ignore(
                        $user->id
                    ),
                ],

                'role' => [
                    'required',
                    'in:student,security,pco,sysadmin',
                ],
            ], [
                'contact_number.string' => 'Enter an 11-digit mobile number in 09XXXXXXXXX format.',
                'contact_number.regex' => 'Enter an 11-digit mobile number in 09XXXXXXXXX format.',
            ]);


        /*
        |--------------------------------------------------------------------------
        | Protect Logged-in System Administrator
        |--------------------------------------------------------------------------
        |
        | The currently logged-in administrator cannot accidentally
        | remove their own System Administrator role.
        |
        */

        if (
            $request->user()->id ===
                $user->id &&
            $validated['role'] !==
                'sysadmin'
        ) {
            return response()->json([
                'message' =>
                    'You cannot remove the System Administrator role from your own account while you are logged in.',
            ], 422);
        }


        /*
        |--------------------------------------------------------------------------
        | Store Previous Values
        |--------------------------------------------------------------------------
        */


        // QRPASS_STUDENT_ACADEMIC_V105: validate student fields provided by System Administrator.
        $academic = $request->validate([
            'college' => ['nullable', 'string', Rule::in([
                'College of Allied Engineering',
                'College of Arts and Sciences',
                'College of Business and Accountancy',
                'College of Computer Studies',
                'College of Criminal Justice',
                'College of Customs Administration',
                'College of Hospitality Management',
                'College of Nursing',
                'College of Social Work',
                'College of Teacher Education',
            ])],
            'year_level' => ['nullable', 'string', Rule::in([
                'Senior High School', '1st Year', '2nd Year', '3rd Year', '4th Year'
            ])],
        ]);

        if ($validated['role'] === 'student') {
            if (empty($academic['year_level'])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'year_level' => 'Year level is required for student accounts.'
                ]);
            }
            if ($academic['year_level'] !== 'Senior High School' && empty($academic['college'])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'college' => 'Department is required for college students.'
                ]);
            }
        }

        $oldValues = [
            'name' =>
                $user->name,

            'email' =>
                $user->email,

            'username' =>
                $user->username,

            'role' =>
                $user->role,
        ];


        /*
        |--------------------------------------------------------------------------
        | Update User
        |--------------------------------------------------------------------------
        */

        $user->name =
            $validated['name'];

        $user->email =
            $validated['email'];

        if (array_key_exists('contact_number', $validated)) {
            $user->contact_number = $validated['contact_number'];
        }

        $user->username =
            $validated['username'];

        $user->role =
            $validated['role'];

        if ($validated['role'] === 'student') {
            $user->year_level = $academic['year_level'];
            $user->college = $academic['year_level'] === 'Senior High School'
                ? null : $academic['college'];
        }

        $user->save();


        /*
        |--------------------------------------------------------------------------
        | Audit Log - User Updated
        |--------------------------------------------------------------------------
        */

        AuditLogger::log(
            action:
                'update_user',

            description:
                $request->user()->name .
                ' updated user account "' .
                $user->name .
                '".',

            eventType:
                'update',

            module:
                'User Management',

            status:
                'success',

            metadata: [
                'updated_user_id' =>
                    $user->id,

                'before' =>
                    $oldValues,

                'after' => [
                    'name' =>
                        $user->name,

                    'email' =>
                        $user->email,

                    'username' =>
                        $user->username,

                    'role' =>
                        $user->role,
                ],
            ],

            user:
                $request->user()
        );


        return response()->json([
            'message' =>
                'User account updated successfully.',

            'user' =>
                $user,
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | ENABLE / DISABLE USER
    |--------------------------------------------------------------------------
    */

    public function updateStatus(
        Request $request,
        $id
    ) {
        $request->validate([
            'status' =>
                'required|in:approved,inactive',
        ]);

        $user =
            User::findOrFail($id);


        /*
        |--------------------------------------------------------------------------
        | Prevent Administrator From Disabling Own Account
        |--------------------------------------------------------------------------
        */

        if (
            $request->user()->id ===
                $user->id &&
            $request->status ===
                'inactive'
        ) {
            return response()->json([
                'message' =>
                    'You cannot deactivate your own administrator account.',
            ], 422);
        }


        /*
        |--------------------------------------------------------------------------
        | Store Previous Status
        |--------------------------------------------------------------------------
        */

        $previousStatus =
            $user->status;


        /*
        |--------------------------------------------------------------------------
        | Update Status
        |--------------------------------------------------------------------------
        */

        $user->status =
            $request->status;

        $user->save();


        /*
        |--------------------------------------------------------------------------
        | Audit Log - User Status Changed
        |--------------------------------------------------------------------------
        */

        AuditLogger::log(
            action:
                $user->status ===
                'approved'
                    ? 'activate_user'
                    : 'deactivate_user',

            description:
                $request->user()->name .
                (
                    $user->status ===
                    'approved'
                        ? ' activated user account "'
                        : ' deactivated user account "'
                ) .
                $user->name .
                '".',

            eventType:
                'status_change',

            module:
                'User Management',

            status:
                'success',

            metadata: [
                'target_user_id' =>
                    $user->id,

                'name' =>
                    $user->name,

                'username' =>
                    $user->username,

                'role' =>
                    $user->role,

                'previous_status' =>
                    $previousStatus,

                'new_status' =>
                    $user->status,
            ],

            user:
                $request->user()
        );


        return response()->json([
            'message' =>
                $user->status ===
                'approved'
                    ? 'User account activated successfully.'
                    : 'User account deactivated successfully.',

            'user' =>
                $user,
        ]);
    }
    // QRPASS_PERMANENT_REVOKE_OFFICE_V3: legacy entry point delegates to safe, non-destructive revocation.
    public function permanentRevoke(Request $request, $id)
    {
        return app(QrpassAccessRevocationController::class)->permanentRevoke($request, $id);
    }
}
