import { Head, Link, router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    formatMinutes,
    formatMonth,
    formatShortDay,
    formatTimes,
} from '@/lib/format';
import { index } from '@/routes/attendance';

type Label = { value: string; label: string };

export type AttendanceRow = {
    /** Empty when nobody turned up for the shift. */
    id: number | null;
    shift_id: number | null;
    day: string;
    staff: string;
    location: string;
    planned: {
        start: string;
        end: string;
        is_overnight: boolean;
        break_minutes: number;
    } | null;
    clocked_in: string | null;
    clocked_out: string | null;
    ends_next_day: boolean;
    is_on_break: boolean;
    break_minutes: number;
    breaks: { start: string; end: string | null }[];
    flags: Label[];
    status: Label | null;
};

type Props = {
    period: {
        type: 'week' | 'month';
        from: string;
        to: string;
        previous: string;
        next: string;
    };
    filters: { staff: number | null; location: number | null; show: string };
    staff: { id: number; name: string }[];
    locations: { id: number; name: string }[];
    records: AttendanceRow[];
};

function Filter({
    label,
    value,
    options,
    onChange,
}: {
    label: string;
    value: string;
    options: [string, string][];
    onChange: (value: string) => void;
}) {
    return (
        <Select value={value} onValueChange={onChange}>
            <SelectTrigger aria-label={label}>
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                {options.map(([id, name]) => (
                    <SelectItem key={id} value={id}>
                        {name}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

export default function Attendance({
    period,
    filters,
    staff,
    locations,
    records,
}: Props) {
    const current = { period: period.type, date: period.from, ...filters };
    const urlFor = (changes: Record<string, string | null>) =>
        index({
            query: Object.fromEntries(
                Object.entries({ ...current, ...changes }).map(
                    ([key, value]) => [key, value ?? undefined],
                ),
            ),
        }).url;
    const change = (changes: Record<string, string | null>) =>
        router.get(urlFor(changes), {}, { preserveScroll: true });
    const orAll = (value: string) => (value === 'all' ? null : value);

    return (
        <>
            <Head title="Attendance" />

            <div className="px-4 py-6">
                <Heading
                    title="Attendance"
                    description="Planned times beside what really happened"
                />

                <div className="mb-4 flex flex-wrap items-center gap-2">
                    <Button variant="outline" size="icon" asChild>
                        <Link
                            href={urlFor({ date: period.previous })}
                            aria-label={`Previous ${period.type}`}
                        >
                            <ChevronLeft />
                        </Link>
                    </Button>
                    <Button variant="outline" size="icon" asChild>
                        <Link
                            href={urlFor({ date: period.next })}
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
                    <div className="flex flex-wrap gap-2 lg:ml-auto">
                        <Filter
                            label="Period"
                            value={period.type}
                            options={[
                                ['week', 'Week'],
                                ['month', 'Month'],
                            ]}
                            onChange={(type) => change({ period: type })}
                        />
                        <Filter
                            label="Person"
                            value={String(filters.staff ?? 'all')}
                            options={[
                                ['all', 'Everyone'],
                                ...staff.map(
                                    ({ id, name }): [string, string] => [
                                        String(id),
                                        name,
                                    ],
                                ),
                            ]}
                            onChange={(value) =>
                                change({ staff: orAll(value) })
                            }
                        />
                        <Filter
                            label="Location"
                            value={String(filters.location ?? 'all')}
                            options={[
                                ['all', 'All locations'],
                                ...locations.map(
                                    ({ id, name }): [string, string] => [
                                        String(id),
                                        name,
                                    ],
                                ),
                            ]}
                            onChange={(value) =>
                                change({ location: orAll(value) })
                            }
                        />
                        <Filter
                            label="Show"
                            value={filters.show}
                            options={[
                                ['all', 'All records'],
                                ['flagged', 'Flagged'],
                            ]}
                            onChange={(show) => change({ show })}
                        />
                    </div>
                </div>

                {records.length === 0 ? (
                    <p className="rounded-lg border border-dashed p-8 text-center font-medium">
                        {filters.staff ||
                        filters.location ||
                        filters.show !== 'all'
                            ? 'No records match'
                            : `No attendance this ${period.type}`}
                    </p>
                ) : (
                    <div className="overflow-x-auto rounded-lg border">
                        <table className="w-full min-w-[56rem] text-sm">
                            <thead>
                                <tr className="border-b text-left [&>th]:p-3 [&>th]:font-medium">
                                    <th scope="col">Day</th>
                                    <th scope="col">Person</th>
                                    <th scope="col">Planned</th>
                                    <th scope="col">Actual</th>
                                    <th scope="col">Breaks</th>
                                    <th scope="col">Flags</th>
                                    <th scope="col">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {records.map((record) => (
                                    <tr
                                        key={
                                            record.id
                                                ? `record-${record.id}`
                                                : `shift-${record.shift_id}`
                                        }
                                        className="border-b align-top last:border-b-0 [&>td]:p-3"
                                    >
                                        <td className="whitespace-nowrap">
                                            {formatShortDay(record.day)}
                                        </td>
                                        <td className="whitespace-nowrap">
                                            <span className="font-medium">
                                                {record.staff}
                                            </span>
                                            <span className="block text-muted-foreground">
                                                {record.location}
                                            </span>
                                        </td>
                                        <td className="whitespace-nowrap">
                                            {record.planned
                                                ? formatTimes(
                                                      record.planned.start,
                                                      record.planned.end,
                                                      record.planned
                                                          .is_overnight,
                                                  )
                                                : 'No shift'}
                                            {!!record.planned
                                                ?.break_minutes && (
                                                <span className="block text-muted-foreground">
                                                    {formatMinutes(
                                                        record.planned
                                                            .break_minutes,
                                                    )}{' '}
                                                    break
                                                </span>
                                            )}
                                        </td>
                                        <td className="whitespace-nowrap">
                                            {record.clocked_in
                                                ? formatTimes(
                                                      record.clocked_in,
                                                      record.clocked_out,
                                                      record.ends_next_day,
                                                  )
                                                : 'None'}
                                        </td>
                                        <td className="whitespace-nowrap">
                                            {record.breaks.length === 0
                                                ? 'None'
                                                : formatMinutes(
                                                      record.break_minutes,
                                                  )}
                                            {record.breaks.map((pause) => (
                                                <span
                                                    key={pause.start}
                                                    className="block text-muted-foreground"
                                                >
                                                    {formatTimes(
                                                        pause.start,
                                                        pause.end,
                                                    )}
                                                </span>
                                            ))}
                                        </td>
                                        <td>
                                            <div className="flex flex-wrap gap-1">
                                                {record.flags.map((flag) => (
                                                    <Badge
                                                        key={flag.value}
                                                        variant="outline"
                                                    >
                                                        {flag.label}
                                                    </Badge>
                                                ))}
                                            </div>
                                        </td>
                                        <td className="whitespace-nowrap">
                                            {record.status?.label}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </>
    );
}

Attendance.layout = {
    breadcrumbs: [{ title: 'Attendance', href: index() }],
};
