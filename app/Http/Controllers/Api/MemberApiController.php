<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventBooking;
use App\Models\Member;
use App\Models\PaymentHistory;
use App\Models\SponsorOffer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Str;

class MemberApiController extends Controller
{
    /**
     * API Health Check Endpoint
     */
    public function health(Request $request)
    {
        $dbStatus = 'up';
        try {
            \Illuminate\Support\Facades\DB::select('SELECT 1');
        } catch (\Exception $e) {
            $dbStatus = 'down';
        }

        $storageStatus = 'up';
        try {
            if (!is_writable(storage_path('framework/cache'))) {
                $storageStatus = 'degraded';
            }
        } catch (\Exception $e) {
            $storageStatus = 'down';
        }

        $cacheStatus = 'up';
        try {
            \Illuminate\Support\Facades\Cache::put('health_check', 'ok', 10);
            if (\Illuminate\Support\Facades\Cache::get('health_check') !== 'ok') {
                $cacheStatus = 'degraded';
            }
        } catch (\Exception $e) {
            $cacheStatus = 'down';
        }

        $isHealthy = ($dbStatus === 'up') && ($storageStatus === 'up');

        // SEC-018: Minimize public health-check output (no PHP/Laravel versions, DB driver, or raw errors)
        return response()->json([
            'status' => $isHealthy ? 'healthy' : 'unhealthy',
            'timestamp' => now()->toIso8601String(),
            'checks' => [
                'database' => $dbStatus,
                'storage' => $storageStatus,
                'cache' => $cacheStatus,
            ],
        ], $isHealthy ? 200 : 503);
    }

