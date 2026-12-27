import type { ReactNode } from 'react';
import { formatTime } from '@/lib/format';
import type { Person, Shift } from '@/pages/rota/index';
import { OffOrAdd, ShiftButton } from '@/pages/rota/shift-button';

const DAY_MINUTES = 24 * 60;

function minutesOf(time: string): number {
    const [hours, minutes] = time.split(':').map(Number);

    return hours * 60 + minutes;
}

/** Where a shift is on this day, in minutes after midnight. A night shift can go past 24 hours. */
function placeOn(day: string, shift: Shift): { start: number; end: number } {
    const end = minutesOf(shift.end);

    if (shift.day < day) {
        return { start: 0, end };
    }

    return {
        start: minutesOf(shift.start),
        end: shift.is_overnight ? end + DAY_MINUTES : end,
    };
}

function hourLabel(hour: number): string {
    return formatTime(`${String(hour % 24).padStart(2, '0')}:00`);
}

/** One day with the hours across the top, and a bar for each shift. */
export default function DayTimeline({
    day,
    staff,
    shifts,
    locationNames,
    heading,
    onOpen,
    onAdd,
    onRemoveOff,
}: {
    day: string;
    staff: Person[];
    shifts: Shift[];
    /** Empty when only one location is shown. */
    locationNames: Map<number, string>;
    heading: (person: Person) => ReactNode;
    onOpen: (shift: Shift) => void;
    onAdd: (person: Person) => void;
    onRemoveOff: (person: Person) => void;
}) {
    const places = shifts.map((shift) => placeOn(day, shift));
    const firstHour = Math.floor(
        Math.min(8 * 60, ...places.map(({ start }) => start)) / 60,
    );
    const lastHour = Math.ceil(
        Math.max(18 * 60, ...places.map(({ end }) => end)) / 60,
    );
    const length = (lastHour - firstHour) * 60;
    // Every hour is too close together on a long day.
    const step = lastHour - firstHour > 12 ? 2 : 1;
    const hours = Array.from(
        { length: Math.ceil((lastHour - firstHour) / step) },
        (_, position) => firstHour + position * step,
    );
    const across = (minutes: number) => `${(minutes / length) * 100}%`;

    // Shifts are in order of start, so this puts the first to arrive at the top and people without one last.
    const order = shifts.map(({ staff_id }) => staff_id);
    const position = ({ id }: Person) =>
        order.includes(id) ? order.indexOf(id) : order.length;
    const rows = [...staff].sort((a, b) => position(a) - position(b));

    return (
        <div className="overflow-x-auto rounded-xl border bg-card">
            <table className="w-full min-w-[56rem] table-fixed border-collapse text-sm">
                <thead>
                    <tr className="border-b">
                        <th
                            scope="col"
                            className="sticky left-0 z-10 w-40 bg-card p-3 text-left font-medium"
                        >
                            Staff
                        </th>
                        <th scope="col" className="p-0 font-normal">
                            <span className="sr-only">Shifts</span>
                            <div aria-hidden className="relative h-11">
                                {hours.map((hour) => (
                                    <span
                                        key={hour}
                                        className="absolute inset-y-0 flex items-center border-l pl-1.5 text-xs text-muted-foreground"
                                        style={{
                                            left: across(
                                                (hour - firstHour) * 60,
                                            ),
                                        }}
                                    >
                                        {hourLabel(hour)}
                                    </span>
                                ))}
                            </div>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((person) => {
                        const own = shifts.filter(
                            ({ staff_id }) => staff_id === person.id,
                        );

                        return (
                            <tr
                                key={person.id}
                                className="border-b last:border-b-0"
                            >
                                <th
                                    scope="row"
                                    className="sticky left-0 z-10 bg-card p-3 text-left align-top font-medium"
                                >
                                    {heading(person)}
                                </th>
                                <td className="relative py-1.5 align-top">
                                    {hours.map((hour) => (
                                        <span
                                            key={hour}
                                            aria-hidden
                                            className="absolute inset-y-0 border-l"
                                            style={{
                                                left: across(
                                                    (hour - firstHour) * 60,
                                                ),
                                            }}
                                        />
                                    ))}
                                    <div className="relative flex min-h-11 flex-col gap-1.5">
                                        {own.map((shift) => {
                                            const { start, end } = placeOn(
                                                day,
                                                shift,
                                            );

                                            return (
                                                <ShiftButton
                                                    key={shift.id}
                                                    shift={shift}
                                                    location={locationNames.get(
                                                        shift.location_id,
                                                    )}
                                                    style={{
                                                        marginLeft: across(
                                                            start -
                                                                firstHour * 60,
                                                        ),
                                                        width: across(
                                                            end - start,
                                                        ),
                                                    }}
                                                    onClick={() =>
                                                        onOpen(shift)
                                                    }
                                                />
                                            );
                                        })}
                                        <OffOrAdd
                                            person={person}
                                            day={day}
                                            onAdd={() => onAdd(person)}
                                            onRemoveOff={() =>
                                                onRemoveOff(person)
                                            }
                                        />
                                    </div>
                                </td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}
