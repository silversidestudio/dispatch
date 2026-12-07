<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateDataExport;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\DataExport;
use App\Models\MailingList;
use App\Models\Organisation;
use App\Models\Suppression;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DataExportController extends Controller
{
    public function contacts(Request $request, Organisation $organisation)
    {
        Gate::authorize('manageCampaigns', $organisation);
        $data = $request->validate([
            'ids' => 'sometimes|array|min:1|max:500',
            'ids.*' => 'integer',
            'all_matching' => 'sometimes|boolean',
            'search' => 'nullable|string|max:120',
            'eligibility' => 'nullable|string|max:40',
            'view' => 'nullable|in:active,archived,trash',
            'rows_per_file' => ['required', 'integer', 'in:5000,10000,25000'],
        ]);
        $allMatching = (bool) ($data['all_matching'] ?? false);
        abort_unless($allMatching || ! empty($data['ids']), 422, 'Select contacts or choose all matching contacts before exporting.');

        $filters = [
            'all_matching' => $allMatching,
            'ids' => array_values(array_unique($data['ids'] ?? [])),
            'max_id' => Contact::where('organisation_id', $organisation->id)->max('id') ?? 0,
            'search' => $data['search'] ?? null,
            'eligibility' => $data['eligibility'] ?? null,
            'view' => $data['view'] ?? 'active',
        ];
        if (! $allMatching) {
            $query = Contact::where('organisation_id', $organisation->id)
                ->whereIn('id', $filters['ids']);
            abort_unless($query->count() === count($filters['ids']), 404);
        }

        return $this->queue($request, $organisation, 'contacts', null, $filters, (int) $data['rows_per_file']);
    }

    public function mailingList(Request $request, Organisation $organisation, MailingList $list)
    {
        Gate::authorize('manageCampaigns', $organisation);
        abort_unless($list->organisation_id === $organisation->id, 404);
        $data = $request->validate([
            'ids' => 'sometimes|array|min:1|max:500',
            'ids.*' => 'integer',
            'all_matching' => 'sometimes|boolean',
            'search' => 'nullable|string|max:120',
            'rows_per_file' => ['required', 'integer', 'in:5000,10000,25000'],
        ]);
        $allMatching = (bool) ($data['all_matching'] ?? false);
        abort_unless($allMatching || ! empty($data['ids']), 422, 'Select contacts or choose all matching list members before exporting.');
        $ids = array_values(array_unique($data['ids'] ?? []));
        if (! $allMatching) {
            $count = Contact::where('organisation_id', $organisation->id)->whereIn('id', $ids)
                ->whereHas('lists', fn ($query) => $query->where('mailing_lists.id', $list->id))->count();
            abort_unless($count === count($ids), 404);
        }

        return $this->queue($request, $organisation, 'mailing-list', $list, [
            'all_matching' => $allMatching,
            'ids' => $ids,
            'max_id' => Contact::where('organisation_id', $organisation->id)->max('id') ?? 0,
            'search' => $data['search'] ?? null,
            'list_name' => $list->name,
        ], (int) $data['rows_per_file']);
    }

    public function suppressions(Request $request, Organisation $organisation)
    {
        Gate::authorize('manageCampaigns', $organisation);
        $data = $request->validate([
            'search' => 'nullable|string|max:120',
            'reason' => 'nullable|string|max:40',
            'rows_per_file' => ['required', 'integer', 'in:5000,10000,25000'],
        ]);

        return $this->queue($request, $organisation, 'suppressed-addresses', null, [
            'search' => $data['search'] ?? null,
            'reason' => $data['reason'] ?? null,
            'max_id' => Suppression::where('organisation_id', $organisation->id)->max('id') ?? 0,
        ], (int) $data['rows_per_file']);
    }

    public function download(Request $request, Organisation $organisation, DataExport $export)
    {
        Gate::authorize('manageCampaigns', $organisation);
        abort_unless($export->organisation_id === $organisation->id && $export->user_id === $request->user()->id, 404);
        abort_unless($export->status === 'completed' && $export->file_path && $export->expires_at?->isFuture(), 404);
        abort_unless(Storage::disk('local')->exists($export->file_path), 404);

        AuditLog::record('data_export.downloaded', $organisation->id, ['export_id' => $export->id, 'source' => $export->source]);

        return Storage::disk('local')->download($export->file_path, $export->file_name, ['Content-Type' => 'application/zip']);
    }

    public function recentFor(Organisation $organisation): array
    {
        return DataExport::where('organisation_id', $organisation->id)
            ->where('user_id', auth()->id())
            ->latest('id')->limit(10)->get([
                'id', 'source', 'status', 'total_rows', 'processed_rows', 'file_name', 'failure_reason', 'created_at', 'expires_at',
            ])->map(fn (DataExport $export) => [
                'id' => $export->id,
                'source' => $export->source,
                'status' => $export->status,
                'total_rows' => $export->total_rows,
                'processed_rows' => $export->processed_rows,
                'file_name' => $export->file_name,
                'failure_reason' => $export->failure_reason,
                'created_at' => $export->created_at,
                'expires_at' => $export->expires_at,
            ])->all();
    }

    private function queue(Request $request, Organisation $organisation, string $source, ?MailingList $list, array $filters, int $rowsPerFile)
    {
        $label = match ($source) {
            'mailing-list' => 'mailing-list-'.Str::slug($list?->name ?? 'list'),
            'suppressed-addresses' => 'suppressed-addresses',
            default => 'contacts',
        };
        $export = DataExport::create([
            'organisation_id' => $organisation->id,
            'user_id' => $request->user()->id,
            'source' => $source,
            'mailing_list_id' => $list?->id,
            'filters' => $filters,
            'rows_per_file' => $rowsPerFile,
            'status' => 'queued',
            'file_name' => $label.'-'.now()->format('Y-m-d-His').'.zip',
        ]);
        AuditLog::record('data_export.queued', $organisation->id, [
            'export_id' => $export->id,
            'source' => $source,
            'mailing_list_id' => $list?->id,
            'selection' => ($filters['all_matching'] ?? true) ? 'matching' : 'selected',
        ]);
        GenerateDataExport::dispatch($export->id);

        return back()->with('success', 'Export queued. This page will update when the ZIP is ready to download. The link is available for seven days.');
    }
}
