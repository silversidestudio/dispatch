import { DeliveryStatus } from '@/components/delivery-status';
import { StatCards } from '@/components/stat-cards';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Errors, Panel, Workspace } from '@/components/workspace';
import { readableLabel } from '@/lib/labels';
import { Link, router, useForm } from '@inertiajs/react';
import { Building2, CircleCheck, FlaskConical, Megaphone, UsersRound } from 'lucide-react';
type Props = {
    organisationPage: {
        data: { id: number; name: string; status: string; members_count: number }[];
        prev_page_url: string | null;
        next_page_url: string | null;
        current_page: number;
        last_page: number;
    };
    users: { id: number; name: string; email: string; is_platform_admin: boolean }[];
    stats: { organisations: number; users: number; active: number; contacts: number; campaigns: number; simulated_attempts: number };
    logs: { id: number; action: string; organisation_id: number | null; created_at: string }[];
    filters: { search: string; status?: string };
    runtime: Record<string, string>;
    features: { bi: { configured: boolean; enabled: boolean; available: boolean } };
};
export default function Platform({ organisationPage: organisations, users, stats, logs, filters, runtime, features }: Props) {
    const create = useForm({ name: '', owner_email: '' });
    const f = useForm({ search: filters.search, status: filters.status ?? '' });
    const bi = useForm({ bi_enabled: features.bi.enabled });
    return (
        <Workspace
            title="Platform administration"
            subtitle="Platform-wide company, account and service status."
            actions={
                <Button variant="outline" asChild>
                    <a href="/horizon">Queue monitor</a>
                </Button>
            }
        >
            <StatCards items={[
                { label: 'Organisations', value: stats.organisations, icon: Building2 },
                { label: 'Active organisations', value: stats.active, icon: CircleCheck },
                { label: 'Users', value: stats.users, icon: UsersRound },
                { label: 'Contacts', value: stats.contacts, icon: UsersRound },
                { label: 'Campaigns', value: stats.campaigns, icon: Megaphone },
                { label: 'Simulated attempts', value: stats.simulated_attempts, icon: FlaskConical },
            ]} />
            <Panel title="Create company" description="Choose an existing account as owner or send an invitation to a new owner.">
                <form
                    className="flex flex-wrap items-end gap-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        create.post('/platform/companies');
                    }}
                >
                    <div>
                        <Label htmlFor="company-name">Company name</Label>
                        <Input id="company-name" required value={create.data.name} onChange={(e) => create.setData('name', e.target.value)} />
                    </div>
                    <div>
                        <Label htmlFor="owner-email">Owner email</Label>
                        <Input
                            id="owner-email"
                            type="email"
                            required
                            value={create.data.owner_email}
                            onChange={(e) => create.setData('owner_email', e.target.value)}
                        />
                    </div>
                    <Button>Create company</Button>
                    <Button variant="outline" asChild>
                        <Link href="/platform/users">Manage users</Link>
                    </Button>
                </form>
                <Errors errors={create.errors} />
            </Panel>
            <Panel title="Optional platform tools" description="Control features that are available across this installation. Organisation access is still restricted separately.">
                <form
                    className="flex flex-wrap items-center justify-between gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        bi.patch('/platform/features');
                    }}
                >
                    <div className="min-w-0 flex-1">
                        <p className="font-medium">Business Intelligence audience source</p>
                        <p className="text-muted-foreground mt-1 text-sm">
                            {features.bi.available
                                ? 'BI tools are enabled for explicitly authorised organisations.'
                                : features.bi.enabled
                                  ? 'BI tools are off because this installation is not configured for BI access.'
                                  : features.bi.configured
                                    ? 'BI access is configured for approved organisations, but the tools are currently off.'
                                    : 'Off. Add the BI connection and authorised organisation in the server configuration before enabling.'}
                        </p>
                    </div>
                    <label className="flex min-h-11 items-center gap-3 rounded-lg border px-3 text-sm">
                        <input
                            aria-label="Enable Business Intelligence tools"
                            type="checkbox"
                            className="accent-primary size-4"
                            checked={bi.data.bi_enabled}
                            disabled={(!features.bi.configured && !features.bi.enabled) || bi.processing}
                            onChange={(event) => bi.setData('bi_enabled', event.target.checked)}
                        />
                        <span>{features.bi.enabled ? 'Enabled' : 'Disabled'}</span>
                    </label>
                    <Button disabled={bi.processing || (!features.bi.configured && !bi.data.bi_enabled)}>
                        {bi.processing ? 'Saving…' : 'Save BI setting'}
                    </Button>
                    <Errors errors={bi.errors} />
                </form>
            </Panel>
            <Panel title="Organisations">
                <form
                    className="mb-5 flex max-w-lg gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        f.get('/platform');
                    }}
                >
                    <Input
                        aria-label="Search organisations"
                        placeholder="Search organisations…"
                        value={f.data.search}
                        onChange={(e) => f.setData('search', e.target.value)}
                    />
                    <select
                        aria-label="Company status filter"
                        className="bg-background rounded-lg border p-2 text-sm"
                        value={f.data.status}
                        onChange={(e) => f.setData('status', e.target.value)}
                    >
                        <option value="">All statuses</option>
                        <option value="active">Active</option>
                        <option value="suspended">Suspended</option>
                    </select>
                    <Button variant="outline">Search</Button>
                </form>
                <div className="overflow-x-auto">
                    <table className="w-full text-left text-sm">
                        <thead>
                            <tr className="text-muted-foreground border-b">
                                {['Organisation', 'Members', 'Status', 'Action'].map((x) => (
                                    <th key={x} className="p-3">
                                        {x}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {organisations.data.map((o) => (
                                <tr key={o.id} className="border-b last:border-0">
                                    <td className="p-3 font-medium">
                                        <Link className="underline" href={`/platform/companies/${o.id}`}>
                                            {o.name}
                                        </Link>
                                    </td>
                                    <td className="p-3">{o.members_count}</td>
                                    <td className="p-3">
                                        <DeliveryStatus status={o.status} />
                                    </td>
                                    <td className="p-3">
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                router.patch(`/platform/organisations/${o.id}`, {
                                                    status: o.status === 'active' ? 'suspended' : 'active',
                                                })
                                            }
                                        >
                                            {o.status === 'active' ? 'Suspend' : 'Activate'}
                                        </Button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <div className="mt-4 flex items-center justify-between text-sm">
                    <span className="text-muted-foreground">
                        Page {organisations.current_page} of {organisations.last_page}
                    </span>
                    <div className="flex gap-3">
                        {organisations.prev_page_url && <Link href={organisations.prev_page_url}>Previous</Link>}
                        {organisations.next_page_url && <Link href={organisations.next_page_url}>Next</Link>}
                    </div>
                </div>
            </Panel>
            <div className="grid gap-6 lg:grid-cols-2">
                <Panel title="System configuration" description="Service settings and queue status.">
                    <dl className="space-y-4 text-sm">
                        {Object.entries(runtime).map(([k, v]) => (
                            <div key={k} className="flex justify-between gap-4">
                                <dt className="text-muted-foreground">{readableLabel(k)}</dt>
                                <dd className="text-right font-medium">{v}</dd>
                            </div>
                        ))}
                    </dl>
                </Panel>
                <Panel title="System audit log">
                    <ul className="max-h-72 space-y-4 overflow-auto">
                        {logs.map((l) => (
                            <li key={l.id} className="flex justify-between gap-3 text-sm">
                                <span>{readableLabel(l.action)}</span>
                                <time className="text-muted-foreground text-xs">{new Date(l.created_at).toLocaleDateString()}</time>
                            </li>
                        ))}
                    </ul>
                </Panel>
            </div>
            <Panel title="Users" description="Latest 20 accounts. Platform administrator access is managed from the server.">
                <div className="overflow-x-auto">
                    <table className="w-full text-left text-sm">
                        <thead>
                            <tr className="border-b">
                                <th className="p-3">Name</th>
                                <th className="p-3">Email</th>
                                <th className="p-3">Platform role</th>
                            </tr>
                        </thead>
                        <tbody>
                            {users.map((u) => (
                                <tr key={u.id} className="border-b last:border-0">
                                    <td className="p-3">{u.name}</td>
                                    <td className="p-3">{u.email}</td>
                                    <td className="p-3">{u.is_platform_admin ? 'Super administrator' : 'Member'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </Panel>
        </Workspace>
    );
}
