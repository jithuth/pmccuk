<?php namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventBooking;
use App\Models\Member;
use App\Models\FareRubric;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Mail;

class BookingController extends Controller
{
    public function showForm($id)
    {
        $event = Event::with(['rubric.items.category', 'prices.category'])->findOrFail($id);
        
        // If the event uses a Rubric, use those items, otherwise use specific prices
        $pricing = [];
        if ($event->rubric) {
            foreach ($event->rubric->items as $item) {
                $pricing[] = [
                    'category_id' => $item->category_id,
                    'name' => $item->category->name ?? 'Category',
                    'member_price' => $item->member_price,
                    'guest_price' => $item->guest_price,
                ];
            }
        } elseif ($event->prices->count() > 0) {
            foreach ($event->prices as $price) {
                $pricing[] = [
                    'category_id' => $price->category_id,
                    'name' => $price->category->name ?? 'Category',
                    'member_price' => $price->member_price,
                    'guest_price' => $price->guest_price,
                ];
            }
        }

        // Ensure Student category is always included in $pricing
        $hasStudentInPricing = false;
        foreach ($pricing as $p) {
            if (str_contains(strtolower($p['name']), 'student')) {
                $hasStudentInPricing = true;
                break;
            }
        }

        if (!$hasStudentInPricing) {
            $studentCat = \App\Models\FareCategory::firstOrCreate(['name' => 'Student Pass']);
            $defaultPrice = 15.00;
            foreach ($pricing as $p) {
                if (str_contains(strtolower($p['name']), 'child') || str_contains(strtolower($p['name']), 'kid')) {
                    $defaultPrice = floatval($p['member_price']);
                    break;
                }
            }
            $pricing[] = [
                'category_id' => $studentCat->id,
                'name' => 'Student Pass',
                'member_price' => $defaultPrice,
                'guest_price' => $defaultPrice,
            ];
        }

        return view('events.booking_form', compact('event', 'pricing'));
    }

    public function verifyMember(Request $request)
    {
        $id = strtoupper(trim($request->membership_id));
        if ($id && !str_starts_with($id, 'PMCC-')) {
            $id = 'PMCC-' . $id;
        }

        $member = Member::where('membership_id_assigned', $id)->first();

        if (!$member) {
            return response()->json(['success' => false, 'message' => 'Membership ID not found']);
        }

        if (!in_array($member->status, ['approved', 'active'])) {
            return response()->json(['success' => false, 'message' => "Membership is {$member->status}. Only Active accounts can book at member rates."]);
        }

        // Mask email for privacy
        $email = $member->email;
        $masked_email = '***';
        if ($email) {
            $parts = explode('@', $email);
            $name = $parts[0];
            $domain = $parts[1];
            $masked_name = substr($name, 0, 1) . '***' . substr($name, -1);
            $masked_email = $masked_name . '@' . $domain;
        }

        Session::put('verifying_member_id', $member->id);

        return response()->json([
            'success' => true,
            'masked_email' => $masked_email
        ]);
    }

    public function sendOTP(Request $request)
    {
        $phone = null;
        // For members, we use their registered email
        if ($request->has('membership_id') && !empty($request->membership_id)) {
            $id = strtoupper(trim($request->membership_id));
            if (!str_starts_with($id, 'PMCC-')) {
                $id = 'PMCC-' . $id;
            }
            $member = Member::where('membership_id_assigned', $id)->first();
            if (!$member) return response()->json(['success' => false, 'message' => 'Member not found']);
            $email = $member->email;
            $phone = $member->mobile_number;
        } else {
            // For guests
            $request->validate(['email' => 'required|email']);
            $email = $request->email;
            $phone = $request->input('phone');
        }
        
        // Rate-limited cryptographic OTP generation (60s cooldown)
        $lastSent = (int) Session::get('booking_otp_time', 0);
        if ($lastSent > 0 && (time() - $lastSent) < 60) {
            $wait = 60 - (time() - $lastSent);
            return response()->json([
                'success' => false,
                'message' => "Please wait {$wait} seconds before requesting another verification code."
            ], 429);
        }

        $otp = (string) random_int(100000, 999999);
        Session::put('booking_otp_hash', \Illuminate\Support\Facades\Hash::make($otp));
        Session::put('booking_otp_email', $email);
        Session::put('booking_otp_time', time());
        Session::put('booking_otp_attempts', 0);
        Session::forget('booking_otp_verified');

        try {
            Mail::raw("Your PMCC Event Booking verification code is: $otp", function ($message) use ($email) {
                $message->to($email)
                    ->subject('Event Booking OTP Verification');
            });
            \Illuminate\Support\Facades\Log::info("OTP sent successfully to: " . $email);

            if (!empty($phone)) {
                try {
                    \App\Services\OpenWaService::sendOtp($phone, $otp, 'PMCC Event Booking Verification');
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::error("Booking WhatsApp OTP Failure: " . $e->getMessage());
                }
            }
            
            // Mask Email for UI privacy
            $parts = explode("@", $email);
            $user_part = $parts[0];
            $domain = $parts[1];
            $masked_user = (strlen($user_part) <= 3) ? $user_part . "***" : substr($user_part, 0, 2) . "***" . substr($user_part, -1);
            $masked_email = $masked_user . "@" . $domain;

            return response()->json(['success' => true, 'message' => 'Verification code sent to ' . $masked_email]);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error("Mail Failure: " . $e->getMessage());
            return response()->json([
                'success' => false, 
                'message' => 'Mail delivery failed. Please check your SMTP settings.',
                'debug' => $e->getMessage()
            ]);
        }
    }

