<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessSuppressionImport;
use App\Http\Controllers\DataExportController;
use App\Models\AuditLog;
use App\Models\Organisation;
use App\Models\Suppression;
use App\Models\SuppressionImport;
use App\Models\SuppressionImportRow;
use App\Services\CsvExportService;
use App\Services\SuppressionImportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class SuppressionController extends Controller
{
    public function index(Request $request, Organisation $organisation)
    {
        Gate::authorize('view', $organisation);
        $data = $request->validate(['search' => 'nullable|string|max:120', 'reason' => 'nullable|string|max:40']);
        $query = Suppression::where('organisation_id', $organisation->id);
        if ($search = $data['search'] ?? '') {
            $query->where(fn ($q) => $q->where('email', 'like', "%$search%")
                ->orWhere('reason', 'like', "%$search%")
                ->orWhere('evidence', 'like', "%$search%"));
        }
        if ($reason = $data['reason'] ?? '') {
            $query->where('reason', $reason);
        }

        return Inertia::render('suppressions', [
            'company' => $organisation,
            'suppressions' => $query->latest('id')->paginate(25)->withQueryString(),
            'filters' => $data,
            'imports' => SuppressionImport::where('organisation_id', $organisation->id)->latest('id')->limit(10)->get(),
            'total' => Suppression::where('organisation_id', $organisation->id)->count(),
            'maxRows' => (int) config('dispatch.import_max_rows', 25000),
            'canManage' => Gate::allows('manageCampaigns', $organisation),
            'exports' => app(DataExportController::class)->recentFor($organisation),
        ]);
    }

    public function export(Request $request, Organisation $organisation)
    {
        Gate::authorize('manageCampaigns', $organisation);
        $data = $request->validate(['search' => 'nullable|string|max:120', 'reason' => 'nullable|string|max:40']);
        $query = Suppression::where('organisation_id', $organisation->id);
        if ($search = $data['search'] ?? '') {
            $query->where(fn ($q) => $q->where('email', 'like', "%$search%")
                ->orWhere('reason', 'like', "%$search%")
                ->orWhere('evidence', 'like', "%$search%"));
        }
        if ($reason = $data['reason'] ?? '') {
            $query->where('reason', $reason);
        }

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            $csv = app(CsvExportService::class);
            fputcsv($out, ['Email', 'Reason', 'Evidence', 'Added']);
            $query->orderBy('id')->chunkById(500, function ($rows) use ($out, $csv) {
                foreach ($rows as $row) {
                    fputcsv($out, array_map($csv->cell(...), [$row->email, $row->reason, $row->evidence, $row->created_at?->toISOString()]));
                }
            });
            fclose($out);
        }, 'suppressed-addresses-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function upload(Request $request, Organisation $organisation)
    {
        Gate::authorize('manageCampaigns', $organisation);
        $data = $request->validate([
            'file' => 'required|file|max:5120|mimes:csv,txt',
            'source' => 'required|string|max:120',
            'evidence' => 'nullable|string|max:1000',
        ]);
        $path = $request->file('file')->store('suppression-imports');
        try {
            [$headers, $total] = app(SuppressionImportService::class)->inspect($path);
        } catch (\Throwable $exception) {
            Storage::delete($path);
            throw $exception;
        }
        if ($total === 0) {
            Storage::delete($path);

            return back()->withErrors(['file' => 'The CSV has no email rows to import.']);
        }

        $import = SuppressionImport::create([
            'organisation_id' => $organisation->id,
            'user_id' => $request->user()->id,
            'path' => $path,
            'headers' => $headers,
            'source' => $data['source'],
            'evidence' => $data['evidence'] ?? null,
            'total' => $total,
        ]);
        AuditLog::record('suppression_import.uploaded', $organisation->id, ['suppression_import_id' => $import->id, 'rows' => $total]);

        return redirect("/organisations/$organisation->id/suppressions/imports/$import->id");
    }

    public function show(Organisation $organisation, SuppressionImport $import)
    {
        Gate::authorize('view', $organisation);
        abort_unless($import->organisation_id === $organisation->id, 404);

        $sample = [];
        if (Storage::exists($import->path) && in_array($import->status, ['preview', 'failed'], true)) {
            $sample = app(SuppressionImportService::class)->sample($import->path);
        }

        return Inertia::render('suppression-import-detail', [
            'company' => $organisation,
            'import' => $import,
            'sample' => $sample,
            'rows' => SuppressionImportRow::where('suppression_import_id', $import->id)->latest('id')->limit(30)->get(),
            'canManage' => Gate::allows('manageCampaigns', $organisation),
        ]);
    }

    public function start(Request $request, Organisation $organisation, SuppressionImport $import)
    {
        Gate::authorize('manageCampaigns', $organisation);
        abort_unless($import->organisation_id === $organisation->id, 404);
        $data = $request->validate(['email_column' => 'required|integer|min:0']);
        abort_unless($data['email_column'] < count($import->headers), 422, 'Choose a column from this CSV.');
        if ($import->processed > 0 && $import->email_column !== (int) $data['email_column']) {
            throw ValidationException::withMessages(['email_column' => 'This import has already started and must continue with its original email column.']);
        }

        $import->update(['email_column' => $data['email_column'], 'status' => 'queued', 'failure' => null]);
        ProcessSuppressionImport::dispatch($import->id)->afterCommit();

        return redirect("/organisations/$organisation->id/suppressions/imports/$import->id")->with('success', 'Import started. These addresses will be excluded from all campaigns in this workspace.');
    }

    public function errors(Organisation $organisation, SuppressionImport $import)
    {
        Gate::authorize('view', $organisation);
        abort_unless($import->organisation_id === $organisation->id, 404);

        return response()->streamDownload(function () use ($import) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['row', 'error']);
            SuppressionImportRow::where('suppression_import_id', $import->id)->where('status', 'rejected')->orderBy('row_number')->chunkById(200, function ($rows) use ($handle) {
                foreach ($rows as $row) {
                    fputcsv($handle, [$row->row_number, $row->error]);
                }
            });
            fclose($handle);
        }, 'suppression-import-errors.csv', ['Content-Type' => 'text/csv']);
    }
}
