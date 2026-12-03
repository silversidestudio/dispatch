import { ConfirmDialog } from '@/components/confirm-dialog';
import { DeliveryStatus } from '@/components/delivery-status';
import { EmailPreview } from '@/components/email-preview';
import { Company, Field, Metrics, Page, Pages, Select } from '@/components/marketing';
import { Button } from '@/components/ui/button';
import { Errors, Panel, Workspace } from '@/components/workspace';
import { readableLabel } from '@/lib/labels';
import { SharedData } from '@/types';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { CalendarClock, CircleCheckBig, LoaderCircle } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Campaign } from './campaigns';
export default function Detail({
    company,
    campaign,
    preflight,
    stats,
    lastSendGridFeedbackAt,
    processingStartedAt,
    recipients,
    events,
    history,
    eventsPerPage,
    historyPerPage,
    canManage,
    canUseSimulation,
    canUseSmtp,
    canUseBi,
    biImport,
    biOps,
}: {
    company: Company;
    campaign: Campaign;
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
    history: Page<{ id: number; action: string; created_at: string; metadata?: { diagnostic?: string } }>;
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
    const providerOutcomesRecorded = Math.max(0, acceptedCount - awaitingSendGridFeedback);
    const liveProviderName = mode === 'smtp_live' ? 'SMTP relay' : 'SendGrid';
    const waitingForSendGridFeedback = campaign.status === 'completed' && mode === 'sendgrid_live' && awaitingSendGridFeedback > 0;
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
    const test = useForm({ email: '', mode: canUseSimulation ? 'simulation' : mode === 'smtp_live' && canUseSmtp ? 'smtp_live' : 'sendgrid_live', confirmation: 'PREPARE' });
    const [link, setLink] = useState('');
    const [biLists, setBiLists] = useState<{ id: string; name: string; description: string; count: number }[]>([]);
    const [biListsLoading, setBiListsLoading] = useState(false);
    const [biListsError, setBiListsError] = useState('');
    const biImportForm = useForm({ list_id: '' });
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
        if (!['scheduled', 'processing'].includes(campaign.status) && !providerFeedbackPending) return;
        const interval = ['scheduled', 'processing'].includes(campaign.status) ? 5000 : 15000;
        const t = setInterval(() => router.reload({ only: ['campaign', 'stats', 'lastSendGridFeedbackAt', 'recipients', 'events', 'history'] }), interval);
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
            {campaign.status === 'processing' && (
                <div className="mb-5 flex items-start gap-3 rounded-xl border border-amber-500/30 bg-amber-500/10 p-4" role="status">
                    <LoaderCircle aria-hidden="true" className="mt-0.5 size-5 shrink-0 animate-spin text-amber-700 dark:text-amber-300" />
                    <div className="min-w-0 flex-1 space-y-3">
                        <div>
                            <p className="font-semibold">
                                {mode === 'simulation'
                                    ? 'Simulation is processing'
                                    : mode === 'sendgrid_sandbox'
                                      ? 'Checking with SendGrid sandbox'
                                      : `Submitting to ${liveProviderName}`}
                            </p>
                            <p className="text-sm">
                                {mode === 'simulation' ? (
                                    <>Snapshot: {eligibleCount.toLocaleString()} eligible recipients · {Number(stats.processed ?? 0).toLocaleString()} simulated outcomes recorded · {Number(stats.handed_to_horizon ?? 0).toLocaleString()} recipient jobs handed to Horizon · {Number(stats.queued_for_horizon ?? 0).toLocaleString()} currently queued or retrying · {Number(stats.not_yet_queued ?? 0).toLocaleString()} waiting for the next queue batch · {Number(stats.submitting ?? 0).toLocaleString()} jobs in progress.</>
                                ) : mode === 'sendgrid_sandbox' ? (
                                    <>Snapshot: {eligibleCount.toLocaleString()} eligible recipients · {Number(stats.sandbox_validated ?? 0).toLocaleString()} requests validated by SendGrid sandbox · {Number(stats.handed_to_horizon ?? 0).toLocaleString()} recipient jobs handed to Horizon · {Number(stats.queued_for_horizon ?? 0).toLocaleString()} currently queued · {Number(stats.not_yet_queued ?? 0).toLocaleString()} waiting for the next queue batch.</>
                                ) : (
                                    <>Snapshot: {eligibleCount.toLocaleString()} eligible recipients · {Number(stats.handed_to_horizon ?? 0).toLocaleString()} recipient jobs handed to Horizon · {Number(stats.queued_for_horizon ?? 0).toLocaleString()} currently queued or retrying · {Number(stats.not_yet_queued ?? 0).toLocaleString()} waiting for the next queue batch or retry · {Number(stats.submitting ?? 0).toLocaleString()} submitting · {acceptedCount.toLocaleString()} accepted by {liveProviderName}.</>
                                )}
                            </p>
                            <p className="text-muted-foreground text-xs">
                                {mode === 'simulation'
                                    ? 'Simulation runs inside the application and does not send to SendGrid. The queue count is remaining work, not a cumulative count; it falls as jobs finish. Updates appear automatically.'
                                    : mode === 'sendgrid_sandbox'
                                      ? 'Sandbox validation does not deliver messages to recipients. Updates appear automatically while requests are being checked.'
                                    : mode === 'sendgrid_live'
                                      ? 'This status updates automatically. SendGrid acceptance confirms it took the request; the panel stays active until each accepted recipient has a final delivery result.'
                                      : `This status updates automatically until every recipient has a final submission outcome. Accepted by ${liveProviderName} means the provider accepted the request; relay delivery feedback is reported separately.`}
                            </p>
                            {mode !== 'simulation' && stats.submission_limit_per_minute != null && (
                                <p className="text-muted-foreground text-xs">Provider submission limit: up to {Number(stats.submission_limit_per_minute).toLocaleString()} requests per minute for this workspace. Deferred attempts will retry automatically.</p>
                            )}
                            {processingStartedAt && <p className="text-muted-foreground text-xs">Started {new Date(processingStartedAt).toLocaleString()}</p>}
                        </div>
                        {['sendgrid_live', 'smtp_live'].includes(mode) && (
                            <>
                                <dl className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-4">
                                    {[
                                        ['Submission attempts', stats.submission_attempts, 'Includes retries'],
                                        ['Recipient jobs handed to Horizon', stats.handed_to_horizon, 'Cumulative distinct recipients'],
                                        ['Currently queued', stats.queued_for_horizon, 'Remaining or retrying'],
                                        ['Accepted by provider', stats.recipients_accepted, 'Submission acknowledged'],
                                        ['Delivered', stats.recipients_delivered, 'Receiving server accepted'],
                                        ...(mode === 'sendgrid_live' ? [['Awaiting final result', stats.awaiting_sendgrid_feedback, 'SendGrid feedback still expected']] : []),
                                        ['Deferred', stats.recipients_deferred_by_provider, 'Provider reported'],
                                        ['Bounced', stats.recipients_bounced, 'Provider reported'],
                                        ['Blocked', stats.recipients_blocked, 'Provider or sender policy'],
                                        ['Dropped', stats.recipients_dropped, 'Provider reported'],
                                        ['Complaints', stats.recipients_complained, 'Spam complaints'],
                                        ['Unsubscribed', stats.recipients_unsubscribed, 'Provider reported'],
                                        ['Failed', stats.failed, 'Submission failures'],
                                        ['Suppressed', stats.suppressed_before_submission, 'Stopped before submission'],
                                        ['Uncertain', stats.uncertain, 'Needs reconciliation'],
                                    ].map(([label, value, hint]) => (
                                        <div key={String(label)} className="bg-background/70 rounded-lg border px-3 py-2">
                                            <dt className="text-muted-foreground text-xs">{label}</dt>
                                            <dd className="mt-0.5 text-lg font-semibold tabular-nums">{Number(value ?? 0).toLocaleString()}</dd>
                                            <dd className="text-muted-foreground text-xs">{hint}</dd>
                                        </div>
                                    ))}
                                </dl>
                                <p className="text-muted-foreground text-xs">Delivery means the receiving mail server accepted the message; it doesn’t confirm inbox placement. Provider feedback can arrive after submission.</p>
                            </>
                        )}
                    </div>
                </div>
            )}
            {campaign.status === 'completed' && (
                <div className={`mb-5 flex items-start gap-3 rounded-xl border p-4 ${waitingForSendGridFeedback ? 'border-amber-500/30 bg-amber-500/10' : 'border-emerald-500/30 bg-emerald-500/10'}`} role="status">
                    {waitingForSendGridFeedback ? (
                        <LoaderCircle aria-hidden="true" className="mt-0.5 size-5 shrink-0 animate-spin text-amber-700 dark:text-amber-300" />
                    ) : (
                        <CircleCheckBig aria-hidden="true" className="mt-0.5 size-5 shrink-0 text-emerald-700 dark:text-emerald-300" />
                    )}
                    <div className="min-w-0 flex-1 space-y-1">
                        <p className="font-semibold">
                            {waitingForSendGridFeedback
                                ? 'Waiting for SendGrid delivery results'
                                : mode === 'simulation' && canUseSimulation
                                  ? 'Simulation completed'
                                  : mode === 'sendgrid_sandbox'
                                    ? 'SendGrid sandbox checks finished'
                                    : mode === 'sendgrid_live'
                                      ? 'SendGrid delivery results complete'
                                      : mode === 'smtp_live'
                                        ? 'SMTP submission run finished'
                                        : 'Campaign processing completed'}
                        </p>
                        {mode === 'sendgrid_live' ? (
                            <>
                                <p className="text-sm">
                                    {waitingForSendGridFeedback
                                        ? `${providerOutcomesRecorded.toLocaleString()} of ${acceptedCount.toLocaleString()} accepted submissions have a final outcome · ${awaitingSendGridFeedback.toLocaleString()} awaiting SendGrid feedback.`
                                        : `${acceptedCount.toLocaleString()} accepted by SendGrid · ${Number(stats.recipients_delivered ?? 0).toLocaleString()} delivered to receiving servers · ${Number(stats.recipients_bounced ?? 0).toLocaleString()} bounced · ${Number(stats.recipients_blocked ?? 0).toLocaleString()} blocked · ${Number(stats.recipients_dropped ?? 0).toLocaleString()} dropped · ${Number(stats.recipients_complained ?? 0).toLocaleString()} complaints · ${Number(stats.recipients_unsubscribed ?? 0).toLocaleString()} unsubscribed · ${failedCount.toLocaleString()} failed · ${suppressedCount.toLocaleString()} suppressed before submission.`}
                                </p>
                                {waitingForSendGridFeedback && <p className="text-muted-foreground text-xs">SendGrid has accepted these messages. This panel turns green when final delivery results arrive. If the waiting count does not clear, check the SendGrid event webhook.</p>}
                                <p className="text-muted-foreground text-xs">
                                    {processingStartedAt && <>Sending started {new Date(processingStartedAt).toLocaleString()} · </>}
                                    {campaign.completed_at && <>Submission queue finished {new Date(campaign.completed_at).toLocaleString()}</>}
                                    {lastSendGridFeedbackAt && <> · Latest SendGrid event {new Date(lastSendGridFeedbackAt).toLocaleString()}</>}.
                                </p>
                                <p className="text-muted-foreground text-xs">Delivered means the receiving mail server accepted the message; it does not confirm inbox placement. Open and click events may arrive later and do not affect this completion status.</p>
                            </>
                        ) : (
                            <>
                                <p className="text-sm">
                                    {processingStartedAt && <>Started {new Date(processingStartedAt).toLocaleString()} · </>}
                                    Finished {campaign.completed_at ? new Date(campaign.completed_at).toLocaleString() : '—'}.
                                </p>
                                {mode === 'simulation' && canUseSimulation && <p className="text-muted-foreground text-xs">Simulation results are shown below. No messages were sent to an external provider.</p>}
                                {mode === 'sendgrid_sandbox' && <p className="text-muted-foreground text-xs">{Number(stats.sandbox_validated ?? 0).toLocaleString()} of {eligibleCount.toLocaleString()} requests validated. Sandbox checks do not send messages to recipients.</p>}
                                {mode === 'smtp_live' && <p className="text-muted-foreground text-xs">{acceptedCount.toLocaleString()} of {eligibleCount.toLocaleString()} accepted by the SMTP relay · {failedCount.toLocaleString()} failed · {suppressedCount.toLocaleString()} suppressed before submission. Provider acceptance is not confirmation of delivery.</p>}
                            </>
                        )}
                    </div>
                </div>
            )}
            {campaign.status === 'failed' && campaign.recipient_snapshot_error && (
                <div className="mb-5 rounded-xl border border-destructive/30 bg-destructive/5 p-4 text-sm" role="alert">
                    <p className="font-semibold">Campaign could not be prepared</p>
                    <p>{campaign.recipient_snapshot_error}</p>
                </div>
            )}
            {canManageCampaign && (
                <Panel
                    title="Test this campaign"
                    description={canUseSimulation ? `Create a separate draft for one existing eligible contact. Simulation stays in ${appName}. SendGrid test mode checks the request but does not deliver an email.` : 'Prepare a separate live campaign for one existing eligible contact. It sends a real email only after you review it and confirm scheduling.'}
                >
                    <form
                        className="grid items-end gap-3 md:grid-cols-3"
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
                </Panel>
            )}
            <div className="text-muted-foreground flex flex-wrap items-center justify-between gap-3 text-sm">
                <p>Draft · Preview · Review · Schedule</p>
                <Button asChild size="sm" variant="outline">
                    <a href="#email-preview">Review email preview</a>
                </Button>
            </div>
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
            {(canUseSimulation || mode !== 'simulation') && <Metrics data={stats} />}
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
                                const utc = f.data.scheduled_at ? new Date(f.data.scheduled_at).toISOString() : '';
                                router.post(base + '/schedule', { scheduled_at: utc, confirmation: f.data.confirmation });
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
                            <Button>
                                {campaign.delivery_mode === 'simulation'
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