    public function verifyOTP(Request $request)
    {
        $otp = trim((string) $request->otp);
        $storedHash = Session::get('booking_otp_hash');
        $storedTime = (int) Session::get('booking_otp_time', 0);
        $attempts = (int) Session::get('booking_otp_attempts', 0);

        if (!$storedHash || (time() - $storedTime) > 300) {
            return response()->json(['success' => false, 'message' => 'OTP expired or not found. Please request a new code.'], 422);
        }

        if ($attempts >= 5) {
            Session::forget(['booking_otp_hash', 'booking_otp_time', 'booking_otp_email']);
            return response()->json(['success' => false, 'message' => 'Too many failed attempts. Please request a new verification code.'], 429);
        }

        if (\Illuminate\Support\Facades\Hash::check($otp, $storedHash)) {
            Session::put('booking_otp_verified', true);
            Session::forget(['booking_otp_attempts']);
            $member_id = Session::get('verifying_member_id');
            if ($member_id) {
                $member = Member::find($member_id);
                if ($member) {
                    return response()->json([
                        'success' => true,
                        'name' => $member->full_name,
                        'email' => $member->email,
                        'phone' => $member->mobile_number
                    ]);
                }
            }
            return response()->json(['success' => true, 'message' => 'OTP Verified Successfully']);
        }

        Session::put('booking_otp_attempts', $attempts + 1);
        return response()->json(['success' => false, 'message' => 'Invalid OTP code'], 422);
    }

