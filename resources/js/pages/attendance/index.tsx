import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import RecordsController from '@/actions/App/Modules/Attendance/RecordsController';
import Heading from '@/components/heading';
import PeriodNav from '@/components/period-nav';
import type { Period } from '@/components/period-nav';
import SummaryCards from '@/components/summary-cards';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useCurrentLocation } from '@/hooks/use-current-location';
import { formatMinutes, formatShortDay, formatTimes } from '@/lib/format';
import { index } from '@/routes/attendance';
import { index as pay } from '@/routes/pay';
import { create, show as showRecord } from '@/routes/records';
import type { CurrentLocation } from '@/types';

type Label = { value: string; label: string };

export type AttendanceRow = {
    /** Empty when nobody turned up for the shift. */
    id: number | null;
    shift_id: number | null;
    day: string;
    staff_id: number;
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
    counted_minutes: number | null;
    early_minutes: number;
    /** The answer to an early start, or null until answered. */
    counts_early_start: boolean | null;
    can_approve: boolean;
    /** Sent back when approving, so times that changed since aren’t approved. */
    version: string | null;
    flags: Label[];
    status: Label | null;
};

type Props = {
    period: Period;
    filters: { staff: number | null; show: string };
    staff: { id: number; name: string }[];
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

export default function Attendance({ period, filters, staff, records }: Props) {
    const location = useCurrentLocation();
    const { auth } = usePage().props;
    const [selected, setSelected] = useState<number[]>([]);
    const [isSending, setIsSending] = useState(false);
    const notApproved = records.filter(
        ({ id, status }) =>
            id !== null &&
            status?.value !== 'approved' &&
            status?.value !== 'rejected',
    );
    // A manager can't approve their own.
    const selectable = notApproved.filter(
        ({ staff_id }) => staff_id !== auth.own_staff_id,
    );
    const chosen = selectable.filter(({ id }) => selected.includes(id ?? 0));
    const earlyStarts = chosen.filter(({ early_minutes }) => early_minutes > 0);

    const countedMinutes = records.reduce(
        (total, { counted_minutes }) => total + (counted_minutes ?? 0),
        0,
    );

    const act = (url: string, rows: AttendanceRow[], data = {}) => {
        setIsSending(true);
        router.put(
            url,
            {
                ids: rows.map(({ id }) => id),
                versions: Object.fromEntries(
                    rows.map(({ id, version }) => [id, version]),
                ),
                ...data,
            },
            {
                preserveScroll: true,
                onSuccess: () => setSelected([]),
                onFinish: () => setIsSending(false),
            },
        );
    };

    const current = { period: period.type, date: period.from, ...filters };
    const urlFor = (changes: Record<string, string | null>) =>
        index(location.id, {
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
                <div className="flex flex-wrap items-start justify-between gap-x-4 max-sm:mb-4">
                    <Heading
                        title="Attendance"
                        description="Planned times beside what really happened"
                    />
                    <div className="flex flex-wrap gap-2">
                        <Button variant="outline" asChild>
                            <Link href={create(location.id)}>
                                Add a missing record
                            </Link>
                        </Button>
                        {auth.can_manage_pay && (
                            <Button variant="outline" asChild>
                                <Link
                                    href={pay(location.id, {
                                        query: {
                                            period: period.type,
                                            date: period.from,
                                        },
                                    })}
                                >
                                    Hours and pay
                                </Link>
                            </Button>
                        )}
                    </div>
                </div>

                <div className="mb-4 flex flex-wrap items-center gap-2">
                    <PeriodNav
                        period={period}
                        urlFor={(date) => urlFor({ date })}
                    />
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
                            label="Show"
                            value={filters.show}
                            options={[
                                ['all', 'All records'],
                                ['flagged', 'Flagged'],
                                ['not_approved', 'Not approved'],
                            ]}
                            onChange={(show) => change({ show })}
                        />
                    </div>
                </div>

                {records.length > 0 && (
                    <SummaryCards
                        items={[
                            {
                                label: 'Counted hours',
                                value: formatMinutes(countedMinutes),
                            },
                            {
                                label: 'Not approved',
                                value: notApproved.length,
                            },
                            {
                                label: 'Flagged',
                                value: records.filter(
                                    ({ flags }) => flags.length > 0,
                                ).length,
                            },
                            {
                                label: 'No record',
                                value: records.filter(({ id }) => id === null)
                                    .length,
                            },
                        ]}
                    />
                )}

                {chosen.length > 0 && (
                    <div className="mb-4 flex flex-wrap items-center gap-2 rounded-xl border bg-muted px-4 py-2 text-sm">
                        <span className="mr-2 font-medium">
                            {chosen.length} selected
                        </span>
                        <Button
                            size="sm"
                            disabled={
                                isSending ||
                                !chosen.some((row) => row.can_approve)
                            }
                            onClick={() =>
                                act(
                                    RecordsController.approveMany(location.id)
                                        .url,
                                    chosen,
                                )
                            }
                        >
                            Approve
                        </Button>
                        {earlyStarts.length > 0 && (
                            <>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={isSending}
                                    onClick={() =>
                                        act(
                                            RecordsController.answerEarlyStarts(
                                                location.id,
                                            ).url,
                                            earlyStarts,
                                            { counts: true },
                                        )
                                    }
                                >
                                    Count early start
                                </Button>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={isSending}
                                    onClick={() =>
                                        act(
                                            RecordsController.answerEarlyStarts(
                                                location.id,
                                            ).url,
                                            earlyStarts,
                                            { counts: false },
                                        )
                                    }
                                >
                                    Don’t count early start
                                </Button>
                            </>
                        )}
                        {chosen.some((row) => !row.can_approve) && (
                            <span className="text-muted-foreground">
                                Flagged or unfinished records must be opened
                                before approving.
                            </span>
                        )}
                    </div>
                )}

                {selectable.length < notApproved.length && (
                    <p className="mb-4 text-sm text-muted-foreground">
                        You can’t select your own records, because the owner
                        approves them.
                    </p>
                )}

                {records.length === 0 ? (
                    <p className="rounded-xl border border-dashed p-8 text-center font-medium">
                        {filters.staff || filters.show !== 'all'
                            ? 'No records match'
                            : `No attendance this ${period.type}`}
                    </p>
                ) : (
                    <div className="overflow-x-auto rounded-xl border bg-card">
                        <table className="w-full min-w-[56rem] text-sm">
                            <thead>
                                <tr className="border-b text-left [&>th]:p-3 [&>th]:font-medium">
                                    <th scope="col" className="w-10">
                                        <Checkbox
                                            aria-label="Select all"
                                            disabled={selectable.length === 0}
                                            checked={
                                                selectable.length > 0 &&
                                                chosen.length ===
                                                    selectable.length
                                            }
                                            onCheckedChange={(checked) =>
                                                setSelected(
                                                    checked
                                                        ? selectable.map(
                                                              ({ id }) =>
                                                                  id ?? 0,
                                                          )
                                                        : [],
                                                )
                                            }
                                        />
                                    </th>
                                    <th scope="col">Day</th>
                                    <th scope="col">Person</th>
                                    <th scope="col">Planned</th>
                                    <th scope="col">Actual</th>
                                    <th scope="col">Breaks</th>
                                    <th scope="col">Counted</th>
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
                                        <td>
                                            {selectable.includes(record) && (
                                                <Checkbox
                                                    aria-label={`Select ${record.staff}, ${formatShortDay(record.day)}`}
                                                    checked={selected.includes(
                                                        record.id ?? 0,
                                                    )}
                                                    onCheckedChange={(
                                                        checked,
                                                    ) =>
                                                        setSelected(
                                                            checked
                                                                ? [
                                                                      ...selected,
                                                                      record.id ??
                                                                          0,
                                                                  ]
                                                                : selected.filter(
                                                                      (id) =>
                                                                          id !==
                                                                          record.id,
                                                                  ),
                                                        )
                                                    }
                                                />
                                            )}
                                        </td>
                                        <td className="whitespace-nowrap">
                                            {formatShortDay(record.day)}
                                        </td>
                                        <td className="whitespace-nowrap">
                                            {record.id === null &&
                                            record.staff_id ===
                                                auth.own_staff_id ? (
                                                <span className="font-medium">
                                                    {record.staff}
                                                </span>
                                            ) : (
                                                <Link
                                                    href={
                                                        record.id
                                                            ? showRecord({
                                                                  location:
                                                                      location.id,
                                                                  record: record.id,
                                                              })
                                                            : create(
                                                                  location.id,
                                                                  {
                                                                      query: {
                                                                          shift: record.shift_id,
                                                                      },
                                                                  },
                                                              )
                                                    }
                                                    className="font-medium underline underline-offset-4"
                                                >
                                                    {record.staff}
                                                </Link>
                                            )}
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
                                        <td className="whitespace-nowrap">
                                            {record.counted_minutes !== null &&
                                                formatMinutes(
                                                    record.counted_minutes,
                                                )}
                                        </td>
                                        <td>
                                            <div className="flex flex-wrap gap-1">
                                                {record.flags.map((flag) => (
                                                    <Badge
                                                        key={flag.value}
                                                        variant="outline"
                                                    >
                                                        {flag.label}
                                                        {flag.value ===
                                                            'early_start' &&
                                                            ` ${formatMinutes(record.early_minutes)}${record.counts_early_start === null ? '' : record.counts_early_start ? ', counted' : ', not counted'}`}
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

Attendance.layout = ({ location }: { location: CurrentLocation }) => ({
    breadcrumbs: [{ title: 'Attendance', href: index(location.id) }],
});
