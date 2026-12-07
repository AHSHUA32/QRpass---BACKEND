<?php

namespace App\Http\Controllers;

use App\Models\LostFoundItem;
use App\Models\Notification;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class LostFoundItemController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | GET LOST & FOUND REGISTRY
    |--------------------------------------------------------------------------
    */

    public function index(Request $request)
    {
        $items = LostFoundItem::with([
            'finder:id,name,username,role',
            'lostBy:id,name,username,role',
            'processor:id,name,username,role',
            'reporter:id,name,username,role',
            'claimant:id,name,username,role',
        ])
            ->orderByDesc('created_at')
            ->get();

        // QRPASS_CLAIM_EVIDENCE_V1: do not disclose claim evidence to unrelated students.
        foreach ($items as $item) {
            if ($request->user()->role === 'security' || (int) $item->claimed_by === (int) $request->user()->id) {
                $item->makeVisible('claim_details');
            }
        }
        return response()->json([
            'items' => $items,
        ]);
    }
    /*
    |--------------------------------------------------------------------------
    | CREATE LOST OR FOUND REPORT
    |--------------------------------------------------------------------------
    */

    public function store(Request $request)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if ($user->role !== 'security') {
            return response()->json([
                'message' =>
                    'Only Security Personnel can create Lost & Found reports.',
            ], 403);
        }

        /*
        |--------------------------------------------------------------------------
        | VALIDATION
        |--------------------------------------------------------------------------
        */

        $validated = $request->validate([
            'report_type' => [
                'required',
                'in:found,lost',
            ],

            /*
            |--------------------------------------------------------------------------
            | PERSON
            |--------------------------------------------------------------------------
            */

            'found_by_identifier' => [
                'nullable',
                'required_if:report_type,found',
                'string',
                'max:255',
            ],

            'lost_by_identifier' => [
                'nullable',
                'required_if:report_type,lost',
                'string',
                'max:255',
            ],

            /*
            |--------------------------------------------------------------------------
            | ITEM DETAILS
            |--------------------------------------------------------------------------
            */

            'item_name' => [
                'required',
                'string',
                'max:255',
            ],

            'category' => [
                'nullable',
                'string',
                'max:255',
            ],

            'brand_model' => [
                'nullable',
                'string',
                'max:255',
            ],

            'color' => [
                'nullable',
                'string',
                'max:100',
            ],

            'description' => [
                'nullable',
                'string',
                'max:2000',
            ],

            'photo' => [
            'nullable',
            'image',
            'mimes:jpeg,jpg,png,webp',
            'max:5120',
            ],

            /*
            |--------------------------------------------------------------------------
            | FOUND DETAILS
            |--------------------------------------------------------------------------
            */

            'location_found' => [
                'nullable',
                'required_if:report_type,found',
                'string',
                'max:255',
            ],

            'date_found' => [
                'nullable',
                'required_if:report_type,found',
                'date',
                static function ($attribute, $value, $fail) {
                    try {
                        $reported = \Carbon\CarbonImmutable::parse($value, 'Asia/Manila');
                        if ($reported->greaterThan(\Carbon\CarbonImmutable::now('Asia/Manila'))) {
                            $fail('The date and time must not be in the future.');
                        }
                    } catch (\Throwable $e) {
                        $fail('Please enter a valid date and time.');
                    }
                } /* QRPASS_LOST_FOUND_MANILA_TIME_V1 */,
            ],

            /*
            |--------------------------------------------------------------------------
            | LOST DETAILS
            |--------------------------------------------------------------------------
            */

            'location_lost' => [
                'nullable',
                'required_if:report_type,lost',
                'string',
                'max:255',
            ],

            'date_lost' => [
                'nullable',
                'required_if:report_type,lost',
                'date',
                static function ($attribute, $value, $fail) {
                    try {
                        $reported = \Carbon\CarbonImmutable::parse($value, 'Asia/Manila');
                        if ($reported->greaterThan(\Carbon\CarbonImmutable::now('Asia/Manila'))) {
                            $fail('The date and time must not be in the future.');
                        }
                    } catch (\Throwable $e) {
                        $fail('Please enter a valid date and time.');
                    }
                } /* QRPASS_LOST_FOUND_MANILA_TIME_V1 */,
            ],
        ]);

        $photoPath = null;

