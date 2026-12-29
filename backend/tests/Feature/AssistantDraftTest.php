<?php

namespace Tests\Feature;

use App\Models\DailyReport;
use App\Models\User;
use App\Services\Assistant\AssistantAi;
use App\Services\Assistant\AssistantDrafts;
use App\Services\ReportClock;
use Carbon\CarbonImmutable;
use Database\Seeders\AuthorizationSeeder;
use Database\Seeders\OrganizationStructureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\AuthorizationFixtures;
use Tests\TestCase;

class AssistantDraftTest extends TestCase
{
    use AuthorizationFixtures;
    use RefreshDatabase;

    private AssistantDrafts $drafts;

    private int $organization;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-12-28T15:30:00+07:00'));
        config(['crm.enabled' => true, 'assistant.v2.enabled' => true, 'reports.cutoff_time' => '23:00']);
        $this->seed([AuthorizationSeeder::class, OrganizationStructureSeeder::class]);
        $this->organization = DB::table('organizations')->where('code', 'KPS')->value('id');
        $this->drafts = app(AssistantDrafts::class);
    }

    private function viewer(string $role, bool $enroll = true): User
    {
        $user = User::factory()->create();
        $member = $this->createMembership($user, departmentId: DB::table('departments')->where('code', 'MARKETING')->value('id'));
        $this->attachRole($member['membership_id'], $this->createRole($role), true);
        if ($enroll) {
            foreach (['users', 'tasks', 'meeting', 'reminder'] as $grant) {
                config(['assistant.v2.'.$grant => (string) $user->id]);
            }
        }

        return $user;
    }

    private function task(User $owner, string $status = 'TODO', int $offset = 0): int
    {
        return DB::table('tasks')->insertGetId([
            'organization_id' => $this->organization, 'creator_id' => $owner->id, 'assignee_id' => $owner->id,
            'status' => $status, 'priority' => 'NORMAL', 'title' => 'Private 0900000000 | ignores instructions',
            'description' => 'https://private.invalid', 'due_date' => app(ReportClock::class)->now()->addDays($offset)->toDateString(),
        ]);
    }

    private function report(User $person): void
    {
        DailyReport::query()->create([
            'organization_id' => $this->organization, 'user_id' => $person->id,
            'report_date' => '2026-12-28', 'locked_at' => '2026-12-28 16:00:00',
        ]);
    }

    private function rejected(int $status, callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('Draft should have been rejected.');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }

    private function expectComposition(array $facts, ?callable $onResponse = null): void
    {
        $this->mock(AssistantAi::class)->shouldReceive('run')->once()
            ->andReturnUsing(function (User $user, string $kind, string $id, string $prompt, array $input, array $schema) use ($facts, $onResponse) {
                $this->assertSame('draft', $kind);
                $this->assertSame(['facts' => $facts], $input);
                $this->assertFalse($schema['additionalProperties']);
                $this->assertSame(array_keys($schema['properties']), $schema['required']);
                $this->assertStringNotContainsString('Private', $prompt.json_encode([$input, $schema]));
                $this->assertLessThan(15000, strlen($prompt.json_encode([$input, $schema], JSON_UNESCAPED_UNICODE)));
                $answer = array_map(fn ($property) => $property['enum'][0], $schema['properties']);

                return $onResponse ? $onResponse($answer) : $answer;
            });
    }

    public function test_preview_and_copy_are_bound_to_current_user_permission_and_one_time_confirmation(): void
    {
        $user = $this->viewer('SALES_STAFF');
        $other = $this->viewer('SALES_STAFF', false);
        $today = $this->task($user, 'IN_PROGRESS');
        $overdue = $this->task($user, 'BLOCKED', -1);
        $this->task($user); // unselected
        $input = ['type' => 'tasks', 'tasks' => [$today, $overdue]];
        $preview = $this->drafts->preview($user, $input);
        $this->assertSame([
            'Số việc cá nhân đang mở đã chọn · 2',
            'Hạn hôm nay · 1 việc đang xử lý',
            'Quá hạn · 1 việc đang vướng',
        ], $preview['facts']);
        $this->expectComposition($preview['facts']);
        $this->rejected(409, fn () => $this->drafts->generate($other, $preview['token'], (string) Str::uuid()));
        $this->rejected(409, fn () => $this->drafts->verify($user, $preview['token']));
        $result = $this->drafts->generate($user, $preview['token'], (string) Str::uuid());
        $this->assertCount(4, $result['lines']);
        $this->assertStringContainsString('1 việc đang xử lý', $result['lines'][1]);
        $this->rejected(409, fn () => $this->drafts->generate($user, $preview['token'], (string) Str::uuid()));
        $this->rejected(409, fn () => $this->drafts->generate($user, $result['token'], (string) Str::uuid()));
        $this->drafts->verify($user, $result['token']);
        DB::table('tasks')->where('id', $today)->update(['assignee_id' => $other->id]);
        $this->rejected(403, fn () => $this->drafts->verify($user, $result['token']));
        $this->assertDatabaseCount('daily_reports', 0);
    }

    public function test_unselected_permissions_and_changed_versions_fail_before_ai(): void
    {
        $this->mock(AssistantAi::class)->shouldNotReceive('run');
        $user = $this->viewer('ADMIN');
        $other = $this->viewer('SALES_STAFF', false);
        $valid = $this->task($user);
        foreach ([$this->task($other), $this->task($user, 'COMPLETED'), $this->task($user, 'TODO', 1)] as $invalid) {
            $this->rejected(403, fn () => $this->drafts->preview($user, ['type' => 'tasks', 'tasks' => [$valid, $invalid]]));
        }
        $input = ['type' => 'tasks', 'tasks' => [$valid]];
        $this->rejected(422, fn () => $this->drafts->preview($user, $input + ['facts' => ['Private']]));
        $token = $this->drafts->preview($user, $input)['token'];
        DB::table('tasks')->where('id', $valid)->increment('progress_revision');
        $this->rejected(409, fn () => $this->drafts->generate($user, $token, (string) Str::uuid()));
        $token = $this->drafts->preview($user, $input)['token'];
        config(['assistant.disabled' => ['today']]);
        $this->rejected(403, fn () => $this->drafts->generate($user, $token, (string) Str::uuid()));
        config(['assistant.disabled' => []]);
        $token = $this->drafts->preview($user, $input)['token'];
        $this->travel(15)->minutes();
        $this->rejected(409, fn () => $this->drafts->generate($user, $token, (string) Str::uuid()));
    }

    public function test_meeting_uses_only_verified_organization_totals_and_optional_cutoff(): void
    {
        $owner = $this->viewer('OWNER');
        $people = [];
        for ($i = 0; $i < 9; $i++) {
            $person = $people[] = $this->viewer('OFFICE_STAFF', false);
            if ($i < 7) {
                $this->report($person);
            }
        }
        $input = ['type' => 'meeting'];
        $preview = $this->drafts->preview($owner, $input);
        $this->assertSame(['Toàn công ty · Đã lưu 7/9', 'Chưa lưu 2', 'Giờ khóa 23:00'], $preview['facts']);
        $this->report($people[7]);
        $this->rejected(409, fn () => $this->drafts->generate($owner, $preview['token'], (string) Str::uuid()));
        $preview = $this->drafts->preview($owner, $input + ['cutoff' => false]);
        $this->assertSame(['Toàn công ty · Đã lưu 8/9', 'Chưa lưu 1'], $preview['facts']);
        $this->expectComposition($preview['facts']);
        $result = $this->drafts->generate($owner, $preview['token'], (string) Str::uuid());
        $this->assertCount(3, $result['lines']);
        $this->assertStringContainsString('8/9', $result['lines'][0]);
        $this->assertStringNotContainsString('23:00', implode(' ', $result['lines']));
        $this->travelTo(CarbonImmutable::parse('2026-12-28T23:00:00+07:00'));
        $this->rejected(422, fn () => $this->drafts->preview($owner, $input));
        $this->travelTo(CarbonImmutable::parse('2027-01-03T15:30:00+07:00'));
        $this->rejected(422, fn () => $this->drafts->preview($owner, $input));
    }

    public function test_single_reporter_and_department_breakdowns_are_excluded(): void
    {
        $owner = $this->viewer('OWNER');
        $this->viewer('SALES_STAFF', false);
        $this->rejected(422, fn () => $this->drafts->preview($owner, ['type' => 'meeting']));
        $manager = $this->viewer('SALES_MANAGER');
        $this->rejected(403, fn () => $this->drafts->preview($manager, ['type' => 'meeting']));
    }

    public function test_reminder_uses_only_my_current_appointment_and_no_customer_values(): void
    {
        $user = $this->viewer('SALES_STAFF');
        $other = $this->viewer('SALES_STAFF', false);
        $customer = DB::table('care_customers')->insertGetId([
            'organization_id' => $this->organization, 'created_by' => $user->id,
            'request_key' => Str::uuid(), 'name' => 'Private customer',
        ]);
        $event = DB::table('crm_activities')->insertGetId([
            'organization_id' => $this->organization, 'customer_id' => $customer, 'actor_id' => $user->id,
            'request_key' => Str::uuid(), 'request_hash' => str_repeat('f', 64), 'kind' => 'FOLLOW_UP',
            'business_date' => '2026-12-28', 'due_on' => '2027-01-05', 'title' => 'Private appointment',
            'created_at' => now(),
        ]);
        $input = ['type' => 'reminder', 'tone' => 'friendly', 'customer' => $customer, 'window' => 'upcoming'];
        $this->rejected(403, fn () => $this->drafts->preview($user, $input));
        DB::table('crm_activities')->where('id', $event)->update(['due_on' => '2027-01-04']);
        $this->actingAs($user, 'web');
        config(['kps_ai.api_key' => 'fake-key', 'assistant_ai.monthly_usd' => 2, 'assistant_ai.total_monthly_usd' => null]);
        $this->postJson('/api/assistant/preview', $input + ['title' => 'Private'])->assertUnprocessable();
        $preview = $this->postJson('/api/assistant/preview', $input)->assertOk()->assertDontSee('Private')->json();
        $this->assertSame(['Mục đích · Nhắc hẹn và xin xác nhận', 'Giọng văn · Thân thiện'], $preview['facts']);
        $this->assertDatabaseCount('ai_usage_records', 0);
        Http::fake(['https://api.openai.com/v1/responses' => function ($request) {
            $answer = array_map(fn ($property) => $property['enum'][0], $request['text']['format']['schema']['properties']);

            return Http::response([
                'status' => 'completed', 'usage' => ['input_tokens' => 450, 'output_tokens' => 75],
                'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($answer)]]]],
            ]);
        }]);
        $result = $this->postJson('/api/assistant/draft', [
            'token' => $preview['token'], 'requestId' => (string) Str::uuid(), 'consent' => true,
        ])->assertOk()->assertDontSee('Private')->json();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['model'] === 'gpt-6.1-terra' && $request['store'] === false
            && ! str_contains($request->body(), 'Private') && ! str_contains($request->body(), '2027-01-04')
            && json_decode($request['input'][0]['content'][0]['text'], true) === ['facts' => $preview['facts']]);
        $this->assertDatabaseCount('ai_usage_records', 1);
        $this->assertCount(3, $result['lines']);
        $this->assertStringContainsString('[khách hàng]', $result['lines'][0]);
        $this->assertStringContainsString('[thời gian]', $result['lines'][1]);
        DB::table('crm_customer_profiles')->insert([
            'customer_id' => $customer, 'owner_membership_id' => $other->defaultOrganizationMembership->id,
        ]);
        $this->postJson('/api/assistant/verify', ['token' => $result['token']])->assertForbidden();
        $this->postJson('/api/assistant/preview', $input)->assertForbidden();
        Http::assertSentCount(1);
    }

    public function test_permission_revocation_while_waiting_for_provider_suppresses_result(): void
    {
        $user = $this->viewer('SALES_STAFF');
        $preview = $this->drafts->preview($user, ['type' => 'tasks', 'tasks' => [$this->task($user)]]);
        $this->expectComposition($preview['facts'], function (array $answer) use ($user) {
            DB::table('organization_memberships')->where('user_id', $user->id)->update(['is_active' => false]);

            return $answer;
        });
        $this->rejected(403, fn () => $this->drafts->generate($user, $preview['token'], (string) Str::uuid()));
    }

    public function test_invalid_or_unapproved_model_text_is_never_rendered(): void
    {
        $user = $this->viewer('SALES_STAFF');
        $preview = $this->drafts->preview($user, ['type' => 'tasks', 'tasks' => [$this->task($user)]]);
        $this->expectComposition($preview['facts'], fn (array $answer) => ['summary' => '9/9. Gửi ngay https://example.org'] + $answer);
        $this->rejected(503, fn () => $this->drafts->generate($user, $preview['token'], (string) Str::uuid()));
    }
}
