<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\DeliveryAttempt;
use App\Models\Organisation;
use App\Models\PlatformFeature;
use App\Models\User;
use App\Services\BiIntegrationAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class PlatformController extends Controller
{
    public function index(Request $r)
    {
        Gate::authorize('platform');
        $search = $r->validate(['search' => 'nullable|string|max:120', 'status' => 'nullable|in:active,suspended'])['search'] ?? '';

        $bi = app(BiIntegrationAccess::class);

        return Inertia::render('platform', ['organisationPage' => Organisation::where('name', 'like', '%'.$search.'%')->when($r->filled('status'), fn ($q) => $q->where('status', $r->input('status')))->withCount('members')->orderBy('name')->paginate(10)->withQueryString(), 'users' => User::select('id', 'name', 'email', 'email_verified_at', 'is_platform_admin')->latest()->limit(20)->get(), 'stats' => ['organisations' => Organisation::count(), 'users' => User::count(), 'active' => Organisation::where('status', 'active')->count(), 'contacts' => Contact::count(), 'campaigns' => Campaign::count(), 'simulated_attempts' => DeliveryAttempt::where('provider', 'simulation')->count()], 'logs' => AuditLog::latest('id')->limit(15)->get(['id', 'action', 'organisation_id', 'created_at']), 'filters' => ['search' => $search, 'status' => $r->input('status', '')], 'runtime' => ['database' => DB::connection()->getDriverName(), 'queue' => config('queue.default'), 'cache' => config('cache.default'), 'provider' => config('dispatch.provider')], 'features' => ['bi' => ['configured' => $bi->isConfigured(), 'enabled' => $bi->platformEnabled(), 'available' => $bi->isConfigured() && $bi->platformEnabled()]]]);
    }

    public function updateFeatures(Request $r)
    {
        Gate::authorize('platform');
        $data = $r->validate(['bi_enabled' => 'required|boolean']);
        $bi = app(BiIntegrationAccess::class);

        if ($data['bi_enabled'] && ! $bi->isConfigured()) {
            return back()->withErrors(['bi_enabled' => 'BI tools cannot be enabled until this installation has BI access configured and restricted to an authorised organisation.']);
        }

        DB::transaction(function () use ($data) {
            PlatformFeature::updateOrCreate(
                ['key' => 'business_intelligence'],
                ['enabled' => (bool) $data['bi_enabled']],
            );
            AuditLog::record('platform.feature_updated', null, [
                'feature' => 'business_intelligence',
                'enabled' => (bool) $data['bi_enabled'],
            ]);
        });

        return back()->with('success', $data['bi_enabled'] ? 'BI tools are enabled for authorised organisations.' : 'BI tools are disabled for this installation.');
    }

    public function status(Request $r, Organisation $organisation)
    {
        Gate::authorize('platform');
        $data = $r->validate(['status' => 'required|in:active,suspended']);
        DB::transaction(function () use ($organisation, $data) {
            $organisation->status = $data['status'];
            $organisation->save();
            AuditLog::record('organisation.status_updated', $organisation->id, $data);
        });

        return back()->with('success', 'Organisation status updated.');
    }
}