    /**
     * Authenticate Member via Member ID / Email / Phone and Password / DOB
     */
    public function login(Request $request)
    {
        $request->validate([
            'login' => 'required|string',
            'password' => 'required|string',
        ]);

        $login = trim($request->login);
        
        // Find member by membership_no, email, or mobile_number
        $member = Member::where('membership_id_assigned', $login)
            ->orWhere('email', $login)
            ->orWhere('mobile_number', $login)
            ->orWhere('guid', $login)
            ->first();

        if (!$member) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid credentials.'
            ], 401);
        }

        // Verify password strictly against bcrypt password hash (DOB fallback removed)
        $passwordValid = !empty($member->password) && Hash::check($request->password, $member->password);

        if (!$passwordValid) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid credentials.'
            ], 401);
        }

        // SEC-004: Enforce member TOTP MFA if enabled on the account
        if (!empty($member->two_factor_enabled)) {
            $totpCode = trim((string) $request->input('totp_code', ''));
            if ($totpCode === '') {
                return response()->json([
                    'success' => false,
                    'mfa_required' => true,
                    'message' => 'Two-factor authentication code is required.'
                ], 403);
            }
            $mfaService = app(\App\Services\Auth\MfaService::class);
            if (!$mfaService->verifyTotp($member, 'member', $totpCode, $request)) {
                return response()->json([
                    'success' => false,
                    'mfa_required' => true,
                    'message' => 'Invalid two-factor authentication code.'
                ], 401);
            }
        }

        // Issue revocable Sanctum Personal Access Token (fallback to signed HMAC if tokens table absent)
        $expiresAt = now()->addDays(7);
        if (\Illuminate\Support\Facades\Schema::hasTable('personal_access_tokens')) {
            $token = $member->createToken('mobile-api', ['member:access'], $expiresAt)->plainTextToken;
        } else {
            $timestamp = time();
            $signature = hash_hmac('sha256', "{$member->id}:{$member->guid}:{$timestamp}", config('app.key'));
            $token = base64_encode("{$member->id}:{$member->guid}:{$timestamp}:{$signature}");
        }

        return response()->json([
            'success' => true,
            'message' => 'Login successful.',
            'data' => [
                'token' => $token,
                'token_type' => 'Bearer',
                'expires_at' => $expiresAt->toIso8601String(),
                'member' => [
                    'id' => $member->id,
                    'guid' => $member->guid,
                    'membership_no' => $member->membership_id_assigned ?: 'PENDING',
                    'full_name' => $member->full_name,
                    'email' => $member->email,
                    'mobile_number' => $member->mobile_number,
                    'status' => $member->getMembershipStatusLabel(),
                    'is_active' => $member->isActive(),
                    'expiry_date' => $member->expiry_date,
                    'membership_type' => $member->membership_type,
                    'photo_url' => $member->photo_url,
                ]
            ]
        ]);
    }

    /**
     * Get Authenticated Member Profile & Dependents
     */
    public function profile(Request $request)
    {
        $member = $this->getAuthMember($request);
        if (!$member) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $member->id,
                'guid' => $member->guid,
                'membership_no' => $member->membership_id_assigned ?: 'PENDING',
                'full_name' => $member->full_name,
                'title' => $member->title,
                'email' => $member->email,
                'mobile_number' => $member->mobile_number,
                'dob' => $member->dob,
                'house_details' => $member->house_details,
                'post_code' => $member->post_code,
                'residing_area' => $member->residing_area,
                'marital_status' => $member->marital_status,
                'spouse_name' => $member->spouse_name,
                'spouse_mobile' => $member->spouse_mobile,
                'emergency_name' => $member->emergency_name,
                'emergency_mobile' => $member->emergency_mobile,
                'membership_type' => $member->membership_type,
                'status' => $member->getMembershipStatusLabel(),
                'is_active' => $member->isActive(),
                'expiry_date' => $member->expiry_date,
                'photo_url' => $member->photo_url,
                'family_photo_url' => $member->family_photo_url,
                'children' => $member->children->map(fn($c) => [
                    'id' => $c->id,
                    'name' => $c->child_name,
                    'gender' => $c->child_gender,
                    'dob' => $c->child_dob
                ]),
            ]
        ]);
    }

    /**
     * Get Digital Member Identity Card Payload & Signed QR Code
     */
    public function digitalCard(Request $request)
    {
        $member = $this->getAuthMember($request);
        if (!$member) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $timestamp = time();
        $membershipNo = $member->membership_id_assigned ?: 'PENDING';
        $signature = hash_hmac('sha256', $member->id . ':' . $membershipNo . ':' . $timestamp, config('app.key'));

        $qrPayload = [
            'type' => 'PMCC_MEMBER_ID',
            'member_id' => $member->id,
            'membership_no' => $membershipNo,
            'guid' => $member->guid,
            'status' => $member->getMembershipStatusLabel(),
            'ts' => $timestamp,
            'sig' => substr($signature, 0, 16)
        ];

        return response()->json([
            'success' => true,
            'data' => [
                'card_title' => 'PMCC-UK MEMBER IDENTITY CARD',
                'membership_no' => $membershipNo,
                'full_name' => $member->full_name,
                'membership_type' => strtoupper($member->membership_type ?: 'Standard'),
                'status' => $member->getMembershipStatusLabel(),
                'is_active' => $member->isActive(),
                'expiry_date' => $member->expiry_date ? date('d M Y', strtotime($member->expiry_date)) : 'N/A',
                'photo_url' => $member->photo_url,
                'qr_code_raw' => json_encode($qrPayload),
                'verification_url' => url('/verify-membership?no=' . urlencode($membershipNo)),
                'organization' => 'Plymouth Malayalee Community Club (PMCC-UK)',
            ]
        ]);
    }

    /**
     * Get Member Event Tickets Wallet
     */
    public function tickets(Request $request)
    {
        $member = $this->getAuthMember($request);
        if (!$member) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $bookings = EventBooking::with('event')
            ->where(function($q) use ($member) {
                if ($member->membership_id_assigned) {
                    $q->where('membership_no', $member->membership_id_assigned);
                }
                if ($member->email) {
                    $q->orWhere('email', $member->email);
                }
            })
            ->orderBy('id', 'desc')
            ->get();

        $ticketList = $bookings->map(function($b) {
            return [
                'id' => $b->id,
                'reference_no' => $b->reference_no,
                'event_title' => $b->event->title ?? 'Event Pass',
                'event_date' => $b->event->event_date ?? null,
                'location' => $b->event->location ?? 'Plymouth, UK',
                'booking_status' => ucfirst($b->booking_status),
                'headcount' => [
                    'adults' => $b->adult_count,
                    'children' => $b->child_count,
                    'students' => $b->student_count,
                    'infants' => $b->infant_count,
                    'total' => ($b->adult_count + $b->child_count + $b->student_count + $b->infant_count)
                ],
                'total_amount' => number_format($b->total_amount, 2),
                'check_in_status' => $b->check_in_at ? 'Attended' : 'Not Checked In',
                'check_in_at' => $b->check_in_at ? $b->check_in_at->format('d M Y, h:i A') : null,
                'qr_code_data' => $b->qr_code_data ?: $b->reference_no,
            ];
        });

        return response()->json([
            'success' => true,
            'count' => $ticketList->count(),
            'data' => $ticketList
        ]);
    }

    /**
     * Get Member Transaction History
     */
    public function transactions(Request $request)
    {
        $member = $this->getAuthMember($request);
        if (!$member) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $payments = PaymentHistory::where('member_id', $member->id)
            ->orderBy('created_at', 'desc')
            ->get();

        // SEC-006: Guard against null or empty identifier fields
        $eventPurchases = collect();
        if (!empty($member->email) || !empty($member->membership_id_assigned)) {
            $eventPurchases = EventBooking::where(function ($q) use ($member) {
                if (!empty($member->email)) {
                    $q->where('email', $member->email);
                }
                if (!empty($member->membership_id_assigned)) {
                    if (!empty($member->email)) {
                        $q->orWhere('membership_no', $member->membership_id_assigned);
                    } else {
                        $q->where('membership_no', $member->membership_id_assigned);
                    }
                }
            })->orderBy('id', 'desc')->get();
        }

        $transactions = [];

        foreach ($payments as $p) {
            $transactions[] = [
                'type' => 'Membership Payment',
                'description' => 'Membership Fee (' . ucfirst($p->payment_type) . ')',
                'amount' => '£' . number_format($p->amount, 2),
                'status' => 'Completed',
                'reference' => $p->transaction_ref ?: ('MEM-' . $p->id),
                'date' => $p->created_at ? $p->created_at->format('d M Y, h:i A') : null,
            ];
        }

        foreach ($eventPurchases as $ep) {
            $transactions[] = [
                'type' => 'Event Booking',
                'description' => 'Ticket: ' . ($ep->event->title ?? 'PMCC Event'),
                'amount' => '£' . number_format($ep->total_amount, 2),
                'status' => ucfirst($ep->booking_status),
                'reference' => $ep->reference_no,
                'date' => $ep->created_at ? \Carbon\Carbon::parse($ep->created_at)->format('d M Y, h:i A') : null,
            ];
        }

        return response()->json([
            'success' => true,
            'count' => count($transactions),
            'data' => $transactions
        ]);
    }

    /**
     * Get Active Sponsor Offers & Discounts
     */
    public function offers(Request $request)
    {
        $offers = SponsorOffer::where('status', 'active')->orderBy('id', 'desc')->get();
        return response()->json([
            'success' => true,
            'data' => $offers
        ]);
    }

    /**
     * Get Upcoming Public Events
     */
    public function events(Request $request)
    {
        $events = Event::orderBy('event_date', 'desc')->get();
        return response()->json([
            'success' => true,
            'data' => $events
        ]);
    }

    /**
     * Revoke current Mobile API access token (SEC-004)
     */
    public function logout(Request $request)
    {
        $header = $request->header('Authorization');
        if ($header && str_starts_with($header, 'Bearer ')) {
            $token = trim(substr($header, 7));
            if ($token !== '') {
                if (str_contains($token, '|') && \Illuminate\Support\Facades\Schema::hasTable('personal_access_tokens')) {
                    $pat = \Laravel\Sanctum\PersonalAccessToken::findToken($token);
                    if ($pat && $pat->tokenable_type === Member::class) {
                        $pat->delete();
                    }
                } else {
                    \Illuminate\Support\Facades\Cache::put('revoked_api_token:' . hash('sha256', $token), true, 7 * 86400);
                }
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Logged out and token revoked.',
        ]);
    }

    /**
     * Helper to authenticate member strictly from Authorization Bearer header
     */
    private function getAuthMember(Request $request): ?Member
    {
        $header = $request->header('Authorization');
        if (!$header || !str_starts_with($header, 'Bearer ')) {
            return null;
        }

        $token = trim(substr($header, 7));
        if ($token === '' || \Illuminate\Support\Facades\Cache::has('revoked_api_token:' . hash('sha256', $token))) {
            return null;
        }

        // 1. Sanctum Personal Access Token (primary revocable token mechanism)
        if (str_contains($token, '|') && \Illuminate\Support\Facades\Schema::hasTable('personal_access_tokens')) {
            $pat = \Laravel\Sanctum\PersonalAccessToken::findToken($token);
            if ($pat && $pat->tokenable_type === Member::class) {
                if ($pat->expires_at && $pat->expires_at->isPast()) {
                    return null;
                }
                $pat->forceFill(['last_used_at' => now()])->save();
                return $pat->tokenable;
            }
            return null;
        }

        // 2. Cryptographic HMAC-SHA256 Signed Token (strictly signed, 7-day expiry, zero unsigned fallback)
        $decoded = base64_decode($token, true);
        if (!$decoded || !str_contains($decoded, ':')) {
            return null;
        }

        $parts = explode(':', $decoded);
        $memberId = $parts[0] ?? null;
        $guid = $parts[1] ?? null;
        $timestamp = $parts[2] ?? null;
        $signature = $parts[3] ?? null;

        if (!$memberId || !$guid || !$signature || !$timestamp) {
            return null;
        }

        // SEC-001: Strict Cryptographic HMAC-SHA256 Verification (no unsigned fallback)
        $expectedSignature = hash_hmac('sha256', "{$memberId}:{$guid}:{$timestamp}", config('app.key'));
        if (!hash_equals($expectedSignature, $signature)) {
            return null;
        }

        // SEC-004: Enforce 7-day token lifetime
        if (abs(time() - (int) $timestamp) > (7 * 86400)) {
            return null;
        }

        return Member::where('id', $memberId)->where('guid', $guid)->first();
    }
}
