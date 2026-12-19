<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WebsiteLead;
use App\Services\CustomerCare;
use App\Services\WebsiteLeads\WebsiteLeadService;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\AuthorizationFixtures;
use Tests\TestCase;

class WebsiteLeadCrmTest extends TestCase
{
    use AuthorizationFixtures, RefreshDatabase;

    private User $sale;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed(AuthorizationSeeder::class);
        $this->sale = $this->member();
        config([
            'crm.enabled' => true,
            'website_leads.enabled' => true,
            'website_leads.organization_code' => 'KPS',
            'website_leads.source' => 'wordpress_staging',
            'website_leads.default_assignee_email' => $this->sale->email,
            'website_leads.test_recipient' => $this->sale->email,
        ]);
    }

    public function test_only_sales_recipients_prefer_assigned_profiles_when_both_features_are_ready(): void
    {
        $this->actingAs($this->sale)->getJson('/api/crm/capabilities')->assertOk()->assertJsonPath('data.prefer_assigned', true);
        foreach (['ADMIN', 'SALES_MANAGER', 'EXECUTIVE_ASSISTANT', 'KPS_SPA_MANAGER'] as $role) {
            $this->actingAs($this->member($role))->getJson('/api/crm/capabilities')->assertOk()->assertJsonPath('data.prefer_assigned', false);
        }
        config(['website_leads.enabled' => false]);
        $this->actingAs($this->sale)->getJson('/api/crm/capabilities')->assertOk()->assertJsonPath('data.prefer_assigned', false);
        config(['website_leads.enabled' => true, 'crm.enabled' => false]);
        $this->getJson('/api/crm/capabilities')->assertOk()->assertJsonPath('data.prefer_assigned', false);
        $this->assertDatabaseCount('website_lead_routes', 0);
    }

    public function test_assignee_explicitly_creates_one_profile_from_a_request_without_reissuing_mail(): void
    {
        $lead = $this->lead();
        $url = '/api/website-leads/'.$lead->id;
        $this->assertDatabaseCount('care_customers', 0);
        $this->actingAs($this->sale)->getJson($url)->assertOk()
            ->assertJsonPath('data.crm.can_create', true)->assertJsonPath('data.crm.matches', []);
        $input = ['name' => 'Tên đã xác nhận', 'expected_revision' => 0, 'phone' => '0909999999'];
        $id = $this->postJson($url.'/customer', $input)->assertSuccessful()
            ->assertJsonPath('data.crm.customer.name', $input['name'])->assertJsonPath('data.revision', 1)
            ->json('data.crm.customer.id');
        $this->postJson($url.'/customer', $input)->assertConflict();
        $this->assertDatabaseCount('care_customers', 1);
        $this->assertDatabaseCount('website_lead_events', 1);
        $this->assertDatabaseHas('website_lead_events', ['website_lead_id' => $lead->id, 'action' => 'LINKED', 'customer_id' => $id]);
        $this->assertDatabaseHas('crm_customer_profiles', ['customer_id' => $id, 'owner_membership_id' => $this->sale->defaultOrganizationMembership->id]);
        $this->assertDatabaseHas('care_customer_contacts', ['customer_id' => $id, 'value' => $lead->phone, 'channel' => 'PHONE']);
        $this->assertDatabaseHas('crm_activities', ['customer_id' => $id, 'kind' => 'INTAKE', 'title' => 'Tiếp nhận khách mới từ website']);
        $this->assertSame($lead->getRawOriginal('mail_payload'), $lead->fresh()->getRawOriginal('mail_payload'));
        $this->assertDatabaseHas('website_leads', ['id' => $lead->id, 'mail_status' => 'queued', 'mail_attempts' => 0, 'customer_id' => $id]);
        $this->assertDatabaseCount('user_notifications', 1);
        Http::assertNothingSent();
    }

    public function test_manager_creates_for_the_assigned_rep_and_shared_crm_does_not_expose_request_links(): void
    {
        $lead = $this->lead();
        $manager = $this->member('EXECUTIVE_ASSISTANT');
        $url = '/api/website-leads/'.$lead->id;
        $this->actingAs($manager)->getJson($url)->assertOk()->assertJsonPath('data.crm.can_create', true);
        $id = $this->postJson($url.'/customer', ['expected_revision' => 0])->assertSuccessful()
            ->assertJsonPath('data.crm.customer.name', $lead->name)->json('data.crm.customer.id');
        $crm = '/api/crm/customers/'.$id;
        $this->getJson($crm)->assertOk()->assertJsonPath('data.owner_membership_id', $this->sale->defaultOrganizationMembership->id)
            ->assertJsonPath('data.website_leads', [[
                'id' => $lead->id, 'code' => app(WebsiteLeadService::class)->code($lead),
                'status' => 'NEW', 'revision' => 1, 'can_complete' => true,
            ]]);
        $this->actingAs($this->sale)->getJson($crm)->assertOk()->assertJsonPath('data.website_leads.0.id', $lead->id);
        foreach ([$this->member(), $this->member('KPS_SPA_MANAGER')] as $other) {
            $this->actingAs($other)->getJson($crm)->assertOk()->assertJsonPath('data.website_leads', [])
                ->assertDontSee($lead->product_name)->assertDontSee(app(WebsiteLeadService::class)->code($lead));
        }
        config(['website_leads.enabled' => false]);
        $this->actingAs($manager)->getJson($crm)->assertOk()->assertJsonPath('data.website_leads', []);
    }

    public function test_matching_requires_explicit_confirmation_of_exact_normalized_phone_and_customer_write_scope(): void
    {
        $lead = $this->lead();
        $url = '/api/website-leads/'.$lead->id;
        $owner = $this->member();
        $this->actingAs($owner);
        $id = $this->customer('+84 901 234 567');
        $different = $this->customer('0901987654');
        $this->postJson($url.'/customer', ['customer_id' => $id, 'expected_revision' => 0])->assertNotFound();
        $this->actingAs($this->sale)->getJson($url)->assertOk()->assertJsonPath('data.crm.can_create', false)
            ->assertJsonPath('data.crm.matches.0.id', $id)->assertJsonPath('data.crm.matches.0.can_link', false);
        $this->postJson($url.'/customer', ['expected_revision' => 0])->assertUnprocessable();
        $this->postJson($url.'/customer', ['expected_revision' => 0, 'customer_id' => $id])->assertForbidden();
        $this->actingAs($this->member('ADMIN'))->getJson($url)->assertOk()->assertJsonPath('data.crm.matches.0.can_link', true);
        $this->postJson($url.'/customer', ['expected_revision' => 0, 'customer_id' => $different])->assertUnprocessable();
        $this->assertDatabaseCount('website_lead_events', 0);
        $this->postJson($url.'/customer', ['expected_revision' => 0, 'customer_id' => $id])->assertSuccessful()
            ->assertJsonPath('data.crm.customer.id', $id)->assertJsonPath('data.crm.matches', []);
        $this->assertDatabaseCount('care_customers', 2);
        $this->assertDatabaseHas('crm_customer_profiles', ['customer_id' => $id, 'owner_membership_id' => $owner->defaultOrganizationMembership->id, 'version' => 1]);
        $this->assertDatabaseHas('crm_activities', ['customer_id' => $id, 'kind' => 'WEBSITE_LEAD']);
        $this->assertDatabaseMissing('crm_activities', ['kind' => 'CONSULTATION']);
    }

    public function test_two_requests_for_one_phone_cannot_create_two_profiles_or_link_silently(): void
    {
        $first = $this->lead();
        $second = $this->lead('+84901234567');
        $url = '/api/website-leads/'.$second->id;
        $this->actingAs($this->sale)->getJson($url)->assertOk()->assertJsonPath('data.crm.can_create', true);
        $id = $this->postJson('/api/website-leads/'.$first->id.'/customer', ['expected_revision' => 0])
            ->assertSuccessful()->json('data.crm.customer.id');
        $this->postJson($url.'/customer', ['expected_revision' => 0])->assertUnprocessable();
        $this->assertNull($second->fresh()->customer_id);
        $this->postJson($url.'/customer', ['expected_revision' => 0, 'customer_id' => $id])->assertSuccessful();
        $this->getJson('/api/crm/customers/'.$id)->assertOk()->assertJsonCount(2, 'data.website_leads');
        $this->assertDatabaseCount('care_customers', 1);
    }

    public function test_legacy_contact_from_a_report_is_matched_and_revoking_crm_access_hides_the_link(): void
    {
        $lead = $this->lead();
        $url = '/api/website-leads/'.$lead->id;
        $legacy = app(CustomerCare::class)->createCustomer($this->sale, (int) $lead->organization_id, [
            'request_key' => (string) Str::uuid(), 'name' => 'Hồ sơ từ báo cáo', 'channel' => 'ZALO', 'contact' => '84 901 234 567',
        ], 'contact');
        $this->assertDatabaseCount('crm_customer_profiles', 0);
        $this->actingAs($this->sale)->getJson($url)->assertOk()
            ->assertJsonPath('data.crm.matches.0.id', $legacy->id)->assertJsonPath('data.crm.matches.0.can_link', true);
        $this->postJson($url.'/customer', ['customer_id' => $legacy->id, 'expected_revision' => 0])
            ->assertOk()->assertJsonPath('data.history.0.customer_id', $legacy->id);
        DB::table('role_permissions')->where('role_id', $this->createRole('SALES_STAFF'))
            ->where('permission_id', $this->createPermission('customers.view'))->delete();
        $this->getJson($url)->assertOk()->assertJsonPath('data.crm.customer', null)
            ->assertJsonPath('data.history.0.customer_id', null)->assertJsonPath('data.crm.blocked', true);
        $this->postJson($url.'/customer', ['customer_id' => $legacy->id, 'expected_revision' => 1])->assertConflict();
        $this->assertDatabaseCount('care_customers', 1);
    }

    public function test_handoff_after_preview_revokes_the_old_owners_right_to_confirm_a_match(): void
    {
        $lead = $this->lead();
        $url = '/api/website-leads/'.$lead->id;
        $this->actingAs($this->sale);
        $id = $this->customer($lead->phone);
        $this->getJson($url)->assertOk()->assertJsonPath('data.crm.matches.0.can_link', true);
        $this->actingAs($this->member('ADMIN'))->patchJson('/api/crm/customers/'.$id.'/assignment', [
            'membership_id' => $this->member()->defaultOrganizationMembership->id, 'version' => 1,
            'request_key' => (string) Str::uuid(), 'reason' => 'Bàn giao cho nhân viên khác',
        ])->assertOk();
        $this->actingAs($this->sale)->postJson($url.'/customer', ['customer_id' => $id, 'expected_revision' => 0])->assertForbidden();
        $this->assertNull($lead->fresh()->customer_id);
        $this->assertDatabaseMissing('crm_activities', ['kind' => 'WEBSITE_LEAD']);
    }

    public function test_same_phone_in_another_organization_is_neither_suggested_nor_linkable(): void
    {
        $lead = $this->lead();
        $url = '/api/website-leads/'.$lead->id;
        $foreign = User::factory()->create();
        $org = $this->createMembership($foreign, organizationCode: 'OTHER')['organization_id'];
        $foreignId = DB::table('care_customers')->insertGetId([
            'organization_id' => $org, 'created_by' => $foreign->id, 'name' => 'Other org', 'request_key' => (string) Str::uuid(),
        ]);
        DB::table('care_customer_contacts')->insert([
            'organization_id' => $org, 'customer_id' => $foreignId, 'channel' => 'PHONE', 'value' => $lead->phone,
            'identity_hash' => hash('sha256', 'phone:+84901234567'),
        ]);
        $this->actingAs($this->sale)->getJson($url)->assertOk()->assertJsonPath('data.crm.can_create', true)
            ->assertJsonPath('data.crm.matches', [])->assertDontSee('Other org');
        $this->postJson($url.'/customer', ['expected_revision' => 0, 'customer_id' => $foreignId])->assertUnprocessable();
        $this->postJson($url.'/customer', ['expected_revision' => 0])->assertSuccessful();
        $this->assertDatabaseCount('care_customers', 2);
        $this->assertDatabaseHas('care_customer_contacts', ['organization_id' => $lead->organization_id, 'value' => $lead->phone]);
    }

    public function test_unassigned_declined_malformed_and_crm_disabled_requests_stay_readable_without_creating_customers(): void
    {
        $lead = $this->lead();
        $url = '/api/website-leads/'.$lead->id;
        $this->actingAs($this->member('ADMIN'));
        foreach ([['assignee_user_id' => null], ['assignee_user_id' => $this->sale->id, 'status' => 'NO_INTEREST']] as $blocked) {
            $lead->update($blocked);
            $this->getJson($url)->assertOk()->assertJsonPath('data.crm.blocked', true);
            $this->postJson($url.'/customer', ['expected_revision' => 0])->assertConflict();
        }
        $lead->update(['status' => 'NEW', 'phone' => '123456789']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.crm.blocked', true);
        $this->postJson($url.'/customer', ['expected_revision' => 0])->assertUnprocessable();
        config(['crm.enabled' => false]);
        $lead->update(['phone' => '0901234567']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.crm.blocked', true);
        $this->postJson($url.'/customer', ['expected_revision' => 0])->assertConflict();
        $this->assertDatabaseCount('care_customers', 0);
        $this->assertDatabaseCount('website_lead_events', 0);
    }

    public function test_older_open_request_stays_available_ahead_of_fifty_newer_closed_requests(): void
    {
        [$open, $customerId] = $this->linkedLead();
        $open->refresh();
        for ($i = 0; $i < 50; $i++) {
            $closed = $open->replicate()->fill(['event_id' => (string) Str::uuid(), 'status' => 'COMPLETED']);
            $closed->save();
        }

        $this->getJson('/api/crm/customers/'.$customerId)->assertOk()
            ->assertJsonCount(50, 'data.website_leads')
            ->assertJsonPath('data.website_leads.0.id', $open->id)
            ->assertJsonPath('data.website_leads.0.can_complete', true)
            ->assertJsonPath('data.website_leads.1.id', $closed->id)
            ->assertJsonPath('data.website_leads.1.can_complete', false);
    }

    public function test_consultation_can_complete_only_the_selected_lead_atomically_and_replay_once(): void
    {
        [$first, $customerId] = $this->linkedLead();
        $other = $this->lead('+84901234567');
        $this->postJson('/api/website-leads/'.$other->id.'/customer', ['customer_id' => $customerId, 'expected_revision' => 0])->assertOk();
        $leadUrl = '/api/website-leads/'.$first->id;
        $crm = '/api/crm/customers/'.$customerId;
        $this->patchJson($leadUrl, ['status' => 'IN_PROGRESS', 'note' => 'Ghi chú gốc', 'expected_revision' => 1])->assertOk();
        $this->getJson($crm)->assertOk()->assertJsonCount(2, 'data.website_leads')
            ->assertJsonPath('data.website_leads.1.id', $first->id)
            ->assertJsonPath('data.website_leads.1.status', 'IN_PROGRESS')
            ->assertJsonPath('data.website_leads.1.can_complete', true)
            ->assertJsonPath('data.website_leads.1.revision', 2);

        $input = [...$this->consultation(), 'complete_website_lead_id' => $first->id, 'expected_lead_revision' => 2];
        $activity = $this->postJson($crm.'/activities', $input)->assertCreated()->json('data.id');
        $this->postJson($crm.'/activities', $input)->assertCreated()->assertJsonPath('data.id', $activity);
        $this->postJson($crm.'/activities', [
            ...$input, 'complete_website_lead_id' => $other->id, 'expected_lead_revision' => 1,
        ])->assertConflict();
        $this->assertDatabaseHas('crm_activities', ['id' => $activity, 'kind' => 'CONSULTATION', 'customer_id' => $customerId]);
        $this->assertSame(1, DB::table('crm_activities')->where('kind', 'CONSULTATION')->count());
        $this->assertDatabaseHas('website_lead_events', [
            'website_lead_id' => $first->id, 'revision' => 3, 'actor_user_id' => $this->sale->id,
            'action' => 'UPDATED', 'status' => 'COMPLETED', 'note' => null,
        ]);
        $this->getJson($leadUrl)->assertOk()->assertJsonPath('data.status', 'COMPLETED')
            ->assertJsonPath('data.note', 'Ghi chú gốc')->assertJsonPath('data.revision', 3)
            ->assertJsonCount(3, 'data.history')->assertDontSee($input['result']);
        $this->getJson($crm)->assertOk()->assertJsonPath('data.website_leads.0.can_complete', true)
            ->assertJsonPath('data.website_leads.1.can_complete', false)
            ->assertJsonPath('data.website_leads.1.status', 'COMPLETED');
        $this->assertDatabaseHas('website_leads', ['id' => $other->id, 'status' => 'NEW', 'revision' => 1]);
        $this->assertSame($first->getRawOriginal('mail_payload'), $first->fresh()->getRawOriginal('mail_payload'));
        $this->assertDatabaseCount('user_notifications', 2);
        Http::assertNothingSent();
    }

    public function test_record_without_opt_in_leaves_lead_open_and_invalid_combinations_are_rejected(): void
    {
        [$lead, $id] = $this->linkedLead();
        $url = '/api/crm/customers/'.$id.'/activities';
        $input = $this->consultation();
        $fields = ['complete_website_lead_id' => $lead->id, 'expected_lead_revision' => 1];
        $this->postJson($url, [...$input, 'complete_website_lead_id' => $lead->id])->assertUnprocessable();
        $this->postJson($url, [...$input, 'expected_lead_revision' => 1])->assertUnprocessable();
        $this->postJson($url, [...$input, ...$fields, 'kind' => 'OPPORTUNITY', 'title' => 'B5'])->assertUnprocessable();
        $this->postJson($url, [...$input, ...$fields, 'services' => ['B5', 'B5']])->assertUnprocessable();
        $this->assertDatabaseMissing('crm_activities', ['kind' => 'CONSULTATION']);
        $this->postJson($url, $input)->assertCreated();
        $this->postJson($url, [...$input, ...$fields])->assertConflict();
        $this->assertDatabaseHas('website_leads', ['id' => $lead->id, 'revision' => 1, 'status' => 'NEW']);
        $this->assertDatabaseCount('website_lead_events', 1);
    }

    public function test_stale_mismatched_or_closed_requests_roll_back_the_consultation(): void
    {
        [$lead, $customerId] = $this->linkedLead();
        $other = $this->customer('0901987654');
        $input = [...$this->consultation(), 'complete_website_lead_id' => $lead->id, 'expected_lead_revision' => 1];
        $this->postJson('/api/crm/customers/'.$other.'/activities', $input)->assertConflict();
        $crm = '/api/crm/customers/'.$customerId;
        $this->postJson($crm.'/activities', [...$input, 'expected_lead_revision' => 0])->assertConflict();
        foreach (['NO_INTEREST', 'COMPLETED'] as $status) {
            $lead->update(['status' => $status]);
            $this->getJson($crm)->assertOk()->assertJsonPath('data.website_leads.0.can_complete', false);
            $this->postJson($crm.'/activities', $input)->assertConflict();
            $this->assertDatabaseHas('website_leads', ['id' => $lead->id, 'status' => $status, 'revision' => 1]);
        }
        $this->assertDatabaseMissing('crm_activities', ['kind' => 'CONSULTATION']);
        $this->assertDatabaseCount('website_lead_events', 1);
    }

    public function test_shared_directory_access_does_not_grant_completion_or_bypass_revocation_or_disabled_workflow(): void
    {
        [$lead, $customerId] = $this->linkedLead();
        $input = [...$this->consultation(), 'complete_website_lead_id' => $lead->id, 'expected_lead_revision' => 1];
        $crm = '/api/crm/customers/'.$customerId;
        $this->actingAs($this->member())->getJson($crm)->assertOk()
            ->assertJsonPath('data.can_consult', true)->assertJsonPath('data.website_leads', []);
        $this->postJson($crm.'/activities', $input)->assertNotFound();
        DB::table('role_permissions')->where('role_id', $this->createRole('SALES_STAFF'))
            ->where('permission_id', $this->createPermission('leads.website.receive'))->delete();
        $this->actingAs($this->sale)->getJson($crm)->assertOk()->assertJsonPath('data.website_leads.0.can_complete', false);
        $this->postJson($crm.'/activities', $input)->assertForbidden();
        $this->actingAs($this->member('ADMIN'));
        config(['website_leads.enabled' => false]);
        $this->postJson($crm.'/activities', $input)->assertForbidden();
        $this->assertDatabaseMissing('crm_activities', ['kind' => 'CONSULTATION']);
        $this->assertDatabaseCount('website_lead_events', 1);
        config(['website_leads.enabled' => true]);
        $this->postJson($crm.'/activities', $input)->assertCreated();
        $this->assertDatabaseHas('website_leads', ['id' => $lead->id, 'status' => 'COMPLETED', 'revision' => 2]);
    }

    public function test_pending_website_workflow_schema_blocks_only_opt_in_completion(): void
    {
        [$lead, $customerId] = $this->linkedLead();
        $crm = '/api/crm/customers/'.$customerId;
        (require database_path('migrations/2026_12_18_000000_add_website_lead_workflow.php'))->down();
        $this->getJson($crm)->assertOk()->assertJsonPath('data.website_leads', []);
        $input = $this->consultation();
        $this->postJson($crm.'/activities', [
            ...$input, 'complete_website_lead_id' => $lead->id, 'expected_lead_revision' => 1,
        ])->assertStatus(503);
        $this->assertDatabaseMissing('crm_activities', ['kind' => 'CONSULTATION']);
        $this->postJson($crm.'/activities', $input)->assertCreated();
    }

    private function linkedLead(): array
    {
        $lead = $this->lead();
        $id = $this->actingAs($this->sale)->postJson('/api/website-leads/'.$lead->id.'/customer', ['expected_revision' => 0])
            ->assertOk()->json('data.crm.customer.id');

        return [$lead, $id];
    }

    private function consultation(): array
    {
        return [
            'request_key' => (string) Str::uuid(), 'kind' => 'CONSULTATION',
            'services' => ['Hướng dẫn sử dụng'], 'result' => 'CRM_RESULT_ONLY',
        ];
    }

    private function member(string $role = 'SALES_STAFF'): User
    {
        $user = User::factory()->create();
        $membership = $this->createMembership($user);
        $this->attachRole($membership['membership_id'], $this->createRole($role));

        return $user;
    }

    private function lead(string $phone = '0901234567'): WebsiteLead
    {
        [$lead] = app(WebsiteLeadService::class)->receive([
            'event_id' => (string) Str::uuid(), 'wp_record_id' => 1, 'created_at' => now()->toIso8601String(),
            'name' => 'Khách thử', 'phone' => $phone, 'product_slug' => 'b5', 'product_name' => 'Serum B5', 'is_test' => true,
        ]);

        return $lead;
    }

    private function customer(string $phone): int
    {
        return $this->postJson('/api/crm/customers', [
            'request_key' => (string) Str::uuid(), 'name' => 'Khách đã có', 'channel' => 'PHONE', 'contact' => $phone,
        ])->assertCreated()->json('data.id');
    }
}
