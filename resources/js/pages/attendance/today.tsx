import { Head, Link, router, usePoll } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatShortDay, formatTime, formatTimes } from '@/lib/format';
import { cn } from '@/lib/utils';
import type { AttendanceRow } from '@/pages/attendance/index';
import RequestDialog from '@/pages/attendance/request-dialog';
import type { OpenRequest } from '@/pages/attendance/request-dialog';
import { home } from '@/routes';
import { show as showRecord } from '@/routes/records';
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

const taskRow =
    'flex w-full items-center gap-3 px-4 py-3 text-left hover:bg-muted/50';

/** A list of things waiting for the owner. */
function TaskCard({
    id,
    title,
    count,
    children,
}: {
    id: string;
    title: string;
    count: number;
    children: ReactNode;
}) {
    return (
        <section
            className="overflow-hidden rounded-xl border bg-card text-sm"
            aria-labelledby={id}
        >
            <h2 id={id} className="flex justify-between p-4 pb-2 font-medium">
                {title}
                <span className="text-muted-foreground tabular-nums">
                    {count}
                </span>
            </h2>
            <ul className="divide-y">{children}</ul>
        </section>
    );
}

function TaskText({
    staff,
    day,
    children,
}: {
    staff: string;
    day: string;
    children: ReactNode;
}) {
    return (
        <>
            <span className="min-w-0 flex-1">
                <span className="flex justify-between gap-4">
                    <span className="font-medium">{staff}</span>
                    <span className="shrink-0 text-muted-foreground">
                        {formatShortDay(day)}
                    </span>
                </span>
                <span className="block text-muted-foreground">{children}</span>
            </span>
            <ChevronRight className="size-4 shrink-0 text-muted-foreground" />
        </>
    );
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

    const allGroups = Object.keys(groupTitles) as Group[];
    const hasShifts = allGroups.some((group) => groups[group].length > 0);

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

                {!hasShifts ? (
                    <div className="flex flex-col items-center gap-4 rounded-xl border border-dashed p-8 text-center">
                        <p className="font-medium">No shifts today</p>
                        <Button variant="outline" asChild>
                            <Link href={rota()}>Open the rota</Link>
                        </Button>
                    </div>
                ) : (
                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
                        {allGroups.map((group) => (
                            <section
                                key={group}
                                className={cn(
                                    'rounded-xl border bg-card p-4',
                                    groups[group].length === 0 &&
                                        'max-sm:hidden',
                                )}
                                aria-labelledby={group}
                            >
                                <h2
                                    id={group}
                                    className={cn(
                                        'flex items-baseline justify-between text-sm font-medium xl:flex-col-reverse xl:gap-1',
                                        groups[group].length === 0 &&
                                            'text-muted-foreground',
                                    )}
                                >
                                    {groupTitles[group]}
                                    <span className="text-2xl font-semibold tabular-nums">
                                        {groups[group].length}
                                    </span>
                                </h2>
                                {groups[group].length > 0 && (
                                    <ul className="mt-4 space-y-3 text-sm">
                                        {groups[group].map((row) => (
                                            <li
                                                key={
                                                    row.id ?? `s${row.shift_id}`
                                                }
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
                                )}
                            </section>
                        ))}
                    </div>
                )}

                {(requests.length > 0 || toCheck.length > 0) && (
                    <div className="mt-4 grid items-start gap-4 lg:grid-cols-[repeat(auto-fit,minmax(24rem,1fr))]">
                        {requests.length > 0 && (
                            <TaskCard
                                id="requests"
                                title="Requests"
                                count={requests.length}
                            >
                                {requests.map((request) => (
                                    <li key={request.id}>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setAnswering(request)
                                            }
                                            className={taskRow}
                                        >
                                            <TaskText
                                                staff={request.staff}
                                                day={request.day}
                                            >
                                                {request.type}
                                                {request.message &&
                                                    `: ${request.message}`}
                                            </TaskText>
                                        </button>
                                    </li>
                                ))}
                            </TaskCard>
                        )}
                        {toCheck.length > 0 && (
                            <TaskCard
                                id="to-check"
                                title="Records to check"
                                count={toCheck.length}
                            >
                                {toCheck.map((row) => (
                                    <li key={row.id}>
                                        <Link
                                            href={showRecord(row.id ?? 0)}
                                            className={taskRow}
                                        >
                                            <TaskText
                                                staff={row.staff}
                                                day={row.day}
                                            >
                                                {[
                                                    ...row.flags.map(
                                                        ({ label }) => label,
                                                    ),
                                                    row.location,
                                                ].join(' · ')}
                                            </TaskText>
                                        </Link>
                                    </li>
                                ))}
                            </TaskCard>
                        )}
                    </div>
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