    public function process(Request $request)
    {
        $request->validate([
            'event_id' => 'required|exists:events,id',
            'full_name' => 'required|string',
            'email' => 'required|email',
            'counts' => 'required|array',
            'otp' => 'required',
            'student_doc' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:5120'
        ]);

        // Check if any student ticket count > 0
        $hasStudentTicket = false;
        foreach ($request->counts as $cat_id => $count) {
            if (intval($count) > 0) {
                $cat_name = strtolower(\App\Models\FareCategory::find($cat_id)?->name ?? '');
                if (str_contains($cat_name, 'student')) {
                    $hasStudentTicket = true;
                    break;
                }
            }
        }

        if ($hasStudentTicket && !$request->hasFile('student_doc')) {
            return back()->with('error', 'Please upload your Student ID Card or proof of student status.')->withInput();
        }

        // OTP Validation (hashed, 5-min expiry, attempt-limited)
        $storedHash = Session::get('booking_otp_hash');
        $storedEmail = Session::get('booking_otp_email');
        $storedTime = (int) Session::get('booking_otp_time', 0);
        $attempts = (int) Session::get('booking_otp_attempts', 0);

        if (!$storedHash || (time() - $storedTime) > 300 || $attempts >= 5) {
            return back()->with('error', 'Verification code expired or locked. Please request a new OTP.')->withInput();
        }

        $otpMatch = \Illuminate\Support\Facades\Hash::check(trim((string) $request->otp), $storedHash);
        if (!$otpMatch || strcasecmp((string) $request->email, (string) $storedEmail) !== 0) {
            Session::put('booking_otp_attempts', $attempts + 1);
            return back()->with('error', 'Invalid or expired OTP code.')->withInput();
        }

        // Clear OTP after single use
        Session::forget(['booking_otp_hash', 'booking_otp_email', 'booking_otp_time', 'booking_otp_attempts', 'booking_otp_verified']);

        // Handle Student Document Upload (Private Storage - SEC-011)
        $studentDocPath = null;
        if ($request->hasFile('student_doc')) {
            $studentDocPath = $request->file('student_doc')->store('event_student_docs', 'local');
        }

        $event = Event::with(['rubric.items', 'prices'])->findOrFail($request->event_id);

        // Verify member status strictly on the server for member pricing
        $isVerifiedMember = false;
        if ($request->is_member == '1' && !empty($request->membership_no)) {
            $memNo = strtoupper(trim((string) $request->membership_no));
            if (!str_starts_with($memNo, 'PMCC-')) {
                $memNo = 'PMCC-' . $memNo;
            }
            $verifiedMember = Member::where('membership_id_assigned', $memNo)
                ->whereIn('status', ['active', 'approved'])
                ->first();
            if ($verifiedMember && (int) Session::get('verifying_member_id') === (int) $verifiedMember->id) {
                $isVerifiedMember = true;
            }
        }

        // Build authoritative server-side price map (SEC-006: never trust client-submitted prices)
        $serverPriceMap = [];
        if ($event->rubric && $event->rubric->items->count() > 0) {
            foreach ($event->rubric->items as $rItem) {
                $serverPriceMap[(int) $rItem->category_id] = $isVerifiedMember
                    ? floatval($rItem->member_price)
                    : floatval($rItem->guest_price);
            }
        } elseif ($event->prices->count() > 0) {
            foreach ($event->prices as $ePrice) {
                $serverPriceMap[(int) $ePrice->category_id] = $isVerifiedMember
                    ? floatval($ePrice->member_price)
                    : floatval($ePrice->guest_price);
            }
        }

        $total_amount = 0;
        $breakdown = [];
        $adults = 0;
        $children = 0;
        $infants = 0;
        $students = 0;

        foreach ($request->counts as $cat_id => $count) {
            $count = intval($count);
            if ($count > 0) {
                if (!array_key_exists((int) $cat_id, $serverPriceMap)) {
                    return back()->with('error', 'Invalid ticket category selected for this event.')->withInput();
                }
                $cat_title = \App\Models\FareCategory::find($cat_id)?->name ?? 'Item';
                $price = $serverPriceMap[(int) $cat_id];

                $total_amount += ($count * $price);
                
                $breakdown[] = [
                    'category' => $cat_title,
                    'count' => $count,
                    'price' => $price,
                    'subtotal' => $count * $price
                ];

                // Legacy counting logic
                $name_l = strtolower($cat_title);
                if (strpos($name_l, 'student') !== false) {
                    $students += $count;
                } elseif (strpos($name_l, 'adult') !== false) {
                    $adults += $count;
                }
                if (strpos($name_l, 'child') !== false || strpos($name_l, 'kid') !== false) $children += $count;
                if (strpos($name_l, 'infant') !== false) $infants += $count;
            }
        }

        if ($students == 0 && !empty($studentDocPath)) {
            $students = 1;
        }

        if ($total_amount <= 0) {
            return back()->with('error', 'Please select at least one ticket.')->withInput();
        }

        $booking = EventBooking::create([
            'event_id' => $event->id,
            'membership_no' => $request->is_member == '1' ? (str_starts_with($request->membership_no, 'PMCC-') ? $request->membership_no : 'PMCC-' . $request->membership_no) : 'NON-MEMBER',
            'full_name' => $request->full_name,
            'email' => $request->email,
            'phone' => $request->phone,
            'adult_count' => $adults,
            'child_count' => $children,
            'infant_count' => $infants,
            'student_count' => $students,
            'attendee_breakdown' => $breakdown,
            'total_amount' => $total_amount,
            'student_doc_path' => $studentDocPath,
            'booking_status' => 'pending',
        ]);

        // Send Telegram Notification
        try {
            $docText = $studentDocPath ? "\n🎓 <b>Student Proof:</b> Uploaded (Attached)" : "";
            \App\Services\TelegramService::sendMessage(
                "🎟️ <b>New Event Ticket Booking</b>\n\n" .
                "📅 <b>Event:</b> " . htmlspecialchars($event->title) . "\n" .
                "👤 <b>Booked By:</b> " . htmlspecialchars($request->full_name) . "\n" .
                "📧 <b>Email:</b> " . htmlspecialchars($request->email) . "\n" .
                "📱 <b>Phone:</b> " . htmlspecialchars($request->phone) . "\n" .
                "🎫 <b>Tickets:</b> " . ($adults + $children + $infants) . " (" . $adults . " Adult, " . $children . " Child, " . $infants . " Infant)\n" .
                "💰 <b>Total Paid:</b> £" . number_format($total_amount, 2) . $docText,
                [
                    [
                        ['text' => '✅ Approve Booking', 'callback_data' => "approve_book:{$booking->id}"],
                        ['text' => '❌ Decline', 'callback_data' => "decline_book:{$booking->id}"]
                    ]
                ]
            );
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error("Telegram failed for event booking: " . $e->getMessage());
        }

        return view('events.booking_confirmation', [
            'booking' => $booking,
            'event' => $event,
            'reference' => "BOOK-" . ($booking->membership_no != 'NON-MEMBER' ? $booking->membership_no : "NM") . "-" . $booking->id
        ]);
    }
    
    public function verifyTicket($reference)
    {
        // Extract ID from reference (format: BOOK-PREFIX-ID)
        $parts = explode('-', $reference);
        $id = end($parts);

        $booking = EventBooking::where('id', $id)->with(['event', 'checker'])->first();
        
        if (!$booking || $booking->reference_no !== $reference) {
            abort(404, 'Invalid Ticket Reference.');
        }

        $isValidState = in_array($booking->booking_status, ['approved']);
        $alreadyScanned = !is_null($booking->check_in_at);

        // If it's a valid ticket and hasn't been scanned yet, mark it as checked in right now
        if ($isValidState && !$alreadyScanned) {
            $booking->check_in_at = now();
            $booking->check_in_status = 'checked_in';
            $booking->check_in_by = auth('admin')->id() ?? null;
            $booking->save();
            
            // Reload the relationship for the view
            $booking->load('checker');
        }

        return view('events.verify_ticket', compact('booking', 'alreadyScanned'));
    }
}
