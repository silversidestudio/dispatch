import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { readableLabel } from '@/lib/labels';
import { Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { ReactNode, useId } from 'react';
export type Company = { id: number; name: string; postal_address?: string | null; email_branding?: { button_color?: string } | null };
export type Contact = {
    id: number;
    email: string;
    first_name: string | null;
    last_name: string | null;
    company_name: string | null;
    telephone: string | null;
    source: string;
    status: string;
    eligibility: string;
    attributes: Record<string, string> | null;
    created_at: string;
    member?: boolean;
    list_subscription_eligible?: boolean;
};
export type Page<T> = { data: T[]; prev_page_url: string | null; next_page_url: string | null; total: number; current_page: number };
export function Field({
    label,
    value,
    change,
    type = 'text',
    required = false,
    disabled = false,
}: {
    label: string;
    value: string;
    change: (s: string) => void;
    type?: string;
    required?: boolean;
    disabled?: boolean;
}) {
    const id = useId();
    return (
        <div className="space-y-2">
            <Label htmlFor={id}>{label}</Label>
            <Input id={id} type={type} required={required} disabled={disabled} value={value} onChange={(e) => change(e.target.value)} />
        </div>
    );
}
export function Select({
    label,
    value,
    change,
    children,
    compact = false,
}: {
    label: string;
    value: string;
    change: (s: string) => void;
    children: ReactNode;
    compact?: boolean;
}) {
    const id = useId();
    return (
        <div className={compact ? 'flex flex-col items-end gap-1 sm:flex-row sm:items-center sm:gap-2' : 'space-y-2'}>
            <Label className={compact ? 'text-muted-foreground text-xs sm:whitespace-nowrap' : undefined} htmlFor={id}>
                {label}
            </Label>
            <select
                id={id}
                className={
                    compact ? 'bg-background h-8 w-32 rounded-lg border px-2 text-xs' : 'bg-background h-10 w-full rounded-lg border px-3 text-sm'
                }
                value={value}
                onChange={(e) => change(e.target.value)}
            >
                {children}
            </select>
        </div>
    );
}
export function Pages<T>({ page }: { page: Page<T> }) {
    return (
        <div className="mt-5 flex flex-wrap items-center justify-between gap-3 text-sm">
            <span className="text-muted-foreground">
                {page.total.toLocaleString()} {page.total === 1 ? 'record' : 'records'} · Page {page.current_page}
            </span>
            <div className="flex gap-4">
                {page.prev_page_url && (
                    <Link
                        preserveScroll
                        className="hover:bg-muted inline-flex items-center gap-1 rounded-md border px-3 py-1.5"
                        href={page.prev_page_url}
                    >
                        <ChevronLeft aria-hidden="true" className="size-4" />
                        Previous
                    </Link>
                )}
                {page.next_page_url && (
                    <Link
                        preserveScroll
                        className="hover:bg-muted inline-flex items-center gap-1 rounded-md border px-3 py-1.5"
                        href={page.next_page_url}
                    >
                        Next
                        <ChevronRight aria-hidden="true" className="size-4" />
                    </Link>
                )}
            </div>
        </div>
    );
}
export function Metrics({ data }: { data: Record<string, number | null> }) {
    return (
        <div className="grid gap-4 sm:grid-cols-3 xl:grid-cols-4">
            {Object.entries(data).map(([key, value]) => (
                <div key={key} className="bg-card rounded-xl border p-5">
                    <p className="text-muted-foreground text-sm">{readableLabel(key)}</p>
                    <p className="mt-3 text-3xl font-semibold tabular-nums">{value == null ? '—' : value.toLocaleString()}</p>
                </div>
            ))}
        </div>
    );
}