if ($request->hasFile('photo')) {
    $photoPath = $request
        ->file('photo')
        ->store('lost-found', 'public');
}

        /*
        |--------------------------------------------------------------------------
        | FOUND REPORT
        |--------------------------------------------------------------------------
        */

        if ($validated['report_type'] === 'found') {
            $finder = User::where(
                'username',
                trim($validated['found_by_identifier'])
            )->first();

            if (!$finder) {
                return response()->json([
                    'message' =>
                        'No QRPass user was found with that Student/Employee ID.',
                ], 422);
            }

            $item = DB::transaction(function () use ($user, $validated, $finder, $photoPath) {
            $item = LostFoundItem::create([
                'reported_by' =>
                    $user->id,

                'found_by_user_id' =>
                    $finder->id,

                'lost_by_user_id' =>
                    null,

                'processed_by_user_id' =>
                    $user->id,

                'report_type' =>
                    'found',

                'item_name' =>
                    trim($validated['item_name']),

                'category' =>
                    !empty($validated['category'])
                        ? trim($validated['category'])
                        : null,

                'brand_model' =>
                    !empty($validated['brand_model'])
                        ? trim($validated['brand_model'])
                        : null,

                'color' =>
                    !empty($validated['color'])
                        ? trim($validated['color'])
                        : null,

                'location_found' =>
                    trim($validated['location_found']),

                'location_lost' =>
                    null,

                'date_found' =>
                    $this->normalizeReportDate($validated['date_found']),

                'date_lost' =>
                    null,

                'description' =>
                    !empty($validated['description'])
                        ? trim($validated['description'])
                        : null,

                'photo_path' =>
                 $photoPath,

                'status' =>
                    'Found',

                'claimed_by' =>
                    null,

                'claimed_at' =>
                    null,
            ]);
            $this->notifyStudentsOfReport($item);
            $kind = strtolower((string) $item->report_type);
            $this->notifySecurityOfEvent($item, $kind, 'New ' . ucfirst($kind) . ' Item Report', 'Item "' . $item->item_name . '" was reported ' . $kind . ' by another CSU officer.', (int) $item->reported_by);
            return $item;
            });

            $item->load([
                'finder:id,name,username,role',
                'lostBy:id,name,username,role',
                'processor:id,name,username,role',
                'reporter:id,name,username,role',
                'claimant:id,name,username,role',
            ]);

            return response()->json([
                'message' =>
                    'Found item recorded successfully. Credit was assigned to ' .
                    $finder->name .
                    '.',

                'item' => $item,
            ], 201);
        }

        /*
        |--------------------------------------------------------------------------
        | LOST REPORT
        |--------------------------------------------------------------------------
        */

        $lostBy = User::where(
            'username',
            trim($validated['lost_by_identifier'])
        )->first();

        if (!$lostBy) {
            return response()->json([
                'message' =>
                    'No QRPass user was found with that Student/Employee ID.',
            ], 422);
        }

        $item = DB::transaction(function () use ($user, $validated, $lostBy, $photoPath) {
        $item = LostFoundItem::create([
            'reported_by' =>
                $user->id,

            'found_by_user_id' =>
                null,

            'lost_by_user_id' =>
                $lostBy->id,

            'processed_by_user_id' =>
                $user->id,

            'report_type' =>
                'lost',

            'item_name' =>
                trim($validated['item_name']),

            'category' =>
                !empty($validated['category'])
                    ? trim($validated['category'])
                    : null,

            'brand_model' =>
                !empty($validated['brand_model'])
                    ? trim($validated['brand_model'])
                    : null,

            'color' =>
                !empty($validated['color'])
                    ? trim($validated['color'])
                    : null,

            'location_found' =>
                null,

            'location_lost' =>
                trim($validated['location_lost']),

            'date_found' =>
                null,

            'date_lost' =>
                $this->normalizeReportDate($validated['date_lost']),

            'description' =>
                !empty($validated['description'])
                    ? trim($validated['description'])
                    : null,

            'photo_path' =>
             $photoPath,



            'status' =>
                'Lost',

            'claimed_by' =>
                null,

            'claimed_at' =>
                null,
        ]);
        $this->notifyStudentsOfReport($item);
            $kind = strtolower((string) $item->report_type);
            $this->notifySecurityOfEvent($item, $kind, 'New ' . ucfirst($kind) . ' Item Report', 'Item "' . $item->item_name . '" was reported ' . $kind . ' by another CSU officer.', (int) $item->reported_by);
        return $item;
        });

        $item->load([
            'finder:id,name,username,role',
            'lostBy:id,name,username,role',
            'processor:id,name,username,role',
            'reporter:id,name,username,role',
            'claimant:id,name,username,role',
        ]);

        return response()->json([
            'message' =>
                'Lost item report recorded successfully for ' .
                $lostBy->name .
                '.',

            'item' => $item,
        ], 201);
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE LOST OR FOUND REPORT
    |--------------------------------------------------------------------------
    |
    | Security can correct typographical mistakes or incorrect report details.
    | The report type and workflow status are intentionally not changed here.
    |
    */


    // QRPASS_EDIT_PHOTO_V1: photo-only edit, independent of ownership and status.
    public function updatePhoto(Request $request, $id)
    {
        abort_unless($request->user() && $request->user()->role === 'security', 403);
        $request->validate([
            'photo' => ['required_without:remove_photo', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
            'remove_photo' => ['sometimes', 'boolean'],
        ]);
        $remove = $request->boolean('remove_photo');
        abort_if($remove && $request->hasFile('photo'), 422, 'Choose upload or removal, not both.');
        abort_unless($remove || $request->hasFile('photo'), 422, 'Select an image.');
        $newPath = null;
        try {
            $item = DB::transaction(function () use ($request, $id, $remove, &$newPath) {
                $item = LostFoundItem::whereKey($id)->lockForUpdate()->firstOrFail();
                if (!$remove) {
                    $newPath = $request->file('photo')->store('lost-found', 'public');
                    if (!$newPath) throw new \RuntimeException('Unable to store image.');
                }
                $item->photo_path = $newPath;
                $item->saveOrFail();
                return $item;
            });
        } catch (\Throwable $e) {
            // Keep uploaded bytes if commit outcome is uncertain; avoid broken references.
            throw $e;
        }
        // Retain old bytes for recovery. Removal only detaches the photo from this report.
        return response()->json(['message' => 'Item photo updated successfully.', 'item' => $item]);
    }

    public function update(Request $request, $id)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if ($user->role !== 'security') {
            return response()->json([
                'message' =>
                    'Only Security Personnel can edit Lost & Found reports.',
            ], 403);
        }

        $item = LostFoundItem::findOrFail($id);

        $reportType = strtolower(
            (string) ($item->report_type ?? 'found')
        );

        $rules = [
            'item_name' => [
                'required',
                'string',
                'max:255',
            ],

            'category' => [
                'nullable',
                'string',
                'max:255',
            ],

            'brand_model' => [
                'nullable',
                'string',
                'max:255',
            ],

            'color' => [
                'nullable',
                'string',
                'max:100',
            ],

            'description' => [
                'nullable',
                'string',
                'max:2000',
            ],
        ];

        if ($reportType === 'found') {
            $rules['found_by_identifier'] = [
                'required',
                'string',
                'max:255',
            ];

            $rules['location_found'] = [
                'required',
                'string',
                'max:255',
            ];

            $rules['date_found'] = [
                'required',
                'date',
                static function ($attribute, $value, $fail) {
                    try {
                        $reported = \Carbon\CarbonImmutable::parse($value, 'Asia/Manila');
                        if ($reported->greaterThan(\Carbon\CarbonImmutable::now('Asia/Manila'))) {
                            $fail('The date and time must not be in the future.');
                        }
                    } catch (\Throwable $e) {
                        $fail('Please enter a valid date and time.');
                    }
                } /* QRPASS_LOST_FOUND_MANILA_TIME_V1 */,
            ];
        } else {
            $rules['lost_by_identifier'] = [
                'required',
                'string',
                'max:255',
            ];

            $rules['location_lost'] = [
                'required',
                'string',
                'max:255',
            ];

            $rules['date_lost'] = [
                'required',
                'date',
                static function ($attribute, $value, $fail) {
                    try {
                        $reported = \Carbon\CarbonImmutable::parse($value, 'Asia/Manila');
                        if ($reported->greaterThan(\Carbon\CarbonImmutable::now('Asia/Manila'))) {
                            $fail('The date and time must not be in the future.');
                        }
                    } catch (\Throwable $e) {
                        $fail('Please enter a valid date and time.');
                    }
                } /* QRPASS_LOST_FOUND_MANILA_TIME_V1 */,
            ];
        }

        $rules['photo'] = ['sometimes', 'required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'];
        $rules['remove_photo'] = ['sometimes', 'boolean'];
        $validated = $request->validate($rules);
        abort_if($request->boolean('remove_photo') && $request->hasFile('photo'), 422, 'Choose upload or removal, not both.');

        $item->item_name =
            trim($validated['item_name']);

        $item->category =
            !empty($validated['category'])
                ? trim($validated['category'])
                : null;

        $item->brand_model =
            !empty($validated['brand_model'])
                ? trim($validated['brand_model'])
                : null;

        $item->color =
            !empty($validated['color'])
                ? trim($validated['color'])
                : null;

        $item->description =
            !empty($validated['description'])
                ? trim($validated['description'])
                : null;

        if ($reportType === 'found') {
            $finder = User::where(
                'username',
                trim($validated['found_by_identifier'])
            )->first();

            if (!$finder) {
                return response()->json([
                    'message' =>
                        'No QRPass user was found with that Student/Employee ID.',
                ], 422);
            }

            $item->found_by_user_id =
                $finder->id;

            $item->location_found =
                trim($validated['location_found']);

            $item->date_found =
                $this->normalizeReportDate($validated['date_found']);
        } else {
            $lostBy = User::where(
                'username',
                trim($validated['lost_by_identifier'])
            )->first();

            if (!$lostBy) {
                return response()->json([
                    'message' =>
                        'No QRPass user was found with that Student/Employee ID.',
                ], 422);
            }

            $item->lost_by_user_id =
                $lostBy->id;

            $item->location_lost =
                trim($validated['location_lost']);

            $item->date_lost =
                $this->normalizeReportDate($validated['date_lost']);
        }

        $item->processed_by_user_id =
            $user->id;

        // QRPASS_EDIT_PHOTO_V2: save photo reference and report details in one SQL write.
        if ($request->boolean('remove_photo')) {
            $item->photo_path = null;
        } elseif ($request->hasFile('photo')) {
            $newPath = $request->file('photo')->store('lost-found', 'public');
            if (!$newPath) throw new \RuntimeException('Unable to store image.');
            $item->photo_path = $newPath;
        }
        // Retain prior image bytes for recovery; never delete the old file on edit.
        $item->saveOrFail();

        $item->load([
            'finder:id,name,username,role',
            'lostBy:id,name,username,role',
            'processor:id,name,username,role',
            'reporter:id,name,username,role',
            'claimant:id,name,username,role',
        ]);

        return response()->json([
            'message' =>
                'Lost & Found report updated successfully.',
            'item' => $item,
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | STUDENT CLAIM FOUND ITEM
    |--------------------------------------------------------------------------
    */

    public function claimProofImage(Request $request, $id, $position)
    {
        $user = $request->user();
        $item = LostFoundItem::findOrFail($id);
        abort_unless($user && ($user->role === 'security' || ($user->role === 'student' && (int) $item->claimed_by === (int) $user->id)), 403);
        $proof = DB::table('qrpass_claim_proof_images')->where('lost_found_item_id', $item->id)->where('claimant_id', $item->claimed_by)->where('position', $position)->first();
        abort_unless($proof, 404);
        $bytes = base64_decode($proof->image_data, true);
        abort_if($bytes === false, 404);
        return response($bytes, 200, ['Content-Type' => $proof->mime_type, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function claim(Request $request, $id)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if ($user->role !== 'student') {
            return response()->json([
                'message' =>
                    'Only students can submit a claim for a found item.',
            ], 403);
        }

        $details = $request->validate([
            'contact_number' => ['required', 'string', 'regex:/\A09[0-9]{9}\z/'],
            'item_description' => ['required', 'string', 'max:2000'],
            'identifying_features' => ['required', 'string', 'max:2000'],
            'date_lost' => ['required', 'date_format:Y-m-d', 'before_or_equal:' . now('Asia/Manila')->toDateString()],
            'location_lost' => ['required', 'string', 'max:255'],
        ]);
        // QRPASS_CLAIM_PROOF_IMAGES_V1
        $request->validate([
            'proof_images' => ['sometimes', 'array', 'max:3'],
            'proof_images.*' => ['required', 'file', 'image', 'mimes:jpeg,jpg,png', 'max:5120'],
        ]);
        $proofImages = $request->file('proof_images', []);
        return DB::transaction(function () use ($id, $user, $details, $proofImages) {
            $item = LostFoundItem::lockForUpdate()->findOrFail($id);
            $status = strtolower((string) $item->status);
            $legacy = $status === 'pending' && (int) $item->claimed_by === (int) $user->id && empty($item->claim_details);
            abort_unless(strtolower((string) $item->report_type) === 'found' && (($status === 'found' && !$item->claimed_by) || $legacy), 422, 'This item is not available for a new claim.');
            $item->claimed_by = $user->id;
            $item->claimed_at = now();
            DB::table('qrpass_claim_proof_images')->where('lost_found_item_id', $item->id)->delete();
            foreach ($proofImages as $index => $image) {
                $mime = $image->getMimeType();
                abort_unless(in_array($mime, ['image/jpeg', 'image/png'], true), 422, 'Invalid proof image type.');
                $bytes = file_get_contents($image->getRealPath());
                abort_if($bytes === false || strlen($bytes) > 5242880, 422, 'Invalid proof image size.');
                DB::table('qrpass_claim_proof_images')->insert([
                    'lost_found_item_id' => $item->id,
                    'claimant_id' => $user->id,
                    'position' => $index,
                    'mime_type' => $mime,
                    'image_data' => base64_encode($bytes),
                ]);
            }
            $item->claim_details = array_merge($details, ['name' => $user->name, 'username' => $user->username, 'proof_image_count' => count($proofImages)]);
            $item->status = 'Pending';
            $item->save();
            $this->notifySecurityOfEvent($item, 'pending', 'New Claim Request', $user->name . ' submitted a claim for "' . $item->item_name . '". Review the claim details before release.');
            return response()->json(['message' => 'Claim request submitted. Please visit the Security office with your school ID and proof of ownership.', 'item' => $item]);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | SECURITY MARK ITEM AS RECOVERED
    |--------------------------------------------------------------------------
    */

    public function markRecovered(
        Request $request,
        $id
    ) {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if ($user->role !== 'security') {
            return response()->json([
                'message' =>
                    'Only Security Personnel can mark Lost & Found items as recovered.',
            ], 403);
        }

        $item = LostFoundItem::findOrFail($id);

        if (
            strtolower((string) $item->status) ===
            'recovered'
        ) {
            return response()->json([
                'message' =>
                    'This item has already been marked as recovered.',
            ], 422);
        }

        $reportType =
            strtolower((string) $item->report_type);

        /*
        |--------------------------------------------------------------------------
        | FOUND REPORT
        |--------------------------------------------------------------------------
        | A found item must have an approved claimant before release.
        */

        if ($reportType === 'found') {
            $checks = $request->validate([
                'claimant_id' => ['required', 'integer'],
                'id_verified' => ['required', 'accepted'],
                'description_verified' => ['required', 'accepted'],
                'proof_verified' => ['required', 'accepted'],
            ]);
            return DB::transaction(function () use ($id, $user, $checks) {
                $item = LostFoundItem::lockForUpdate()->findOrFail($id);
                abort_unless(strtolower((string) $item->report_type) === 'found' && strtolower((string) $item->status) === 'pending' && (int) $item->claimed_by === (int) $checks['claimant_id'] && !empty($item->claim_details), 422, 'The pending claim has changed or is missing ownership details. Refresh and review it again.');
                // QRPASS_TIME_ENTRY_EXIT_V1: preserve request time; claimed_at means actual release time.
                $releasedAt = now();
                $requestedAt = $item->claimed_at?->toISOString();
                $item->claimed_at = $releasedAt;
                $item->status = 'Claimed';
                $item->processed_by_user_id = $user->id;
                $item->claim_details = array_merge($item->claim_details, ['requested_at' => $item->claim_details['requested_at'] ?? $requestedAt, 'verified_by' => $user->id, 'verified_at' => $releasedAt->toISOString(), 'id_verified' => true, 'description_verified' => true, 'proof_verified' => true]);
                $item->save();
                $this->notifyConcernedStudent($item->claimed_by, $item, 'claimed', 'Item Claim Approved', 'CSU has verified your claim for "' . $item->item_name . '". Item release confirmed.');
                $this->notifySecurityOfEvent($item, 'claimed', 'Item Released', 'Claim verified and item "' . $item->item_name . '" released.');
                \App\Services\AuditLogger::log(action: 'verify_lost_found_claim', description: $user->name . ' verified and released item "' . $item->item_name . '".', eventType: 'update', module: 'Lost & Found', status: 'success', metadata: ['report_id' => $item->id, 'claimant_id' => $item->claimed_by], user: $user);
                return response()->json(['message' => 'CSU verified ownership. Item release confirmed.', 'item' => $item]);
            });
        }

        /*
        |--------------------------------------------------------------------------
        | LOST REPORT
        |--------------------------------------------------------------------------
        | Before marking a lost item recovered, Security must record:
        | - who found / returned it
        | - where it was found / turned over
        | - exact date and time
        */

        $validated = $request->validate([
            'found_by_identifier' => [
                'required',
                'string',
                'max:255',
            ],

            'location_found' => [
                'required',
                'string',
                'max:255',
            ],

            'date_found' => [
                'required',
                'date',
                static function ($attribute, $value, $fail) {
                    try {
                        $reported = \Carbon\CarbonImmutable::parse($value, 'Asia/Manila');
                        if ($reported->greaterThan(\Carbon\CarbonImmutable::now('Asia/Manila'))) {
                            $fail('The date and time must not be in the future.');
                        }
                    } catch (\Throwable $e) {
                        $fail('Please enter a valid date and time.');
                    }
                } /* QRPASS_LOST_FOUND_MANILA_TIME_V1 */,
            ],
        ]);

        $finder = User::where(
            'username',
            trim($validated['found_by_identifier'])
        )->first();

        if (!$finder) {
            return response()->json([
                'message' =>
                    'No QRPass user was found with that Student/Employee ID.',
            ], 422);
        }

        $item->found_by_user_id =
            $finder->id;

        $item->location_found =
            trim($validated['location_found']);

        $item->date_found =
            $this->normalizeReportDate($validated['date_found']);

        DB::transaction(function () use ($item) {
            $item->status = 'Recovered';
            $item->save();
            $this->notifyConcernedStudent($item->lost_by_user_id, $item, 'recovered', 'Item Recovered', 'Your reported lost item "' . $item->item_name . '" has been marked recovered by CSU.');
        });

        $item->load([
            'finder:id,name,username,role',
            'lostBy:id,name,username,role',
            'processor:id,name,username,role',
            'reporter:id,name,username,role',
            'claimant:id,name,username,role',
        ]);
    
                return response()->json([
            'message' =>
                'Lost item recovered successfully. Turnover credit was assigned to ' .
                $finder->name .
                '.',

            'item' => $item,
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | SECURITY DELETE LOST & FOUND REPORT
    |--------------------------------------------------------------------------
    */

    public function destroy(
        Request $request,
        $id
    ) {
        $user = $request->user();

        /*
        |--------------------------------------------------------------------------
        | AUTHENTICATION CHECK
        |--------------------------------------------------------------------------
        */

        if (!$user) {
            return response()->json([
                'message' =>
                    'Unauthenticated.',
            ], 401);
        }

        /*
        |--------------------------------------------------------------------------
        | SECURITY ONLY
        |--------------------------------------------------------------------------
        */

        if ($user->role !== 'security') {
            return response()->json([
                'message' =>
                    'Only Security Personnel can delete Lost & Found reports.',
            ], 403);
        }

        /*
        |--------------------------------------------------------------------------
        | FIND LOST & FOUND REPORT
        |--------------------------------------------------------------------------
        */

        $item =
            LostFoundItem::findOrFail($id);

        /*
        |--------------------------------------------------------------------------
        | DELETE ATTACHED PHOTO
        |--------------------------------------------------------------------------
        |
        | If a report has an uploaded photo, delete the actual image file
        | from storage/app/public/lost-found before deleting the report.
        |
        */

        if ($item->photo_path) {
            Storage::disk('public')->delete(
                $item->photo_path
            );
        }

        /*
        |--------------------------------------------------------------------------
        | DELETE DATABASE RECORD
        |--------------------------------------------------------------------------
        */

        $item->delete();

        return response()->json([
            'message' =>
                'Lost & Found report deleted successfully.',
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | DISPLAY LOST & FOUND PHOTO
    |--------------------------------------------------------------------------
    */

    public function photo($id)
    {
        $item =
            LostFoundItem::findOrFail($id);

        if (!$item->photo_path) {
            abort(404);
        }

        $path = storage_path(
            'app/public/' .
            $item->photo_path
        );

        if (!is_file($path)) {
            abort(404);
        }

        return response()->file($path, [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }
    private function normalizeReportDate(string $value): string
    {
        return \Carbon\CarbonImmutable::parse($value, 'Asia/Manila')
            ->setTimezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i:s');
    }

    private function notifySecurityOfEvent(LostFoundItem $item, string $status, string $title, string $message, ?int $exclude = null): void
    {
        User::where('role', 'security')->where('status', 'approved')->orderBy('id')->pluck('id')
            ->each(function ($id) use ($item, $status, $title, $message, $exclude) {
                if ($exclude !== null && (int) $id === $exclude) return;
                DB::transaction(function () use ($id, $item, $status, $title, $message) {
                    User::whereKey($id)->lockForUpdate()->firstOrFail();
                    Notification::firstOrCreate(['user_id' => $id, 'type' => 'security_lost_found_' . $item->id . '_' . $status], [
                        'title' => $title, 'message' => $message, 'is_read' => false, 'read_at' => null,
                    ]);
                });
            });
    }

    // QRPASS_STUDENT_LOST_FOUND_NOTIFICATIONS_V1
    private function notifyStudentsOfReport(LostFoundItem $item): void
    {
        $lost = strtolower((string) $item->report_type) === 'lost';
        $kind = $lost ? 'lost' : 'found';
        $location = $lost ? $item->location_lost : $item->location_found;
        $title = $lost ? 'New Lost Item Reported' : 'New Found Item Reported';
        $message = 'Item "' . $item->item_name . '" has been reported ' . $kind
            . ($location ? ' at ' . $location : '') . '. View Lost & Found for details.';
        User::where('role', 'student')->where('status', 'approved')
            ->select('id')->chunkById(500, function ($students) use ($item, $kind, $title, $message) {
                $now = now();
                $rows = [];
                foreach ($students as $student) {
                    $rows[] = [
                        'user_id' => $student->id,
                        'type' => 'student_lost_found_' . $item->id . '_' . $kind,
                        'title' => $title,
                        'message' => $message,
                        'is_read' => false,
                        'read_at' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                if ($rows) Notification::insert($rows);
            });
    }

    private function notifyConcernedStudent($userId, LostFoundItem $item, string $event, string $title, string $message): void
    {
        if (!$userId || !User::whereKey($userId)->where('role', 'student')->where('status', 'approved')->exists()) return;
        Notification::firstOrCreate([
            'user_id' => $userId,
            'type' => 'student_lost_found_' . $item->id . '_' . $event,
        ], [
            'title' => $title,
            'message' => $message,
            'is_read' => false,
            'read_at' => null,
        ]);
    }

}
// QRPASS_CLAIM_INSTALL_COMPLETE_V1
