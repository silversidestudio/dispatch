import { Company, Contact, Field, Select } from '@/components/marketing';
import { Button } from '@/components/ui/button';
import { Errors, Panel, Workspace } from '@/components/workspace';
import { contactFieldLabel, eligibilityLabel, readableLabel } from '@/lib/labels';
import { router, useForm } from '@inertiajs/react';
type Evidence = {
    id: number;
    basis: string;
    evidence: string;
    method: string;
    recorded_at: string;
    mailing_list?: { id: number; name: string } | null;
};
export default function Detail({
    company,
    contact,
    eligible,
    eligibleLists,
    canManage,
    canPrivacy,
    evidence,
    suppression,
    resubscribeLists,
    history,
}: {
    company: Company;
    contact: Contact;
    eligible: boolean;
    eligibleLists: string[];
    canManage: boolean;
    canPrivacy: boolean;
    evidence: Evidence[];
    suppression: { reason: string } | null;
    resubscribeLists: { id: number; name: string }[];
    history: { id: number; action: string; created_at: string }[];
}) {
    const base = `/organisations/${company.id}/contacts/${contact.id}`;
    const f = useForm({
        email: contact.email,
        first_name: contact.first_name ?? '',
        last_name: contact.last_name ?? '',
        company_name: contact.company_name ?? '',
        telephone: contact.telephone ?? '',
        source: contact.source,
        status: contact.status,
        attributes: contact.attributes ?? {},
    });
    const e = useForm({ basis: 'consent', evidence: '', method: '', policy_version: '', recorded_at: new Date().toISOString().slice(0, 16) });
    const s = useForm({ reason: 'administratively_blocked', evidence: '' });
    const re = useForm<{ mailing_list_id: string; evidence: string; method: string; policy_version: string; confirmed: boolean }>({
        mailing_list_id: '',
        evidence: '',
        method: 'Confirmed request from contact',
        policy_version: '',
        confirmed: false,
    });
    const a = useForm({ key: '', value: '' });
    return (
        <Workspace
            title={contact.email}
            subtitle={`${company.name} · ${eligible ? 'Eligible for marketing' : eligibleLists.length ? `${suppression ? 'Reconfirmed for' : 'Confirmed for'} ${eligibleLists.join(', ')} only` : 'Not eligible for marketing'}${suppression ? ` · Company-wide ${eligibilityLabel(suppression.reason)} remains in place` : ''}`}
        >
            <Panel title="Contact profile">
                <form
                    className="grid gap-4 md:grid-cols-2"
                    onSubmit={(ev) => {
                        ev.preventDefault();
                        f.patch(base);
                    }}
                >
                    {(['email', 'first_name', 'last_name', 'company_name', 'telephone', 'source'] as const).map((k) => (
                        <Field key={k} label={contactFieldLabel(k)} value={f.data[k]} change={(v) => f.setData(k, v)} />
                    ))}
                    <Select label="Status" value={f.data.status} change={(v) => f.setData('status', v)}>
                        <option value="active">Active</option>
                        <option value="archived">Archived</option>
                    </Select>
                    <Errors errors={f.errors} />
                    {canManage && (
                        <div>
                            <Button disabled={f.processing}>Save contact</Button>
                        </div>
                    )}
                </form>
                <dl className="mt-5 grid gap-3 text-sm sm:grid-cols-2">
                    {Object.entries(f.data.attributes).map(([k, v]) => (
                        <div key={k} className="rounded-lg border p-3">
                            <dt className="text-muted-foreground">{readableLabel(k)}</dt>
                            <dd className="mt-1 break-words font-medium">{v}</dd>
                        </div>
                    ))}
                </dl>
                {canManage && (
                    <div className="mt-4 flex flex-wrap items-end gap-3">
                        <Field label="Attribute key" value={a.data.key} change={(v) => a.setData('key', v)} />
                        <Field label="Attribute value" value={a.data.value} change={(v) => a.setData('value', v)} />
                        <Button
                            variant="outline"
                            onClick={() => {
                                if (/^[a-zA-Z][a-zA-Z0-9_]{0,39}$/.test(a.data.key)) {
                                    f.setData('attributes', { ...f.data.attributes, [a.data.key]: a.data.value });
                                    a.reset();
                                }
                            }}
                        >
                            Add attribute to form
                        </Button>
                    </div>
                )}
            </Panel>
            {canManage && (
                <div className="grid gap-6 lg:grid-cols-2">
                    <Panel
                        title="Record eligibility evidence"
                        description="Record the source and reason the company considers this contact eligible. Saving a record does not create permission to email them."
                    >
                        <form
                            className="space-y-4"
                            onSubmit={(ev) => {
                                ev.preventDefault();
                                e.post(base + '/eligibility');
                            }}
                        >
                            <Select label="Basis" value={e.data.basis} change={(v) => e.setData('basis', v)}>
                                <option value="consent">Explicit marketing consent</option>
                                <option value="documented_basis">Other documented eligibility assessment</option>
                                <option value="unknown">Unknown / withdraw eligibility</option>
                            </Select>
                            <Field label="Evidence" value={e.data.evidence} required change={(v) => e.setData('evidence', v)} />
                            <Field label="Method" value={e.data.method} required change={(v) => e.setData('method', v)} />
                            <Field
                                label="Evidence timestamp"
                                type="datetime-local"
                                value={e.data.recorded_at}
                                change={(v) => e.setData('recorded_at', v)}
                            />
                            <Field label="Notice or policy version" value={e.data.policy_version} change={(v) => e.setData('policy_version', v)} />
                            <Errors errors={e.errors} />
                            <Button disabled={e.processing || !!suppression}>Save eligibility record</Button>
                        </form>
                    </Panel>
                    <Panel
                        title="Suppress contact"
                        description="This contact will be excluded from every list and campaign in the company. Editing the contact will not remove the suppression."
                    >
                        <form
                            className="space-y-4"
                            onSubmit={(ev) => {
                                ev.preventDefault();
                                s.post(base + '/suppress');
                            }}
                        >
                            <Select label="Suppression reason" value={s.data.reason} change={(v) => s.setData('reason', v)}>
                                {['administratively_blocked', 'unsubscribed', 'suppressed', 'hard_bounce', 'complaint'].map((v) => (
                                    <option key={v}>{v}</option>
                                ))}
                            </Select>
                            <Field label="Suppression evidence" value={s.data.evidence} required change={(v) => s.setData('evidence', v)} />
                            <Errors errors={s.errors} />
                            <Button variant="outline">Record suppression</Button>
                        </form>
                    </Panel>
                </div>
            )}
            {canManage && suppression?.reason === 'unsubscribed' && resubscribeLists.length > 0 && (
                <Panel
                    title="Record a new subscription"
                    description="Use this only after the person has asked to receive messages from a specific list again. This clears Dispatch’s unsubscribe block after recording the request. Other lists still need their own consent, and your email provider may keep a separate block."
                >
                    <form
                        className="max-w-2xl space-y-4"
                        onSubmit={(ev) => {
                            ev.preventDefault();
                            re.post(base + '/resubscribe');
                        }}
                    >
                        <Select label="Mailing list" value={re.data.mailing_list_id} change={(value) => re.setData('mailing_list_id', value)}>
                            <option value="">Choose a list</option>
                            {resubscribeLists.map((list) => (
                                <option key={list.id} value={list.id}>
                                    {list.name}
                                </option>
                            ))}
                        </Select>
                        <Field
                            label="How did they ask to subscribe?"
                            value={re.data.method}
                            required
                            change={(value) => re.setData('method', value)}
                        />
                        <Field label="Record of their request" value={re.data.evidence} required change={(value) => re.setData('evidence', value)} />
                        <Field
                            label="Notice or policy version (optional)"
                            value={re.data.policy_version}
                            change={(value) => re.setData('policy_version', value)}
                        />
                        <label className="flex items-start gap-3 text-sm">
                            <input
                                className="accent-primary mt-1 size-4"
                                type="checkbox"
                                checked={re.data.confirmed}
                                onChange={(event) => re.setData('confirmed', event.target.checked)}
                            />
                            <span>I have a new request from this person to receive email from this list.</span>
                        </label>
                        <Errors errors={re.errors} />
                        <Button disabled={re.processing || !re.data.mailing_list_id || !re.data.confirmed}>Record new subscription</Button>
                    </form>
                </Panel>
            )}
            <Panel title="Eligibility history">
                {evidence.length ? (
                    evidence.map((e) => (
                        <div key={e.id} className="border-b py-3 text-sm">
                            <p className="font-medium">
                                {eligibilityLabel(e.basis)}
                                {e.mailing_list ? ` for ${e.mailing_list.name}` : ''} · {e.method === 'csv_import' ? 'CSV import' : e.method}
                            </p>
                            <p>{e.evidence}</p>
                            <time className="text-muted-foreground text-xs">{new Date(e.recorded_at).toLocaleString()}</time>
                        </div>
                    ))
                ) : (
                    <p className="text-muted-foreground text-sm">No eligibility evidence recorded.</p>
                )}
            </Panel>
            <Panel title="Contact audit history">
                {history.map((h) => (
                    <p key={h.id} className="py-2 text-sm">
                        {readableLabel(h.action)} · {new Date(h.created_at).toLocaleString()}
                    </p>
                ))}
            </Panel>
            {canPrivacy && (
                <Panel
                    title="Personal data controls"
                    description="Available to owners and administrators. Active sends must finish first. A minimal suppression record remains to prevent future contact."
                >
                    <div className="flex flex-wrap gap-3">
                        <Button variant="outline" asChild>
                            <a href={base + '/privacy-export'}>Export contact data</a>
                        </Button>
                        <Button
                            variant="outline"
                            onClick={() => {
                                const confirmation = prompt(
                                    'Type ERASE to remove this contact’s personal details. A minimal suppression record will remain to prevent future contact.',
                                );
                                if (confirmation === 'ERASE') router.post(base + '/erase', { confirmation });
                            }}
                        >
                            Erase personal data
                        </Button>
                    </div>
                </Panel>
            )}
        </Workspace>
    );
}
