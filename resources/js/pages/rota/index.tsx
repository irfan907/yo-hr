import { Head, Link, router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useState } from 'react';
import RotaController from '@/actions/App/Modules/Rota/RotaController';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatMinutes, formatMonth, formatShortDay } from '@/lib/format';
import DayTimeline from '@/pages/rota/day-timeline';
import DaysTable from '@/pages/rota/days-table';
import ShiftDialog from '@/pages/rota/shift-dialog';
import type { ShiftDraft } from '@/pages/rota/shift-dialog';
import { index } from '@/routes/rota';

export type Location = {
    id: number;
    name: string;
    is_active: boolean;
    is_published: boolean;
    draft_count: number;
};

export type Person = {
    id: number;
    name: string;
    is_active: boolean;
    location_ids: number[];
    contracted_minutes: number | null;
    planned_minutes: number;
    off_days: string[];
};

export type Shift = {
    id: number;
    staff_id: number;
    location_id: number;
    day: string;
    start: string;
    end: string;
    is_overnight: boolean;
    is_draft: boolean;
    has_clocked_in: boolean;
    planned_break_minutes: number;
    note: string | null;
};

type CopyResult = { copied: number; skipped: string[] };

type View = 'week' | 'day' | 'person';

type Props = {
    view: View;
    period: {
        date: string;
        week_starts_on: string;
        previous: string;
        next: string;
    };
    /** The hours are filled in only when one person is shown. */
    weeks: {
        starts_on: string;
        days: string[];
        planned_minutes: number | null;
        contracted_minutes: number | null;
    }[];
    today: string;
    locationId: number | null;
    /** The person shown in the person view. */
    staffId: number | null;
    locations: Location[];
    staff: Person[];
    shifts: Shift[];
};

const views: { value: View; label: string }[] = [
    { value: 'week', label: 'Week' },
    { value: 'day', label: 'Day' },
    { value: 'person', label: 'Person' },
];

const periodNames = { week: 'week', day: 'day', person: 'month' };

function describeHours(planned: number, contracted: number | null): string {
    return contracted === null
        ? formatMinutes(planned)
        : `${formatMinutes(planned)} of ${formatMinutes(contracted)}`;
}

function publishStatus({ is_published, draft_count }: Location): string {
    if (!is_published) {
        return 'Not published';
    }

    return draft_count === 0
        ? 'Published'
        : `Published, ${draft_count} ${draft_count === 1 ? 'draft' : 'drafts'} not visible to staff`;
}

