import { Button } from '@/components/ui/button';

type WorkflowStatus = 'not_saved' | 'draft' | 'ready';

const steps = [
    { name: 'Create draft', description: 'Complete the campaign and save it. You can edit the draft later.' },
    { name: 'Review & schedule/send', description: 'Preview the email, check the details, then choose a time or start now.' },
];

export function CampaignWorkflow({ status, previewHref }: { status: WorkflowStatus; previewHref?: string }) {
    const statusLabel = status === 'not_saved' ? 'Step 1 of 2 · Create draft' : status === 'draft' ? 'Step 2 of 2 · Review & schedule/send' : 'Step 2 of 2 · Ready to schedule';
    const description = status === 'not_saved'
        ? 'Saving creates an editable draft. After saving, preview and check the campaign before choosing when to send.'
        : status === 'draft'
          ? 'This page contains the preview, sender and audience checks, and the controls to schedule or start the campaign.'
          : 'Campaign checks have passed. Review the summary, choose a send time and confirm.';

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
            <ol className="mt-4 grid grid-cols-1 gap-2 sm:grid-cols-2" aria-label="Campaign steps">
                {steps.map((step, index) => {
                    const current = status === 'not_saved' ? index === 0 : index === 1;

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
                            {current && <span className="text-primary ml-auto shrink-0 text-xs">Current</span>}
                        </li>
                    );
                })}
            </ol>
        </section>
    );
}
