import { Head, useForm, usePage } from '@inertiajs/react';
import { CheckCircle2, MailCheck } from 'lucide-react';
import { FormEvent } from 'react';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Props = {
    mode: 'subscribe' | 'confirm' | 'success';
    organisationName?: string;
    listName?: string;
    description?: string | null;
    privacyPolicyUrl?: string | null;
    postUrl?: string;
};

export default function PublicSubscription({ mode, organisationName, listName, description, privacyPolicyUrl, postUrl }: Props) {
    const form = useForm({ email: '', first_name: '', last_name: '', website: '' });
    const { flash } = usePage<{ flash: { subscription_notice?: string } }>().props;

    function submit(event: FormEvent) {
        event.preventDefault();
        if (!postUrl) return;
        form.post(postUrl, { preserveScroll: true, onSuccess: () => form.reset() });
    }

    return (
        <main className="bg-muted/40 flex min-h-svh items-center justify-center px-4 py-10">
            <Head title={mode === 'confirm' ? 'Confirm subscription' : 'Subscribe'}>
                <meta name="robots" content="noindex,nofollow" />
            </Head>
            <section className="bg-card w-full max-w-lg rounded-2xl border p-6 shadow-sm sm:p-9">
                {mode === 'subscribe' && (
                    <>
                        <p className="text-muted-foreground text-sm">{organisationName}</p>
                        <h1 className="mt-2 text-2xl font-semibold tracking-tight">Subscribe to {listName}</h1>
                        {description && <p className="text-muted-foreground mt-3 whitespace-pre-line">{description}</p>}
                        <p className="text-muted-foreground mt-4 text-sm">
                            Enter your details below. We’ll email you a link to confirm your subscription. You won’t be added until you confirm.
                        </p>
                        <form className="mt-6 space-y-4" onSubmit={submit}>
                            <div className="space-y-2">
                                <Label htmlFor="subscription-email">Email address</Label>
                                <Input
                                    id="subscription-email"
                                    type="email"
                                    autoComplete="email"
                                    required
                                    maxLength={254}
                                    value={form.data.email}
                                    onChange={(e) => form.setData('email', e.target.value)}
                                />
                                {form.errors.email && <p className="text-destructive text-sm">{form.errors.email}</p>}
                            </div>
                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="space-y-2">
                                    <Label htmlFor="subscription-first-name">
                                        First name <span className="text-muted-foreground">(optional)</span>
                                    </Label>
                                    <Input
                                        id="subscription-first-name"
                                        autoComplete="given-name"
                                        maxLength={120}
                                        value={form.data.first_name}
                                        onChange={(e) => form.setData('first_name', e.target.value)}
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="subscription-last-name">
                                        Last name <span className="text-muted-foreground">(optional)</span>
                                    </Label>
                                    <Input
                                        id="subscription-last-name"
                                        autoComplete="family-name"
                                        maxLength={120}
                                        value={form.data.last_name}
                                        onChange={(e) => form.setData('last_name', e.target.value)}
                                    />
                                </div>
                            </div>
                            <div className="absolute top-auto -left-[10000px] h-px w-px overflow-hidden" aria-hidden="true">
                                <Label htmlFor="subscription-website">Leave this field blank</Label>
                                <Input
                                    id="subscription-website"
                                    tabIndex={-1}
                                    autoComplete="off"
                                    value={form.data.website}
                                    onChange={(e) => form.setData('website', e.target.value)}
                                />
                            </div>
                            <div className="text-muted-foreground text-sm">
                                By subscribing, you’re asking {organisationName} to add your email address and any name you provide to its contact
                                records for {listName}, and to use them to send you emails about that list. You can unsubscribe at any time.
                                {privacyPolicyUrl && (
                                    <>
                                        {' '}
                                        See the{' '}
                                        <a className="underline" href={privacyPolicyUrl} target="_blank" rel="noreferrer">
                                            privacy notice
                                        </a>
                                        .
                                    </>
                                )}
                            </div>
                            {flash?.subscription_notice && (
                                <p role="status" className="bg-muted rounded-lg p-3 text-sm">
                                    {flash.subscription_notice}
                                </p>
                            )}
                            <Button className="w-full" type="submit" disabled={form.processing}>
                                Email me a confirmation link
                            </Button>
                        </form>
                    </>
                )}
                {mode === 'confirm' && (
                    <div className="text-center">
                        <MailCheck aria-hidden="true" className="text-primary mx-auto size-10" />
                        <p className="text-muted-foreground mt-4 text-sm">{organisationName}</p>
                        <h1 className="mt-2 text-2xl font-semibold tracking-tight">Confirm your subscription</h1>
                        <p className="text-muted-foreground mt-3">Select below to confirm that you want to receive emails for {listName}.</p>
                        <form className="mt-6" onSubmit={submit}>
                            <Button className="w-full" type="submit" disabled={form.processing}>
                                Confirm subscription
                            </Button>
                        </form>
                    </div>
                )}
                {mode === 'success' && (
                    <div className="text-center">
                        <CheckCircle2 aria-hidden="true" className="mx-auto size-10 text-emerald-600" />
                        <h1 className="mt-4 text-2xl font-semibold tracking-tight">Subscription confirmed</h1>
                        <p className="text-muted-foreground mt-3">
                            You’re subscribed to this mailing list. You can unsubscribe from any email you receive.
                        </p>
                    </div>
                )}
                <p className="text-muted-foreground mt-8 border-t pt-4 text-center text-xs">{organisationName || 'Email subscription'}</p>
            </section>
        </main>
    );
}
