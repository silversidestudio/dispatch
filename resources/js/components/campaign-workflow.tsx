import { Button } from '@/components/ui/button';

type WorkflowStatus = 'not_saved' | 'draft' | 'ready';

const steps = [
    { name: 'Create draft', description: 'Save the campaign to keep an editable draft.' },
    { name: 'Preview email', description: 'Check how the message looks.' },
    { name: 'Check details', description: 'Confirm sender, audience and eligibility.' },
    { name: 'Schedule / send', description: 'Choose when it goes out and confirm.' },
];

export function CampaignWorkflow({ status, previewHref }: { status: WorkflowStatus; previewHref?: string }) {
    const statusLabel = status === 'not_saved' ? 'Not saved yet · Start with a draft' : status === 'draft' ? 'Current status · Draft · Next: preview' : 'Ready · Next: schedule';
    const description = status === 'not_saved'
        ? 'Fill in the campaign and save. It will be stored as a draft automatically; you can edit it later.'
        : status === 'draft'
          ? 'Your campaign is saved as a draft. Preview it, check the sender and audience, then choose when to send.'
          : 'The campaign checks are complete. Choose a send time and confirm.';

    return (
        <section className="bg-card mb-5 rounded-xl border p-4" aria-label="Campaign workflow">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <div className="flex flex-wrap items-center gap-2">
                        <h2 className="font-semibold">Campaign workflow</h2>
                        <span className="bg-primary/10 text-primary rounded-full px-2.5 py-1 text-xs font-medium">{statusLabel}</span>
                    </div>
                    <p className="text-muted-foreground mt-1 text-sm">{description}</p>
                </div>
                {previewHref && (
                    <Button asChild size="sm" variant="outline">
                        <a href={previewHref}>Preview email</a>
                    </Button>
                )}
            </div>
            <ol className="mt-4 grid grid-cols-2 gap-2 sm:grid-cols-4" aria-label="Campaign steps">
                {steps.map((step, index) => {
                    const current = status !== 'ready' && index === 0;
                    const next = status === 'draft' && index === 1 || status === 'ready' && index === 3;

                    return (
                        <li
                            key={step.name}
                            aria-current={current ? 'step' : undefined}
                            className={`flex min-w-0 items-start gap-2 rounded-lg border px-3 py-2 text-sm ${current ? 'border-primary bg-primary/5 text-foreground font-medium' : 'text-muted-foreground bg-muted/20 border-border'}`}
                        >
                            <span className={`flex size-6 shrink-0 items-center justify-center rounded-full text-xs ${current ? 'bg-primary text-primary-foreground' : 'bg-muted text-muted-foreground'}`}>
                                {index + 1}
                            </span>
                            <span className="min-w-0">
                                <span className="block">{step.name}</span>
                                <span className="text-muted-foreground mt-0.5 block text-xs font-normal">{step.description}</span>
                            </span>
                            {(current || next) && <span className="text-primary ml-auto shrink-0 text-xs">{current ? status === 'not_saved' ? 'Start here' : 'Current' : 'Next'}</span>}
                        </li>
                    );
                })}
            </ol>
        </section>
    );
}
