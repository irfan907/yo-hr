import { Plus } from 'lucide-react';
import type { CSSProperties } from 'react';
import { formatShortDay, formatTime } from '@/lib/format';
import { cn } from '@/lib/utils';
import type { Person, Shift } from '@/pages/rota/index';

export function ShiftButton({
    shift,
    location,
    style,
    onClick,
}: {
    shift: Shift;
    location?: string;
    style?: CSSProperties;
    onClick: () => void;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            style={style}
            className={cn(
                'relative w-full rounded-md border bg-card px-2 py-1.5 text-left text-xs hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                shift.is_draft && 'border-dashed border-foreground/40',
            )}
        >
            <span className="block font-medium">
                {formatTime(shift.start)} – {formatTime(shift.end)}
                {shift.is_overnight && (
                    <span className="font-normal whitespace-nowrap text-muted-foreground">
                        {' '}
                        (+1 day)
                    </span>
                )}
            </span>
            {location && (
                <span className="block text-muted-foreground">{location}</span>
            )}
            {shift.is_draft && (
                <span className="block text-muted-foreground italic">
                    Draft
                </span>
            )}
        </button>
    );
}

/** What fills the rest of a person's day: Off, or a button to add a shift. */
export function OffOrAdd({
    person,
    day,
    onAdd,
    onRemoveOff,
}: {
    person: Person;
    day: string;
    onAdd: () => void;
    onRemoveOff: () => void;
}) {
    if (person.off_days.includes(day)) {
        return (
            <button
                type="button"
                className="w-full flex-1 rounded-md bg-muted px-2 py-1.5 text-xs text-muted-foreground hover:text-foreground"
                title="Remove Off"
                aria-label={`${person.name} is Off on ${formatShortDay(day)}. Remove Off.`}
                onClick={onRemoveOff}
            >
                Off
            </button>
        );
    }

    return (
        person.is_active && (
            <button
                type="button"
                className="flex min-h-6 w-full flex-1 items-center justify-center rounded-md text-muted-foreground/40 hover:bg-muted hover:text-foreground focus-visible:bg-muted focus-visible:text-foreground"
                aria-label={`Add shift for ${person.name} on ${formatShortDay(day)}`}
                onClick={onAdd}
            >
                <Plus className="size-4" />
            </button>
        )
    );
}
