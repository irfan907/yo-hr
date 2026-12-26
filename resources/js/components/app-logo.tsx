import { usePage } from '@inertiajs/react';
import { cn } from '@/lib/utils';

/** The owner's logo, or the first letter of the brand name until one is added. */
export function BrandMark({ className }: { className?: string }) {
    const { brand } = usePage().props;

    if (brand.logoUrl) {
        return (
            <img
                src={brand.logoUrl}
                alt=""
                className={cn('size-8 rounded-md object-contain', className)}
            />
        );
    }

    return (
        <div
            aria-hidden="true"
            className={cn(
                'flex size-8 items-center justify-center rounded-md bg-primary font-semibold text-primary-foreground',
                className,
            )}
        >
            {brand.name.charAt(0).toUpperCase()}
        </div>
    );
}

export default function AppLogo() {
    const { brand } = usePage().props;

    return (
        <>
            <BrandMark className="shrink-0" />
            <span className="ml-1 flex-1 truncate text-left text-sm font-semibold">
                {brand.name}
            </span>
        </>
    );
}
