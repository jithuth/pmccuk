<?php

namespace Tests\Feature;

use App\Services\HtmlSanitizer;
use App\Services\Auth\MfaService;
use App\Models\Admin;
use Tests\TestCase;

class Phase2And3SecurityHardeningTest extends TestCase
{
    public function test_html_sanitizer_strips_xss_payloads_and_preserves_safe_markup(): void
    {
        $dirty = '<p class="lead">Welcome</p><script>alert(1)</script><img src=x onerror=alert(2)><a href="javascript:alert(3)" onclick="evil()">Click</a><a href="https://pmccuk.org" target="_blank">Safe</a>';
        $clean = HtmlSanitizer::clean($dirty);

        $this->assertStringContainsString('<p class="lead">Welcome</p>', $clean);
        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringNotContainsString('onerror', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);
        $this->assertStringNotContainsString('onclick', $clean);
        $this->assertStringContainsString('rel="noopener noreferrer"', $clean);
    }

    public function test_mfa_enrollment_does_not_leak_secret_to_external_qr_service(): void
    {
        $admin = new Admin();
        $admin->id = 9999;
        $admin->username = 'test_security_admin';

        $service = app(MfaService::class);
        $result = $service->initiateEnrollment($admin, 'admin');

        $this->assertNull($result['qr_image_url']);
        $this->assertStringStartsWith('otpauth://totp/', $result['otp_auth_url']);
        $this->assertNotEmpty($result['secret']);
    }

    public function test_fix_ids_maintenance_route_is_disabled(): void
    {
        $response = $this->get('/fix-ids');
        $this->assertTrue(in_array($response->status(), [302, 403], true));
    }

    public function test_csrf_is_enforced_on_member_otp_and_mfa_endpoints(): void
    {
        // Calling without session/CSRF token in raw middleware check should not be excluded in VerifyCsrfToken
        $appFile = file_get_contents(base_path('bootstrap/app.php'));
        $this->assertStringNotContainsString('member/login/otp', $appFile);
        $this->assertStringNotContainsString('member/mfa/verify', $appFile);
    }

    public function test_admin_routes_enforce_mandatory_mfa_middleware(): void
    {
        $webRoutes = file_get_contents(base_path('routes/web.php'));
        $this->assertStringContainsString("Route::middleware(['auth:admin', 'admin.mfa', 'mfa.check:admin'])", $webRoutes);
    }

    public function test_admin_auth_controller_does_not_send_plaintext_passwords_to_telegram(): void
    {
        $authController = file_get_contents(app_path('Http/Controllers/Admin/AdminAuthController.php'));
        $this->assertStringNotContainsString('Entered Password', $authController);
        $this->assertStringNotContainsString('$enteredPass', $authController);
        $this->assertStringNotContainsString('http://ip-api.com', $authController);
    }

    public function test_state_changing_booking_routes_reject_get_requests(): void
    {
        $this->get('/admin/events/bookings/1/status/approved')->assertStatus(405);
        $this->get('/admin/events/bookings/1/resend')->assertStatus(405);
    }

    public function test_api_health_endpoint_does_not_expose_versions_or_environment(): void
    {
        $response = $this->getJson('/api/health');
        $json = $response->json();

        $this->assertArrayNotHasKey('environment', $json);
        $this->assertArrayNotHasKey('app', $json);
    }

    public function test_api_rejects_unsigned_legacy_tokens_and_query_string_tokens(): void
    {
        // Unsigned token (missing HMAC signature)
        $unsignedToken = base64_encode('1:00000000-0000-0000-0000-000000000000:' . time());
        $this->withHeader('Authorization', 'Bearer ' . $unsignedToken)
            ->getJson('/api/v1/member/profile')
            ->assertStatus(401);

        // Signed token passed via query string instead of Authorization header
        $sig = hash_hmac('sha256', '1:00000000-0000-0000-0000-000000000000:' . time(), config('app.key'));
        $signedToken = base64_encode('1:00000000-0000-0000-0000-000000000000:' . time() . ':' . $sig);
        $this->getJson('/api/v1/member/profile?token=' . urlencode($signedToken))
            ->assertStatus(401);
    }

    public function test_openwa_service_does_not_have_hardcoded_fallback_api_key(): void
    {
        $content = file_get_contents(app_path('Services/OpenWaService.php'));
        $this->assertStringNotContainsString('pmcc_wa_sec_key_2026_x9', $content);
    }

    public function test_csp_does_not_permit_unsafe_eval(): void
    {
        $csp = (string) $this->getJson('/api/health')->headers->get('Content-Security-Policy', '');
        $this->assertNotEmpty($csp);
        $this->assertStringNotContainsString("'unsafe-eval'", $csp);
    }
}
