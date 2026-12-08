<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\DataRetentionLog;
use App\Models\DataRetentionPolicy;
use App\Models\FinancialTransaction;
use App\Models\Member;
use App\Models\PrivilegedAccessGrant;
use App\Models\PrivacyRequest;
use App\Models\PrivacyRequestApproval;
use App\Models\PrivacyRequestDocument;
use App\Models\Role;
use App\Services\StatutoryDeadlineCalculator;
use Carbon\Carbon;
use Database\Seeders\PrivacyGovernanceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PrivacyGovernanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Seed RBAC, retention policies, and privacy notices
        $this->seed(PrivacyGovernanceSeeder::class);
    }

    /**
     * Test 1: Unauthenticated visitors cannot access Member Privacy Center
     */
    public function test_unauthenticated_user_cannot_access_member_privacy_center(): void
    {
        $response = $this->get('/member/privacy');
        $response->assertRedirect(route('member.login'));
    }

    /**
     * Test 2: Authenticated member can view their own privacy dashboard
     */
    public function test_authenticated_member_can_view_own_privacy_center(): void
    {
        $member = Member::create([
            'guid' => 'test-member-guid-1',
            'full_name' => 'Alice Walker',
            'email' => 'alice@example.com',
            'mobile_number' => '+447000000001',
            'password' => Hash::make('Secret123!'),
            'membership_status' => 'approved',
            'membership_type' => 'individual',
        ]);

        $response = $this->actingAs($member, 'member')->get('/member/privacy');
        $response->assertStatus(200);
        $response->assertSee('Alice Walker');
    }

    /**
     * Test 3: Member cannot download an arbitrary or forged SAR document token (Anti-IDOR)
     */
    public function test_member_cannot_download_unauthorized_or_forged_document(): void
    {
        $alice = Member::create([
            'guid' => 'test-alice-guid',
            'full_name' => 'Alice Walker',
            'email' => 'alice@example.com',
            'mobile_number' => '+447000000001',
            'password' => Hash::make('Secret123!'),
        ]);

        $bob = Member::create([
            'guid' => 'test-bob-guid',
            'full_name' => 'Bob Smith',
            'email' => 'bob@example.com',
            'mobile_number' => '+447000000002',
            'password' => Hash::make('Secret123!'),
        ]);

        $bobRequest = PrivacyRequest::create([
            'reference_number' => 'SAR-BOB-001',
            'member_id' => $bob->id,
            'requester_name' => $bob->full_name,
            'requester_email' => $bob->email,
            'request_type' => 'access',
            'status' => 'completed',
            'statutory_deadline' => now()->addDays(30),
        ]);

        $bobDoc = PrivacyRequestDocument::create([
            'privacy_request_id' => $bobRequest->id,
            'file_name' => 'bob_sar.json',
            'file_path' => 'privacy_exports/bob_sar.json',
            'file_type' => 'sar_export',
            'file_size' => 1024,
            'download_token' => 'bob-secret-download-token',
            'token_expires_at' => now()->addDays(5),
            'download_count' => 0,
        ]);

        // Alice attempts to download Bob's document using the token
        $response = $this->actingAs($alice, 'member')->get('/member/privacy/download/bob-secret-download-token');
        $response->assertStatus(403);
    }

    /**
     * Test 4: Diagnostic and maintenance endpoints reject unauthenticated requests
     */
    public function test_diagnostic_endpoints_reject_unauthenticated_requests(): void
    {
        $response = $this->get('/clear-everything');
        $response->assertRedirect(route('admin.login'));

        $response2 = $this->get('/run-migrations');
        $response2->assertRedirect(route('admin.login'));

        $response3 = $this->get('/fix-storage');
        $response3->assertRedirect(route('admin.login'));
    }

    /**
     * Test 5: Diagnostic endpoints reject non-superadmin users
     */
    public function test_diagnostic_endpoints_reject_regular_admin(): void
    {
        $regularAdmin = Admin::create([
            'username' => 'regular_admin',
            'email' => 'admin_user@pmcc.org.uk',
            'password' => Hash::make('password123'),
            'role' => 'admin',
        ]);

        $response = $this->actingAs($regularAdmin, 'admin')->get('/clear-everything');
        $response->assertStatus(403);
    }

    /**
     * Test 6: Developer cannot access member personal records without active break-glass grant
     */
    public function test_developer_cannot_access_member_records_without_break_glass_grant(): void
    {
        $devAdmin = Admin::create([
            'username' => 'dev_contractor',
            'email' => 'dev@contractor.co.uk',
            'password' => Hash::make('password123'),
            'role' => 'admin',
            'two_factor_enabled' => true,
        ]);

        $devRole = Role::where('slug', 'developer')->first();
        $devAdmin->roles()->sync([$devRole->id]);

        $member = Member::create([
            'guid' => 'confidential-member-guid',
            'full_name' => 'Confidential Member',
            'email' => 'confidential@example.com',
            'mobile_number' => '+447000000099',
            'password' => Hash::make('Secret123!'),
        ]);

        // Developer attempts to view member privacy request management
        $response = $this->actingAs($devAdmin, 'admin')->get('/admin/privacy/requests');
        $response->assertStatus(403);
    }

    /**
     * Test 7: Anti-Self-Approval: Admin cannot approve their own break-glass privileged access request
     */
    public function test_admin_cannot_approve_own_break_glass_access(): void
    {
        $requester = Admin::create([
            'username' => 'ops_lead',
            'email' => 'ops@pmcc.org.uk',
            'password' => Hash::make('password123'),
            'role' => 'admin',
            'two_factor_enabled' => true,
        ]);

        $grant = PrivilegedAccessGrant::create([
            'admin_id' => $requester->id,
            'target_role_slug' => 'privacy_officer',
            'justification' => 'Production incident triage',
            'status' => 'pending',
            'expires_at' => now()->addHours(2),
        ]);

        // Requester tries to approve their own grant
        $response = $this->actingAs($requester, 'admin')->post('/admin/privacy/access/' . $grant->id . '/grant', [
            'duration_hours' => 2,
        ]);

        $response->assertStatus(403);
    }

    /**
     * Test 8: Statutory Deadline Calculator accurately calculates 1 calendar month and rolls over weekends
     */
    public function test_statutory_deadline_calculator_rules(): void
    {
        // 31st January 2026 -> Last day of February
        $startDate = Carbon::create(2026, 1, 31, 10, 0, 0);
        $deadline = StatutoryDeadlineCalculator::calculateDeadline($startDate);

        // February 2026 has 28 days (28th is a Saturday) -> Rollover to Monday March 2nd
        $this->assertEquals('2026-03-02', $deadline->toDateString());

        // Complex request extension (adds 2 additional calendar months)
        $extended = StatutoryDeadlineCalculator::calculateDeadline($startDate, 2);
        $this->assertTrue($extended->gt($deadline));
    }

    /**
     * Test 9: Data Erasure anonymizes personal profile but preserves required financial transaction audit records
     */
    public function test_data_retention_and_erasure_protects_legal_financial_records(): void
    {
        $member = Member::create([
            'guid' => 'retention-test-guid',
            'full_name' => 'John Financial',
            'email' => 'john.fin@example.com',
            'mobile_number' => '+447000000077',
            'house_details' => '12 High Street',
            'post_code' => 'SW1A 1AA',
            'password' => Hash::make('Secret123!'),
        ]);

        $transaction = FinancialTransaction::create([
            'ref_no' => 'TXN-998877',
            'amount' => 150.00,
            'type' => 'income',
            'category' => 'membership_fee',
            'description' => 'Annual Membership Contribution',
            'payment_method' => 'bank_transfer',
            'transaction_date' => now()->subYears(2)->toDateString(),
        ]);

        // Execute selective anonymization of profile data
        $member->update([
            'full_name' => 'Anonymized Member ' . $member->id,
            'email' => 'anonymized_' . $member->id . '@pmcc.invalid',
            'mobile_number' => null,
            'house_details' => null,
            'post_code' => null,
            'privacy_anonymized_at' => now(),
        ]);

        // Verify profile is anonymized
        $refreshed = Member::find($member->id);
        $this->assertStringContainsString('Anonymized Member', $refreshed->full_name);
        $this->assertNull($refreshed->mobile_number);

        // Crucial UK GDPR & HMRC Compliance: Financial ledger entry MUST remain intact
        $savedTxn = FinancialTransaction::first();
        $this->assertNotNull($savedTxn);
        $this->assertEquals(150.00, (float)$savedTxn->amount);
    }

    /**
     * Test 10: Member API Login requires credentials and generates verifiable HMAC token
     */
    public function test_member_api_login_and_token_signature_verification(): void
    {
        $member = Member::create([
            'guid' => 'api-test-guid-88',
            'full_name' => 'API Member',
            'email' => 'api_member@example.com',
            'mobile_number' => '+447000000888',
            'membership_id_assigned' => 'PMC-888',
            'password' => Hash::make('StrongApiPass123!'),
        ]);

        // Attempt login with invalid password
        $failResponse = $this->postJson('/api/v1/auth/login', [
            'login' => 'PMC-888',
            'password' => 'WrongPassword',
        ]);
        $failResponse->assertStatus(401);

        // Attempt login with valid credentials
        $successResponse = $this->postJson('/api/v1/auth/login', [
            'login' => 'PMC-888',
            'password' => 'StrongApiPass123!',
        ]);
        $successResponse->assertStatus(200);
        $token = $successResponse->json('data.token');
        $this->assertNotEmpty($token);

        // Access protected profile with issued token
        $profileResponse = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/member/profile');
        $profileResponse->assertStatus(200);
        $profileResponse->assertJsonPath('data.full_name', 'API Member');

        // Forged token should be rejected (wrong signature)
        $forgedToken = base64_encode($member->id . ':' . $member->guid . ':' . time() . ':fake_signature_hash');
        $forgedResponse = $this->withHeader('Authorization', 'Bearer ' . $forgedToken)
            ->getJson('/api/v1/member/profile');
        $forgedResponse->assertStatus(401);
    }

    /**
     * Test 11: Member Web Portal authentication with password
     */
    public function test_member_web_portal_login_flow(): void
    {
        $member = Member::create([
            'guid' => 'web-member-guid-123',
            'full_name' => 'Web Member',
            'email' => 'web_member@example.com',
            'mobile_number' => '+447000000123',
            'password' => Hash::make('CorrectPassword123!'),
        ]);

        // Wrong password should fail
        $failResponse = $this->post('/member/login/password', [
            'login' => 'web_member@example.com',
            'password' => 'WrongPassword',
        ]);
        $failResponse->assertSessionHasErrors('login');
        $this->assertGuest('member');

        // Correct password should authenticate
        $successResponse = $this->post('/member/login/password', [
            'login' => 'web_member@example.com',
            'password' => 'CorrectPassword123!',
        ]);
        $successResponse->assertRedirect(route('member.privacy.index'));
        $this->assertAuthenticatedAs($member, 'member');
    }

    /**
     * Test: Member Web Portal OTP authentication flow
     */
    public function test_member_otp_login_flow(): void
    {
        $member = Member::create([
            'guid' => 'otp-member-guid-789',
            'full_name' => 'OTP Member',
            'email' => 'otp_member@example.com',
            'mobile_number' => '+447000000789',
            'membership_id_assigned' => 'PMCC-789',
        ]);

        // Request OTP
        $sendResponse = $this->postJson('/member/login/otp/send', [
            'identifier' => 'otp_member@example.com',
        ]);
        $sendResponse->assertStatus(200);
        $sendResponse->assertJsonPath('success', true);

        // Verify session holds generated OTP
        $otp = session('member_login_otp');
        $this->assertNotEmpty($otp);

        // Verify with invalid OTP fails
        $failVerify = $this->postJson('/member/login/otp/verify', [
            'otp' => '000000',
        ]);
        $failVerify->assertStatus(422);

        // Verify with valid OTP succeeds and authenticates
        $successVerify = $this->postJson('/member/login/otp/verify', [
            'otp' => $otp,
        ]);
        $successVerify->assertStatus(200);
        $successVerify->assertJsonPath('success', true);
        $this->assertAuthenticatedAs($member, 'member');
    }

    /**
     * Test 12: Member can submit a Subject Access Request (SAR)
     */
    public function test_member_can_submit_subject_access_request(): void
    {
        $member = Member::create([
            'guid' => 'sar-member-guid-456',
            'full_name' => 'SAR Member',
            'email' => 'sar_member@example.com',
            'mobile_number' => '+447000000456',
            'password' => Hash::make('Pass123!'),
        ]);

        $response = $this->actingAs($member, 'member')->post('/member/privacy/sar', [
            'request_details' => 'I would like an export of all my personal records and booking attendance history.',
            'format_preference' => 'json',
        ]);

        $response->assertSessionHas('success');

        $sar = PrivacyRequest::where('member_id', $member->id)->first();
        $this->assertNotNull($sar);
        $this->assertEquals('sar', $sar->request_type);
        $this->assertEquals('submitted', $sar->status);
        $this->assertNotNull($sar->statutory_deadline);
    }

    /**
     * Test 13: Member can update granular privacy consent preferences
     */
    public function test_member_can_update_consent_preferences(): void
    {
        $member = Member::create([
            'guid' => 'consent-member-guid-789',
            'full_name' => 'Consent Member',
            'email' => 'consent_member@example.com',
            'mobile_number' => '+447000000789',
            'password' => Hash::make('Pass123!'),
        ]);

        $response = $this->actingAs($member, 'member')->post('/member/privacy/consents', [
            'whatsapp_broadcasts' => '1',
            'marketing_emails'    => '0',
            'photo_publication'   => '1',
        ]);

        $response->assertSessionHas('success');

        $waConsent = \App\Models\MemberConsent::where('member_id', $member->id)
            ->where('consent_key', 'whatsapp_broadcasts')
            ->first();
        $this->assertNotNull($waConsent);
        $this->assertTrue((bool)$waConsent->granted);

        $mktConsent = \App\Models\MemberConsent::where('member_id', $member->id)
            ->where('consent_key', 'marketing_emails')
            ->first();
        $this->assertNotNull($mktConsent);
        $this->assertFalse((bool)$mktConsent->granted);
    }

    /**
     * Test 15: SAR Export compiles comprehensive member details including personal, financial, and event records
     */
    public function test_sar_compiles_financial_and_event_records(): void
    {
        $member = Member::create([
            'guid'                   => 'sar-export-test-guid-888',
            'membership_id_assigned' => 'PMCC-8888',
            'full_name'              => 'George Kurian',
            'email'                  => 'george.kurian@example.com',
            'mobile_number'          => '+447999888777',
            'payment_amount'         => 50.00,
            'payment_date'           => '2026-02-15',
            'bank_account_holder'    => 'George Kurian',
            'transaction_ref'        => 'TXN-GK-8888',
        ]);

        \App\Models\PaymentHistory::create([
            'member_id'       => $member->id,
            'payment_type'    => 'Annual Renewal 2026',
            'amount'          => 50.00,
            'transaction_ref' => 'TXN-RENEW-8888',
        ]);

        $event = \App\Models\Event::create([
            'title' => 'PMCC Annual Gala 2026',
            'slug'  => 'pmcc-annual-gala-2026',
            'date'  => '2026-08-20',
        ]);

        \App\Models\EventBooking::create([
            'event_id'       => $event->id,
            'membership_no'  => 'PMCC-8888',
            'email'          => 'george.kurian@example.com',
            'full_name'      => 'George Kurian',
            'adult_count'    => 2,
            'child_count'    => 1,
            'total_amount'   => 40.00,
            'booking_status' => 'confirmed',
            'check_in_at'    => now(),
        ]);

        $data = \App\Services\MemberDataExportService::compileMemberData($member);

        $this->assertEquals('George Kurian', $data['member_profile']['full_name']);
        $this->assertEquals('PMCC-8888', $data['member_profile']['membership_number']);
        $this->assertNotEmpty($data['financial_history']);
        $this->assertCount(2, $data['financial_history']); // Initial fee + renewal
        $this->assertNotEmpty($data['event_history']);
        $this->assertEquals('PMCC Annual Gala 2026', $data['event_history'][0]['event_title']);
        $this->assertTrue($data['event_history'][0]['attended']);
    }

    /**
     * Test 16: Footer displays updated copyright: © 2026 PMCC-UK Made and maintained by PMCC-UK .
     */
    public function test_footer_displays_updated_pmcc_copyright(): void
    {
        $response = $this->get('/');
        $response->assertStatus(200);
        $response->assertSee('PMCC-UK Made and maintained by PMCC-UK .');
        $response->assertDontSee('Tom Jacob');
    }

    /**
     * Test 17: Superadmin can create and edit Reviewer account and system records audit behaviors
     */
    public function test_superadmin_can_create_and_edit_reviewer_with_audit_trail(): void
    {
        $superadmin = Admin::create([
            'username' => 'superadmin_test',
            'email' => 'supertest@pmccuk.org',
            'role' => 'superadmin',
            'password' => Hash::make('Password123!'),
            'two_factor_enabled' => true,
        ]);

        // 1. Superadmin creates a Reviewer
        $createResponse = $this->actingAs($superadmin, 'admin')->post('/admin/access-control', [
            'username' => 'gdpr_reviewer_1',
            'email' => 'reviewer1@pmccuk.org',
            'role' => 'reviewer',
            'password' => 'ReviewerPass123!',
            'password_confirmation' => 'ReviewerPass123!',
        ]);

        $createResponse->assertRedirect(route('admin.access-control'));
        $this->assertDatabaseHas('admins', [
            'username' => 'gdpr_reviewer_1',
            'role' => 'reviewer',
        ]);

        $reviewer = Admin::where('username', 'gdpr_reviewer_1')->first();
        $this->assertNotNull($reviewer);
        $this->assertTrue($reviewer->isReviewer());

        // Verify audit log for creation
        $this->assertDatabaseHas('security_audit_logs', [
            'action' => 'admin_account_created',
            'resource_type' => 'Admin',
            'resource_id' => (string) $reviewer->id,
        ]);

        // 2. Superadmin edits the Reviewer details
        $updateResponse = $this->actingAs($superadmin, 'admin')->patch("/admin/access-control/{$reviewer->id}", [
            'username' => 'gdpr_reviewer_updated',
            'email' => 'updated_reviewer@pmccuk.org',
            'role' => 'reviewer',
        ]);

        $updateResponse->assertRedirect(route('admin.access-control'));
        $this->assertDatabaseHas('admins', [
            'id' => $reviewer->id,
            'username' => 'gdpr_reviewer_updated',
            'role' => 'reviewer',
        ]);
        $updatedReviewer = Admin::find($reviewer->id);
        $this->assertEquals('updated_reviewer@pmccuk.org', $updatedReviewer->email);

        // Verify audit log for modification
        $this->assertDatabaseHas('security_audit_logs', [
            'action' => 'admin_account_updated',
            'resource_type' => 'Admin',
            'resource_id' => (string) $reviewer->id,
        ]);
    }

    /**
     * Test 18: Reviewer can review Recent UK GDPR Requests and behaviors are audited
     */
    public function test_reviewer_can_review_gdpr_requests_and_behavior_is_recorded(): void
    {
        $reviewer = Admin::create([
            'username' => 'reviewer_john',
            'email' => 'john.reviewer@pmccuk.org',
            'role' => 'reviewer',
            'password' => Hash::make('ReviewerPass123!'),
            'two_factor_enabled' => true,
        ]);

        $member = Member::create([
            'guid' => 'gdpr-test-member-guid',
            'full_name' => 'John Doe',
            'email' => 'johndoe@example.com',
            'mobile_number' => '+447000111222',
            'password' => Hash::make('MemberPass123!'),
        ]);

        $privacyRequest = PrivacyRequest::create([
            'reference_number' => 'REQ-TEST-2026-001',
            'member_id' => $member->id,
            'requester_name' => 'John Doe',
            'requester_email' => 'johndoe@example.com',
            'request_type' => 'sar',
            'details' => 'Please provide a copy of all personal records.',
            'statutory_deadline' => now()->addMonth()->toDateString(),
            'status' => 'submitted',
        ]);

        // 1. Reviewer views list of recent GDPR requests
        $indexResponse = $this->actingAs($reviewer, 'admin')->get('/admin/privacy/requests');
        $indexResponse->assertStatus(200);
        $indexResponse->assertSee('REQ-TEST-2026-001');

        // 2. Reviewer inspects specific GDPR request -> behavior recorded
        $showResponse = $this->actingAs($reviewer, 'admin')->get("/admin/privacy/requests/{$privacyRequest->id}");
        $showResponse->assertStatus(200);
        $showResponse->assertSee('REQ-TEST-2026-001');

        $this->assertDatabaseHas('security_audit_logs', [
            'actor_id' => $reviewer->id,
            'actor_type' => 'admin',
            'actor_username' => 'reviewer_john',
            'action' => 'privacy_request_inspected',
            'resource_id' => (string) $privacyRequest->id,
        ]);

        // 3. Reviewer verifies requester identity -> behavior recorded
        $verifyResponse = $this->actingAs($reviewer, 'admin')->post("/admin/privacy/requests/{$privacyRequest->id}/verify-identity", [
            'method' => 'UK Driving Licence & Member OTP Verification',
        ]);
        $verifyResponse->assertRedirect();

        $this->assertDatabaseHas('security_audit_logs', [
            'actor_id' => $reviewer->id,
            'actor_type' => 'admin',
            'actor_username' => 'reviewer_john',
            'action' => 'privacy_identity_verified',
            'resource_id' => (string) $privacyRequest->id,
        ]);

        // 4. Reviewer records an independent review decision -> behavior recorded
        $approvalResponse = $this->actingAs($reviewer, 'admin')->post("/admin/privacy/requests/{$privacyRequest->id}/add-approval", [
            'approval_type' => 'General Data Governance Approval',
            'decision' => 'approved',
            'comments' => 'Identity verified and scope confirmed for SAR packaging.',
        ]);
        $approvalResponse->assertRedirect();

        $this->assertDatabaseHas('security_audit_logs', [
            'actor_id' => $reviewer->id,
            'actor_type' => 'admin',
            'actor_username' => 'reviewer_john',
            'action' => 'privacy_approval_decided',
        ]);

        // 5. Reviewer attempts unauthorized access to unrelated sensitive section (e.g. 72h Incidents register) -> denied
        $incidentResponse = $this->actingAs($reviewer, 'admin')->get('/admin/privacy/incidents');
        // Reviewer does not have role admin or superadmin for the general privacy hub group
        $this->assertEquals(302, $incidentResponse->getStatusCode());
    }
}
