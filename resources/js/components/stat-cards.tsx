import { LucideIcon } from 'lucide-react';

export type StatCard = { label: string; value: number | null; icon?: LucideIcon; description?: string };

export function StatCards({ items }: { items: StatCard[] }) {
    return (
        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            {items.map(({ label, value, icon: Icon, description }) => (
                <div key={label} className="bg-card rounded-xl border p-4 shadow-xs">
                    <div className="flex items-start justify-between gap-3">
                        <p className="text-muted-foreground text-sm font-medium">{label}</p>
                        {Icon && <span className="bg-primary/10 text-primary rounded-lg p-2"><Icon aria-hidden="true" className="size-4" /></span>}
                    </div>
                    <p className="mt-2 text-2xl font-semibold tracking-tight tabular-nums">{value === null ? '—' : value.toLocaleString()}</p>
                    {description && <p className="text-muted-foreground mt-1 text-xs">{description}</p>}
                </div>
            ))}
        </div>
    );
}
