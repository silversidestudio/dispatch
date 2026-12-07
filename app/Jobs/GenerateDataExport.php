<?php

namespace App\Jobs;

use App\Models\Contact;
use App\Models\DataExport;
use App\Models\Suppression;
use App\Services\CsvExportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Throwable;
use ZipArchive;

class GenerateDataExport implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 140;

    public int $uniqueFor = 1800;

    public function __construct(public int $exportId) {}

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function uniqueId(): string
    {
        return 'data-export:'.$this->exportId;
    }

    public function handle(): void
    {
        $export = DataExport::find($this->exportId);
        if (! $export || ! in_array($export->status, ['queued', 'processing'], true)) {
            return;
        }

        $export->update(['status' => 'processing', 'started_at' => now(), 'failure_reason' => null]);

        $query = $this->query($export);
        $export->update(['total_rows' => (clone $query)->count()]);

        $disk = Storage::disk('local');
        $relativePath = 'data-exports/'.$export->organisation_id.'/'.$export->id.'.zip';
        $archivePath = $disk->path($relativePath);
        $temporaryArchive = $archivePath.'.tmp';
        $directory = dirname($archivePath);
        if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
            throw new \RuntimeException('Unable to prepare private export storage.');
        }

        $zip = new ZipArchive;
        if ($zip->open($temporaryArchive, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($temporaryArchive);
            throw new \RuntimeException('Unable to create export archive.');
        }
        $zipClosed = false;
        $archiveStored = false;

        $temporaryCsvFiles = [];
        $csvHandle = null;
        $csvPath = null;
        $csvRows = 0;
        $part = 0;
        $processed = 0;
        $csv = app(CsvExportService::class);

        $startPart = function () use (&$csvHandle, &$csvPath, &$csvRows, &$part, $export): void {
            $part++;
            $csvPath = tempnam(sys_get_temp_dir(), 'dispatch-export-');
            $csvHandle = fopen($csvPath, 'wb');
            $csvRows = 0;
            fputcsv($csvHandle, $this->headers($export->source));
        };
        $finishPart = function () use (&$csvHandle, &$csvPath, &$csvRows, &$part, &$temporaryCsvFiles, $zip, $export): void {
            if (! is_resource($csvHandle) || ! $csvPath) {
                return;
            }
            fclose($csvHandle);
            $entry = sprintf('%s-%03d.csv', $export->source, $part);
            if (! $zip->addFile($csvPath, $entry)) {
                throw new \RuntimeException('Unable to add an export part to the archive.');
            }
            $temporaryCsvFiles[] = $csvPath;
            $csvHandle = null;
            $csvPath = null;
            $csvRows = 0;
        };

        try {
            $query->chunkById(500, function ($rows) use ($export, $csv, &$csvHandle, &$csvPath, &$csvRows, &$part, &$processed, &$temporaryCsvFiles, $startPart, $finishPart) {
                foreach ($rows as $row) {
                    if (! is_resource($csvHandle)) {
                        $startPart();
                    } elseif ($csvRows >= $export->rows_per_file) {
                        $finishPart();
                        $startPart();
                    }

                    fputcsv($csvHandle, array_map($csv->cell(...), $this->cells($export, $row)));
                    $csvRows++;
                    $processed++;
                }

                $export->update(['processed_rows' => $processed]);
            });

            $finishPart();
            if ($part === 0) {
                $startPart();
                $finishPart();
            }

            if (! $zip->close()) {
                throw new \RuntimeException('Unable to finish export archive.');
            }
            $zipClosed = true;

            if (! rename($temporaryArchive, $archivePath)) {
                throw new \RuntimeException('Unable to store completed export archive.');
            }

            $export->update([
                'status' => 'completed',
                'processed_rows' => $processed,
                'file_path' => $relativePath,
                'completed_at' => now(),
                'expires_at' => now()->addDays(7),
            ]);
            $archiveStored = true;
        } finally {
            if (! $zipClosed) {
                $zip->close();
            }
            if (is_resource($csvHandle)) {
                fclose($csvHandle);
            }
            if (is_file($csvPath ?: '')) {
                @unlink($csvPath);
            }
            foreach ($temporaryCsvFiles as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
            if (is_file($temporaryArchive)) {
                @unlink($temporaryArchive);
            }
            if (! $archiveStored && is_file($archivePath)) {
                @unlink($archivePath);
            }
        }
    }

    public function failed(?Throwable $exception): void
    {
        DataExport::whereKey($this->exportId)->whereIn('status', ['queued', 'processing'])->update([
            'status' => 'failed',
            'failure_reason' => 'The export could not be created. Please try again or contact your administrator.',
            'completed_at' => now(),
        ]);
    }

    private function query(DataExport $export)
    {
        $filters = $export->filters ?? [];
        if ($export->source === 'suppressed-addresses') {
            $query = Suppression::where('organisation_id', $export->organisation_id)
                ->where('id', '<=', (int) ($filters['max_id'] ?? PHP_INT_MAX));
            if (! empty($filters['search'])) {
                $search = $filters['search'];
                $query->where(fn ($q) => $q->where('email', 'like', "%$search%")
                    ->orWhere('reason', 'like', "%$search%")
                    ->orWhere('evidence', 'like', "%$search%"));
            }
            if (! empty($filters['reason'])) {
                $query->where('reason', $filters['reason']);
            }

            return $query->orderBy('id');
        }

        $query = Contact::where('contacts.organisation_id', $export->organisation_id)
            ->where('contacts.id', '<=', (int) ($filters['max_id'] ?? PHP_INT_MAX));
        if ($export->source === 'mailing-list') {
            $query->whereHas('lists', fn ($q) => $q->where('mailing_lists.id', $export->mailing_list_id));
        } else {
            $view = $filters['view'] ?? 'active';
            if ($view === 'trash') {
                $query->onlyTrashed();
            } else {
                $query->whereNull('contacts.deleted_at')->where('contacts.status', $view === 'archived' ? 'archived' : 'active');
            }
            if (! empty($filters['eligibility'])) {
                $query->where('contacts.eligibility', $filters['eligibility']);
            }
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(fn ($q) => $q->where('contacts.email', 'like', "%$search%")
                ->orWhere('contacts.first_name', 'like', "%$search%")
                ->orWhere('contacts.last_name', 'like', "%$search%")
                ->orWhere('contacts.company_name', 'like', "%$search%"));
        }
        if (! empty($filters['ids']) && ! ($filters['all_matching'] ?? false)) {
            $query->whereIn('contacts.id', $filters['ids']);
        }
        if ($export->source === 'contacts') {
            $query->with('lists:id,name');
        }

        return $query->orderBy('contacts.id');
    }

    private function headers(string $source): array
    {
        return match ($source) {
            'suppressed-addresses' => ['Email', 'Reason', 'Evidence', 'Added'],
            'mailing-list' => ['Email', 'First name', 'Last name', 'Company', 'Telephone', 'Eligibility', 'Source', 'Mailing list'],
            default => ['Email', 'First name', 'Last name', 'Company', 'Telephone', 'Status', 'Eligibility', 'Source', 'Lists'],
        };
    }

    private function cells(DataExport $export, Contact|Suppression $row): array
    {
        if ($row instanceof Suppression) {
            return [$row->email, $row->reason, $row->evidence, $row->created_at?->toISOString()];
        }

        if ($export->source === 'mailing-list') {
            return [$row->email, $row->first_name, $row->last_name, $row->company_name, $row->telephone, $row->eligibility, $row->source, $export->filters['list_name'] ?? ''];
        }

        return [$row->email, $row->first_name, $row->last_name, $row->company_name, $row->telephone, $row->status, $row->eligibility, $row->source, $row->lists->pluck('name')->implode('; ')];
    }
}
