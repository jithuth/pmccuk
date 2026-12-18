<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Member;
use App\Models\Setting;
use App\Models\WhatsAppScheduledBroadcast;
use App\Services\OpenWaService;
use Database\Seeders\SecurityPolicySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use ReflectionProperty;
use Tests\TestCase;

class FestiveWhatsAppInvitesTest extends TestCase
{
    use RefreshDatabase;

    private array $createdAttachmentPaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SecurityPolicySeeder::class);

        Setting::updateOrCreate(['setting_key' => 'whatsapp_enabled'], ['setting_value' => '1']);
        Setting::updateOrCreate(['setting_key' => 'whatsapp_server_url'], ['setting_value' => 'http://127.0.0.1:8085']);
        Setting::updateOrCreate(['setting_key' => 'whatsapp_api_key'], ['setting_value' => 'test-wa-key']);

        $this->resetOpenWaSettingsCache();
    }

    protected function tearDown(): void
    {
        foreach ($this->createdAttachmentPaths as $path) {
            if (is_string($path) && file_exists($path)) {
                @unlink($path);
            }
        }
        $this->resetOpenWaSettingsCache();
        parent::tearDown();
    }

    private function resetOpenWaSettingsCache(): void
    {
        $prop = new ReflectionProperty(OpenWaService::class, 'settingsCache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
    }

    private function createAdmin(array $attributes = []): Admin
    {
        return Admin::create(array_merge([
            'username' => 'festive_admin_' . uniqid(),
            'email' => 'festive_' . uniqid() . '@pmccuk.org',
            'password' => Hash::make('AdminPass123!'),
            'role' => 'superadmin',
            'two_factor_enabled' => true,
        ], $attributes));
    }

    private function createActiveMember(string $name, string $phone, string $membershipId): Member
    {
        return Member::create([
            'guid' => 'festive-mem-' . uniqid(),
            'full_name' => $name,
            'email' => strtolower(str_replace(' ', '.', $name)) . '.' . uniqid() . '@example.com',
            'mobile_number' => $phone,
            'membership_id_assigned' => $membershipId,
            'status' => 'active',
            'membership_type' => 'individual',
            'two_factor_enabled' => false,
        ]);
    }

    public function test_unauthenticated_and_non_mfa_admins_are_redirected_from_festive_console(): void
    {
        $this->get(route('admin.whatsapp.festive.index'))
            ->assertRedirect(route('admin.login'));

        $nonMfaAdmin = $this->createAdmin(['two_factor_enabled' => false]);

        $this->actingAs($nonMfaAdmin, 'admin')
            ->get(route('admin.whatsapp.festive.index'))
            ->assertRedirect(route('admin.2fa.setup'));
    }

    public function test_authenticated_mfa_admin_can_view_and_create_festive_campaign(): void
    {
        Http::fake([
            'http://127.0.0.1:8085/status' => Http::response(['connected' => true, 'phone' => '447901296858'], 200),
            'http://127.0.0.1:8085/*' => Http::response(['success' => true], 200),
        ]);

        $admin = $this->createAdmin();
        $alice = $this->createActiveMember('Alice Thomas', '+447911111111', 'PMCC-101');
        $bob = $this->createActiveMember('Bob Abraham', '+447922222222', 'PMCC-102');

        $this->actingAs($admin, 'admin')
            ->get(route('admin.whatsapp.festive.index'))
            ->assertOk()
            ->assertSee('Festive & Celebration WhatsApp Invites')
            ->assertSee($alice->full_name)
            ->assertSee($bob->full_name);

        $pdfFile = UploadedFile::fake()->createWithContent(
            'christmas_invite.pdf',
            "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF"
        );

        $saveResponse = $this->actingAs($admin, 'admin')
            ->post(route('admin.whatsapp.festive.save'), [
                'title' => 'Christmas Carol Evening 2026',
                'message' => 'Dear {name}, you are warmly invited to our Christmas Carol Evening!',
                'source' => 'members',
                'documents' => [$pdfFile],
            ]);

        $saveResponse->assertOk()->assertJson([
            'success' => true,
        ]);

        $campaign = WhatsAppScheduledBroadcast::where('audience', 'festive_manual')->latest('id')->first();
        $this->assertNotNull($campaign);
        $this->assertSame('manual_campaign', $campaign->status);
        $this->assertSame(2, $campaign->total_recipients);
        $this->assertSame(0, $campaign->sent_count);
        $this->assertCount(1, $campaign->attachments['documents'] ?? []);

        foreach ($campaign->attachments['documents'] ?? [] as $doc) {
            if (!empty($doc['path'])) {
                $this->createdAttachmentPaths[] = $doc['path'];
            }
        }
    }

    public function test_clicking_member_sends_personalized_invite_and_tracks_all_message_ids_for_revocation(): void
    {
        $seq = 0;
        Http::fake([
            'http://127.0.0.1:8085/send/text' => function () use (&$seq) {
                $seq++;
                return Http::response(['success' => true, 'messageId' => "MSG_TEXT_{$seq}"], 200);
            },
            'http://127.0.0.1:8085/send/file' => function () use (&$seq) {
                $seq++;
                return Http::response(['success' => true, 'messageId' => "MSG_FILE_{$seq}"], 200);
            },
            'http://127.0.0.1:8085/message/revoke' => Http::response(['success' => true, 'revoked_count' => 2], 200),
            'http://127.0.0.1:8085/*' => Http::response(['success' => true], 200),
        ]);

        $admin = $this->createAdmin();
        $alice = $this->createActiveMember('Alice Thomas', '+447911111111', 'PMCC-101');
        $bob = $this->createActiveMember('Bob Abraham', '+447922222222', 'PMCC-102');

        $pdfFile = UploadedFile::fake()->createWithContent(
            'carol_flyer.pdf',
            "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF"
        );

        $this->actingAs($admin, 'admin')
            ->post(route('admin.whatsapp.festive.save'), [
                'title' => 'Easter Celebration 2026',
                'message' => 'Warm wishes {name}! Join PMCC Easter Sunday.',
                'source' => 'members',
                'documents' => [$pdfFile],
            ])
            ->assertOk();

        $campaign = WhatsAppScheduledBroadcast::where('audience', 'festive_manual')->latest('id')->firstOrFail();
        foreach ($campaign->attachments['documents'] ?? [] as $doc) {
            if (!empty($doc['path'])) {
                $this->createdAttachmentPaths[] = $doc['path'];
            }
        }

        // Send only to Alice (index 0)
        $sendRes = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.whatsapp.festive.send-one', $campaign->id), [
                'index' => 0,
            ]);

        $sendRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('recipient.status', 'sent')
            ->assertJsonPath('counts.sent', 1)
            ->assertJsonPath('counts.pending', 1);

        $campaign->refresh();
        $recipients = $campaign->recipients_data;
        $this->assertSame('sent', $recipients[0]['status']);
        $this->assertSame('pending', $recipients[1]['status']);
        $this->assertCount(2, $recipients[0]['message_ids']);
        $this->assertSame(['MSG_TEXT_1', 'MSG_FILE_2'], $recipients[0]['message_ids']);

        Http::assertSent(function ($request) use ($alice) {
            if (!str_ends_with($request->url(), '/send/text')) {
                return false;
            }
            $data = $request->data();
            return ($data['to'] ?? '') === '447911111111'
                && str_contains($data['message'] ?? '', 'Alice Thomas');
        });

        // Revoke Alice's message + attachment individually
        $revokeOneRes = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.whatsapp.festive.revoke-one', $campaign->id), [
                'index' => 0,
            ]);

        $revokeOneRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('recipient.status', 'revoked')
            ->assertJsonPath('counts.revoked', 1)
            ->assertJsonPath('counts.sent', 0);

        Http::assertSent(function ($request) {
            if (!str_ends_with($request->url(), '/message/revoke')) {
                return false;
            }
            $items = $request->data()['items'] ?? [];
            $ids = array_column($items, 'messageId');
            return in_array('MSG_TEXT_1', $ids, true) && in_array('MSG_FILE_2', $ids, true);
        });

        // Send to Bob (index 1) and Alice again, then test campaign-wide Revoke All
        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.whatsapp.festive.send-one', $campaign->id), ['index' => 1])
            ->assertOk();

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.whatsapp.festive.send-one', $campaign->id), ['index' => 0])
            ->assertOk();

        $revokeAllRes = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.whatsapp.festive.revoke-all', $campaign->id));

        $revokeAllRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('revoked_recipients', 2)
            ->assertJsonPath('revoked_items', 4)
            ->assertJsonPath('counts.revoked', 2)
            ->assertJsonPath('counts.sent', 0);

        $campaign->refresh();
        $this->assertSame('revoked', $campaign->recipients_data[0]['status']);
        $this->assertSame('revoked', $campaign->recipients_data[1]['status']);
        $this->assertEmpty($campaign->recipients_data[0]['message_ids']);
        $this->assertEmpty($campaign->recipients_data[1]['message_ids']);
        $this->assertNotNull($bob->id);
    }
}
