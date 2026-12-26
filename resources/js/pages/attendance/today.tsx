import { Head, Link, router, usePoll } from '@inertiajs/react';
import { useState } from 'react';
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
import { formatShortDay, formatTime, formatTimes } from '@/lib/format';
import type { AttendanceRow } from '@/pages/attendance/index';
import RequestDialog from '@/pages/attendance/request-dialog';
import type { OpenRequest } from '@/pages/attendance/request-dialog';
import { home } from '@/routes';
import { index as attendance } from '@/routes/attendance';
import { index as rota } from '@/routes/rota';

const groupTitles = {
    working: 'Working',
    on_break: 'On break',
    late: 'Late',
    not_arrived: 'Not arrived',
    due_later: 'Due later',
} as const;

type Group = keyof typeof groupTitles;

type Props = {
    now: string;
    day: string;
    locationId: number | null;
    locations: { id: number; name: string }[];
    groups: Record<Group, AttendanceRow[]>;
    requests: OpenRequest[];
    toCheck: AttendanceRow[];
};

/** What matters about one person right now. */
function describe(group: Group, row: AttendanceRow): string {
    if (group === 'on_break') {
        return `Since ${formatTime(row.breaks.at(-1)?.start ?? '')}`;
    }

    if (group === 'working') {
        return `In at ${formatTime(row.clocked_in ?? '')}${row.planned ? `, until ${formatTime(row.planned.end)}` : ', no shift'}`;
    }

    return row.planned
        ? formatTimes(
              row.planned.start,
              row.planned.end,
              row.planned.is_overnight,
          )
        : '';
}

export default function Today({
    now,
    day,
    locationId,
    locations,
    groups,
    requests,
    toCheck,
}: Props) {
    const [answering, setAnswering] = useState<OpenRequest | null>(null);
    usePoll(30_000);

    const shownGroups = (Object.keys(groupTitles) as Group[]).filter(
        (group) => groups[group].length > 0,
    );

    return (
        <>
            <Head title="Today" />

            <div className="px-4 py-6">
                <div className="flex flex-wrap items-start justify-between gap-x-4">
                    <Heading
                        title="Today"
                        description={`${formatShortDay(day)}, ${formatTime(now)}`}
                    />
                    <Select
                        value={String(locationId ?? 'all')}
                        onValueChange={(value) =>
                            router.get(
                                home({
                                    query: {
                                        location:
                                            value === 'all' ? undefined : value,
                                    },
                                }).url,
                            )
                        }
                    >
                        <SelectTrigger aria-label="Location">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">All locations</SelectItem>
                            {locations.map(({ id, name }) => (
                                <SelectItem key={id} value={String(id)}>
                                    {name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>

                {shownGroups.length === 0 ? (
                    <div className="flex flex-col items-center gap-4 rounded-lg border border-dashed p-8 text-center">
                        <p className="font-medium">No shifts today</p>
                        <Button variant="outline" asChild>
                            <Link href={rota()}>Open the rota</Link>
                        </Button>
                    </div>
                ) : (
                    <div className="grid items-start gap-4 sm:grid-cols-2 xl:grid-cols-3">
                        {shownGroups.map((group) => (
                            <section
                                key={group}
                                className="rounded-lg border"
                                aria-labelledby={group}
                            >
                                <h2
                                    id={group}
                                    className="flex justify-between border-b px-4 py-3 font-medium"
                                >
                                    {groupTitles[group]}
                                    <span className="text-muted-foreground tabular-nums">
                                        {groups[group].length}
                                    </span>
                                </h2>
                                <ul>
                                    {groups[group].map((row) => (
                                        <li
                                            key={row.id ?? `s${row.shift_id}`}
                                            className="border-b px-4 py-3 text-sm last:border-b-0"
                                        >
                                            <span className="font-medium">
                                                {row.staff}
                                            </span>
                                            <span className="block text-muted-foreground">
                                                {describe(group, row)}
                                            </span>
                                            {!locationId && (
                                                <span className="block text-muted-foreground">
                                                    {row.location}
                                                </span>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            </section>
                        ))}
                    </div>
                )}

                {requests.length > 0 && (
                    <section className="mt-8" aria-labelledby="requests">
                        <h2 id="requests" className="mb-3 font-medium">
                            Requests
                        </h2>
                        <ul className="rounded-lg border text-sm">
                            {requests.map((request) => (
                                <li
                                    key={request.id}
                                    className="border-b last:border-b-0"
                                >
                                    <button
                                        type="button"
                                        onClick={() => setAnswering(request)}
                                        className="flex w-full flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 text-left hover:bg-muted"
                                    >
                                        <span className="w-24 text-muted-foreground">
                                            {formatShortDay(request.day)}
                                        </span>
                                        <span className="font-medium">
                                            {request.staff}
                                        </span>
                                        <span>{request.type}</span>
                                        {request.message && (
                                            <span className="min-w-0 flex-1 truncate text-muted-foreground">
                                                {request.message}
                                            </span>
                                        )}
                                    </button>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                {toCheck.length > 0 && (
                    <section className="mt-8" aria-labelledby="to-check">
                        <h2 id="to-check" className="mb-3 font-medium">
                            Records to check
                        </h2>
                        <ul className="rounded-lg border text-sm">
                            {toCheck.map((row) => (
                                <li
                                    key={row.id}
                                    className="border-b last:border-b-0"
                                >
                                    <Link
                                        href={attendance({
                                            query: {
                                                date: row.day,
                                                show: 'flagged',
                                            },
                                        })}
                                        className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 hover:bg-muted"
                                    >
                                        <span className="w-24 text-muted-foreground">
                                            {formatShortDay(row.day)}
                                        </span>
                                        <span className="font-medium">
                                            {row.staff}
                                        </span>
                                        <span className="text-muted-foreground">
                                            {row.location}
                                        </span>
                                        <span className="flex flex-wrap gap-1 sm:ml-auto">
                                            {row.flags.map((flag) => (
                                                <Badge
                                                    key={flag.value}
                                                    variant="outline"
                                                >
                                                    {flag.label}
                                                </Badge>
                                            ))}
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
            </div>

            {answering && (
                <RequestDialog
                    key={answering.id}
                    request={answering}
                    onClose={() => setAnswering(null)}
                />
            )}
        </>
    );
}

Today.layout = {
    breadcrumbs: [{ title: 'Today', href: home() }],
};