export default function Rota({
    view,
    period,
    weeks,
    today,
    locationId,
    staffId,
    locations,
    staff,
    shifts,
}: Props) {
    const [draft, setDraft] = useState<ShiftDraft | null>(null);
    const [copyResult, setCopyResult] = useState<CopyResult | null>(null);
    const [isCopying, setIsCopying] = useState(false);
    const [publishingId, setPublishingId] = useState<number | null>(null);

    const days = weeks[0].days;
    const person = staff.find(({ id }) => id === staffId);
    const isNow =
        view === 'week'
            ? days.includes(today)
            : view === 'day'
              ? period.date === today
              : period.date.slice(0, 7) === today.slice(0, 7);
    // With one location chosen, naming it on every shift adds nothing.
    const locationNames = new Map(
        locationId && view !== 'person'
            ? []
            : locations.map(({ id, name }) => [id, name]),
    );

    const urlFor = (
        changes: Partial<{
            view: View;
            date: string;
            location: number | null;
            staff: number;
        }>,
    ) => {
        const next = {
            view,
            date: period.date,
            location: locationId,
            staff: staffId,
            ...changes,
        };

        return index({
            query: {
                view: next.view === 'week' ? undefined : next.view,
                date: next.date,
                location: next.location ?? undefined,
                staff: next.staff ?? undefined,
            },
        }).url;
    };
    const go = (changes: Parameters<typeof urlFor>[0]) =>
        router.get(urlFor(changes), {}, { preserveScroll: true });

    const newShift = (day: string, person?: Person): ShiftDraft => {
        const choices = person?.location_ids ?? [];

        return {
            day,
            staff_id: person?.id,
            location_id:
                locationId && choices.includes(locationId)
                    ? locationId
                    : choices.length === 1
                      ? choices[0]
                      : undefined,
        };
    };

    const copyLastWeek = () => {
        router.post(
            RotaController.copyLastWeek().url,
            { week: period.week_starts_on, location_id: locationId },
            {
                preserveScroll: true,
                onStart: () => setIsCopying(true),
                onFinish: () => setIsCopying(false),
                onFlash: (flash) =>
                    flash.copyResult &&
                    setCopyResult(flash.copyResult as CopyResult),
            },
        );
    };

    const publish = (location: Location) => {
        router.post(
            RotaController.publish().url,
            { week: period.week_starts_on, location_id: location.id },
            {
                preserveScroll: true,
                onStart: () => setPublishingId(location.id),
                onFinish: () => setPublishingId(null),
            },
        );
    };

    const removeOff = (person: Person, day: string) => {
        router.put(
            RotaController.updateOff().url,
            { staff_id: person.id, day, is_off: false },
            { preserveScroll: true },
        );
    };

    const defaultDay =
        view === 'day' || !isNow
            ? view === 'week'
                ? period.week_starts_on
                : period.date
            : today;
    const actions = (
        <div className="flex flex-wrap gap-2">
            {view === 'week' && (
                <Button
                    variant="outline"
                    onClick={copyLastWeek}
                    disabled={isCopying}
                >
                    Copy last week
                </Button>
            )}
            <Button onClick={() => setDraft(newShift(defaultDay, person))}>
                Add shift
            </Button>
        </div>
    );

    const personLink = (each: Person, hours: string) => (
        <>
            <Link
                href={urlFor({ view: 'person', staff: each.id })}
                className="underline-offset-4 hover:underline"
            >
                {each.name}
            </Link>
            <span className="block text-xs font-normal text-muted-foreground">
                {hours}
                {!each.is_active && ', inactive'}
            </span>
        </>
    );
    const tableProps = { shifts, today, locationNames, onOpen: setDraft };

    return (
        <>
            <Head title="Rota" />

            <div className="px-4 py-6">
                <div className="flex flex-wrap items-start justify-between gap-x-4 max-sm:mb-4">
                    <Heading
                        title="Rota"
                        description="Plan who works, where and when"
                    />
                    {shifts.length > 0 && actions}
                </div>

                <div className="mb-4 flex flex-wrap items-center gap-2">
                    <nav
                        aria-label="View"
                        className="flex rounded-lg border bg-card p-0.5"
                    >
                        {views.map(({ value, label }) => (
                            <Button
                                key={value}
                                variant={value === view ? 'secondary' : 'ghost'}
                                size="sm"
                                asChild
                            >
                                <Link
                                    href={urlFor({ view: value })}
                                    aria-current={
                                        value === view ? 'page' : undefined
                                    }
                                >
                                    {label}
                                </Link>
                            </Button>
                        ))}
                    </nav>
                    <Button variant="outline" size="icon" asChild>
                        <Link
                            href={urlFor({ date: period.previous })}
                            aria-label={`Previous ${periodNames[view]}`}
                        >
                            <ChevronLeft />
                        </Link>
                    </Button>
                    <Button variant="outline" size="icon" asChild>
                        <Link
                            href={urlFor({ date: period.next })}
                            aria-label={`Next ${periodNames[view]}`}
                        >
                            <ChevronRight />
                        </Link>
                    </Button>
                    <p className="px-1 font-medium">
                        {view === 'week' &&
                            `${formatShortDay(days[0])} – ${formatShortDay(days[6])}`}
                        {view === 'day' && formatShortDay(period.date)}
                        {view === 'person' && formatMonth(period.date)}
                    </p>
                    {!isNow && (
                        <Button variant="ghost" size="sm" asChild>
                            <Link href={urlFor({ date: today })}>
                                {view === 'day'
                                    ? 'Today'
                                    : `This ${periodNames[view]}`}
                            </Link>
                        </Button>
                    )}
                    <div className="flex flex-wrap gap-2 sm:ml-auto">
                        {view === 'day' && (
                            <Input
                                type="date"
                                aria-label="Go to a day"
                                className="w-40"
                                value={period.date}
                                onChange={(event) =>
                                    event.target.value &&
                                    go({ date: event.target.value })
                                }
                            />
                        )}
                        {view === 'person' ? (
                            <Select
                                value={String(staffId ?? '')}
                                onValueChange={(value) =>
                                    go({ staff: Number(value) })
                                }
                            >
                                <SelectTrigger aria-label="Person">
                                    <SelectValue placeholder="Choose a person" />
                                </SelectTrigger>
                                <SelectContent>
                                    {staff.map(({ id, name }) => (
                                        <SelectItem key={id} value={String(id)}>
                                            {name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        ) : (
                            <Select
                                value={String(locationId ?? 'all')}
                                onValueChange={(value) =>
                                    go({
                                        location:
                                            value === 'all'
                                                ? null
                                                : Number(value),
                                    })
                                }
                            >
                                <SelectTrigger aria-label="Location">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">
                                        All locations
                                    </SelectItem>
                                    {locations.map(({ id, name }) => (
                                        <SelectItem key={id} value={String(id)}>
                                            {name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        )}
                    </div>
                </div>

                {view === 'week' && (
                    <ul
                        aria-label="Publishing"
                        className="mb-4 grid gap-4 text-sm sm:grid-cols-2 xl:grid-cols-4"
                    >
                        {locations
                            .filter(
                                ({ id, is_active }) =>
                                    is_active &&
                                    (!locationId || id === locationId),
                            )
                            .map((location) => (
                                <li
                                    key={location.id}
                                    className="flex min-h-16 items-center justify-between gap-4 rounded-xl border bg-card px-4 py-3"
                                >
                                    <span className="min-w-0">
                                        <span className="block font-medium">
                                            {location.name}
                                        </span>
                                        <span className="block text-muted-foreground">
                                            {publishStatus(location)}
                                        </span>
                                    </span>
                                    {(!location.is_published ||
                                        location.draft_count > 0) && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            disabled={publishingId !== null}
                                            aria-label={`Publish ${location.name}`}
                                            onClick={() => publish(location)}
                                        >
                                            Publish
                                        </Button>
                                    )}
                                </li>
                            ))}
                    </ul>
                )}

                {shifts.length === 0 && (
                    <div className="mb-4 flex flex-col items-center gap-4 rounded-xl border border-dashed p-8 text-center">
                        <p className="font-medium">
                            No shifts this {periodNames[view]}
                        </p>
                        {actions}
                    </div>
                )}

                {view === 'week' && staff.length > 0 && (
                    <DaysTable
                        {...tableProps}
                        corner="Staff"
                        columns={days.map((day) => ({
                            key: day,
                            isToday: day === today,
                            heading: (
                                <Link
                                    href={urlFor({ view: 'day', date: day })}
                                    className="underline-offset-4 hover:underline"
                                >
                                    {formatShortDay(day)}
                                </Link>
                            ),
                        }))}
                        rows={staff.map((each) => ({
                            key: each.id,
                            person: each,
                            days: days.map((day) => ({ day })),
                            heading: personLink(
                                each,
                                describeHours(
                                    each.planned_minutes,
                                    each.contracted_minutes,
                                ),
                            ),
                        }))}
                        onAdd={(each, day) => setDraft(newShift(day, each))}
                        onRemoveOff={removeOff}
                    />
                )}

                {view === 'day' && staff.length > 0 && (
                    <DayTimeline
                        day={period.date}
                        staff={staff}
                        shifts={shifts}
                        locationNames={locationNames}
                        heading={(each) =>
                            personLink(
                                each,
                                shifts.some(
                                    ({ staff_id }) => staff_id === each.id,
                                )
                                    ? formatMinutes(each.planned_minutes)
                                    : 'No shift',
                            )
                        }
                        onOpen={setDraft}
                        onAdd={(each) => setDraft(newShift(period.date, each))}
                        onRemoveOff={(each) => removeOff(each, period.date)}
                    />
                )}

                {view === 'person' && person && (
                    <DaysTable
                        {...tableProps}
                        corner="Week"
                        columns={days.map((day) => ({
                            key: day,
                            isToday: false,
                            heading: formatShortDay(day).split(' ')[0],
                        }))}
                        rows={weeks.map((week) => ({
                            key: week.starts_on,
                            person,
                            days: week.days.map((day) => ({
                                day,
                                label: formatShortDay(day)
                                    .split(' ')
                                    .slice(1)
                                    .join(' '),
                                isFaded:
                                    day.slice(0, 7) !== period.date.slice(0, 7),
                            })),
                            heading: (
                                <>
                                    <Link
                                        href={urlFor({
                                            view: 'week',
                                            date: week.starts_on,
                                        })}
                                        className="underline-offset-4 hover:underline"
                                    >
                                        {formatShortDay(week.starts_on)}
                                    </Link>
                                    <span className="block text-xs font-normal text-muted-foreground">
                                        {describeHours(
                                            week.planned_minutes ?? 0,
                                            week.contracted_minutes,
                                        )}
                                    </span>
                                </>
                            ),
                        }))}
                        onAdd={(each, day) => setDraft(newShift(day, each))}
                        onRemoveOff={removeOff}
                    />
                )}
            </div>

            {draft && (
                <ShiftDialog
                    key={draft.id ?? `${draft.staff_id}-${draft.day}`}
                    draft={draft}
                    staff={staff}
                    locations={locations}
                    onClose={() => setDraft(null)}
                />
            )}

            <Dialog
                open={copyResult !== null}
                onOpenChange={(open) => !open && setCopyResult(null)}
            >
                <DialogContent className="max-h-[90svh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>
                            {copyResult?.copied === 1
                                ? '1 shift copied'
                                : `${copyResult?.copied ?? 0} shifts copied`}
                        </DialogTitle>
                        <DialogDescription>
                            {copyResult?.skipped.length
                                ? 'These shifts were skipped:'
                                : copyResult?.copied
                                  ? 'Nothing was skipped.'
                                  : 'There were no shifts last week.'}
                        </DialogDescription>
                    </DialogHeader>
                    {copyResult && copyResult.skipped.length > 0 && (
                        <ul className="list-disc space-y-2 pl-5 text-sm">
                            {copyResult.skipped.map((line) => (
                                <li key={line}>{line}</li>
                            ))}
                        </ul>
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}

Rota.layout = {
    breadcrumbs: [{ title: 'Rota', href: index() }],
};
