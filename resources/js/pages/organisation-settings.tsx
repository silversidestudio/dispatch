import { ConfirmDialog } from '@/components/confirm-dialog';
import { EmailBranding, type Branding } from '@/components/email-branding';
import { TrackingReview } from '@/components/provider-controls';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Errors, Panel, Workspace } from '@/components/workspace';
import { WorkspaceBranding } from '@/components/workspace-branding';
import { readableLabel } from '@/lib/labels';
import { router, useForm } from '@inertiajs/react';
type Props = {
    organisation: {
        id: number;
        name: string;
        website: string | null;
        postal_address: string | null;
        email_branding?: Branding | null;
        workspace_branding?: { primary_color?: string } | null;
        campaign_alert_preferences?: { notify_owners?: boolean; additional_user_ids?: number[] } | null;
        max_campaign_recipients: number | null;
        platform_max_campaign_recipients: number;
        campaign_pacing_interval_hours: number;
        simulation_pacing_interval_minutes: number;
        tracking: { open: boolean; click: boolean; reviewed_at: string | null };
        public_subscriptions_enabled: boolean;
        privacy_policy_url: string | null;
    };
    canUpdate: boolean;
    canManageMembers: boolean;
    members: { id: number; name: string; email: string; role: string }[];
};
export default function OrganisationSettings({ organisation, canUpdate, canManageMembers, members }: Props) {
    const f = useForm({ name: organisation.name, website: organisation.website ?? '', postal_address: organisation.postal_address ?? '' });
    const transfer = useForm({ member_id: '', confirmation: '' });
    const subscriptionSettings = useForm({
        public_subscriptions_enabled: organisation.public_subscriptions_enabled,
        privacy_policy_url: organisation.privacy_policy_url ?? '',
    });
    const campaignLimits = useForm({ max_campaign_recipients: organisation.max_campaign_recipients ? String(organisation.max_campaign_recipients) : '' });
    const campaignPacing = useForm({
        campaign_pacing_interval_hours: String(organisation.campaign_pacing_interval_hours),
        simulation_pacing_interval_minutes: String(organisation.simulation_pacing_interval_minutes),
    });
    const alerts = useForm({
        notify_owners: organisation.campaign_alert_preferences?.notify_owners ?? true,
        additional_user_ids: organisation.campaign_alert_preferences?.additional_user_ids ?? [] as number[],
    });
    return (
        <Workspace title="Workspace settings" subtitle={organisation.name}>
            <Panel
                title="Organisation details"
                description={canUpdate ? 'Company name, website and sender postal address.' : 'These details are view-only for your role.'}
            >
                <form
                    className="max-w-lg space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        f.patch(`/organisations/${organisation.id}`);
                    }}
                >
                    <Label htmlFor="name">Organisation name</Label>
                    <Input id="name" value={f.data.name} disabled={!canUpdate} onChange={(e) => f.setData('name', e.target.value)} />
                    <Label htmlFor="website">Company website</Label>
                    <Input id="website" disabled={!canUpdate} value={f.data.website} onChange={(e) => f.setData('website', e.target.value)} />
                    <Label htmlFor="postal-address">Sender postal address</Label>
                    <Input
                        id="postal-address"
                        disabled={!canUpdate}
                        value={f.data.postal_address}
                        onChange={(e) => f.setData('postal_address', e.target.value)}
                    />
                    <Errors errors={f.errors} />
                    {canUpdate && <Button disabled={f.processing}>Save changes</Button>}
                </form>
            </Panel>
            <WorkspaceBranding id={organisation.id} primaryColor={organisation.workspace_branding?.primary_color} canUpdate={canUpdate} />
            <EmailBranding id={organisation.id} branding={organisation.email_branding} canUpdate={canUpdate} />
            {canManageMembers && <Panel title="Campaign alert recipients" description="Owners receive hold and resume alerts by default. Campaign creators and the users who schedule campaigns are also notified. Platform administrators receive health-hold alerts.">
                <form className="space-y-4" onSubmit={(event) => { event.preventDefault(); alerts.patch(`/organisations/${organisation.id}/campaign-alerts`); }}>
                    <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={alerts.data.notify_owners} onChange={(e) => alerts.setData('notify_owners', e.target.checked)} /> Notify company owners</label>
                    <p className="text-sm font-medium">Additional workspace members</p>
                    {members.map((member) => <label key={member.id} className="flex items-center gap-2 text-sm">
                        <input type="checkbox" checked={alerts.data.additional_user_ids.includes(member.id)} onChange={(e) => alerts.setData('additional_user_ids', e.target.checked ? [...alerts.data.additional_user_ids, member.id] : alerts.data.additional_user_ids.filter((id) => id !== member.id))} />
                        {member.name} · {member.email}
                    </label>)}
                    <Errors errors={alerts.errors} />
                    <Button disabled={alerts.processing}>Save alert recipients</Button>
                </form>
            </Panel>}
            <Panel
                title="Campaign audience limit"
                description={`Set the maximum number of eligible recipients for a campaign in this workspace. The platform limit is ${organisation.platform_max_campaign_recipients.toLocaleString()}. This setting applies to new campaigns.`}
            >
                <form
                    className="max-w-xl space-y-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        campaignLimits.patch(`/organisations/${organisation.id}/campaign-limits`);
                    }}
                >
                    <Label htmlFor="max-campaign-recipients">Maximum recipients per campaign</Label>
                    <Input
                        id="max-campaign-recipients"
                        type="number"
                        min={1}
                        max={organisation.platform_max_campaign_recipients}
                        step={1}
                        placeholder={`Platform maximum (${organisation.platform_max_campaign_recipients.toLocaleString()})`}
                        value={campaignLimits.data.max_campaign_recipients}
                        disabled={!canUpdate}
                        onChange={(event) => campaignLimits.setData('max_campaign_recipients', event.target.value)}
                    />
                    <p className="text-muted-foreground text-sm">Leave blank to use the platform maximum. The platform administrator controls that maximum.</p>
                    <Errors errors={campaignLimits.errors} />
                    {canUpdate && <Button disabled={campaignLimits.processing}>Save campaign limit</Button>}
                </form>
            </Panel>
            <Panel
                title="Campaign sending pace"
                description="Set the wait between recipient batches for this workspace. Changes apply to new campaigns; campaigns already scheduled keep their saved pace."
            >
                <form
                    className="max-w-xl space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        campaignPacing.patch(`/organisations/${organisation.id}/campaign-pacing`);
                    }}
                >
                    <div className="space-y-2">
                        <Label htmlFor="campaign-pacing-interval-hours">Live campaign interval (hours)</Label>
                        <Input
                            id="campaign-pacing-interval-hours"
                            type="number"
                            min={1}
                            max={168}
                            step={1}
                            value={campaignPacing.data.campaign_pacing_interval_hours}
                            disabled={!canUpdate}
                            onChange={(event) => campaignPacing.setData('campaign_pacing_interval_hours', event.target.value)}
                        />
                        <p className="text-muted-foreground text-sm">The next live batch waits this long after the previous batch finishes. SendGrid warm-up and daily submission limits still apply.</p>
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="simulation-pacing-interval-minutes">Simulation interval (minutes)</Label>
                        <Input
                            id="simulation-pacing-interval-minutes"
                            type="number"
                            min={0}
                            max={1440}
                            step={1}
                            value={campaignPacing.data.simulation_pacing_interval_minutes}
                            disabled={!canUpdate}
                            onChange={(event) => campaignPacing.setData('simulation_pacing_interval_minutes', event.target.value)}
                        />
                        <p className="text-muted-foreground text-sm">Use 5 to release each simulation batch five minutes after the previous one. Set to 0 to turn simulation pacing off. Simulations never contact SendGrid or SMTP.</p>
                    </div>
                    <Errors errors={campaignPacing.errors} />
                    {canUpdate && <Button disabled={campaignPacing.processing}>Save sending pace</Button>}
                </form>
            </Panel>
            <Panel
                title="Public subscriptions"
                description="Allow people to subscribe to individual mailing lists through a hosted sign-up page. Subscribers must confirm by email before they become eligible for that list."
            >
                <form
                    className="max-w-xl space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        subscriptionSettings.patch(`/organisations/${organisation.id}/subscription-settings`);
                    }}
                >
                    <label className="flex items-start gap-3 text-sm">
                        <input
                            type="checkbox"
                            className="accent-primary mt-1 size-4"
                            checked={subscriptionSettings.data.public_subscriptions_enabled}
                            disabled={!canUpdate}
                            onChange={(event) => subscriptionSettings.setData('public_subscriptions_enabled', event.target.checked)}
                        />
                        <span>
                            <span className="block font-medium">Allow hosted sign-up pages</span>
                            <span className="text-muted-foreground">Each mailing list can then have its own shareable subscription link.</span>
                        </span>
                    </label>
                    <div className="space-y-2">
                        <Label htmlFor="privacy-policy-url">Privacy notice link</Label>
                        <Input
                            id="privacy-policy-url"
                            type="url"
                            placeholder="https://example.com/privacy"
                            value={subscriptionSettings.data.privacy_policy_url}
                            disabled={!canUpdate}
                            onChange={(event) => subscriptionSettings.setData('privacy_policy_url', event.target.value)}
                        />
                        <p className="text-muted-foreground text-sm">Shown on sign-up pages when provided.</p>
                    </div>
                    {canUpdate && <Button disabled={subscriptionSettings.processing}>Save subscription settings</Button>}
                    <Errors errors={subscriptionSettings.errors} />
                </form>
            </Panel>
            {canManageMembers && (
                <>
                    <Panel title="Members" description="The owner manages membership roles.">
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-sm">
                                <thead>
                                    <tr className="text-muted-foreground border-b">
                                        <th className="p-3">Name</th>
                                        <th className="p-3">Email</th>
                                        <th className="p-3">Role</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {members.map((m) => (
                                        <tr key={m.id} className="border-b last:border-0">
                                            <td className="p-3">{m.name}</td>
                                            <td className="p-3">{m.email}</td>
                                            <td className="p-3">
                                                {m.role === 'owner' ? (
                                                    'Owner'
                                                ) : (
                                                    <select
                                                        aria-label={`Role for ${m.name}`}
                                                        className="bg-background rounded-md border p-2"
                                                        value={m.role}
                                                        onChange={(e) =>
                                                            router.patch(`/organisations/${organisation.id}/members/${m.id}`, {
                                                                role: e.target.value,
                                                            })
                                                        }
                                                    >
                                                        {['administrator', 'campaign_manager', 'viewer'].map((r) => (
                                                            <option key={r} value={r}>
                                                                {readableLabel(r)}
                                                            </option>
                                                        ))}
                                                    </select>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </Panel>
                </>
            )}
            {canManageMembers && (
                <Panel
                    title="Ownership and membership"
                    description="Transfer ownership before removing the current owner. A workspace always needs an owner."
                >
                    <form
                        className="flex flex-wrap gap-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            transfer.post(`/organisations/${organisation.id}/transfer`);
                        }}
                    >
                        <select
                            aria-label="New owner"
                            className="bg-background rounded border p-2"
                            value={transfer.data.member_id}
                            onChange={(e) => transfer.setData('member_id', e.target.value)}
                        >
                            <option value="">Choose new owner</option>
                            {members
                                .filter((m) => m.role !== 'owner')
                                .map((m) => (
                                    <option value={m.id} key={m.id}>
                                        {m.name}
                                    </option>
                                ))}
                        </select>
                        <Input
                            aria-label="Confirm transfer"
                            className="max-w-xs"
                            placeholder="Type TRANSFER to confirm"
                            value={transfer.data.confirmation}
                            onChange={(e) => transfer.setData('confirmation', e.target.value)}
                        />
                        <Button>Transfer ownership</Button>
                    </form>
                    <Errors errors={transfer.errors} />
                    <div className="mt-5 space-y-3">
                        {members
                            .filter((m) => m.role !== 'owner')
                            .map((m) => (
                                <div key={m.id} className="flex justify-between text-sm">
                                    <span>
                                        {m.name} · {readableLabel(m.role)}
                                    </span>
                                    <ConfirmDialog
                                        trigger={
                                            <Button size="sm" variant="outline">
                                                Remove member
                                            </Button>
                                        }
                                        title={`Remove ${m.name} from this company?`}
                                        description="They will lose access to this company. Their account and activity history will remain."
                                        confirmLabel="Remove member"
                                        onConfirm={() => router.delete(`/organisations/${organisation.id}/members/${m.id}`)}
                                    />
                                </div>
                            ))}
                    </div>
                </Panel>
            )}
            {canUpdate && <TrackingReview companyId={organisation.id} tracking={organisation.tracking} />}
        </Workspace>
    );
}
