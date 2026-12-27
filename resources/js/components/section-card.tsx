import { useId } from 'react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

/** One titled part of a page. `isFlush` lets a list or table reach the edges. */
export default function SectionCard({
    title,
    description,
    action,
    isFlush = false,
    children,
}: {
    title: string;
    description?: string;
    action?: ReactNode;
    isFlush?: boolean;
    children?: ReactNode;
}) {
    const id = useId();

    return (
        <section
            aria-labelledby={id}
            className="min-w-0 overflow-hidden rounded-xl border bg-card"
        >
            <div className="flex flex-wrap items-start justify-between gap-4 p-5">
                <div className="min-w-0 space-y-0.5">
                    <h2 id={id} className="font-medium">
                        {title}
                    </h2>
                    {description && (
                        <p className="text-sm text-muted-foreground">
                            {description}
                        </p>
                    )}
                </div>
                {action}
            </div>
            {children && (
                <div
                    className={cn(isFlush ? 'border-t' : 'space-y-6 px-5 pb-5')}
                >
                    {children}
                </div>
            )}
        </section>
    );
}
