import { ConfirmDialog } from '@/components/confirm-dialog';
import { DataExportStatusPanel, type DataExportStatus } from '@/components/data-export-status';
import { EligibilityStatus, StatusPill } from '@/components/delivery-status';
import { Company, Contact, Field, Page, Pages, Select } from '@/components/marketing';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Errors, Panel, Workspace } from '@/components/workspace';
import { readableLabel } from '@/lib/labels';
import { Link, router, useForm } from '@inertiajs/react';
import { Check, Download, Minus, Search, UserMinus, UserPlus } from 'lucide-react';
import { useState } from 'react';
export default function List({
    company,
    list,
    publicSubscriptionsEnabled,
    contacts,
    contactsView,
    searchValue,
    perPage,
    exports,
    allContactCount,
    listContactCount,
    eligible,
    canManage,
    history,
}: {
    company: Company;
    list: {
        id: number;
        name: string;
        description: string | null;
        is_test: boolean;
        subscription_page_enabled: boolean;
        subscriber_page_description: string | null;
        subscription_url: string | null;
    };
    publicSubscriptionsEnabled: boolean;
    contacts: Page<Contact>;
    contactsView: 'all' | 'members' | 'select';
    searchValue: string;
    perPage: number;
    exports: DataExportStatus[];
    allContactCount: number;
    listContactCount: number;
    eligible: number;
    canManage: boolean;
    history: { id: number; action: string; metadata: { contact_id?: number }; created_at: string }[];
}) {
    const base = `/organisations/${company.id}/lists/${list.id}`;
    const f = useForm({
        name: list.name,
        description: list.description ?? '',
        is_test: list.is_test,
        subscription_page_enabled: list.subscription_page_enabled,
        subscriber_page_description: list.subscriber_page_description ?? '',
    });
    const search = useForm({ search: searchValue, per_page: String(perPage) });
    const [ids, setIds] = useState<number[]>([]);
    const [allMembersSelected, setAllMembersSelected] = useState(false);
    const [rowsPerFile, setRowsPerFile] = useState('10000');
    const exportMembers = () => {
        router.post(`${base}/exports`, {
            ids: allMembersSelected ? [] : ids,
            all_matching: allMembersSelected,
            search: search.data.search,
            rows_per_file: rowsPerFile,
        }, { preserveScroll: true });
    };
    return (
        <Workspace title={list.name} subtitle={`${list.is_test ? 'Test audience · ' : ''}${eligible} currently eligible contacts · ${company.name}`}>
            <Panel title="List details">
                <form
                    className="flex flex-wrap items-end gap-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        f.patch(base);
                    }}
                >
                    <Field label="List name" value={f.data.name} change={(v) => f.setData('name', v)} />
                    <Field label="Description" value={f.data.description} change={(v) => f.setData('description', v)} />
                    <label className="basis-full flex items-start gap-3 text-sm">
                        <input
                            type="checkbox"
                            className="accent-primary mt-1 size-4"
                            checked={f.data.is_test}
                            disabled={!canManage}
                            onChange={(event) => f.setData('is_test', event.target.checked)}
                        />
                        <span>
                            <span className="block font-medium">Test audience</span>
                            <span className="text-muted-foreground">Keeps this list in the Test audiences tab. It does not restrict campaign sending.</span>
                        </span>
                    </label>
                    <div className="basis-full rounded-xl border p-4">
                        <label className="flex items-start gap-3 text-sm">
                            <input
                                type="checkbox"
                                className="accent-primary mt-1 size-4"
                                checked={f.data.subscription_page_enabled}
                                disabled={!canManage || !publicSubscriptionsEnabled}
                                onChange={(event) => f.setData('subscription_page_enabled', event.target.checked)}
                            />
                            <span>
                                <span className="block font-medium">Public subscription page</span>
                                <span className="text-muted-foreground">People can request to join this list and must confirm by email.</span>
                            </span>
                        </label>
                        {!publicSubscriptionsEnabled && (
                            <p className="text-muted-foreground mt-3 text-sm">
                                Turn this on in{' '}
                                <Link className="underline" href={`/organisations/${company.id}`}>
                                    workspace settings
                                </Link>{' '}
                                first.
                            </p>
                        )}
                        <div className="mt-4 space-y-2">
                            <Label htmlFor="subscriber-page-description">Sign-up page description</Label>
                            <textarea
                                id="subscriber-page-description"
                                className="border-input bg-background focus-visible:ring-ring min-h-24 w-full rounded-md border px-3 py-2 text-sm shadow-xs outline-none focus-visible:ring-2 disabled:opacity-50"
                                value={f.data.subscriber_page_description}
                                disabled={!canManage || !publicSubscriptionsEnabled}
                                onChange={(event) => f.setData('subscriber_page_description', event.target.value)}
                            />
                            <p className="text-muted-foreground text-xs">Leave blank to use the list description.</p>
                        </div>
                        {list.subscription_url && (
                            <div className="mt-4 space-y-2">
                                <Label htmlFor="subscription-link">Share this sign-up link</Label>
                                <div className="flex gap-2">
                                    <Input id="subscription-link" readOnly value={list.subscription_url} />
                                    <Button type="button" variant="outline" onClick={() => navigator.clipboard.writeText(list.subscription_url!)}>
                                        Copy link
                                    </Button>
                                </div>
                            </div>
                        )}
                    </div>
                    {canManage && <Button>Save list</Button>}
                    <Errors errors={f.errors} />
                </form>
            </Panel>
            <Panel title="Manage membership" description="Being on this list does not override a contact’s eligibility or suppression status.">
                <nav aria-label="List contacts" className="mb-5 flex flex-wrap gap-2 border-b pb-3">
                    {[
                        { key: 'all' as const, label: 'All contacts', count: allContactCount },
                        { key: 'members' as const, label: 'In this list', count: listContactCount },
                        ...(canManage ? [{ key: 'select' as const, label: 'Select contacts', count: allContactCount }] : []),
                    ].map((tab) => {
                        const params = new URLSearchParams({ contacts_view: tab.key });
                        if (search.data.search) params.set('search', search.data.search);
                        params.set('per_page', search.data.per_page);
                        const active = contactsView === tab.key;

                        return (
                            <Link
                                key={tab.key}
                                href={`${base}?${params.toString()}`}
                                preserveScroll
                                preserveState
                                aria-current={active ? 'page' : undefined}
                                onClick={() => { setIds([]); setAllMembersSelected(false); }}
                                className={`inline-flex min-h-10 items-center gap-2 rounded-lg border px-3 text-sm font-medium transition-colors ${active ? 'border-primary bg-primary text-primary-foreground' : 'hover:bg-muted'}`}
                            >
                                {tab.label}
                                <span className={`rounded-full px-2 py-0.5 text-xs ${active ? 'bg-primary-foreground/15' : 'bg-muted'}`}>
                                    {tab.count.toLocaleString()}
                                </span>
                            </Link>
                        );
                    })}
                </nav>
                <form
                    className="mb-4 flex flex-wrap items-end gap-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        setIds([]);
                        setAllMembersSelected(false);
                        router.get(base, { contacts_view: contactsView, search: search.data.search, per_page: search.data.per_page }, { preserveScroll: true, preserveState: true, replace: true });
                    }}
                >
                    <Field label="Search contacts" value={search.data.search} change={(v) => search.setData('search', v)} />
                    <Select label="Rows per page" value={search.data.per_page} change={(value) => {
                        search.setData('per_page', value);
                        setIds([]);
                        setAllMembersSelected(false);
                        router.get(base, { contacts_view: contactsView, search: search.data.search, per_page: value, page: 1 }, { preserveScroll: true, preserveState: true, replace: true });
                    }}>
                        {[25, 50, 100, 250].map((size) => <option value={size} key={size}>{size}</option>)}
                    </Select>
                    <Button variant="outline">
                        <Search aria-hidden="true" />
                        Search
                    </Button>
                </form>
                {canManage && (
                    <div className="mb-4 flex flex-wrap items-end gap-3 rounded-lg border p-3">
                        <Select label="Rows per CSV in ZIP" value={rowsPerFile} change={setRowsPerFile}>
                            {[5000, 10000, 25000].map((size) => <option key={size} value={size}>{size.toLocaleString()}</option>)}
                        </Select>
                        <span className="text-muted-foreground text-sm">Large exports are split into numbered CSV files inside one ZIP.</span>
                    </div>
                )}
                {canManage && contactsView === 'members' && !allMembersSelected && (
                    <Button className="mb-4" variant="outline" disabled={!contacts.total} onClick={() => { setAllMembersSelected(true); setIds([]); }}>
                        Select all matching ({contacts.total.toLocaleString()})
                    </Button>
                )}
                {canManage && contactsView === 'members' && allMembersSelected && (
                    <div className="mb-4 flex flex-wrap items-center gap-2">
                        <span className="text-sm" role="status">All {contacts.total.toLocaleString()} matching contacts are selected.</span>
                        <Button variant="outline" onClick={exportMembers}><Download aria-hidden="true" /> Queue ZIP export</Button>
                        <Button variant="ghost" onClick={() => setAllMembersSelected(false)}>Clear selection</Button>
                        <ConfirmDialog
                            trigger={<Button variant="outline"><UserMinus aria-hidden="true" /> Delete all selected from list</Button>}
                            title="Delete these contacts from this list?"
                            description={`This removes ${contacts.total.toLocaleString()} contacts from this list only. Their contact records, suppression status and other lists remain unchanged.`}
                            confirmLabel="Delete from list"
                            onConfirm={() => router.post(base + '/members', { all_matching: true, search: search.data.search, action: 'remove' }, { onSuccess: () => { setIds([]); setAllMembersSelected(false); } })}
                        />
                    </div>
                )}
                {canManage && contactsView === 'members' && ids.length > 0 && (
                    <div className="mb-4 flex flex-wrap items-center gap-2">
                        <Button variant="outline" onClick={exportMembers}><Download aria-hidden="true" /> Queue ZIP export</Button>
                        <ConfirmDialog
                            trigger={<Button variant="outline"><UserMinus aria-hidden="true" /> Delete from list</Button>}
                            title="Delete these contacts from this list?"
                            description="This removes them from this list only. Their contact records, suppression status and other lists remain unchanged."
                            confirmLabel="Delete from list"
                            onConfirm={() => router.post(base + '/members', { ids, action: 'remove' }, { onSuccess: () => setIds([]) })}
                        />
                    </div>
                )}
                {canManage && contactsView === 'select' && (
                    <div className="mb-4 flex gap-3">
                        <Button
                            disabled={!ids.length}
                            onClick={() => router.post(base + '/members', { ids, action: 'add' }, { onSuccess: () => setIds([]) })}
                        >
                            <UserPlus aria-hidden="true" />
                            Add selected
                        </Button>
                        <Button
                            variant="outline"
                            disabled={!ids.length}
                            onClick={() => router.post(base + '/members', { ids, action: 'remove' }, { onSuccess: () => setIds([]) })}
                        >
                            <UserMinus aria-hidden="true" />
                            Remove selected
                        </Button>
                    </div>
                )}
                <div className="overflow-auto">
                    <table className="w-full text-left text-sm">
                        <thead>
                            <tr>
                                <th className="p-3">
                                    {(contactsView === 'select' || contactsView === 'members') && canManage && (
                                        <input
                                            type="checkbox"
                                            aria-label="Select page"
                                            checked={allMembersSelected || (contacts.data.length > 0 && contacts.data.every((c) => ids.includes(c.id)))}
                                            disabled={allMembersSelected}
                                            onChange={(e) => setIds(e.target.checked ? contacts.data.map((c) => c.id) : [])}
                                        />
                                    )}
                                </th>
                                <th>Contact</th>
                                <th>Member</th>
                                <th className="hidden sm:table-cell">Eligibility</th>
                            </tr>
                        </thead>
                        <tbody>
                            {contacts.data.length === 0 ? (
                                <tr className="border-t">
                                    <td colSpan={4} className="text-muted-foreground p-6 text-center">
                                        {contactsView === 'members' && !search.data.search
                                            ? 'No contacts have been added to this list yet.'
                                            : 'No contacts match your search.'}
                                    </td>
                                </tr>
                            ) : contacts.data.map((c) => (
                                <tr key={c.id} className="border-t">
                                    <td className="p-3">
                                        {(contactsView === 'select' || contactsView === 'members') && canManage && (
                                            <input
                                                type="checkbox"
                                                aria-label={`Select ${c.email}`}
                                                checked={allMembersSelected || ids.includes(c.id)}
                                                disabled={allMembersSelected}
                                                onChange={(e) => setIds(e.target.checked ? [...ids, c.id] : ids.filter((id) => id !== c.id))}
                                            />
                                        )}
                                    </td>
                                    <td>
                                        <Link className="break-all underline sm:break-normal" href={`/organisations/${company.id}/contacts/${c.id}`}>
                                            {c.email}
                                        </Link>
                                        <div className="mt-1.5 sm:hidden">
                                            {c.list_subscription_eligible ? (
                                                <StatusPill label="Confirmed for this list" tone="green" />
                                            ) : (
                                                <EligibilityStatus status={c.eligibility} />
                                            )}
                                        </div>
                                    </td>
                                    <td className="py-2 pr-3">
                                        {c.member ? (
                                            <span
                                                className="inline-flex size-7 items-center justify-center rounded-full bg-emerald-500/10 text-emerald-700 dark:text-emerald-300"
                                                title="Included in list"
                                            >
                                                <Check aria-hidden="true" className="size-4" />
                                                <span className="sr-only">Included in list</span>
                                            </span>
                                        ) : (
                                            <span
                                                className="text-muted-foreground inline-flex size-7 items-center justify-center"
                                                title="Not in list"
                                            >
                                                <Minus aria-hidden="true" className="size-4" />
                                                <span className="sr-only">Not in list</span>
                                            </span>
                                        )}
                                    </td>
                                    <td className="hidden sm:table-cell">
                                        <EligibilityStatus status={c.eligibility} />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <Pages page={contacts} />
            </Panel>
            {canManage && <DataExportStatusPanel organisationId={company.id} exports={exports} />}
            <Panel title="Membership history">
                {history.map((h) => (
                    <p className="py-2 text-sm" key={h.id}>
                        {h.action === 'list.membership_add'
                            ? 'Added to list'
                            : h.action === 'list.membership_remove'
                              ? 'Removed from list'
                              : readableLabel(h.action)}{' '}
                        · contact {h.metadata.contact_id ?? '—'} · {new Date(h.created_at).toLocaleString()}
                    </p>
                ))}
            </Panel>
        </Workspace>
    );
}
