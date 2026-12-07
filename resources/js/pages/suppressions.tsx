import { DeliveryStatus } from '@/components/delivery-status';
import { DataExportStatusPanel, type DataExportStatus } from '@/components/data-export-status';
import { Company, Metrics, Page, Pages } from '@/components/marketing';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Errors, Panel, Workspace } from '@/components/workspace';
import { Link, router, useForm } from '@inertiajs/react';
import { Download, Search, ShieldBan, Upload } from 'lucide-react';
import { useState } from 'react';

type Suppression = { id: number; email: string; reason: string; evidence: string | null; created_at: string };
type SuppressionImport = {
    id: number;
    source: string;
    status: string;
    total: number;
    processed: number;
    added: number;
    existing: number;
    rejected: number;
    created_at: string;
};

export default function Suppressions({
    company,
    suppressions,
    imports,
    total,
    maxRows,
    canManage,
    filters,
    exports,
}: {
    company: Company;
    suppressions: Page<Suppression>;
    imports: SuppressionImport[];
    total: number;
    maxRows: number;
    canManage: boolean;
    filters: { search?: string; reason?: string };
    exports: DataExportStatus[];
}) {
    const base = `/organisations/${company.id}/suppressions`;
    const form = useForm({ file: null as File | null, source: 'Unsubscribe list import', evidence: '' });
    const search = useForm({ search: filters.search ?? '', reason: filters.reason ?? '' });
    const [rowsPerFile, setRowsPerFile] = useState('10000');
    const exportFiltered = () => {
        router.post(`${base}/exports`, { ...search.data, rows_per_file: rowsPerFile }, { preserveScroll: true });
    };

    return (
        <Workspace
            title="Suppressed addresses"
            subtitle={`${company.name} · These company-wide opt-outs apply across all mailing lists. Someone can re-subscribe to a specific list by signing up and confirming again.`}
        >
            <Metrics data={{ 'Suppressed addresses': total }} />
            {canManage && (
                <Panel
                    title="Import unsubscribe list"
                    description="Import addresses that should not receive campaigns. A person can later re-subscribe to a specific list by confirming a new sign-up."
                >
                    <form
                        className="grid max-w-3xl gap-4 sm:grid-cols-2"
                        onSubmit={(event) => {
                            event.preventDefault();
                            form.post(`${base}/imports`);
                        }}
                    >
                        <div className="space-y-2 sm:col-span-2">
                            <Label htmlFor="suppression-file">CSV file</Label>
                            <Input
                                id="suppression-file"
                                type="file"
                                accept=".csv,.txt"
                                required
                                onChange={(event) => form.setData('file', event.target.files?.[0] ?? null)}
                            />
                            <p className="text-muted-foreground text-sm">
                                Use a CSV with a header row and a column of email addresses. Up to {maxRows.toLocaleString()} rows per file.
                            </p>
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="suppression-source">Source</Label>
                            <Input
                                id="suppression-source"
                                value={form.data.source}
                                onChange={(event) => form.setData('source', event.target.value)}
                                required
                                maxLength={120}
                            />
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="suppression-evidence">Note (optional)</Label>
                            <Input
                                id="suppression-evidence"
                                value={form.data.evidence}
                                onChange={(event) => form.setData('evidence', event.target.value)}
                                maxLength={1000}
                                placeholder="Add a note about this file"
                            />
                        </div>
                        <div className="sm:col-span-2">
                            <Errors errors={form.errors} />
                            <Button disabled={form.processing}>
                                <Upload aria-hidden="true" /> Upload and preview
                            </Button>
                        </div>
                    </form>
                </Panel>
            )}

            <Panel
                title="Recent imports"
                description="An imported opt-out remains in effect across lists unless the address owner confirms a new subscription to a specific list."
            >
                {imports.length ? (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-sm">
                            <thead>
                                <tr>
                                    {['Source', 'Status', 'Rows', 'Added', 'Already suppressed', 'Rejected'].map((heading) => (
                                        <th key={heading} className="p-3">
                                            {heading}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {imports.map((item) => (
                                    <tr key={item.id} className="border-t">
                                        <td className="p-3">
                                            <Link className="font-medium underline" href={`${base}/imports/${item.id}`}>
                                                {item.source}
                                            </Link>
                                            <div className="text-muted-foreground text-xs">Import #{item.id}</div>
                                        </td>
                                        <td>
                                            <DeliveryStatus status={item.status} />
                                        </td>
                                        <td>
                                            {item.processed}/{item.total}
                                        </td>
                                        <td>{item.added}</td>
                                        <td>{item.existing}</td>
                                        <td>{item.rejected}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                ) : (
                    <p className="text-muted-foreground text-sm">No unsubscribe lists have been imported yet.</p>
                )}
            </Panel>

            <Panel
                title="Suppressed addresses"
                description="These opt-outs remain company-wide. A new confirmed subscription applies only to the list chosen; it does not restore access to other lists."
            >
                <form
                    className="mb-5 flex flex-wrap items-end gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        search.get(base, { preserveScroll: true, preserveState: true, replace: true });
                    }}
                >
                    <div className="min-w-56 flex-1 space-y-2">
                        <Label htmlFor="suppression-search">Search email or reason</Label>
                        <Input
                            id="suppression-search"
                            value={search.data.search}
                            onChange={(event) => search.setData('search', event.target.value)}
                        />
                    </div>
                    <div className="min-w-48 space-y-2">
                        <Label htmlFor="suppression-reason">Reason</Label>
                        <select
                            id="suppression-reason"
                            className="border-input bg-background h-9 w-full rounded-md border px-3 text-sm"
                            value={search.data.reason}
                            onChange={(event) => search.setData('reason', event.target.value)}
                        >
                            <option value="">All reasons</option>
                            {['unsubscribed', 'objection', 'hard_bounce', 'complaint', 'administratively_blocked', 'suppressed'].map((reason) => (
                                <option value={reason} key={reason}>
                                    {reason.replaceAll('_', ' ')}
                                </option>
                            ))}
                        </select>
                    </div>
                    <Button variant="outline">
                        <Search aria-hidden="true" /> Search
                    </Button>
                    {canManage && (
                        <>
                            <div className="min-w-40 space-y-2">
                                <Label htmlFor="suppression-rows-per-file">Rows per CSV in ZIP</Label>
                                <select
                                    id="suppression-rows-per-file"
                                    className="border-input bg-background h-9 w-full rounded-md border px-3 text-sm"
                                    value={rowsPerFile}
                                    onChange={(event) => setRowsPerFile(event.target.value)}
                                >
                                    {[5000, 10000, 25000].map((size) => <option key={size} value={size}>{size.toLocaleString()}</option>)}
                                </select>
                            </div>
                            <Button type="button" variant="outline" onClick={exportFiltered}>
                                <Download aria-hidden="true" /> Queue ZIP export
                            </Button>
                        </>
                    )}
                </form>
                {suppressions.data.length ? (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-sm">
                            <thead>
                                <tr>
                                    {['Email address', 'Reason', 'Source / evidence', 'Added'].map((heading) => (
                                        <th key={heading} className="p-3">
                                            {heading}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {suppressions.data.map((item) => (
                                    <tr key={item.id} className="border-t">
                                        <td className="p-3 font-medium">{item.email}</td>
                                        <td className="capitalize">{item.reason.replaceAll('_', ' ')}</td>
                                        <td className="max-w-md truncate">{item.evidence ?? '—'}</td>
                                        <td>{new Date(item.created_at).toLocaleDateString()}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                ) : (
                    <div className="rounded-lg border border-dashed p-8 text-center">
                        <ShieldBan className="text-muted-foreground mx-auto mb-2 h-6 w-6" />
                        <p className="font-medium">No suppressed addresses yet</p>
                        <p className="text-muted-foreground text-sm">
                            Import a CSV of addresses to exclude them from campaigns across the workspace.
                        </p>
                    </div>
                )}
                <Pages page={suppressions} />
            </Panel>
            {canManage && <DataExportStatusPanel organisationId={company.id} exports={exports} />}
        </Workspace>
    );
}
