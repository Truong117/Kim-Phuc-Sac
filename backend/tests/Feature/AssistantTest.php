<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ReportClock;
use Database\Seeders\AuthorizationSeeder;
use Database\Seeders\OrganizationStructureSeeder;
use Database\Seeders\WebsiteLeadPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AuthorizationFixtures;
use Tests\TestCase;

class AssistantTest extends TestCase
{
    use AuthorizationFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['website_leads.enabled' => true, 'crm.enabled' => true]);
        $this->seed([AuthorizationSeeder::class, OrganizationStructureSeeder::class, WebsiteLeadPermissionSeeder::class]);
    }

    private function viewer(string $role, bool $pilot = false): User
    {
        $user = User::factory()->create();
        $member = $this->createMembership($user, departmentId: DB::table('departments')->where('code', 'MARKETING')->value('id'));
        $id = $this->createRole($role);
        if ($pilot) {
            $this->grantPermission($id, $this->createPermission('ai.assistant.use'), null);
        }
        $this->attachRole($member['membership_id'], $id, true);

        return $user;
    }

    public static function roles(): array
    {
        return [
            ['OWNER', 'progress'], ['ADMIN', 'costs'], ['EXECUTIVE_ASSISTANT', 'history'],
            ['SALES_MANAGER', 'unassigned'], ['SALES_STAFF', 'leads'],
            ['HR_MANAGER', 'report', true], ['DEPARTMENT_MANAGER', 'department', true], ['OFFICE_STAFF', 'today', true],
        ];
    }

    #[DataProvider('roles')]
    public function test_every_visible_topic_is_readable_without_creating_ai_usage(string $role, string $topic, bool $pilot = false): void
    {
        $user = $this->viewer($role, $pilot);
        $this->actingAs($user, 'web');
        $topics = $this->getJson('/api/assistant')->assertOk()->json('topics');
        $this->assertContains($topic, $topics);
        foreach ($topics as $key) {
            $this->getJson('/api/assistant?topic='.$key)->assertOk()->assertJsonStructure(['result', 'at']);
        }
        $this->assertDatabaseCount('ai_usage_records', 0);
        $this->assertDatabaseCount('work_report_analyses', 0);
        if ($role === 'OWNER') {
            $this->assertNotContains('report', $topics);
        }
        if ($role === 'SALES_MANAGER') {
            $this->assertContains('progress', $topics);
            $this->assertNotContains('department', $topics);
        }
    }

    public function test_production_is_excluded_even_if_the_feature_is_enabled(): void
    {
        $owner = $this->viewer('OWNER');
        $this->app['env'] = 'production';
        config(['assistant.enabled' => true]);
        $this->actingAs($owner, 'web')->getJson('/api/assistant')->assertForbidden();
        $this->getJson('/api/navigation')->assertJsonMissing(['ai.assistant']);
    }

    public function test_entry_and_topics_are_server_authorized_and_switchable(): void
    {
        $this->getJson('/api/assistant')->assertUnauthorized();
        foreach (['HR_MANAGER', 'DEPARTMENT_MANAGER', 'OFFICE_STAFF', 'KPS_SPA_ONLY'] as $role) {
            auth()->forgetGuards();
            $this->actingAs($this->viewer($role), 'web')->getJson('/api/assistant')->assertForbidden();
        }
        auth()->forgetGuards();
        $sales = $this->viewer('SALES_STAFF');
        $this->actingAs($sales, 'web');
        foreach (['unassigned', 'history', 'costs', 'progress', 'department'] as $topic) {
            $this->getJson('/api/assistant?topic='.$topic)->assertForbidden();
        }
        $this->getJson('/api/assistant?topic=leads&user_id=2')->assertUnprocessable();
        $this->getJson('/api/assistant?topic=leads&page=-1')->assertUnprocessable();
        $this->postJson('/api/assistant/feedback', ['topic' => 'leads', 'helpful' => true])->assertNoContent();
        $this->postJson('/api/assistant/feedback', ['topic' => 'leads', 'helpful' => true, 'text' => 'secret'])->assertUnprocessable();
        $this->postJson('/api/assistant/feedback', ['topic' => 'costs', 'helpful' => true])->assertForbidden();
        config(['assistant.disabled' => ['leads']]);
        $this->getJson('/api/assistant?topic=leads')->assertForbidden();
        foreach ([['assistant.users' => ['999999']], ['assistant.users' => ['*'], 'assistant.enabled' => false]] as $settings) {
            config($settings);
            $this->getJson('/api/assistant')->assertForbidden();
            $this->getJson('/api/navigation')->assertJsonMissing(['ai.assistant']);
        }
    }

    public function test_task_pagination_excludes_completed_and_other_assignees(): void
    {
        $user = $this->viewer('OFFICE_STAFF', true);
        $other = $this->viewer('OFFICE_STAFF');
        $org = DB::table('organizations')->where('code', 'KPS')->value('id');
        $today = app(ReportClock::class)->now();
        for ($i = 1; $i <= 26; $i++) {
            DB::table('tasks')->insert(['organization_id' => $org, 'creator_id' => $user->id,
                'assignee_id' => $i === 26 ? $other->id : $user->id, 'title' => 'Task '.$i,
                'priority' => 'NORMAL', 'status' => $i === 25 ? 'COMPLETED' : 'TODO',
                'due_date' => ($i === 24 ? $today->subDay() : $today)->toDateString()]);
        }
        $this->actingAs($user, 'web')->getJson('/api/assistant?topic=today&page=2')->assertOk()
            ->assertJsonPath('result.total', 23)->assertJsonCount(8, 'result.rows');
        $this->getJson('/api/assistant?topic=overdue')->assertOk()->assertJsonPath('result.total', 1)
            ->assertJsonPath('result.rows.0.label', 'Task 24');
    }

    public function test_leads_respect_assignment_order_reassignment_and_private_fields(): void
    {
        $sales = $this->viewer('SALES_STAFF');
        $other = $this->viewer('SALES_STAFF');
        $manager = $this->viewer('SALES_MANAGER');
        $org = DB::table('organizations')->where('code', 'KPS')->value('id');
        foreach ([116, 128, 124, 130, 132, 135, 136] as $id) {
            DB::table('website_leads')->insert(['id' => $id, 'organization_id' => $org, 'source' => 'wordpress',
                'event_id' => Str::uuid()->toString(), 'wp_record_id' => $id, 'payload_hash' => str_repeat('a', 64),
                'name' => 'Private name', 'phone' => '0123456789', 'product_name' => 'Cream', 'product_slug' => 'cream',
                'consent' => true, 'is_test' => $id === 130, 'submitted_at' => now()->startOfDay()->addMinutes($id),
                'mail_payload' => 'secret', 'note' => 'Private note', 'status' => match ($id) {
                    116,135 => 'IN_PROGRESS',136 => 'COMPLETED',default => 'NEW'
                },
                'assignee_user_id' => $id >= 132 ? null : $sales->id]);
        }
        $this->actingAs($sales, 'web')->getJson('/api/assistant?topic=leads')->assertOk()
            ->assertJsonPath('result.total', 2)->assertJsonPath('result.rows.0.label', 'TV-000124')
            ->assertDontSee('Private')->assertDontSee('0123456789')->assertDontSee('secret');
        DB::table('website_leads')->where('id', 124)->update(['assignee_user_id' => $other->id]);
        $this->getJson('/api/assistant?topic=leads')->assertJsonPath('result.total', 1)->assertDontSee('TV-000124');
        auth()->forgetGuards();
        $this->actingAs($manager, 'web')->getJson('/api/assistant?topic=unassigned')->assertOk()
            ->assertJsonPath('result.total', 2)->assertJsonPath('result.rows.0.label', 'TV-000132');
    }
}
