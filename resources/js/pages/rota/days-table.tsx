import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';
import type { Person, Shift } from '@/pages/rota/index';
import { OffOrAdd, ShiftButton } from '@/pages/rota/shift-button';

export type DaysRow = {
    key: string | number;
    heading: ReactNode;
    person: Person;
    days: { day: string; label?: string; isFaded?: boolean }[];
};

/** Seven days across. Each row is one person's week. */
export default function DaysTable({
    corner,
    columns,
    rows,
    shifts,
    today,
    locationNames,
    onOpen,
    onAdd,
    onRemoveOff,
}: {
    corner: string;
    columns: { key: string; heading: ReactNode; isToday: boolean }[];
    rows: DaysRow[];
    shifts: Shift[];
    today: string;
    /** Empty when only one location is shown. */
    locationNames: Map<number, string>;
    onOpen: (shift: Shift) => void;
    onAdd: (person: Person, day: string) => void;
    onRemoveOff: (person: Person, day: string) => void;
}) {
    return (
        <div className="overflow-x-auto rounded-xl border bg-card">
            <table className="w-full min-w-[60rem] table-fixed border-collapse text-sm">
                <thead>
                    <tr className="border-b">
                        <th
                            scope="col"
                            className="sticky left-0 z-10 w-40 bg-card p-3 text-left font-medium"
                        >
                            {corner}
                        </th>
                        {columns.map(({ key, heading, isToday }) => (
                            <th
                                key={key}
                                scope="col"
                                className={cn(
                                    'border-l p-3 text-left font-medium',
                                    isToday && 'bg-muted',
                                )}
                                aria-current={isToday ? 'date' : undefined}
                            >
                                {heading}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.map(({ key, heading, person, days }) => (
                        <tr key={key} className="border-b last:border-b-0">
                            <th
                                scope="row"
                                className="sticky left-0 z-10 bg-card p-3 text-left align-top font-medium"
                            >
                                {heading}
                            </th>
                            {days.map(({ day, label, isFaded }) => (
                                <td
                                    key={day}
                                    className="border-l p-1.5 align-top"
                                >
                                    <div className="flex min-h-14 flex-col gap-1.5">
                                        {label && (
                                            <span
                                                className={cn(
                                                    'w-fit rounded px-1 text-xs',
                                                    isFaded &&
                                                        'text-muted-foreground',
                                                    day === today &&
                                                        'bg-primary font-medium text-primary-foreground',
                                                )}
                                            >
                                                {label}
                                            </span>
                                        )}
                                        {shifts
                                            .filter(
                                                (shift) =>
                                                    shift.staff_id ===
                                                        person.id &&
                                                    shift.day === day,
                                            )
                                            .map((shift) => (
                                                <ShiftButton
                                                    key={shift.id}
                                                    shift={shift}
                                                    location={locationNames.get(
                                                        shift.location_id,
                                                    )}
                                                    onClick={() =>
                                                        onOpen(shift)
                                                    }
                                                />
                                            ))}
                                        <OffOrAdd
                                            person={person}
                                            day={day}
                                            onAdd={() => onAdd(person, day)}
                                            onRemoveOff={() =>
                                                onRemoveOff(person, day)
                                            }
                                        />
                                    </div>
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
