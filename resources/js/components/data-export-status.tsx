import { Button } from '@/components/ui/button';
import { Panel } from '@/components/workspace';
import { Link, router } from '@inertiajs/react';
import { Download, LoaderCircle } from 'lucide-react';
import { useEffect } from 'react';

export type DataExportStatus = {
    id: number;
    source: string;
    status: 'queued' | 'processing' | 'completed' | 'failed' | 'expired';
    total_rows: number;
    processed_rows: number;
    file_name: string;
    failure_reason: string | null;
    created_at: string;
    expires_at: string | null;
};

export function DataExportStatusPanel({ organisationId, exports }: { organisationId: number; exports: DataExportStatus[] }) {
    const pending = exports.some((item) => item.status === 'queued' || item.status === 'processing');

    useEffect(() => {
        if (!pending) return;
        const timer = window.setInterval(() => {
            router.reload({ only: ['exports'] });
        }, 3000);

        return () => window.clearInterval(timer);
    }, [pending]);

    return (
        <Panel title="Export jobs" description="Exports run in the background. ZIP files are available for seven days after completion.">
            {exports.length ? (
                <div className="space-y-3">
                    {exports.map((item) => (
                        <div key={item.id} className="flex flex-col gap-3 rounded-lg border p-3 sm:flex-row sm:items-center sm:justify-between">
                            <div className="min-w-0">
                                <p className="font-medium">{exportLabel(item.source)}</p>
                                <p className="text-muted-foreground text-xs">
                                    {new Date(item.created_at).toLocaleString()} · {statusLabel(item.status)}
                                    {item.status === 'processing' && item.total_rows > 0 && ` · ${item.processed_rows.toLocaleString()} of ${item.total_rows.toLocaleString()} records`}
                                    {item.status === 'completed' && ` · ${item.total_rows.toLocaleString()} records`}
                                </p>
                                {item.status === 'processing' && item.total_rows > 0 && (
                                    <progress
                                        className="mt-2 h-2 w-full accent-primary sm:max-w-sm"
                                        value={item.processed_rows}
                                        max={item.total_rows}
                                        aria-label={`Export progress: ${item.processed_rows} of ${item.total_rows}`}
                                    />
                                )}
                                {item.status === 'failed' && item.failure_reason && <p className="mt-1 text-sm text-destructive">{item.failure_reason}</p>}
                                {item.status === 'completed' && item.expires_at && <p className="text-muted-foreground mt-1 text-xs">Download before {new Date(item.expires_at).toLocaleString()}.</p>}
                            </div>
                            {item.status === 'completed' ? (
                                <Button variant="outline" size="sm" asChild>
                                    <Link href={`/organisations/${organisationId}/exports/${item.id}/download`}>
                                        <Download aria-hidden="true" /> Download ZIP
                                    </Link>
                                </Button>
                            ) : item.status === 'queued' || item.status === 'processing' ? (
                                <span className="text-muted-foreground inline-flex shrink-0 items-center gap-2 text-sm">
                                    <LoaderCircle className="size-4 animate-spin" aria-hidden="true" /> {statusLabel(item.status)}
                                </span>
                            ) : null}
                        </div>
                    ))}
                </div>
            ) : (
                <p className="text-muted-foreground text-sm">Your export jobs will appear here.</p>
            )}
        </Panel>
    );
}

function exportLabel(source: string): string {
    return ({ contacts: 'Contacts', 'mailing-list': 'Mailing list members', 'suppressed-addresses': 'Suppressed addresses' } as Record<string, string>)[source] ?? 'Data export';
}

function statusLabel(status: DataExportStatus['status']): string {
    return ({ queued: 'Queued', processing: 'Processing', completed: 'Ready to download', failed: 'Failed', expired: 'Download expired' })[status];
}
