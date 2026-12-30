import { type BreadcrumbItem, type SharedData } from '@/types';
import { Transition } from '@headlessui/react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { FormEventHandler, useState } from 'react';

import DeleteUser from '@/components/delete-user';
import HeadingSmall from '@/components/heading-small';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Profile settings',
        href: '/settings/profile',
    },
];

export default function Profile({ mustVerifyEmail, status }: { mustVerifyEmail: boolean; status?: string }) {
    const { auth } = usePage<SharedData>().props;

    const { data, setData, patch, errors, processing, recentlySuccessful } = useForm({
        name: auth.user.name,
        email: auth.user.email,
    });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();

        patch(route('profile.update'));
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Profile settings" />

            <SettingsLayout>
                <div className="space-y-6">
                    <HeadingSmall title="Profile information" description="Your name and email address for this account." />

                    <form onSubmit={submit} className="space-y-6">
                        <div className="grid gap-2">
                            <Label htmlFor="name">Name</Label>

                            <Input
                                id="name"
                                className="mt-1 block w-full"
                                value={data.name}
                                onChange={(e) => setData('name', e.target.value)}
                                required
                                autoComplete="name"
                                placeholder="Full name"
                            />

                            <InputError className="mt-2" message={errors.name} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="email">Email address</Label>

                            <Input
                                id="email"
                                type="email"
                                className="mt-1 block w-full"
                                value={data.email}
                                onChange={(e) => setData('email', e.target.value)}
                                required
                                autoComplete="username"
                                placeholder="Email address"
                            />

                            <InputError className="mt-2" message={errors.email} />
                        </div>

                        {mustVerifyEmail && auth.user.email_verified_at === null && (
                            <div>
                                <p className="mt-2 text-sm text-neutral-800">
                                    Your email address is unverified.
                                    <Link
                                        href={route('verification.send')}
                                        method="post"
                                        as="button"
                                        className="rounded-md text-sm text-neutral-600 underline hover:text-neutral-900 focus:ring-2 focus:ring-offset-2 focus:outline-hidden"
                                    >
                                        Resend verification email
                                    </Link>
                                </p>

                                {status === 'verification-link-sent' && (
                                    <div className="mt-2 text-sm font-medium text-green-600">
                                        A new verification link has been sent to your email address.
                                    </div>
                                )}
                            </div>
                        )}

                        <div className="flex items-center gap-4">
                            <Button disabled={processing}>Save</Button>

                            <Transition
                                show={recentlySuccessful}
                                enter="transition ease-in-out"
                                enterFrom="opacity-0"
                                leave="transition ease-in-out"
                                leaveTo="opacity-0"
                            >
                                <p className="text-sm text-neutral-600">Saved</p>
                            </Transition>
                        </div>
                    </form>
                </div>

                {auth.user.is_platform_admin === true && <QueueHoldAlerts initialEmail={String(auth.user.queue_hold_alert_email ?? '')} accountEmail={auth.user.email} />}

                <DeleteUser />
            </SettingsLayout>
        </AppLayout>
    );
}

function QueueHoldAlerts({ initialEmail, accountEmail }: { initialEmail: string; accountEmail: string }) {
    const { data, setData, patch, processing, errors } = useForm({ queue_hold_alert_email: initialEmail });
    const { errors: pageErrors } = usePage<SharedData>().props;
    const [notice, setNotice] = useState('');
    const [testing, setTesting] = useState(false);

    return (
        <section className="space-y-4 rounded-lg border p-5">
            <HeadingSmall title="Queue hold email alerts" description="Choose where your platform health-hold alerts are sent." />
            <form className="space-y-3" onSubmit={(event) => {
                event.preventDefault();
                setNotice('');
                patch(route('queue-alerts.update'), { onSuccess: () => setNotice('Alert address saved.') });
            }}>
                <div className="grid gap-2">
                    <Label htmlFor="queue_hold_alert_email">Alert email address</Label>
                    <Input id="queue_hold_alert_email" type="email" value={data.queue_hold_alert_email}
                        placeholder={accountEmail} onChange={(event) => setData('queue_hold_alert_email', event.target.value)} />
                    <p className="text-muted-foreground text-sm">Leave blank to use your account email address.</p>
                    <InputError message={errors.queue_hold_alert_email} />
                </div>
                <div className="flex flex-wrap gap-2">
                    <Button disabled={processing}>Save alert address</Button>
                    <Button type="button" variant="outline" disabled={testing || processing || data.queue_hold_alert_email !== initialEmail}
                        onClick={() => {
                            setNotice('');
                            router.post(route('queue-alerts.test'), {}, { preserveScroll: true, onStart: () => setTesting(true),
                                onFinish: () => setTesting(false), onSuccess: () => setNotice('Test email handed to the system mail service. Check your inbox.') });
                        }}>Send test email</Button>
                </div>
                <InputError message={pageErrors?.queue_hold_alert_email as string | undefined} />
                {notice && <p role="status" className="text-sm text-green-700 dark:text-green-400">{notice}</p>}
            </form>
        </section>
    );
}
