<?php

namespace App\Services\Mail;

use App\Models\MailMessage;
use App\Models\ReportAutomationCycle;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Bounded, read-only projections; never reconcile, recover, allocate or send. */
final class ReportAutomationMonitor
{
    public const AI_STATES = ['pending', 'waiting_daily', 'running', 'completed', 'partial', 'failed', 'empty', 'unknown'];

    public const MAIL_STATES = ['not_due', 'waiting', 'pending', 'accepted', 'attention', 'expired', 'no_data'];

    public function ready(): bool
    {
        return Schema::hasTable('report_automation_cycles') && Schema::hasTable('report_automation_deliveries') && Schema::hasTable('mail_messages');
    }

    public function listing(int $organization, array $input): array
    {
        $now = CarbonImmutable::now('UTC');
        $ready = $this->ready();
        $personalReady = $ready && Schema::hasTable('personal_weekly_mail_deliveries');
        $base = ['schema_ready' => $ready, 'personal_schema_ready' => $personalReady, 'as_of' => $now->toIso8601String(),
            'timezone' => config('reports.timezone', 'Asia/Ho_Chi_Minh'),
            'automation_enabled' => (bool) config('report_automation.enabled'), 'company_mail_enabled' => (bool) config('report_automation.mail_enabled'),
            'personal_mail_enabled' => (bool) config('report_automation.personal_weekly_mail_enabled'), 'scheduler_mode' => config('report_automation.scheduler_mode')];
        if (! $ready) {
            return [...$base, 'cycles' => [], 'summary' => ['total' => 0, 'ai_attention' => 0, 'mail_attention' => 0, 'expired' => 0], 'meta' => $this->meta(0, 1, 5)];
        }
        // At most 186 rows: two supported kinds per day, a unique period key,
        // and a validated maximum of 93 calendar days. Recipients are aggregated in SQL.
        $cycles = DB::table('report_automation_cycles')->where('organization_id', $organization)->whereIn('kind', ['daily', 'weekly'])
            ->whereBetween('end_date', [$input['start_date'], $input['end_date']])
            ->when(($input['kind'] ?? 'all') !== 'all', fn ($q) => $q->where('kind', $input['kind']))
            ->orderByDesc('end_date')->orderByDesc('id')->get(['id', 'kind', 'end_date', 'actor_user_id', 'analysis_id', 'status', 'mail_status', 'error_code',
                'due_at', 'mail_due_at', 'source_closes_at', 'next_check_at', 'finalized_at', 'updated_at', 'mail_analysis_id', 'mail_frozen_at']);
        $ids = $cycles->pluck('id')->all();
        $company = $this->counts($organization, $ids, 'company', $now);
        $personal = $personalReady ? $this->counts($organization, $ids, 'personal', $now) : collect();
        $analyses = Schema::hasTable('work_report_analyses') ? DB::table('work_report_analyses')->where('organization_id', $organization)
            ->whereIn('id', $cycles->pluck('analysis_id')->merge($cycles->pluck('mail_analysis_id'))->filter()->unique())->get(['id', 'days', 'end_date', 'status'])->keyBy('id') : collect();
        $names = $this->names($organization, $cycles->pluck('actor_user_id')->all());
        $rows = $cycles->map(function ($cycle) use ($analyses, $company, $personal, $personalReady, $names, $now): array {
            $end = CarbonImmutable::parse($cycle->end_date, config('reports.timezone'));
            $period = new ReportAutomationCycle(['kind' => $cycle->kind, 'end_date' => $end->toDateString()]);
            $expires = ReportMailWindow::expiresAt($period);
            $counts = $this->countPayload($company->get($cycle->id));
            $analysis = $analyses->get($cycle->analysis_id);
            $validAnalysis = $analysis && (int) $analysis->days === ($cycle->kind === 'weekly' ? 7 : 1)
                && CarbonImmutable::parse($analysis->end_date)->toDateString() === $end->toDateString();
            $mailAnalysis = $analyses->get($cycle->mail_analysis_id);
            $validMailAnalysis = $mailAnalysis && (int) $mailAnalysis->days === ($cycle->kind === 'weekly' ? 7 : 1)
                && CarbonImmutable::parse($mailAnalysis->end_date)->toDateString() === $end->toDateString();
            $ai = in_array($cycle->status, ['waiting_daily', 'empty'], true) ? $cycle->status
                : ($cycle->analysis_id !== null ? ($validAnalysis ? $analysis->status : 'unknown') : $cycle->status);
            $ai = in_array($ai, self::AI_STATES, true) ? $ai : 'unknown';
            $mail = match (true) {
                $counts['attention'] > 0 => 'attention',
                $counts['total'] > 0 && $counts['accepted'] === $counts['total'] => 'accepted',
                $ai === 'empty' && $counts['total'] === 0 => 'no_data',
                $now->greaterThanOrEqualTo($expires) => 'expired',
                $counts['pending'] > 0 => 'pending',
                CarbonImmutable::parse($cycle->mail_due_at, 'UTC')->greaterThan($now) => 'not_due',
                default => 'waiting',
            };

            return ['id' => (int) $cycle->id, 'kind' => $cycle->kind, 'start_date' => $end->subDays($cycle->kind === 'weekly' ? 6 : 0)->toDateString(), 'end_date' => $end->toDateString(),
                'actor' => ['id' => (string) $cycle->actor_user_id, 'name' => $names->get($cycle->actor_user_id)],
                'analysis_id' => $validAnalysis ? (int) $analysis->id : null, 'ai_status' => $ai, 'mail_status' => $mail,
                'mail_analysis_id' => $validMailAnalysis ? (int) $mailAnalysis->id : null, 'mail_frozen_at' => $this->time($cycle->mail_frozen_at),
                'error_code' => $cycle->error_code, 'company' => $counts,
                'personal' => $personalReady && $cycle->kind === 'weekly' ? $this->countPayload($personal->get($cycle->id)) : null,
                'due_at' => $this->time($cycle->due_at), 'mail_due_at' => $this->time($cycle->mail_due_at), 'expires_at' => $expires->toIso8601String(),
                'source_closes_at' => $this->time($cycle->source_closes_at), 'next_check_at' => $this->time($cycle->next_check_at),
                'finalized_at' => $this->time($cycle->finalized_at), 'updated_at' => $this->time($cycle->updated_at)];
        })->filter(fn ($row) => (($input['ai_status'] ?? 'all') === 'all' || $row['ai_status'] === $input['ai_status'])
            && (($input['mail_status'] ?? 'all') === 'all' || $row['mail_status'] === $input['mail_status']))->values();
        $summary = ['total' => $rows->count(), 'ai_attention' => $rows->whereIn('ai_status', ['partial', 'failed', 'unknown'])->count(),
            'mail_attention' => $rows->where('mail_status', 'attention')->count(), 'expired' => $rows->where('mail_status', 'expired')->count()];
        $meta = $this->meta($rows->count(), (int) ($input['page'] ?? 1), 5);

        return [...$base, 'cycles' => $rows->slice(($meta['page'] - 1) * 5, 5)->values()->all(), 'summary' => $summary, 'meta' => $meta];
    }

