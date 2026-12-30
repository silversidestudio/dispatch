import { ConfirmDialog } from '@/components/confirm-dialog';
import { DeliveryStatus } from '@/components/delivery-status';
import { StatCards } from '@/components/stat-cards';
import { ProviderIdentity, VerifyIdentity } from '@/components/provider-controls';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Errors, Panel, Workspace } from '@/components/workspace';
import { readableLabel } from '@/lib/labels';
import { SharedData } from '@/types';
import { router, useForm, usePage } from '@inertiajs/react';
import { Activity, FlaskConical, Megaphone, UsersRound } from 'lucide-react';
import { useEffect, useState } from 'react';
type Member = { id: number; name: string; email: string; role: string; status: string };
export default function Company({
    company,
    members,
    invites,
    audit,
    userOptions,
    counts,
    deliveryActivity,
    sendingIdentities,
    sendGridWarmup,
    blockedEvents,
}: {
    blockedEvents: { id: number; campaign_id: number; occurred_at: string; category: string | null }[];
    sendingIdentities: ProviderIdentity[];
    sendGridWarmup: {
        configured: boolean;
        configuration_error: string | null;
        account_started_at: string | null;
        account_age_days: number | null;
        ip_type: 'shared' | 'dedicated' | null;
        native_warmup_confirmed: boolean;
        warmup_started_at: string | null;
        warmup_day: number;
        stage_number: number;
        stage_count: number;
        next_stage_day: number | null;
        next_stage_earliest_at: string | null;
        next_health_review_at: string;
        next_daily_reset_at: string;
        maximum_batch_size: number | null;
        allowed_batch_sizes: number[];
        daily_limit: number | null;
        daily_limit_ceiling: number;
        daily_used: number;
        daily_remaining: number;
        paused_at: string | null;
        pause_reason: string | null;
        stages: { day: number; daily_limit: number }[];
        reviewed_at: string | null;
        stage_started_at: string | null;
        health_checked_at: string | null;
        health_hold_at: string | null;
        health_hold_reason: string | null;
        health: { status: string; counts: Record<string, number>; rates: Record<string, number | null>; reasons: string[]; warnings?: string[]; window_days: number; provider_ip_warning?: boolean } | null;
    };
    counts: Record<string, number>;
    deliveryActivity: { type: string; provider: string | null; total: number; simulated: boolean }[];
    company: { id: number; name: string; website: string | null; postal_address: string | null };
    members: Member[];
    invites: { id: number; email: string; role: string; expires_at: string }[];
    audit: { id: number; action: string; created_at: string }[];
    userOptions: Member[];
}) {
    const base = `/platform/companies/${company.id}`;
    const [reviewEvent, setReviewEvent] = useState('');
    const review = useForm({ note: '', confirmed: false as boolean });
    useEffect(() => {
        const timer = setInterval(() => router.reload({ only: ['sendGridWarmup', 'blockedEvents'] }), 30000);
        return () => clearInterval(timer);
    }, []);
    const f = useForm({ name: company.name, website: company.website ?? '', postal_address: company.postal_address ?? '' });
    const add = useForm({ user_id: '', role: 'viewer' });
    const invite = useForm({ email: '', role: 'viewer' });
    const transfer = useForm({ member_id: '', confirmation: '' });
    const warmup = useForm({
        account_started_at: sendGridWarmup.account_started_at ?? '',
        warmup_started_at: sendGridWarmup.warmup_started_at?.slice(0, 10) ?? '',
        ip_type: sendGridWarmup.ip_type ?? '',
        native_ip_warmup_confirmed: sendGridWarmup.native_warmup_confirmed,
        paused: Boolean(sendGridWarmup.paused_at),
        pause_reason: sendGridWarmup.pause_reason ?? '',
        clear_health_hold: false as boolean,
        notify_hold_cleared: false as boolean,
        health_review_note: '',
    });
    const { flash, errors } = usePage<SharedData>().props;
    return (
        <Workspace title={company.name} subtitle="Company status, membership and delivery setup.">
            <Errors errors={errors as Record<string, string>} />
            <Panel title="Company activity" description="Company totals across all time. Campaign content and recipient details are not shown here.">
                <StatCards items={[
                    { label: 'Contacts', value: counts.contacts ?? 0, icon: UsersRound },
                    { label: 'Campaigns', value: counts.campaigns ?? 0, icon: Megaphone },
                    { label: 'Simulated attempts', value: counts.simulated_attempts ?? 0, icon: FlaskConical, description: 'Local test attempts' },
                ]} />
                <div className="mt-6">
                    <div className="mb-3 flex items-center gap-2"><Activity aria-hidden="true" className="text-primary size-4" /><h3 className="font-medium">Delivery event totals</h3></div>
                    <p className="text-muted-foreground mb-3 text-xs">Events can include multiple updates for the same message. These totals are not unique recipients.</p>
                    <div className="grid gap-4 lg:grid-cols-2">
                        {[false, true].map((simulated) => {
                            const rows = deliveryActivity.filter((event) => event.simulated === simulated);
                            return <div key={String(simulated)} className="min-w-0 overflow-hidden rounded-xl border">
                                <h4 className="bg-muted/40 border-b px-4 py-3 text-sm font-semibold">{simulated ? 'Simulated events' : 'Live provider events'}</h4>
                                {rows.length ? <table className="w-full text-left text-sm">
                                    <thead className="text-muted-foreground text-xs"><tr><th className="px-4 py-2">Event</th><th className="px-2 py-2">Provider</th><th className="px-4 py-2 text-right">Total</th></tr></thead>
                                    <tbody className="divide-y">{rows.map((event) => <tr key={`${event.provider}-${event.type}`}>
                                        <td className="px-4 py-2.5">{readableLabel(event.type)}</td>
                                        <td className="text-muted-foreground px-2 py-2.5">{event.provider === 'sendgrid' ? 'SendGrid' : event.provider === 'smtp' ? 'SMTP' : event.provider ? readableLabel(event.provider) : '—'}</td>
                                        <td className="px-4 py-2.5 text-right font-medium tabular-nums">{Number(event.total).toLocaleString()}</td>
                                    </tr>)}</tbody>
                                </table> : <p className="text-muted-foreground px-4 py-4 text-sm">No events recorded.</p>}
                            </div>;
                        })}
                    </div>
                </div>
            </Panel>
            <Panel
                title="Sending domain authorisation"
                description="Platform control applies to identity/domain configuration only, not private campaign content."
            >
                {sendingIdentities.map((i) => (
                    <div key={i.id} className="mb-5 rounded-lg border p-4 text-sm">
                        <p>
                            {i.name} · {i.email} · {i.domain} · <DeliveryStatus status={i.verification_status} />
                        </p>
                        <VerifyIdentity companyId={company.id} identity={i} />
                    </div>
                ))}
            </Panel>
            <Panel
                title="SendGrid warm-up"
                description="Dispatch raises the company’s daily maximum in stages. Workspace users cannot set or bypass the limit."
            >
                <div className="mb-4 rounded-lg border p-4 text-sm">
                    <p className="font-medium">{sendGridWarmup.paused_at ? 'Live sending is paused' : sendGridWarmup.configured ? `Warm-up stage ${sendGridWarmup.stage_number} of ${sendGridWarmup.stage_count}` : 'Live sending is held until warm-up is configured'}</p>
                    <p className="mt-1 text-muted-foreground">
                        {sendGridWarmup.warmup_started_at ? `Ramp day ${sendGridWarmup.warmup_day}.` : 'The first live submission starts the ramp at its lowest stage.'}
                        {' · '}
                        {sendGridWarmup.daily_used.toLocaleString()} of {sendGridWarmup.daily_limit?.toLocaleString() ?? '—'} daily submissions reserved today.
                    </p>
                    <div className="mt-3 rounded-md border p-3" role="status">
                        <p className="font-semibold">{sendGridWarmup.configuration_error ? 'Sending on hold' : sendGridWarmup.daily_remaining === 0 ? 'Daily allowance reached' : 'Sending available'}</p>
                        {sendGridWarmup.configuration_error ? <>
                            <p className="mt-1">{sendGridWarmup.health_hold_reason ?? sendGridWarmup.configuration_error}</p>
                            <p className="text-muted-foreground mt-1">{sendGridWarmup.health_hold_at ? 'An administrator must clear this hold after review. No automatic resume time is set.' : 'An administrator must resolve this setting before sending resumes.'}</p>
                            {sendGridWarmup.health_hold_at && <p className="text-muted-foreground mt-1">Next scheduled health review {new Date(sendGridWarmup.next_health_review_at).toLocaleString()} (local time).</p>}
                        </> : sendGridWarmup.daily_remaining === 0 ? <p className="text-muted-foreground mt-1">Next daily allowance begins {new Date(sendGridWarmup.next_daily_reset_at).toLocaleString()} (local time), subject to campaign timing and checks.</p>
                            : <p className="text-muted-foreground mt-1">{sendGridWarmup.daily_remaining.toLocaleString()} submissions available today across campaigns.</p>}
                    </div>
                    {sendGridWarmup.health && (
                        <div className="mt-3 space-y-1 border-t pt-3">
                            <p className="font-medium">Feedback health · {readableLabel(sendGridWarmup.health.status)}</p>
                            <p className="text-muted-foreground">Last {sendGridWarmup.health.window_days} days · {sendGridWarmup.health.counts.delivered.toLocaleString()} delivered · {sendGridWarmup.health.counts.observed.toLocaleString()} recipients with feedback · {sendGridWarmup.health.counts.active_days} active days</p>
                            <dl className="grid grid-cols-2 gap-2 py-2 sm:grid-cols-4">
                                {Object.entries(sendGridWarmup.health.rates).map(([label, rate]) => <div key={label} className="rounded-lg border p-2.5">
                                    <dt className="text-muted-foreground text-xs">{readableLabel(label)}</dt>
                                    <dd className="mt-1 font-semibold tabular-nums">{rate === null ? 'N/A' : rate.toFixed(2) + '%'}</dd>
                                </div>)}
                            </dl>
                            {Boolean(sendGridWarmup.health.counts.provider_ip_blocks) && <p className="text-muted-foreground">Shared IP reputation blocks · {sendGridWarmup.health.counts.provider_ip_blocks}</p>}
                            {(sendGridWarmup.health.warnings ?? []).map((warning) => <p key={warning} className="text-amber-700 dark:text-amber-300">{warning}</p>)}
                            {sendGridWarmup.health.provider_ip_warning && <p className="text-amber-700 dark:text-amber-300">Shared IP blocks are elevated. Sending can continue at the current stage while growth waits for feedback to improve.</p>}
                            <p className="text-xs text-muted-foreground">Checked {sendGridWarmup.health_checked_at ?? 'not yet'}. Rates use recipients with feedback.</p>
                        </div>
                    )}
                    {sendGridWarmup.health_hold_at && <p className="mt-2 font-medium text-amber-700 dark:text-amber-400">Health hold · {sendGridWarmup.health_hold_reason}</p>}
                    {sendGridWarmup.health_hold_at && <Button type="button" variant="outline" className="mt-3"
                        onClick={() => router.post(`${base}/send-current-hold-alert`, {}, { preserveScroll: true })}>
                        Send current hold alert to me
                    </Button>}
                    {sendGridWarmup.configuration_error && <p className="mt-2 text-amber-700 dark:text-amber-400">{sendGridWarmup.configuration_error}</p>}
                    <div className="mt-4">
                        <p className="font-medium">Warm-up progression</p>
                        <p className="text-muted-foreground mt-1 text-xs">Each increase requires the minimum time at the current stage and healthy feedback. Times are shown in your local time.</p>
                        <table className="mt-3 w-full text-left text-sm">
                            <thead className="text-muted-foreground border-b text-xs"><tr><th className="py-2 pr-2">Stage</th><th className="pr-2">Daily limit</th><th>Progress</th></tr></thead>
                            <tbody className="divide-y">
                                {sendGridWarmup.stages.map((stage, index) => (
                                    <tr key={stage.day} className={index + 1 === sendGridWarmup.stage_number ? 'bg-primary/5' : ''}>
                                        <td className="py-2 pr-2">{index + 1} · Day {stage.day + 1}</td>
                                        <td className="pr-2 tabular-nums">{stage.daily_limit.toLocaleString()}</td>
                                        <td className="py-2">{index + 1 < sendGridWarmup.stage_number ? 'Complete' : index + 1 === sendGridWarmup.stage_number ? 'Current stage' : index + 1 === sendGridWarmup.stage_number + 1 && sendGridWarmup.next_stage_earliest_at ? `Earliest ${new Date(sendGridWarmup.next_stage_earliest_at).toLocaleString()}` : 'Awaiting prior stage'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>
                {sendGridWarmup.ip_type === 'shared' && blockedEvents.length > 0 && (
                    <div className="mb-4 space-y-3 rounded-lg border p-4 text-sm">
                        <p className="font-medium">Review shared IP blocks</p>
                        <p className="text-muted-foreground">Classify a past block only when SendGrid's response confirms a shared IP reputation listing. Other blocks remain part of the health check.</p>
                        <form className="space-y-2" onSubmit={(event) => {
                            event.preventDefault();
                            review.post(`${base}/sendgrid-blocks/${reviewEvent}/review`, { onSuccess: () => { setReviewEvent(''); review.reset(); } });
                        }}>
                            <Label htmlFor="review-block">Blocked event</Label>
                            <select id="review-block" className="bg-background w-full rounded-md border px-3 py-2" value={reviewEvent} onChange={(event) => setReviewEvent(event.target.value)} required>
                                <option value="">Choose an event</option>
                                {blockedEvents.filter((event) => !event.category).map((event) => <option key={event.id} value={event.id}>Campaign {event.campaign_id} · {new Date(event.occurred_at).toLocaleString()} · Event {event.id}</option>)}
                            </select>
                            <Label htmlFor="review-block-note">Evidence and review note</Label>
                            <Input id="review-block-note" value={review.data.note} onChange={(event) => review.setData('note', event.target.value)} minLength={10} required />
                            <label className="flex items-center gap-2"><input type="checkbox" checked={review.data.confirmed} onChange={(event) => review.setData('confirmed', event.target.checked)} required /> I verified this was a shared IP reputation block.</label>
                            <Errors errors={review.errors} />
                            <Button disabled={!reviewEvent || review.processing}>Record review</Button>
                        </form>
                    </div>
                )}
                <form
                    className="grid max-w-3xl gap-4 md:grid-cols-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        warmup.patch(`${base}/sendgrid-warmup`, { onSuccess: () => warmup.reset('clear_health_hold', 'notify_hold_cleared', 'health_review_note') });
                    }}
                >
                    <div>
                        <Label htmlFor="sendgrid-account-started">SendGrid account active since (optional)</Label>
                        <Input id="sendgrid-account-started" type="date" value={warmup.data.account_started_at} onChange={(event) => warmup.setData('account_started_at', event.target.value)} />
                        <p className="mt-1 text-xs text-muted-foreground">For reference only. Account age does not skip the Dispatch ramp.</p>
                    </div>
                    <div>
                        <Label htmlFor="sendgrid-ip-type">SendGrid sending IP</Label>
                        <select id="sendgrid-ip-type" className="bg-background w-full rounded-md border px-3 py-2 text-sm" value={warmup.data.ip_type} onChange={(event) => warmup.setData('ip_type', event.target.value)}>
                            <option value="">Choose account type</option>
                            <option value="shared">Shared IP pool (Trial or Essentials)</option>
                            <option value="dedicated">Dedicated IP</option>
                        </select>
                    </div>
                    <div>
                        <Label htmlFor="sendgrid-warmup-start">Ramp started on</Label>
                        <Input id="sendgrid-warmup-start" type="date" value={warmup.data.warmup_started_at} onChange={(event) => warmup.setData('warmup_started_at', event.target.value)} />
                        <p className="mt-1 text-xs text-muted-foreground">The first live submission starts the ramp. Stage increases require elapsed time and healthy feedback. Changing this date cannot skip stages.</p>
                    </div>
                    {warmup.data.ip_type === 'dedicated' && <div className="space-y-2">
                        <label className="flex items-center gap-2 text-sm font-medium">
                            <input type="checkbox" checked={warmup.data.native_ip_warmup_confirmed} onChange={(event) => warmup.setData('native_ip_warmup_confirmed', event.target.checked)} />
                            SendGrid’s dedicated IP warm-up is configured
                        </label>
                        <p className="text-xs text-muted-foreground">Check this after enabling or confirming IP warm-up in SendGrid.</p>
                    </div>}
                    <div className="space-y-2">
                        <label className="flex items-center gap-2 text-sm font-medium">
                            <input type="checkbox" checked={warmup.data.paused} onChange={(event) => warmup.setData('paused', event.target.checked)} />
                            Pause live SendGrid sending
                        </label>
                        {warmup.data.paused && <div><Label htmlFor="sendgrid-pause-reason">Reason</Label><Input id="sendgrid-pause-reason" value={warmup.data.pause_reason} onChange={(event) => warmup.setData('pause_reason', event.target.value)} required /></div>}
                    </div>
                    {sendGridWarmup.health_hold_at && <div className="space-y-2 md:col-span-2">
                        <label className="flex items-center gap-2 text-sm font-medium">
                            <input type="checkbox" checked={warmup.data.clear_health_hold} onChange={(event) => warmup.setData({ ...warmup.data, clear_health_hold: event.target.checked, notify_hold_cleared: false })} />
                            Clear health hold after reviewing feedback
                        </label>
                        {warmup.data.clear_health_hold && <><label className="flex items-center gap-2 text-sm">
                            <input type="checkbox" checked={warmup.data.notify_hold_cleared} onChange={(event) => warmup.setData('notify_hold_cleared', event.target.checked)} />
                            Notify health alert recipients that the hold was cleared
                        </label><div>
                            <Label htmlFor="health-review-note">Review note</Label>
                            <Input id="health-review-note" value={warmup.data.health_review_note} onChange={(event) => warmup.setData('health_review_note', event.target.value)} required minLength={10} />
                        </div></>}
                    </div>}
                    <div className="md:col-span-2">
                        <Errors errors={warmup.errors} />
                        <Button disabled={warmup.processing}>Save warm-up settings</Button>
                    </div>
                </form>
                <p className="mt-4 text-xs text-muted-foreground">
                    The daily maximum is shared across campaigns. Dispatch reserves each submission before contacting SendGrid, including uncertain attempts, so retries cannot exceed the limit. SendGrid may apply additional account-specific restrictions. Shared IP plans use SendGrid-managed warmed pools; dedicated IPs need SendGrid’s own IP warm-up as well.
                </p>
            </Panel>
            <Panel title="Company profile">
                <form
                    className="max-w-xl space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        f.patch(base);
                    }}
                >
                    {(['name', 'website', 'postal_address'] as const).map((k) => (
                        <div key={k}>
                            <Label htmlFor={k}>{{ name: 'Company name', website: 'Website', postal_address: 'Sender postal address' }[k]}</Label>
                            <Input id={k} value={f.data[k]} onChange={(e) => f.setData(k, e.target.value)} />
                        </div>
                    ))}
                    <Errors errors={f.errors} />
                    <Button disabled={f.processing}>Save company</Button>
                </form>
            </Panel>
            <Panel title="Members">
                <div className="overflow-auto">
                    <table className="w-full text-left text-sm">
                        <thead>
                            <tr>
                                <th className="p-3">Member</th>
                                <th>Role</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            {members.map((m) => (
                                <tr key={m.id} className="border-t">
                                    <td className="p-3">
                                        {m.name}
                                        <div className="text-muted-foreground text-xs">
                                            {m.email} · <DeliveryStatus status={m.status} />
                                        </div>
                                    </td>
                                    <td>
                                        {m.role === 'owner' ? (
                                            'Owner'
                                        ) : (
                                            <select
                                                aria-label={`Role for ${m.name}`}
                                                className="bg-background rounded border p-2"
                                                value={m.role}
                                                onChange={(e) => router.patch(`${base}/members/${m.id}`, { role: e.target.value })}
                                            >
                                                {['administrator', 'campaign_manager', 'viewer'].map((r) => (
                                                    <option key={r} value={r}>
                                                        {readableLabel(r)}
                                                    </option>
                                                ))}
                                            </select>
                                        )}
                                    </td>
                                    <td>
                                        <ConfirmDialog
                                            trigger={
                                                <Button size="sm" variant="outline">
                                                    Remove
                                                </Button>
                                            }
                                            title={`Remove ${m.name} from this company?`}
                                            description="They will lose access to this company. Their account and activity history will remain."
                                            confirmLabel="Remove member"
                                            onConfirm={() => router.delete(`${base}/members/${m.id}`)}
                                        />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </Panel>
            <div className="grid gap-6 lg:grid-cols-2">
                <Panel title="Add a member">
                    <form
                        className="space-y-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            add.post(base + '/members');
                        }}
                    >
                        <Label htmlFor="existing-user">User</Label>
                        <select
                            id="existing-user"
                            required
                            className="bg-background w-full rounded border p-2"
                            value={add.data.user_id}
                            onChange={(e) => add.setData('user_id', e.target.value)}
                        >
                            <option value="">Choose an account</option>
                            {userOptions
                                .filter((u) => !members.some((m) => m.id === u.id))
                                .map((u) => (
                                    <option value={u.id} key={u.id}>
                                        {u.name} · {u.email}
                                    </option>
                                ))}
                        </select>
                        <Role value={add.data.role} change={(r) => add.setData('role', r)} />
                        <Errors errors={add.errors} />
                        <Button>Add member</Button>
                    </form>
                </Panel>
                <Panel title="Invite a user">
                    <form
                        className="space-y-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            invite.post(base + '/invitations');
                        }}
                    >
                        <Label htmlFor="email">Invitation email</Label>
                        <Input id="email" type="email" required value={invite.data.email} onChange={(e) => invite.setData('email', e.target.value)} />
                        <Role value={invite.data.role} change={(r) => invite.setData('role', r)} />
                        <Errors errors={invite.errors} />
                        <Button>Create invitation</Button>
                    </form>
                    {flash.invitation_url && (
                        <Input
                            aria-label="Invitation link"
                            readOnly
                            value={flash.invitation_url}
                            className="mt-4"
                            onFocus={(e) => e.target.select()}
                        />
                    )}
                    <ul className="mt-4 space-y-2 text-sm">
                        {invites.map((i) => (
                            <li key={i.id}>
                                {i.email} · {readableLabel(i.role)} · expires {new Date(i.expires_at).toLocaleDateString()}
                            </li>
                        ))}
                    </ul>
                </Panel>
            </div>
            <Panel
                title="Transfer ownership"
                description="Promotes an existing active member and changes previous owners to administrators. This action is audited."
            >
                <form
                    className="flex flex-wrap gap-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        transfer.post(base + '/transfer');
                    }}
                >
                    <select
                        aria-label="New owner"
                        required
                        className="bg-background rounded border p-2"
                        value={transfer.data.member_id}
                        onChange={(e) => transfer.setData('member_id', e.target.value)}
                    >
                        <option value="">Select new owner</option>
                        {members
                            .filter((m) => m.status === 'active' && m.role !== 'owner')
                            .map((m) => (
                                <option value={m.id} key={m.id}>
                                    {m.name}
                                </option>
                            ))}
                    </select>
                    <Input
                        aria-label="Confirm transfer"
                        className="max-w-xs"
                        placeholder="Type TRANSFER"
                        required
                        value={transfer.data.confirmation}
                        onChange={(e) => transfer.setData('confirmation', e.target.value)}
                    />
                    <Button>Transfer ownership</Button>
                </form>
                <Errors errors={transfer.errors} />
            </Panel>
            <Panel title="Company audit history">
                <ul className="space-y-2 text-sm">
                    {audit.map((a) => (
                        <li key={a.id}>
                            {readableLabel(a.action)} · {new Date(a.created_at).toLocaleString()}
                        </li>
                    ))}
                </ul>
            </Panel>
        </Workspace>
    );
}
function Role({ value, change }: { value: string; change: (r: string) => void }) {
    return (
        <select
            aria-label="Membership role"
            className="bg-background w-full rounded border p-2"
            value={value}
            onChange={(e) => change(e.target.value)}
        >
            {['viewer', 'campaign_manager', 'administrator'].map((r) => (
                <option key={r} value={r}>
                    {readableLabel(r)}
                </option>
            ))}
        </select>
    );
}
