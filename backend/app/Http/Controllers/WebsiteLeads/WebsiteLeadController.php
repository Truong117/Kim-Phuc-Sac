<?php

namespace App\Http\Controllers\WebsiteLeads;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\WebsiteLeads\WebsiteLeadAccess;
use App\Services\WebsiteLeads\WebsiteLeadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class WebsiteLeadController extends Controller
{
    public function capabilities(Request $request, WebsiteLeadAccess $access): JsonResponse
    {
        $enabled = config('website_leads.enabled') && Schema::hasTable('website_leads') && Schema::hasTable('website_lead_routes');
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => ['enabled' => (bool) $enabled, 'can_view' => $enabled && $access->allowed($user, 'view'),
            'can_manage' => $enabled && $access->allowed($user, 'manage'), 'can_receive' => $enabled && $access->allowed($user, 'receive')]]);
    }

    public function index(Request $request, WebsiteLeadAccess $access, WebsiteLeadService $service): JsonResponse
    {
        $page = $access->visible($request->user())->with('assignee')->latest('id')->paginate(20);

        return response()->json(['data' => $page->getCollection()->map(fn ($lead) => $service->data($lead)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]]);
    }

    public function show(Request $request, int $id, WebsiteLeadAccess $access, WebsiteLeadService $service): JsonResponse
    {
        return response()->json(['data' => $service->data($access->visible($request->user())->with('assignee')->findOrFail($id))]);
    }

    public function update(Request $request, int $id, WebsiteLeadAccess $access, WebsiteLeadService $service): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'in:NEW,IN_PROGRESS,COMPLETED'], 'note' => ['sometimes', 'nullable', 'string', 'max:5000']]);
        $lead = $access->visible($request->user())->findOrFail($id);
        abort_unless($access->allowed($request->user(), 'manage') || ((int) $lead->assignee_user_id === (int) $request->user()->id && $access->allowed($request->user(), 'receive')), 403);
        $lead->fill($data)->save();

        return response()->json(['data' => $service->data($lead->load('assignee'))]);
    }
}
