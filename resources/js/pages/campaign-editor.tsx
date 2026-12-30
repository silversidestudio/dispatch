import { CampaignWorkflow } from '@/components/campaign-workflow';
import { EmailEditor } from '@/components/email-editor';
import { Company, Field, Select } from '@/components/marketing';
import { PlainTextAlternative } from '@/components/plain-text-alternative';
import { Button } from '@/components/ui/button';
import { Errors, Panel, Workspace } from '@/components/workspace';
import { readableLabel } from '@/lib/labels';
import { SharedData } from '@/types';
import { useForm, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Campaign } from './campaigns';
import { Identity } from './identities';
import { Template } from './templates';
export default function Editor({
    company,
    campaign,
    identities,
    lists,
    segments,
    templates,
    defaultEmail,
    pacingIntervalHours,
    simulationPacingIntervalMinutes,
    priorWaveCount,
    sendGridWarmup,
    canUseSimulation,
    canUseSmtp,
}: {
    company: Company;
    campaign: Campaign | null;
    identities: Identity[];
    lists: { id: number; name: string; is_test: boolean }[];
    segments: { id: number; name: string }[];
    templates: Template[];
    defaultEmail: { html: string; text_body: string };
    pacingIntervalHours: number;
    simulationPacingIntervalMinutes: number;
    priorWaveCount: number;
    sendGridWarmup: {
        configured: boolean;
        configuration_error: string | null;
        account_age_days: number | null;
        ip_type: 'shared' | 'dedicated' | null;
        warmup_started_at: string | null;
        warmup_day: number;
        stage_number: number;
        stage_count: number;
        next_stage_day: number | null;
        maximum_batch_size: number | null;
        allowed_batch_sizes: number[];
        daily_limit: number | null;
        daily_used: number;
        daily_remaining: number;
        paused_at: string | null;
        pause_reason: string | null;
    };
    canUseSimulation: boolean;
    canUseSmtp: boolean;
}) {
    const f = useForm({
        delivery_mode: campaign?.delivery_mode ?? 'sendgrid_live',
        open_tracking: campaign?.open_tracking ?? false,
        click_tracking: campaign?.click_tracking ?? false,
        single_wave_only: campaign?.single_wave_only ?? false,
        pacing_auto_growth: campaign?.pacing_auto_growth ?? false,
        pacing_batch_size: String(campaign?.pacing_batch_size ?? ''),
        queue_summary_emails: campaign?.queue_summary_emails ?? [],
        queue_completion_notifications: campaign?.queue_completion_notifications ?? false,
        queue_daily_summary: campaign?.queue_daily_summary ?? false,
        name: campaign?.name ?? '',
        subject: campaign?.subject ?? '',
        preview_text: campaign?.preview_text ?? '',
        sending_identity_id: String(campaign?.sending_identity_id ?? identities.find((i) => i.is_default)?.id ?? identities[0]?.id ?? ''),
        reply_to: campaign?.reply_to ?? '',
        audience_type: campaign?.audience_type ?? 'list',
        audience_id: String(campaign?.audience_id ?? ''),
        html: campaign?.html ?? defaultEmail.html,
        text_body: campaign?.text_body ?? defaultEmail.text_body,
    });
    const [count, setCount] = useState<{ total: number; eligible: number; previously_sent: number } | null>(null);
    const [summaryEmails, setSummaryEmails] = useState((campaign?.queue_summary_emails ?? []).join('\n'));
    const { name: appName } = usePage<SharedData>().props;
    const base = `/organisations/${company.id}`;
    const campaignId = campaign?.id;
    const allBatchSizes = [50, 100, 250, 500, 1000, 2000, 2500, 3000, 5000, 7500, 10000, 20000];
    const isLiveDelivery = ['sendgrid_live', 'smtp_live'].includes(f.data.delivery_mode);
    const isPacedSimulation = f.data.delivery_mode === 'simulation' && simulationPacingIntervalMinutes > 0;
    const pacingEnabled = isLiveDelivery || isPacedSimulation;
    const paceDescription = f.data.delivery_mode === 'simulation'
        ? (isPacedSimulation
            ? `This simulation runs inside ${appName}; no email is sent. The first batch starts when the campaign is ready, then each later batch waits ${simulationPacingIntervalMinutes} minutes after the previous batch finishes.`
            : `Simulation runs inside ${appName} and never sends email. Set a simulation interval in Workspace settings to test timed batches.`)
        : f.data.single_wave_only
          ? `This campaign sends one group only. A follow-up group can be scheduled after ${pacingIntervalHours} hours; the daily provider warm-up allowance still applies.`
          : `The first batch starts when the campaign is ready; each later batch waits ${pacingIntervalHours} hours after the previous batch finishes. This interval is set in Workspace settings.`;
    const batchSizes = f.data.delivery_mode === 'sendgrid_live' ? sendGridWarmup.allowed_batch_sizes : allBatchSizes;
    useEffect(() => {
        setCount(null);
        if (!f.data.audience_id) return;
        const controller = new AbortController();
        const campaignQuery = campaignId ? `&campaign_id=${campaignId}` : '';
        fetch(`${base}/audience-preview?type=${f.data.audience_type}&id=${f.data.audience_id}${campaignQuery}`, {
            signal: controller.signal,
            headers: { Accept: 'application/json' },
        })
            .then((r) => (r.ok ? r.json() : null))
            .then(setCount)
            .catch(() => {});
        return () => controller.abort();
    }, [base, campaignId, f.data.audience_type, f.data.audience_id]);
    return (
        <Workspace
            title={campaign ? 'Edit campaign draft' : 'Create campaign'}
            subtitle="Give the campaign a name, choose its audience and compose the email. You can save a draft at any point."
        >
            <form
                className="space-y-6"
                onSubmit={(e) => {
                    e.preventDefault();
                    f.transform((data) => ({ ...data, queue_summary_emails: (data.queue_completion_notifications || data.queue_daily_summary) ? summaryEmails.split(/[,;\n]+/).map((email) => email.trim()).filter(Boolean) : [] }));
                    if (campaign) f.patch(`${base}/campaigns/${campaign.id}`);
                    else f.post(base + '/campaigns');
                }}
            >
                <CampaignWorkflow status={campaign?.status === 'ready' ? 'ready' : campaign ? 'draft' : 'not_saved'} />
                <Panel title="Sending email notifications" description="Choose which updates to receive. Both options are optional.">
                    <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={f.data.queue_completion_notifications} onChange={(e) => f.setData('queue_completion_notifications', e.target.checked)} /> Notify me when each sending group finishes</label>
                    <label className="mt-3 flex items-center gap-2 text-sm"><input type="checkbox" checked={f.data.queue_daily_summary} onChange={(e) => f.setData('queue_daily_summary', e.target.checked)} /> Include this campaign in the daily summary</label>
                    <p className="text-muted-foreground mt-2 text-xs">Group alerts follow submission. The daily email combines opted-in campaigns for this workspace at 09:00 UTC the next day. Provider feedback may arrive later.</p>
                    {(f.data.queue_completion_notifications || f.data.queue_daily_summary) && <div className="mt-3 space-y-2">
                        <label htmlFor="summary-emails" className="text-sm font-medium">Notification email addresses</label>
                        <textarea id="summary-emails" className="bg-background min-h-24 w-full rounded-md border p-3 text-sm" value={summaryEmails} required
                            onChange={(e) => setSummaryEmails(e.target.value)} placeholder="One email address per line" />
                        <p className="text-muted-foreground text-xs">Enter up to 10 addresses, one per line or separated by commas.</p>
                    </div>}
                    {Object.entries(f.errors).filter(([key]) => key.startsWith('queue_summary_emails')).map(([key, message]) => <p key={key} className="text-destructive text-sm">{message}</p>)}
                </Panel>
                <Panel title="Campaign details">
                    <div className="grid gap-4 md:grid-cols-2">
                        <Field label="Campaign name" required value={f.data.name} change={(v) => f.setData('name', v)} />
                        <Field label="Subject" required value={f.data.subject} change={(v) => f.setData('subject', v)} />
                        <Field label="Preview text" value={f.data.preview_text} change={(v) => f.setData('preview_text', v)} />
                        <Field label="Reply-to address (optional)" type="email" value={f.data.reply_to} change={(v) => f.setData('reply_to', v)} />
                        <Select label="From address" value={f.data.sending_identity_id} change={(v) => f.setData('sending_identity_id', v)}>
                            <option value="">Choose a sender</option>
                            {identities.map((i) => (
                                <option value={i.id} key={i.id}>
                                    {i.name} · {i.email} · {readableLabel(i.verification_status)}
                                </option>
                            ))}
                        </Select>
                    </div>
                </Panel>
                <Panel
                    title="Sending and tracking"
                    description={
                        canUseSimulation
                            ? 'Choose a test or enabled live service. Tracking is optional and remains off unless your organisation has approved it.'
                            : 'Choose an enabled live service. Tracking remains off unless your organisation has approved it.'
                    }
                >
                    {canUseSimulation || canUseSmtp ? (
                        <Select label="Delivery mode" value={f.data.delivery_mode} change={(v) => {
                            f.setData('delivery_mode', v);
                            if (v !== 'sendgrid_live') f.setData('pacing_auto_growth', false);
                            if (!['sendgrid_live', 'smtp_live', 'simulation'].includes(v)) {
                                f.setData('single_wave_only', false);
                                f.setData('pacing_batch_size', '');
                            } else if (v === 'simulation' && simulationPacingIntervalMinutes < 1) {
                                f.setData('single_wave_only', false);
                                f.setData('pacing_batch_size', '');
                            }
                        }}>
                            <option value="sendgrid_live">Send with SendGrid</option>
                            {canUseSmtp && <option value="smtp_live">Send with SMTP</option>}
                            {canUseSimulation && <option value="simulation">Simulation · stays in {appName}</option>}
                            {canUseSimulation && <option value="sendgrid_sandbox">SendGrid test · no email delivered</option>}
                        </Select>
                    ) : (
                        <p className="text-sm font-medium">Send with SendGrid</p>
                    )}
                    <div className="mt-4 flex flex-wrap gap-4">
                        <label className="flex gap-2 text-sm">
                            <input type="checkbox" checked={f.data.open_tracking} onChange={(e) => f.setData('open_tracking', e.target.checked)} />
                            Enable tracked opens
                        </label>
                        <label className="flex gap-2 text-sm">
                            <input type="checkbox" checked={f.data.click_tracking} onChange={(e) => f.setData('click_tracking', e.target.checked)} />
                            Enable tracked clicks
                        </label>
                    </div>
                </Panel>
                <Panel
                    title={f.data.delivery_mode === 'sendgrid_live' ? 'SendGrid warm-up and sending pace' : 'Sending pace'}
                    description={paceDescription}
                >
                    {f.data.delivery_mode === 'sendgrid_live' && (
                        <div className="mb-4 rounded-lg border p-4 text-sm">
                            {!sendGridWarmup.configured ? (
                                <p className="text-amber-700 dark:text-amber-400">SendGrid sending is held until a platform administrator confirms the account uses a shared or dedicated IP and checks the warm-up status.</p>
                            ) : (
                                <>
                                    <p>Automatic warm-up stage <strong>{sendGridWarmup.stage_number} of {sendGridWarmup.stage_count}</strong> · up to <strong>{sendGridWarmup.daily_limit?.toLocaleString()}</strong> submissions today.</p>
                                    <p className="mt-1">Used today: <strong>{sendGridWarmup.daily_used.toLocaleString()}</strong> · remaining: <strong>{sendGridWarmup.daily_remaining.toLocaleString()}</strong>.</p>
                                    {sendGridWarmup.next_stage_day !== null && <p className="mt-1 text-muted-foreground">The next increase requires time at this stage and healthy delivery feedback.</p>}
                                </>
                            )}
                            <p className="mt-1 text-muted-foreground">The available batch choices are limited by this stage, and the daily allowance is shared across campaigns. The ramp starts with the first live submission; unused days before that do not increase the limit.</p>
                            {sendGridWarmup.ip_type === 'shared' && <p className="mt-1 text-muted-foreground">Your account uses a SendGrid shared IP pool. SendGrid manages the IP pool; this is Dispatch’s account-level volume ramp.</p>}
                            {sendGridWarmup.ip_type === 'dedicated' && <p className="mt-1 text-muted-foreground">For a dedicated IP, also follow SendGrid’s IP warm-up guidance in your SendGrid account.</p>}
                        </div>
                    )}
                    {pacingEnabled ? (
                        <Select label={f.data.single_wave_only ? 'Recipients in this group' : f.data.delivery_mode === 'simulation' ? 'Simulation batch size' : 'Live campaign batch size'} value={f.data.pacing_auto_growth ? 'auto' : f.data.pacing_batch_size} change={(v) => {
                            f.setData('pacing_auto_growth', v === 'auto');
                            f.setData('pacing_batch_size', v === 'auto' ? '50' : v);
                            if (v === 'auto') f.setData('single_wave_only', false);
                        }}>
                            <option value="">Choose a batch size</option>
                            {f.data.delivery_mode === 'sendgrid_live' && !f.data.single_wave_only && <option value="auto">Automatic growth · follow warm-up allowance</option>}
                            {!f.data.pacing_auto_growth && f.data.pacing_batch_size && !batchSizes.includes(Number(f.data.pacing_batch_size)) && (
                                <option value={f.data.pacing_batch_size} disabled>{Number(f.data.pacing_batch_size).toLocaleString()} · no longer approved</option>
                            )}
                            {batchSizes.map((size) => (
                                <option value={String(size)} key={size}>
                                    {f.data.single_wave_only
                                        ? `${size.toLocaleString()} recipients in this group`
                                        : `${size.toLocaleString()} recipients every ${f.data.delivery_mode === 'simulation' ? `${simulationPacingIntervalMinutes} minutes` : `${pacingIntervalHours} hours`}`}
                                </option>
                            ))}
                        </Select>
                    ) : f.data.delivery_mode === 'simulation' ? (
                        <p className="rounded-lg border border-dashed p-3 text-sm text-muted-foreground">Timed simulation batches are off. Set a simulation interval in Workspace settings to enable them.</p>
                    ) : null}
                    {f.data.pacing_auto_growth && (
                        <p className="mt-2 text-sm text-muted-foreground">Each group uses the current SendGrid warm-up allowance, with a {pacingIntervalHours}-hour gap after the previous group finishes. The daily limit applies across all campaigns.</p>
                    )}
                    {pacingEnabled && (
                        <label className="mt-4 flex items-start gap-3 rounded-lg border p-4 text-sm">
                            <input type="checkbox" className="mt-1" checked={f.data.single_wave_only} onChange={(event) => {
                                f.setData('single_wave_only', event.target.checked);
                                if (event.target.checked) f.setData('pacing_auto_growth', false);
                            }} />
                            <span>
                                <span className="block font-medium">Send one group only</span>
                                <span className="text-muted-foreground mt-1 block">Process up to the selected group size, then stop. You can prepare the next group after it finishes. Leave this off to continue through the full audience in paced batches.</span>
                            </span>
                        </label>
                    )}
                </Panel>
                <Panel
                    title="Audience"
                    description="Only eligible contacts are included. Suppressed and archived contacts stay out, even when they belong to the selected list."
                >
                    {priorWaveCount > 0 && (
                        <div className="mb-4 rounded-lg border border-primary/30 bg-primary/5 p-4 text-sm">
                            <p className="font-medium">Follow-up send · wave {priorWaveCount + 1}</p>
                            <p className="text-muted-foreground mt-1">This draft continues an earlier campaign series. Contacts already processed in this delivery mode or still in an active group will be skipped automatically.</p>
                        </div>
                    )}
                    <div className="grid gap-4 md:grid-cols-2">
                        <Select
                            label="Audience type"
                            value={f.data.audience_type}
                            change={(v) => {
                                f.setData('audience_type', v);
                                f.setData('audience_id', '');
                            }}
                        >
                            <option value="list">Mailing list</option>
                            <option value="segment">Dynamic segment</option>
                        </Select>
                        <Select label="Audience" value={f.data.audience_id} change={(v) => f.setData('audience_id', v)}>
                            <option value="">Choose a list or segment</option>
                            {(f.data.audience_type === 'list' ? lists : segments).map((a) => (
                                <option value={a.id} key={a.id}>
                                    {a.name}
                                    {'is_test' in a && a.is_test ? ' · Test audience' : ''}
                                </option>
                            ))}
                        </Select>
                    </div>
                    {count && (
                        <p role="status" className="mt-4 text-sm">
                            {count.total.toLocaleString()} contacts · {count.eligible.toLocaleString()} eligible remain · {count.previously_sent.toLocaleString()} already sent or in another wave · {Math.max(0, count.total - count.eligible - count.previously_sent).toLocaleString()} currently ineligible
                            {f.data.single_wave_only && f.data.pacing_batch_size && <span className="block font-medium">This group will include up to {Math.min(count.eligible, Number(f.data.pacing_batch_size)).toLocaleString()} recipients.</span>}
                        </p>
                    )}
                </Panel>
                <Panel title="Email content">
                    <div className="space-y-5">
                        <Select
                            label="Start from a template"
                            value=""
                            change={(v) => {
                                const t = templates.find((t) => t.id === Number(v));
                                if (t)
                                    f.setData({
                                        ...f.data,
                                        html: t.html,
                                        text_body: t.text_body,
                                        subject: t.subject,
                                        preview_text: t.preview_text ?? '',
                                    });
                            }}
                        >
                            <option value="">Start without a template</option>
                            {templates.map((t) => (
                                <option key={t.id} value={t.id}>
                                    {t.name}
                                </option>
                            ))}
                        </Select>
                        <EmailEditor buttonColour={company.email_branding?.button_color} value={f.data.html} onChange={(v) => f.setData('html', v)} />
                        <PlainTextAlternative
                            companyId={company.id}
                            html={f.data.html}
                            value={f.data.text_body}
                            onChange={(v) => f.setData('text_body', v)}
                        />
                    </div>
                </Panel>
                <Errors errors={f.errors} />
                <Button disabled={f.processing}>Save campaign draft</Button>
            </form>
        </Workspace>
    );
}