    public function recipients(int $organization, int $cycleId, string $audience, int $page): array
    {
        abort_unless($this->ready(), 409, 'REPORT_AUTOMATION_MONITOR_SETUP_REQUIRED');
        $cycle = DB::table('report_automation_cycles')->where('organization_id', $organization)->where('id', $cycleId)->whereIn('kind', ['daily', 'weekly'])->first(['id', 'kind']);
        abort_if($cycle === null, 404);
        if ($audience === 'personal' && (! Schema::hasTable('personal_weekly_mail_deliveries') || $cycle->kind !== 'weekly')) {
            return ['schema_ready' => Schema::hasTable('personal_weekly_mail_deliveries'), 'recipients' => [], 'meta' => $this->meta(0, 1, 20)];
        }
        $now = CarbonImmutable::now('UTC');
        $query = $this->deliveries($organization, [$cycleId], $audience, $now);
        $meta = $this->meta((clone $query)->count(), $page, 20);
        $results = $query->orderBy('d.id')->forPage($meta['page'], 20)->get();
        $names = $this->names($organization, $results->pluck('user_id')->all());
        $users = User::query()->whereIn('id', $results->pluck('user_id'))->whereHas('organizationMemberships', fn ($q) => $q->where('organization_id', $organization))->pluck('email', 'id');
        // Decrypt only this page's validated messages; return the address snapshot, never the body/context.
        $messages = MailMessage::query()->where('organization_id', $organization)->whereIn('id', $results->pluck('valid_message_id')->filter())->get(['id', 'payload'])->keyBy('id');
        $rows = $results->map(function ($row) use ($names, $users, $messages): array {
            $message = $messages->get($row->valid_message_id);

            return ['id' => (int) $row->id, 'user_id' => (string) $row->user_id, 'name' => $names->get($row->user_id),
                'email' => $message !== null ? ($message->payload['to'] ?? null) : $users->get($row->user_id), 'email_source' => $message !== null ? 'snapshot' : 'current',
                'status' => $row->status, 'error_code' => $row->error_code, 'message_id' => $row->valid_message_id,
                'created_at' => $this->time($row->created_at), 'updated_at' => $this->time($row->updated_at),
                'accepted_at' => $this->time($row->accepted_at), 'started_at' => $this->time($row->started_at)];
        });

        return ['schema_ready' => true, 'as_of' => $now->toIso8601String(), 'recipients' => $rows->all(),
            'meta' => $meta];
    }

