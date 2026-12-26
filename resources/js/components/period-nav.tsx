import { Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { formatMonth, formatShortDay } from '@/lib/format';

export type Period = {
    type: 'week' | 'month';
    from: string;
    to: string;
    previous: string;
    next: string;
};

/** Back and forward by a week or month, with its dates. */
export default function PeriodNav({
    period,
    urlFor,
}: {
    period: Period;
    urlFor: (date: string) => string;
}) {
    return (
        <>
            <Button variant="outline" size="icon" asChild>
                <Link
                    href={urlFor(period.previous)}
                    aria-label={`Previous ${period.type}`}
                >
                    <ChevronLeft />
                </Link>
            </Button>
            <Button variant="outline" size="icon" asChild>
                <Link
                    href={urlFor(period.next)}
                    aria-label={`Next ${period.type}`}
                >
                    <ChevronRight />
                </Link>
            </Button>
            <p className="px-1 font-medium">
                {period.type === 'month'
                    ? formatMonth(period.from)
                    : `${formatShortDay(period.from)} – ${formatShortDay(period.to)}`}
            </p>
        </>
    );
}
