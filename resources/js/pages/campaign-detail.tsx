import { ConfirmDialog } from '@/components/confirm-dialog';
import { CampaignWorkflow } from '@/components/campaign-workflow';
import { DeliveryStatus } from '@/components/delivery-status';
import { EmailPreview } from '@/components/email-preview';
import { Company, Field, Metrics, Page, Pages, Select } from '@/components/marketing';
import { Button } from '@/components/ui/button';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { Errors, Panel, Workspace } from '@/components/workspace';
import { readableLabel } from '@/lib/labels';
import { SharedData } from '@/types';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { CalendarClock, ChevronDown, CircleCheckBig, LoaderCircle } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Campaign } from './campaigns';

type ProgressRow = { label: string; value: number; detail?: string };

export default function Detail({
    company,
    campaign,
    pacingIntervalHours,
    sendGridWarmup,
    campaignHold,
    preflight,
    stats,
    lastSendGridFeedbackAt,
    processingStartedAt,
    recipients,
    events,
    deliveryIssues,
    history,
    notificationHistory,
    queueSummaries,
    eventsPerPage,
    historyPerPage,
    canManage,
    canUseSimulation,
    simulationPacingIntervalMinutes,
    canUseSmtp,
    canUseBi,
    biImport,
    biOps,
}: {
    company: Company;
    campaign: Campaign;
    pacingIntervalHours: number;
    simulationPacingIntervalMinutes: number;
    sendGridWarmup: {
        configured: boolean;
        maximum_batch_size: number | null;
        daily_limit: number | null;
        daily_used: number;
        daily_remaining: number;
    };
    campaignHold: { reason: string; next_at: string | null; review_at?: string | null; health_review?: { window_days: number; counts: Record<string, number>; checked_at: string | null } | null } | null;
    preflight: {
        sender: string;
        pilot?: { enabled: boolean; recipient_allowlist_enabled: boolean; daily_limit: number };
        sender_name: string;
        sender_email: string;
        postal_address: string | null;
        tracking: { open: boolean; click: boolean };
        errors: string[];
        total: number | null;
        eligible: number | null;
        excluded: number | null;
    };
    stats: Record<string, number | null>;
    lastSendGridFeedbackAt: string | null;
    processingStartedAt: string | null;
    recipients: Page<{ id: number; email: string; status: string; attempt_count: number }>;
    events: Page<{ id: number; type: string; created_at: string; simulated: boolean }>;
    deliveryIssues: Page<{ id: number; type: string; email: string | null; occurred_at: string; smtp_code: string | null; reason: string; diagnostic: string | null }>;
    history: Page<{ id: number; action: string; created_at: string; metadata?: { diagnostic?: string } }>;
    notificationHistory: Page<{ id: number; event: string; status: string; sent_at: string | null; created_at: string; member_name: string | null }>;
    queueSummaries: Page<{ id: number; first_batch: number; last_batch: number; status: string; finished_at: string | null; report_at: string | null; report_mode: string; notify_on_finish: boolean; daily_summary: boolean; sent_count: number; attention_count: number }>;
    eventsPerPage: number;
    historyPerPage: number;
    canManage: boolean;
    canUseSimulation: boolean;
    canUseSmtp: boolean;
    canUseBi: boolean;
    biImport: null | { id: number; list_name: string | null; status: string; eligibility_status: string; imported_count: number; duplicate_count: number; page_count: number; error_code: string | null };
    biOps: null | { held_recipients: number; suppression_feedback_waiting: number; delivery_feedback_waiting: number; last_sync_at: string | null };
}) {
    const mode = campaign.delivery_mode;
    const eligibleCount = Number(campaign.recipient_snapshot_eligible ?? 0);
    const acceptedCount = Number(stats.recipients_accepted ?? 0);
    const failedCount = Number(stats.failed ?? 0);
    const suppressedCount = Number(stats.suppressed_before_submission ?? 0);
    const awaitingSendGridFeedback = Number(stats.awaiting_sendgrid_feedback ?? 0);
    const liveProviderName = mode === 'smtp_live' ? 'SMTP relay' : 'SendGrid';
    const waitingForSendGridFeedback = campaign.status === 'completed' && mode === 'sendgrid_live' && awaitingSendGridFeedback > 0;
    const progressPanelVisible = campaign.status === 'processing' || campaign.status === 'completed';
    const progressComplete = campaign.status === 'completed' && !waitingForSendGridFeedback;
    const [progressExpanded, setProgressExpanded] = useState<boolean | null>(null);
    const showProgressDetails = progressExpanded ?? !progressComplete;
    const progressRows: ProgressRow[] = mode === 'simulation'
        ? [
              { label: 'Eligible recipients in snapshot', value: eligibleCount },
              { label: 'Simulation outcomes recorded', value: Number(stats.processed ?? 0) },
              { label: 'Recipient jobs handed to Horizon', value: Number(stats.handed_to_horizon ?? 0), detail: 'Cumulative unique recipients' },
              { label: 'Queued or retrying now', value: Number(stats.queued_for_horizon ?? 0) },
              { label: 'Waiting for the next queue batch', value: Number(stats.not_yet_queued ?? 0) },
              { label: 'Accepted in simulation', value: Number(stats.recipients_accepted ?? 0) },
              { label: 'Failed', value: failedCount },
              { label: 'Suppressed before processing', value: suppressedCount },
          ]
        : mode === 'sendgrid_sandbox'
          ? [
                { label: 'Eligible recipients in snapshot', value: eligibleCount },
                { label: 'Requests checked by SendGrid sandbox', value: Number(stats.sandbox_validated ?? 0) },
                { label: 'Recipient jobs handed to Horizon', value: Number(stats.handed_to_horizon ?? 0), detail: 'Cumulative unique recipients' },
                { label: 'Queued now', value: Number(stats.queued_for_horizon ?? 0) },
                { label: 'Waiting for the next queue batch', value: Number(stats.not_yet_queued ?? 0) },
                { label: 'Submission requests in progress', value: Number(stats.submitting ?? 0) },
                { label: 'Failed', value: failedCount },
                { label: 'Suppressed before processing', value: suppressedCount },
            ]
          : [
                { label: 'Eligible recipients in snapshot', value: eligibleCount },
                { label: 'Skipped · already included in an earlier wave', value: Number(stats.previously_sent_in_series ?? 0) },
                { label: 'Recipient jobs handed to Horizon', value: Number(stats.handed_to_horizon ?? 0), detail: 'Cumulative unique recipients' },
                { label: 'Queued or retrying now', value: Number(stats.queued_for_horizon ?? 0) },
                { label: 'Waiting for the next queue batch or retry', value: Number(stats.not_yet_queued ?? 0) },
                { label: 'Submission requests in progress', value: Number(stats.submitting ?? 0) },
                { label: 'Submission attempts', value: Number(stats.submission_attempts ?? 0), detail: 'Includes retries' },
                { label: `Accepted by ${liveProviderName}`, value: acceptedCount },
                ...(mode === 'sendgrid_live' ? [{ label: 'Awaiting final SendGrid result', value: awaitingSendGridFeedback }] : []),
                { label: 'Delivered to receiving servers', value: Number(stats.recipients_delivered ?? 0) },
                { label: 'Deferred by provider', value: Number(stats.recipients_deferred_by_provider ?? 0) },
                { label: 'Bounced', value: Number(stats.recipients_bounced ?? 0) },
                { label: 'Blocked', value: Number(stats.recipients_blocked ?? 0) },
                { label: 'Dropped', value: Number(stats.recipients_dropped ?? 0) },
                { label: 'Complaints', value: Number(stats.recipients_complained ?? 0) },
                { label: 'Unsubscribed', value: Number(stats.recipients_unsubscribed ?? 0) },
                { label: 'Failed', value: failedCount },
                { label: 'Suppressed before submission', value: suppressedCount },
                { label: 'Uncertain submissions', value: Number(stats.uncertain ?? 0) },
            ];
    const deliveryLabel = mode === 'sendgrid_live' ? 'Live SendGrid' : mode === 'smtp_live' ? 'Live SMTP' : canUseSimulation ? (mode === 'sendgrid_sandbox' ? 'SendGrid test' : 'Simulation') : 'Campaign activity';
    const { errors, name: appName } = usePage<SharedData>().props;
    const deliveryNotice =
        mode === 'sendgrid_live'
            ? 'This campaign will send to eligible recipients after you confirm the schedule.'
            : mode === 'smtp_live'
              ? 'This campaign will send through the configured SMTP relay after you confirm the schedule.'
            : !canUseSimulation
              ? 'Review the campaign status and recorded activity below.'
              : mode === 'sendgrid_sandbox'
              ? 'SendGrid checks the request. No email is delivered to the recipient.'
              : `The campaign runs inside ${appName}. No email is sent.`;
    const base = `/organisations/${company.id}/campaigns/${campaign.id}`;
    const canManageCampaign = canManage && !campaign.archived_at && (canUseSimulation || mode === 'sendgrid_live' || (mode === 'smtp_live' && canUseSmtp));
    const f = useForm({ scheduled_at: '', confirmation: '' });
    const [startRequestPending, setStartRequestPending] = useState(false);
    const startRequestLock = useRef(false);
    const test = useForm({ email: '', mode: canUseSimulation ? 'simulation' : mode === 'smtp_live' && canUseSmtp ? 'smtp_live' : 'sendgrid_live', confirmation: 'PREPARE' });
    const [testOptionsOpen, setTestOptionsOpen] = useState(false);
    const [link, setLink] = useState('');
    const [biLists, setBiLists] = useState<{ id: string; name: string; description: string; count: number }[]>([]);
    const [biListsLoading, setBiListsLoading] = useState(false);
    const [biListsError, setBiListsError] = useState('');
    const biImportForm = useForm({ list_id: '' });
    useEffect(() => {
        if (Object.keys(test.errors).length > 0) setTestOptionsOpen(true);
    }, [test.errors]);
    useEffect(() => {
        if (!canUseBi || campaign.status !== 'draft' || campaign.snapshot) return;
        setBiListsLoading(true);
        fetch(`/organisations/${company.id}/bi/lists`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(async (response) => {
                if (!response.ok) throw new Error('The business data service is unavailable.');
                return response.json();
            })
            .then((payload) => setBiLists(payload.lists ?? []))
            .catch((error: Error) => setBiListsError(error.message))
            .finally(() => setBiListsLoading(false));
    }, [canUseBi, campaign.status, campaign.snapshot, company.id]);
    const changePageSize = (panel: 'events' | 'history', value: string) => {
        router.get(
            base,
            {
                events_per_page: panel === 'events' ? value : eventsPerPage,
                history_per_page: panel === 'history' ? value : historyPerPage,
                events_page: panel === 'events' ? 1 : events.current_page,
                history_page: panel === 'history' ? 1 : history.current_page,
                page: recipients.current_page,
            },
            { preserveScroll: true, preserveState: true, only: ['events', 'history', 'eventsPerPage', 'historyPerPage'] },
        );
    };
    useEffect(() => {
        const providerFeedbackPending = mode === 'sendgrid_live' && awaitingSendGridFeedback > 0;
        if (!['scheduled', 'processing'].includes(campaign.status) && !providerFeedbackPending && !(mode === 'sendgrid_live' && campaign.status === 'paused')) return;
        const interval = ['scheduled', 'processing'].includes(campaign.status) ? 5000 : 15000;
        const t = setInterval(() => router.reload({ only: ['campaign', 'stats', 'lastSendGridFeedbackAt', 'deliveryIssues', 'campaignHold', 'sendGridWarmup'] }), interval);
        return () => clearInterval(t);
    }, [campaign.status, mode, awaitingSendGridFeedback]);
    useEffect(() => {
        if (!canUseBi || !biImport || biImport.status === 'completed' && biImport.eligibility_status === 'complete' || biImport.status === 'failed' || biImport.eligibility_status === 'failed') return;
        const timer = setInterval(() => router.reload({ only: ['biImport', 'biOps'] }), 3000);
        return () => clearInterval(timer);
    }, [canUseBi, biImport]);
    return (
        <Workspace
            title={campaign.name}
            subtitle={`${waitingForSendGridFeedback ? 'Awaiting SendGrid delivery results' : readableLabel(campaign.status)} · ${deliveryLabel} · ${campaign.subject}`}
            actions={
                canManageCampaign && (
                    <div className="flex flex-wrap gap-2">
                        {campaign.status === 'draft' && (
                            <Button variant="outline" asChild>
                                <Link href={base + '/edit'}>Edit draft</Link>
                            </Button>
                        )}
                        <Button variant="outline" asChild>
                            <Link href={base + '/analytics'}>Campaign analytics</Link>
                        </Button>
                        {['scheduled', 'processing'].includes(campaign.status) && (
                            <Button variant="outline" onClick={() => router.post(base + '/pause')}>
                                Pause
                            </Button>
                        )}
                        {campaign.status === 'paused' && (
                            <Button variant="outline" onClick={() => router.post(base + '/resume')}>
                                Resume
                            </Button>
                        )}
                        {['completed', 'cancelled', 'failed'].includes(campaign.status) &&
                            (['sendgrid_live', 'smtp_live'].includes(String(campaign.snapshot?.delivery_mode ?? '')) || (canUseSimulation && campaign.snapshot?.delivery_mode === 'simulation')) &&
                            (campaign.status !== 'completed' || campaign.snapshot?.single_wave_only === true) &&
                            (campaign.snapshot?.audience as { type?: string } | undefined)?.type !== 'bi_list' && (
                                <Button onClick={() => router.post(base + '/send-to-remaining')}>
                                    Send to remaining people
                                </Button>
                            )}
                        <Button variant="outline" onClick={() => router.post(base + '/duplicate')}>
                            Duplicate
                        </Button>
                        {['draft', 'ready', 'scheduled', 'processing', 'paused'].includes(campaign.status) && (
                            <ConfirmDialog
                                trigger={<Button variant="outline">Cancel campaign</Button>}
                                title="Cancel this campaign?"
                                description="No further recipients will be submitted. A request already accepted by the provider cannot be recalled; recorded attempts will remain in campaign history."
                                confirmLabel="Cancel campaign"
                                onConfirm={() => router.post(base + '/cancel')}
                            />
                        )}
                    </div>
                )
            }
        >
            <Errors errors={errors as Record<string, string>} />
            {canUseBi && canManage && campaign.status === 'draft' && !campaign.snapshot && (
                <Panel title="Business Intelligence audience" description="Choose an approved BI list. Dispatch saves a campaign snapshot and checks each address before sending.">
                    {biImport ? (
                        <div className="space-y-1 text-sm" role="status">
                            <p className="font-medium">{biImport.list_name ?? 'Selected BI list'} · {biImport.status.replaceAll('_', ' ')}</p>
                            <p className="text-muted-foreground">{biImport.imported_count} imported · {biImport.duplicate_count} duplicate addresses skipped · eligibility {biImport.eligibility_status.replaceAll('_', ' ')}</p>
                            {biImport.error_code && <p className="text-destructive">Import check needs attention ({biImport.error_code}).</p>}
                            {biOps && <div className="text-muted-foreground mt-3 grid gap-1 border-t pt-3 sm:grid-cols-2">
                                <p>Held until BI confirms: {biOps.held_recipients}</p>
                                <p>Feedback awaiting review or retry: {biOps.suppression_feedback_waiting + biOps.delivery_feedback_waiting}</p>
                                <p>Last successful BI sync: {biOps.last_sync_at ? new Date(biOps.last_sync_at).toLocaleString() : 'Not yet synced'}</p>
                            </div>}
                        </div>
                    ) : (
                        <form className="flex flex-col gap-3 sm:flex-row sm:items-end" onSubmit={(event) => { event.preventDefault(); biImportForm.post(`${base}/bi-imports`); }}>
                            <div className="min-w-0 flex-1">
                                <Select label="Approved BI list" value={biImportForm.data.list_id} change={(value) => biImportForm.setData('list_id', value)}>
                                    <option value="">Choose a list</option>
                                    {biLists.map((list) => <option key={list.id} value={list.id}>{list.name} · {list.count.toLocaleString()} contacts</option>)}
                                </Select>
                                {biListsLoading && <p className="text-muted-foreground mt-1 text-xs">Loading approved lists…</p>}
                                {biListsError && <p className="text-destructive mt-1 text-xs">{biListsError}</p>}
                            </div>
                            <Button disabled={!biImportForm.data.list_id || biImportForm.processing || biListsLoading}>Import list</Button>
                        </form>
                    )}
                </Panel>
            )}
            {campaign.status === 'scheduled' && campaign.scheduled_at && (
                <div className="mb-5 flex items-start gap-3 rounded-xl border border-sky-500/30 bg-sky-500/10 p-4" role="status">
                    {campaign.recipient_snapshot_status === 'building' ? (
                        <LoaderCircle aria-hidden="true" className="mt-0.5 size-5 shrink-0 animate-spin text-sky-700 dark:text-sky-300" />
                    ) : (
                        <CalendarClock aria-hidden="true" className="mt-0.5 size-5 shrink-0 text-sky-700 dark:text-sky-300" />
                    )}
                    <div>
                        <p className="font-semibold">{campaign.recipient_snapshot_status === 'building' ? 'Preparing campaign recipients' : 'Campaign scheduled'}</p>
                        {campaign.recipient_snapshot_status === 'building' ? (
                            <div className="space-y-2 text-sm">
                                <p>{appName} is checking the audience and preparing the recipient list in the background. Sending will begin after preparation and at {new Date(campaign.scheduled_at).toLocaleString()}.</p>
                                <p>{Number(campaign.recipient_snapshot_processed ?? 0).toLocaleString()} contacts checked · {Number(campaign.recipient_snapshot_eligible ?? 0).toLocaleString()} eligible so far · {Number(campaign.excluded_count ?? 0).toLocaleString()} excluded</p>
                                <div className="bg-background h-2 overflow-hidden rounded-full" role="progressbar" aria-label="Preparing campaign recipients">
                                    <div className="bg-primary h-full w-1/3 animate-pulse rounded-full" />
                                </div>
                            </div>
                        ) : (
                            <p className="text-sm">This campaign is set to send {new Date(campaign.scheduled_at).toLocaleString()}.</p>
                        )}
                    </div>
                </div>
            )}
            {!!campaign.pacing_batch_size && (['sendgrid_live', 'smtp_live'].includes(mode) || (mode === 'simulation' && simulationPacingIntervalMinutes > 0 && canUseSimulation)) && (
                <div className="mb-5 rounded-xl border border-primary/25 bg-primary/5 p-4 text-sm" role="status">
                    <p className="font-semibold">{mode === 'simulation' ? 'Paced simulation' : 'Batched live sending'}</p>
                    <p className="text-muted-foreground mt-1">
                        {campaignHold && !campaignHold.next_at ? ' The next group is on hold until the issue is resolved.' : campaign.pacing_auto_growth && mode === 'sendgrid_live'
                            ? `Automatic batch growth follows the current warm-up allowance, with a ${pacingIntervalHours}-hour gap after each group finishes.`
                            : `Up to ${Number(campaign.pacing_batch_size).toLocaleString()} recipients per batch, with a ${mode === 'simulation' ? `${simulationPacingIntervalMinutes}-minute` : `${pacingIntervalHours}-hour`} gap after each batch has finished.`}
                        {campaign.pacing_auto_growth && mode === 'sendgrid_live'
                            ? campaign.pacing_next_batch_at ? ` Next group is scheduled for ${new Date(campaign.pacing_next_batch_at).toLocaleString()}.` : ''
                            : campaign.pacing_assignment_status === 'building'
                            ? ' Preparing the batch schedule before sending starts.'
                            : campaign.pacing_next_batch_at
                              ? ` Next batch is scheduled for ${new Date(campaign.pacing_next_batch_at).toLocaleString()}.`
                              : ` Current batch: ${Number(campaign.pacing_current_batch ?? 1).toLocaleString()} of ${Math.max(1, Math.ceil(eligibleCount / Number(campaign.pacing_batch_size))).toLocaleString()}.`}
                    </p>
                    {mode === 'sendgrid_live' && sendGridWarmup.configured && (
                        <p className="mt-2 text-muted-foreground">
                            Workspace SendGrid allowance today: {sendGridWarmup.daily_used.toLocaleString()} of {sendGridWarmup.daily_limit?.toLocaleString()} submissions reserved · {sendGridWarmup.daily_remaining.toLocaleString()} remaining across all campaigns.
                        </p>
                    )}
                </div>
            )}
            {campaignHold && (
                <section role="status" className="mb-5 rounded-xl border border-amber-500/40 bg-amber-500/10 p-4 text-sm">
                    <div className="flex items-start gap-3">
                        <CalendarClock aria-hidden="true" className="mt-0.5 size-5 shrink-0 text-amber-700 dark:text-amber-300" />
                        <div>
                            <h2 className="font-semibold">Sending on hold</h2>
                            <p className="mt-1">{campaignHold.reason}</p>
                            <p className="mt-1 font-medium">
                                {campaignHold.next_at
                                    ? `Next eligible sending window: ${new Date(campaignHold.next_at).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short', timeZoneName: undefined })} (your local time). Sending resumes automatically if checks pass.`
                                    : 'No automatic sending time is set. An administrator must resolve the hold and resume the campaign if paused.'}
                            </p>
                            {campaignHold.review_at && <p className="text-muted-foreground mt-1">Next scheduled health review {new Date(campaignHold.review_at).toLocaleString()} (local time). The hold remains until an administrator clears it.</p>}
                            {campaignHold.health_review && <p className="text-muted-foreground mt-2 text-sm">
                                Latest {campaignHold.health_review.window_days}-day review · {campaignHold.health_review.counts.observed ?? 0} recipients with feedback · {campaignHold.health_review.counts.bounces ?? 0} bounced · {campaignHold.health_review.counts.blocked ?? 0} counted as blocked.
                                {campaignHold.health_review.checked_at && ` Checked ${campaignHold.health_review.checked_at} UTC.`}
                            </p>}
                        </div>
                    </div>
                </section>
            )}
            {progressPanelVisible && (
                <Collapsible open={showProgressDetails} onOpenChange={setProgressExpanded}>
                <section className={`mb-5 overflow-hidden rounded-xl border ${progressComplete ? 'border-emerald-500/30 bg-emerald-500/5' : 'border-amber-500/30 bg-amber-500/5'}`}>
                    <div className={`flex items-start gap-3 border-b px-4 py-3 ${progressComplete ? 'border-emerald-500/20' : 'border-amber-500/20'}`}>
                        {progressComplete ? (
                            <CircleCheckBig aria-hidden="true" className="mt-0.5 size-5 shrink-0 text-emerald-700 dark:text-emerald-300" />
                        ) : (
                            <LoaderCircle aria-hidden="true" className="mt-0.5 size-5 shrink-0 animate-spin text-amber-700 dark:text-amber-300" />
                        )}
                        <div className="min-w-0">
                            <h2 className="font-semibold" aria-live="polite">
                                {campaign.status === 'processing'
                                    ? campaignHold ? (campaignHold.review_at ? 'Sending on hold · health review required' : 'Campaign waiting to send') : mode === 'simulation' ? 'Simulation is processing' : mode === 'sendgrid_sandbox' ? 'Checking with SendGrid sandbox' : `Submitting to ${liveProviderName}`
                                    : waitingForSendGridFeedback ? 'Waiting for SendGrid delivery results' : mode === 'simulation' ? 'Simulation completed' : mode === 'sendgrid_sandbox' ? 'SendGrid sandbox checks finished' : mode === 'sendgrid_live' ? 'SendGrid delivery results complete' : mode === 'smtp_live' ? 'SMTP submission run finished' : 'Campaign processing completed'}
                            </h2>
                            <p className="text-muted-foreground mt-0.5 text-sm">
                                {mode === 'simulation'
                                    ? 'Simulation runs within the application. No email is sent to a provider or recipient.'
                                    : mode === 'sendgrid_sandbox'
                                      ? 'Sandbox checks validate requests only. They do not deliver email to recipients.'
                                      : mode === 'sendgrid_live'
                                        ? 'The panel remains in progress until SendGrid reports final outcomes. Delivered means accepted by a receiving server, not confirmed inbox placement.'
                                        : `Accepted by ${liveProviderName} means the relay accepted the message. It does not confirm delivery.`}
                            </p>
                        </div>
                        {progressComplete && (
                            <CollapsibleTrigger asChild>
                                <Button variant="ghost" size="sm" className="group ml-auto shrink-0">
                                    {showProgressDetails ? 'Hide details' : 'More details'}
                                    <ChevronDown className="transition-transform group-data-[state=open]:rotate-180" aria-hidden="true" />
                                </Button>
                            </CollapsibleTrigger>
                        )}
                    </div>
                    <CollapsibleContent>
                    <div className="px-4 py-2">
                        <table className="w-full table-fixed text-sm">
                            <thead className="sr-only">
                                <tr><th scope="col">Progress item</th><th scope="col">Count</th></tr>
                            </thead>
                            <tbody className="divide-y divide-border/70">
                                {progressRows.map((row) => (
                                    <tr key={row.label}>
                                        <th scope="row" className="py-2 pr-3 text-left align-top font-normal">
                                            <span className="block">{row.label}</span>
                                            {row.detail && <span className="text-muted-foreground block text-xs">{row.detail}</span>}
                                        </th>
                                        <td className="w-28 whitespace-nowrap py-2 text-right align-top font-semibold tabular-nums sm:w-36">{row.value.toLocaleString()}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    </CollapsibleContent>
                    <div className={`border-t px-4 py-3 text-xs ${progressComplete ? 'border-emerald-500/20' : 'border-amber-500/20'}`}>
                        {mode !== 'simulation' && stats.submission_limit_per_minute != null && (
                            <p className="text-muted-foreground">Provider limit: up to {Number(stats.submission_limit_per_minute).toLocaleString()} requests per minute. Deferred attempts retry automatically.</p>
                        )}
                        <div className="text-muted-foreground mt-1 flex flex-col gap-x-5 gap-y-1 sm:flex-row sm:flex-wrap">
                            <p>Sending started: {processingStartedAt ? new Date(processingStartedAt).toLocaleString() : 'Not recorded'}</p>
                            <p>{campaign.completed_at ? `Submission queue finished: ${new Date(campaign.completed_at).toLocaleString()}` : campaignHold && !campaignHold.next_at ? 'Submission queue: on hold' : 'Submission queue: still processing'}</p>
                            {mode === 'sendgrid_live' && <p>Latest SendGrid event: {lastSendGridFeedbackAt ? new Date(lastSendGridFeedbackAt).toLocaleString() : 'Awaiting event'}</p>}
                        </div>
                    </div>
                </section>
                </Collapsible>
            )}
            {campaign.status === 'failed' && campaign.recipient_snapshot_error && (
                <div className="mb-5 rounded-xl border border-destructive/30 bg-destructive/5 p-4 text-sm" role="alert">
                    <p className="font-semibold">Campaign could not be prepared</p>
                    <p>{campaign.recipient_snapshot_error}</p>
                </div>
            )}
            {canManageCampaign && (
                <section className="bg-card min-w-0 rounded-2xl border p-5 shadow-xs md:p-6">
                    <Collapsible open={testOptionsOpen} onOpenChange={setTestOptionsOpen}>
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div className="min-w-0">
                                <h2 className="font-semibold tracking-tight">Test this campaign</h2>
                                <p className="text-muted-foreground mt-1 text-sm">
                                    {canUseSimulation ? `Create a separate draft for one existing eligible contact. Simulation stays in ${appName}. SendGrid test mode checks the request but does not deliver an email.` : 'Prepare a separate live campaign for one existing eligible contact. It sends a real email only after you review it and confirm scheduling.'}
                                </p>
                            </div>
                            <CollapsibleTrigger asChild>
                                <Button variant="ghost" size="sm" className="group shrink-0">
                                    {testOptionsOpen ? 'Hide test options' : 'Show test options'}
                                    <ChevronDown className="transition-transform group-data-[state=open]:rotate-180" aria-hidden="true" />
                                </Button>
                            </CollapsibleTrigger>
                        </div>
                        <CollapsibleContent>
                    <form
                        className="mt-5 grid items-end gap-3 md:grid-cols-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            test.post(base + '/prepare-test');
                        }}
                    >
                        <Field label="Test recipient" type="email" value={test.data.email} change={(v) => test.setData('email', v)} />
                        {canUseSimulation ? (
                            <Select label="Test mode" value={test.data.mode} change={(v) => test.setData('mode', v)}>
                                <option value="simulation">Simulation</option>
                                <option value="sendgrid_sandbox">SendGrid test · no email delivered</option>
                                <option value="sendgrid_live">SendGrid live · email delivered</option>
                                {canUseSmtp && <option value="smtp_live">SMTP live email</option>}
                            </Select>
                        ) : canUseSmtp ? (
                            <Select label="Test mode" value={test.data.mode} change={(v) => test.setData('mode', v)}>
                                <option value="sendgrid_live">SendGrid live email</option>
                                <option value="smtp_live">SMTP live email</option>
                            </Select>
                        ) : (
                            <p className="pb-2 text-sm font-medium">Live SendGrid email</p>
                        )}
                        <Button disabled={test.processing}>{canUseSimulation ? 'Create test draft' : 'Prepare live test'}</Button>
                        <Errors errors={test.errors} />
                    </form>
                        </CollapsibleContent>
                    </Collapsible>
                </section>
            )}
            {!campaign.snapshot && ['draft', 'ready'].includes(campaign.status) && (
                <CampaignWorkflow status={campaign.status === 'ready' ? 'ready' : 'draft'} previewHref="#email-preview" />
            )}
            <Panel title="Final campaign review">
                <div
                    className={
                        mode === 'sendgrid_live'
                            ? 'mb-5 rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 text-sm'
                            : 'bg-muted/40 mb-5 rounded-lg border p-3 text-sm'
                    }
                >
                    <p className="font-semibold">{deliveryLabel}</p>
                    <p className="text-muted-foreground mt-1">{deliveryNotice}</p>
                </div>
                <dl className="grid gap-4 text-sm md:grid-cols-2">
                    <div>
                        <dt className="text-muted-foreground">Sender</dt>
                        <dd className="break-words">{preflight.sender}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">Subject</dt>
                        <dd>{campaign.subject}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">Audience and estimated volume</dt>
                        <dd>
                            {preflight.total === null ? 'Counts are checked in the background after scheduling.' : `${preflight.total.toLocaleString()} contacts · ${preflight.eligible?.toLocaleString()} eligible · ${preflight.excluded?.toLocaleString()} excluded`}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">Tracking</dt>
                        <dd>
                            Opens {preflight.tracking.open ? 'enabled' : 'disabled'} · Clicks {preflight.tracking.click ? 'enabled' : 'disabled'}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">Unsubscribe and sender identification</dt>
                        <dd>Unsubscribe link and mail-app unsubscribe option · {preflight.postal_address ?? 'Postal address missing'}</dd>
                    </div>
                </dl>
                {mode === 'sendgrid_live' && preflight.pilot?.enabled && (
                    <p className="bg-muted/40 mt-4 rounded-lg border p-3 text-xs">
                        {preflight.pilot.recipient_allowlist_enabled
                            ? `Live sending is limited to approved test recipients, with a maximum of ${preflight.pilot.daily_limit} submission attempts per day across the platform.`
                            : `Live sending is available to eligible, unsuppressed contacts in this workspace, with a maximum of ${preflight.pilot.daily_limit} submission attempts per day across the platform.`}
                    </p>
                )}
            </Panel>
            {!progressPanelVisible && (canUseSimulation || mode !== 'simulation') && <Metrics data={stats} />}
            {canUseSimulation && campaign.delivery_mode === 'simulation' && (stats.eligible_at_snapshot ?? 0) > 0 && (
                <Panel title="Simulation results" description={`Each contact is counted once, even if ${appName} made more than one attempt.`}>
                    <div className="space-y-4">
                        {[
                            ['Simulated accepted', stats.simulated_acceptances],
                            ['Failed', stats.failed],
                            ['Suppressed before submission', stats.suppressed_before_submission],
                            ['Pending or deferred', stats.pending_or_deferred],
                        ].map(([label, value]) => (
                            <div key={label} className="text-sm">
                                <div className="mb-2 flex justify-between">
                                    <span>{label}</span>
                                    <span>
                                        {Number(value ?? 0)} / {Number(stats.eligible_at_snapshot ?? 0)}
                                    </span>
                                </div>
                                <progress
                                    aria-label={String(label)}
                                    className="accent-primary h-2 w-full"
                                    value={Number(value)}
                                    max={Number(stats.eligible_at_snapshot ?? 0)}
                                />
                            </div>
                        ))}
                    </div>
                </Panel>
            )}
            {!campaign.snapshot && (
                <Panel
                    title="Campaign checks"
                    description={preflight.total === null ? 'Recipient counts are checked in the background after scheduling.' : `${preflight.total.toLocaleString()} audience contacts · ${preflight.eligible?.toLocaleString()} eligible · ${preflight.excluded?.toLocaleString()} excluded`}
                >
                    {preflight.errors.length ? (
                        <ul className="text-destructive space-y-2 text-sm">
                            {preflight.errors.map((e) => (
                                <li key={e}>{e}</li>
                            ))}
                        </ul>
                    ) : (
                        <p className="text-sm text-emerald-600 dark:text-emerald-400">
                            Campaign details are ready. Recipient eligibility and totals will be checked in the background after you confirm.
                        </p>
                    )}
                    {canManageCampaign && ['draft', 'ready'].includes(campaign.status) && (
                        <form
                            className="mt-5 flex flex-wrap items-end gap-3"
                            onSubmit={(e) => {
                                e.preventDefault();
                                if (startRequestLock.current) return;
                                startRequestLock.current = true;
                                setStartRequestPending(true);
                                const utc = f.data.scheduled_at ? new Date(f.data.scheduled_at).toISOString() : '';
                                router.post(base + '/schedule', { scheduled_at: utc, confirmation: f.data.confirmation }, {
                                    onFinish: () => {
                                        startRequestLock.current = false;
                                        setStartRequestPending(false);
                                    },
                                });
                            }}
                        >
                            <div className="bg-muted/40 w-full min-w-0 rounded-lg border p-3 text-sm">
                                <p className="font-semibold">
                                    {deliveryLabel} · Recipient eligibility is checked in the background
                                </p>
                                <p className="mt-1 break-words">From: {preflight.sender}</p>
                                <p className="text-muted-foreground mt-1">{deliveryNotice}</p>
                            </div>
                            <Field
                                label="Send time (optional)"
                                type="datetime-local"
                                value={f.data.scheduled_at}
                                change={(v) => f.setData('scheduled_at', v)}
                            />
                            {campaign.delivery_mode === 'sendgrid_live' && (
                                <Field label="Type SEND to confirm" value={f.data.confirmation} change={(v) => f.setData('confirmation', v)} />
                            )}
                            <Button disabled={startRequestPending} aria-busy={startRequestPending}>
                                {startRequestPending
                                    ? 'Starting campaign…'
                                    : campaign.delivery_mode === 'simulation'
                                      ? 'Start simulation'
                                      : campaign.delivery_mode === 'sendgrid_sandbox'
                                        ? 'Start sandbox check'
                                        : 'Confirm and start sending'}
                            </Button>
                            <p className="text-muted-foreground w-full text-xs">
                                Leave the time empty to start preparation straight away. {campaign.delivery_mode === 'simulation' ? 'No emails will be sent.' : 'Sending begins after the audience has been checked and prepared.'}
                            </p>
                        </form>
                    )}
                </Panel>
            )}
            <EmailPreview
                src={base + '/preview'}
                title="Campaign preview"
                subject={String(campaign.snapshot?.subject ?? campaign.subject)}
                previewText={String(campaign.snapshot?.preview_text ?? campaign.preview_text ?? '')}
                senderName={preflight.sender_name}
                senderEmail={preflight.sender_email}
                postalAddress={preflight.postal_address}
                text={String(campaign.snapshot?.text_body ?? campaign.text_body)}
                version={campaign.html}
            />

            <Panel
                title="Recipients in this campaign"
                description="SendGrid accepting a message means it reached the receiving mail server. It does not confirm inbox placement."
            >
                <div className="overflow-auto">
                    <table className="w-full text-left text-sm">
                        <thead>
                            <tr>
                                {['Recipient', 'Status', 'Attempts', ...(canUseSimulation ? ['Unsubscribe test'] : [])].map((s) => (
                                    <th key={s} className="p-3">
                                        {s}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {recipients.data.map((r) => (
                                <tr key={r.id} className="border-t">
                                    <td className="p-3">{r.email}</td>
                                    <td>
                                        <DeliveryStatus
                                            status={r.status}
                                            label={mode === 'simulation' && r.status === 'accepted' ? 'Simulated acceptance' : undefined}
                                        />
                                    </td>
                                    <td>{r.attempt_count}</td>
                                    {canUseSimulation && <td>
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() =>
                                                fetch(`${base}/recipients/${r.id}/unsubscribe`, { headers: { Accept: 'application/json' } })
                                                    .then((r) => r.json())
                                                    .then((d) => setLink(d.url))
                                            }
                                        >
                                            Generate local link
                                        </Button>
                                    </td>}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <Pages page={recipients} />
                {link && (
                    <p className="mt-4 text-sm break-all">
                        <a className="underline" href={link} target="_blank" rel="noreferrer">
                            Open unsubscribe confirmation
                        </a>
                    </p>
                )}
            </Panel>
            {mode === 'sendgrid_live' && (
                <div className="mb-6">
                    <Panel title="SendGrid delivery issues">
                        <p className="text-muted-foreground mb-4 text-sm">Blocked, dropped, bounced, delayed and complaint events. Updates automatically while the campaign is active. A delay may later resolve.</p>
                        {!!deliveryIssues.data.length && <div className="text-muted-foreground hidden gap-2 border-b pb-2 text-xs font-medium sm:grid sm:grid-cols-[minmax(0,1fr)_minmax(0,2fr)_auto]">
                            <span>Issue / recipient</span><span>Reason</span><span>Time</span>
                        </div>}
                        <div className="divide-border divide-y">
                            {deliveryIssues.data.map((issue) => (
                                <div key={issue.id} className="grid gap-2 py-3 text-sm sm:grid-cols-[minmax(0,1fr)_minmax(0,2fr)_auto]">
                                    <div className="min-w-0">
                                        <p className="font-medium">{readableLabel(issue.type)}{issue.smtp_code ? ` · SMTP ${issue.smtp_code}` : ''}</p>
                                        <p className="text-muted-foreground break-all">{issue.email ?? 'Recipient unavailable'}</p>
                                    </div>
                                    <div>
                                        <p>{issue.reason}</p>
                                        {issue.diagnostic && <p className="text-muted-foreground mt-1 break-words">{issue.diagnostic}</p>}
                                        {!issue.diagnostic && issue.type !== 'spamreport' && <p className="text-muted-foreground mt-1">Original response unavailable here. Check SendGrid Activity for details.</p>}
                                    </div>
                                    <time className="text-muted-foreground" dateTime={issue.occurred_at}>{new Date(issue.occurred_at).toLocaleString()}</time>
                                </div>
                            ))}
                            {!deliveryIssues.data.length && <p className="text-muted-foreground py-3 text-sm">No delivery issues reported.</p>}
                        </div>
                        {deliveryIssues.total > 10 && <Pages page={deliveryIssues} />}
                    </Panel>
                </div>
            )}
            <div className="grid gap-6 lg:grid-cols-2">
                {(canUseSimulation || mode !== 'simulation') && <Panel title={campaign.delivery_mode === 'simulation' ? 'Simulated delivery events' : 'Submission and provider events'}>
                    <div className="mb-3 flex justify-end">
                        <Select compact label="Events per page" value={String(eventsPerPage)} change={(value) => changePageSize('events', value)}>
                            <option value="10">10 per page</option>
                            <option value="50">50 per page</option>
                            <option value="100">100 per page</option>
                        </Select>
                    </div>
                    {events.data.map((e) => (
                        <p className="border-b py-3 text-sm" key={e.id}>
                            {e.type === 'sandbox_validated'
                                ? 'Sandbox validated — no email sent'
                                : `${mode === 'sendgrid_sandbox' ? 'Sandbox' : e.simulated ? 'Simulated' : mode === 'smtp_live' ? 'SMTP' : 'SendGrid'} ${e.type.replaceAll('_', ' ')}`}
                            {' · '}
                            {new Date(e.created_at).toLocaleString()}
                        </p>
                    ))}
                    {!events.data.length && <p className="text-muted-foreground text-sm">No delivery events yet.</p>}
                    <Pages page={events} />
                </Panel>}
                {notificationHistory.total > 0 && <Panel title="Notification history" description="System mail handoffs and their current status. Sent means accepted by the configured mail service.">
                    {notificationHistory.data.map((item) => <div key={item.id} className="flex flex-wrap items-center justify-between gap-2 border-b py-3 text-sm">
                        <span>{item.event.startsWith('held:') ? 'Health hold' : item.event.startsWith('cleared:') ? 'Health hold cleared' : item.event.startsWith('resumed:') ? 'Campaign resumed' : readableLabel(item.event)} · {item.member_name ?? 'Platform administrator'}</span>
                        <span className="text-muted-foreground">{readableLabel(item.status)} · {new Date(item.sent_at ?? item.created_at).toLocaleString()}</span>
                    </div>)}
                    <Pages page={notificationHistory} />
                </Panel>}
                {queueSummaries.total > 0 && <Panel title="Queue summary emails" description="Group alerts follow submission. Daily summaries combine workspace activity the next day; later feedback may arrive afterward.">
                    {queueSummaries.data.map((item) => <div key={item.id} className="flex flex-wrap items-center justify-between gap-2 border-b py-3 text-sm">
                        <span>Queue groups {item.first_batch}–{item.last_batch}</span>
                        <span className="text-muted-foreground">{item.report_mode === 'legacy' ? 'Legacy summary' : item.notify_on_finish ? 'Group alert' : 'No group alert'} · {readableLabel(item.status)} · {item.sent_count} emails sent{item.daily_summary ? ' · Daily summary enabled' : ''}{item.attention_count > 0 ? ` · ${item.attention_count} need attention` : ''}{item.report_at && item.status === 'waiting' ? ` · Due ${new Date(item.report_at).toLocaleString()}` : ''}</span>
                    </div>)}
                    <Pages page={queueSummaries} />
                </Panel>}
                <Panel title="Campaign state history">
                    <div className="mb-3 flex justify-end">
                        <Select compact label="History per page" value={String(historyPerPage)} change={(value) => changePageSize('history', value)}>
                            <option value="10">10 per page</option>
                            <option value="50">50 per page</option>
                            <option value="100">100 per page</option>
                        </Select>
                    </div>
                    {history.data.map((h) => (
                        <p className="border-b py-3 text-sm" key={h.id}>
                            {h.action === 'campaign.pilot_blocked' ? 'Live send held' : readableLabel(h.action)} ·{' '}
                            {new Date(h.created_at).toLocaleString()}
                            {h.action === 'campaign.pilot_blocked' && (
                                <span className="text-muted-foreground mt-1 block">
                                    {(
                                        {
                                            pilot_configuration_invalid:
                                                'Live sending is not available yet. Ask your system administrator to check the sending settings.',
                                            pilot_recipient_not_allowed:
                                                'A recipient is not on the approved test list. Ask your system administrator to update the list.',
                                            pilot_scope_blocked:
                                                'This workspace is not enabled for live sending. Ask your system administrator for help.',
                                            pilot_daily_limit_reached:
                                                'The daily live sending limit has been reached. Try again tomorrow.',
                                            pilot_attempt_already_reserved:
                                                'This message already has a recorded attempt. Check its activity before trying again.',
                                        } as Record<string, string>
                                    )[h.metadata?.diagnostic ?? ''] ?? 'Live sending is not available. Ask your system administrator to check the sending settings.'}
                                </span>
                            )}
                        </p>
                    ))}
                    <Pages page={history} />
                </Panel>
            </div>
        </Workspace>
    );
}