    private function deliveries(int $organization, array $cycleIds, string $audience, CarbonImmutable $now): Builder
    {
        $personal = $audience === 'personal';
        $recipient = $personal ? 'd.user_id' : 'd.recipient_user_id';
        $query = DB::table(($personal ? 'personal_weekly_mail_deliveries' : 'report_automation_deliveries').' as d')
            ->join('report_automation_cycles as c', 'c.id', '=', 'd.cycle_id')->where('c.organization_id', $organization)->whereIn('c.id', $cycleIds)
            ->when($personal, fn ($q) => $q->whereColumn('d.organization_id', 'c.organization_id')->whereRaw('DATE(d.end_date) = DATE(c.end_date)')->where('c.kind', 'weekly'))
            ->leftJoin('mail_messages as m', function ($join) use ($recipient): void {
                $join->on('m.id', '=', 'd.mail_message_id')->on('m.organization_id', '=', 'c.organization_id')->on('m.recipient_user_id', '=', $recipient)
                    ->on('m.created_by', '=', 'c.actor_user_id')->where('m.kind', 'internal');
            });
        $broken = "((d.mail_message_id IS NOT NULL AND m.id IS NULL) OR (d.mail_message_id IS NULL AND d.status IN ('accepted', 'queued', 'sending', 'unknown', 'failed')))";
        $interrupted = "(m.status = 'sending' AND m.started_at < ?)";
        $cutoff = $now->subMinutes(5)->toDateTimeString();

        return $query->select(['d.id', 'd.cycle_id', "$recipient as user_id", 'm.id as valid_message_id', 'd.created_at', 'd.updated_at', 'm.accepted_at', 'm.started_at'])
            // Normalize string expressions to the connection collation when legacy tables differ.
            ->selectRaw("CASE WHEN $broken THEN 'unknown' WHEN $interrupted THEN 'unknown' ELSE COALESCE(CAST(m.status AS CHAR), CAST(d.status AS CHAR)) END as status", [$cutoff])
            ->selectRaw("CASE WHEN $broken THEN 'MAIL_LINK_UNAVAILABLE' WHEN $interrupted THEN 'PROCESS_INTERRUPTED' WHEN m.id IS NOT NULL THEN CAST(m.error_code AS CHAR) ELSE CAST(d.error_code AS CHAR) END as error_code", [$cutoff]);
    }

    private function counts(int $organization, array $ids, string $audience, CarbonImmutable $now): Collection
    {
        if ($ids === []) {
            return collect();
        }

        return DB::query()->fromSub($this->deliveries($organization, $ids, $audience, $now), 'deliveries')->select('cycle_id')->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN status = 'accepted' THEN 1 ELSE 0 END) as accepted")
            ->selectRaw("SUM(CASE WHEN status IN ('pending', 'queued', 'sending', 'waiting_analysis', 'waiting_mail') THEN 1 ELSE 0 END) as pending")
            ->selectRaw("SUM(CASE WHEN status = 'skipped' OR (status = 'cancelled' AND error_code = ?) THEN 1 ELSE 0 END) as skipped", [ReportMailWindow::EXPIRED])
            ->groupBy('cycle_id')->get()->keyBy('cycle_id');
    }

    private function countPayload(?object $row): array
    {
        $counts = ['total' => (int) ($row->total ?? 0), 'accepted' => (int) ($row->accepted ?? 0), 'pending' => (int) ($row->pending ?? 0), 'skipped' => (int) ($row->skipped ?? 0)];

        return [...$counts, 'attention' => $counts['total'] - $counts['accepted'] - $counts['pending'] - $counts['skipped']];
    }

    private function names(int $organization, array $ids): Collection
    {
        return User::query()->whereIn('id', $ids)->whereHas('organizationMemberships', fn ($q) => $q->where('organization_id', $organization))->pluck('name', 'id');
    }

    private function time(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, 'UTC')->toIso8601String();
    }

    private function meta(int $total, int $page, int $perPage): array
    {
        $last = max(1, (int) ceil($total / $perPage));

        return ['total' => $total, 'page' => min($page, $last), 'last_page' => $last, 'per_page' => $perPage];
    }
}
