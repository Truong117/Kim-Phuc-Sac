<?php

namespace App\Http\Controllers\WebsiteLeads;

use App\Http\Controllers\Controller;
use App\Models\WebsiteLead;
use App\Services\WebsiteLeads\WebsiteLeadAccess;
use App\Services\WebsiteLeads\WebsiteLeadMailer;
use App\Services\WebsiteLeads\WebsiteLeadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WordPressLeadController extends Controller
{
    public function status(WebsiteLeadService $service): JsonResponse
    {
        return response()->json(['data' => $service->status()]);
    }

    public function configure(Request $request, WebsiteLeadService $service): JsonResponse
    {
        $data = $request->validate(['assignee_user_id' => ['required', 'integer', 'min:1'], 'expected_revision' => ['required', 'integer', 'min:0']]);

        return response()->json(['data' => $service->configure((int) $data['assignee_user_id'], (int) $data['expected_revision'])]);
    }

    public function receive(Request $request, WebsiteLeadService $service): JsonResponse
    {
        $data = $request->validate(['schema_version' => ['required', 'integer', 'in:1'], 'event_id' => ['required', 'uuid'],
            'wp_record_id' => ['required', 'integer', 'min:1'], 'created_at' => ['required', 'date', 'before_or_equal:'.now()->addMinutes(5)->toIso8601String()],
            'name' => ['required', 'string', 'min:2', 'max:100', 'not_regex:/[\x00-\x1f\x7f]/'],
            'phone' => ['required', 'string', 'regex:/^\+?[0-9]{9,15}$/D'],
            'product_slug' => ['required', 'string', 'max:200'], 'product_name' => ['required', 'string', 'max:255', 'not_regex:/[\x00-\x1f\x7f]/'],
            'consent' => ['required', 'accepted'], 'is_test' => ['required', 'boolean']]);
        abort_unless($data['consent'] === true && is_bool($data['is_test']), 422, 'INVALID_CONSENT');
        $data['schema_version'] = (int) $data['schema_version'];
        $data['wp_record_id'] = (int) $data['wp_record_id'];
        [$lead, $created] = $service->receive($data);

        return response()->json(['data' => $service->data($lead, true)], $created ? 201 : 200);
    }

    public function receipts(Request $request, WebsiteLeadService $service, WebsiteLeadAccess $access): JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'max:20'], 'ids.*' => ['required', 'integer', 'min:1']]);
        $leads = WebsiteLead::query()->where('organization_id', $access->organization()->id)->where('source', config('website_leads.source'))
            ->whereIn('id', $data['ids'])->get();

        return response()->json(['data' => $leads->map(fn ($lead) => $service->data($lead, true))->values()]);
    }

    public function process(WebsiteLeadMailer $mailer): JsonResponse
    {
        return response()->json(['data' => ['processed' => $mailer->processPending(1)]]);
    }
}
