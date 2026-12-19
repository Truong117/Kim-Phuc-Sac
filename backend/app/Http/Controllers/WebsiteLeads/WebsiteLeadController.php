<?php

namespace App\Http\Controllers\WebsiteLeads;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WebsiteLead;
use App\Services\WebsiteLeads\WebsiteLeadAccess;
use App\Services\WebsiteLeads\WebsiteLeadService;
use App\Services\WebsiteLeads\WebsiteLeadWorkflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class WebsiteLeadController extends Controller
{
    public function capabilities(Request $request, WebsiteLeadAccess $access): JsonResponse
    {
        $enabled = config('website_leads.enabled') && Schema::hasTable('website_leads') && Schema::hasTable('website_lead_routes');
        /** @var User $user */
        $user = $request->user();
        $view = $enabled && $access->allowed($user, 'view');
        $manage = $view && $access->allowed($user, 'manage');
        $ready = $view && $access->workflowReady();

        return response()->json(['data' => [
            'enabled' => $enabled,
            'can_view' => $view,
            'can_manage' => $manage,
            'can_receive' => $view && $access->allowed($user, 'receive'),
            'workflow_ready' => $ready,
            'new_count' => $view ? $access->visible($user)->where('status', 'NEW')->count() : 0,
            'assignees' => $manage && $ready ? $access->internalAssignees()->orderBy('name')->get()
                ->map(fn (User $assignee) => [...$access->userData($assignee), 'mail_eligible' => $access->emailAllowed($assignee)]) : [],
        ]]);
    }

    public function index(Request $request, WebsiteLeadAccess $access, WebsiteLeadService $service): JsonResponse
    {
        $query = $access->visible($request->user());
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'status' => ['nullable', Rule::in(WebsiteLead::STATUSES)],
            'assignee_id' => ['nullable', 'integer', 'min:0'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $newCount = (clone $query)->where('status', 'NEW')->count();
        if (isset($data['assignee_id'])) {
            abort_unless($access->allowed($request->user(), 'manage'), 403);
            $assigneeId = (int) $data['assignee_id'];
            $query->where('assignee_user_id', $assigneeId === 0 ? null : $assigneeId);
        }
        if (isset($data['status'])) {
            $query->where('status', $data['status']);
        }
        if (isset($data['q'])) {
            $query->where(function (Builder $search) use ($data): void {
                $term = trim($data['q']);
                $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $search->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("phone LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("product_name LIKE ? ESCAPE '!'", [$pattern]);
                if (preg_match('/^(?:TV-)?([0-9]+)$/i', $term, $matches)) {
                    $search->orWhere('id', (int) $matches[1]);
                }
            });
        }
        $page = $query->with('assignee')->latest('id')->paginate(5);

        return response()->json(['data' => $page->getCollection()->map(fn ($lead) => $service->data($lead)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(),
                'total' => $page->total(), 'new_count' => $newCount]]);
    }

    public function show(Request $request, int $id, WebsiteLeadWorkflow $workflow): JsonResponse
    {
        return response()->json(['data' => $workflow->detail($request->user(), $id)]);
    }

    public function update(Request $request, int $id, WebsiteLeadWorkflow $workflow): JsonResponse
    {
        $data = $request->validate([
            'assignee_user_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['required_without:assignee_user_id', 'missing_with:assignee_user_id', Rule::in(WebsiteLead::STATUSES)],
            'note' => ['missing_with:assignee_user_id', 'nullable', 'string', 'max:5000'],
            'expected_revision' => ['sometimes', 'integer', 'min:0'],
        ]);
        $workflow->update($request->user(), $id, $data);

        return $this->show($request, $id, $workflow);
    }

    public function customer(Request $request, int $id, WebsiteLeadWorkflow $workflow): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => ['sometimes', 'integer', 'min:1'],
            'name' => ['nullable', 'string', 'max:200'],
            'expected_revision' => ['sometimes', 'integer', 'min:0'],
        ]);
        $workflow->customer($request->user(), $id, $data);

        return $this->show($request, $id, $workflow);
    }
}
