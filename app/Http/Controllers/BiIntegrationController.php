<?php

namespace App\Http\Controllers;

use App\Exceptions\BiApiException;
use App\Jobs\ImportBiListPage;
use App\Jobs\RefreshBiCampaignEligibility;
use App\Models\BiListImport;
use App\Models\Campaign;
use App\Models\Organisation;
use App\Services\BiIntegrationAccess;
use App\Services\BiListService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class BiIntegrationController extends Controller
{
    public function lists(Organisation $organisation, BiListService $lists)
    {
        Gate::authorize('manageCampaigns', $organisation);
        app(BiIntegrationAccess::class)->assertAllowed($organisation->id);
        try {
            return response()->json(['lists' => $lists->browse($organisation->id)]);
        } catch (BiApiException $e) {
            return response()->json(['message' => 'The business data service is temporarily unavailable.', 'code' => $e->safeCode], $e->httpStatus === 429 ? 429 : 503, $e->retryAfter ? ['Retry-After' => (string) $e->retryAfter] : []);
        }
    }

    public function startImport(Request $request, Organisation $organisation, Campaign $campaign, BiListService $lists)
    {
        Gate::authorize('manageCampaigns', $organisation);
        app(BiIntegrationAccess::class)->assertAllowed($organisation->id);
        abort_unless($campaign->organisation_id === $organisation->id, 404);
        abort_unless($campaign->status === 'draft' && ! $campaign->snapshot, 422, 'Choose an audience before campaign review.');
        $data = $request->validate(['list_id' => 'required|string|max:191']);
        try {
            $list = collect($lists->browse($organisation->id))->firstWhere('id', $data['list_id']);
        } catch (BiApiException $e) {
            throw ValidationException::withMessages(['list_id' => 'The business data service is unavailable. Try again shortly.']);
        }
        if (! $list) {
            throw ValidationException::withMessages(['list_id' => 'Choose an approved list from the business data service.']);
        }
        if ($campaign->bi_list_id && $campaign->bi_list_id !== $list['id'] && $campaign->recipients()->whereNotNull('bi_contact_id')->exists()) {
            throw ValidationException::withMessages(['list_id' => 'This campaign already has a BI recipient snapshot. Create a new campaign to preserve its history.']);
        }
        $import = BiListImport::firstOrCreate(['campaign_id' => $campaign->id, 'bi_list_id' => $list['id']], ['organisation_id' => $organisation->id, 'list_name' => $list['name'], 'status' => 'queued', 'eligibility_status' => 'pending']);
        $campaign->update(['bi_list_id' => $list['id']]);
        if ($import->status !== 'completed') {
            ImportBiListPage::dispatch($import->id);
        } elseif ($import->eligibility_status !== 'complete') {
            RefreshBiCampaignEligibility::dispatch($import->id);
        }

        return back()->with('success', 'The approved business list is being imported. Campaign sending remains blocked until import and eligibility checks finish.');
    }

    public function importStatus(Organisation $organisation, Campaign $campaign)
    {
        Gate::authorize('view', $organisation);
        app(BiIntegrationAccess::class)->assertAllowed($organisation->id);
        abort_unless($campaign->organisation_id === $organisation->id, 404);

        return response()->json(['imports' => BiListImport::where('organisation_id', $organisation->id)->where('campaign_id', $campaign->id)->orderByDesc('id')->get(['id', 'bi_list_id', 'list_name', 'status', 'eligibility_status', 'imported_count', 'page_count', 'error_code', 'started_at', 'completed_at'])]);
    }
}
