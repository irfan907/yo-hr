import { Head, Link, router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, Plus } from 'lucide-react';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatMinutes, formatShortDay, formatTime } from '@/lib/format';
import { cn } from '@/lib/utils';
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

type Props = {
    week: { starts_on: string; days: string[]; previous: string; next: string };
    today: string;
    locationId: number | null;
    locations: Location[];
    staff: Person[];
    shifts: Shift[];
};

function ShiftButton({
    shift,
    location,
    onClick,
}: {
    shift: Shift;
    location?: string;
    onClick: () => void;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            className={cn(
                'w-full rounded-md border bg-card px-2 py-1.5 text-left text-xs hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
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

function publishStatus({ is_published, draft_count }: Location): string {
    if (!is_published) {
        return 'Not published';
    }

    return draft_count === 0
        ? 'Published'
        : `Published, ${draft_count} ${draft_count === 1 ? 'draft' : 'drafts'} not visible to staff`;
}

export default function Rota({
    week,
    today,
    locationId,
    locations,
    staff,
    shifts,
}: Props) {
    const [draft, setDraft] = useState<ShiftDraft | null>(null);
    const [copyResult, setCopyResult] = useState<CopyResult | null>(null);
    const [isCopying, setIsCopying] = useState(false);
    const [publishingId, setPublishingId] = useState<number | null>(null);

    const locationNames = new Map(locations.map(({ id, name }) => [id, name]));
    const urlFor = (weekStart: string, location: number | null = locationId) =>
        index({
            query: { week: weekStart, location: location ?? undefined },
        }).url;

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
            { week: week.starts_on, location_id: locationId },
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
            { week: week.starts_on, location_id: location.id },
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

    const defaultDay = week.days.includes(today) ? today : week.starts_on;
    const actions = (
        <div className="flex flex-wrap gap-2">
            <Button
                variant="outline"
                onClick={copyLastWeek}
                disabled={isCopying}
            >
                Copy last week
            </Button>
            <Button onClick={() => setDraft(newShift(defaultDay))}>
                Add shift
            </Button>
        </div>
    );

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
                    <Button variant="outline" size="icon" asChild>
                        <Link
                            href={urlFor(week.previous)}
                            aria-label="Previous week"
                        >
                            <ChevronLeft />
                        </Link>
                    </Button>
                    <Button variant="outline" size="icon" asChild>
                        <Link href={urlFor(week.next)} aria-label="Next week">
                            <ChevronRight />
                        </Link>
                    </Button>
                    <p className="px-1 font-medium">
                        {formatShortDay(week.days[0])} –{' '}
                        {formatShortDay(week.days[6])}
                    </p>
                    {!week.days.includes(today) && (
                        <Button variant="ghost" size="sm" asChild>
                            <Link href={urlFor(today)}>This week</Link>
                        </Button>
                    )}
                    <Select
                        value={String(locationId ?? 'all')}
                        onValueChange={(value) =>
                            router.get(
                                urlFor(
                                    week.starts_on,
                                    value === 'all' ? null : Number(value),
                                ),
                                {},
                                { preserveScroll: true },
                            )
                        }
                    >
                        <SelectTrigger
                            aria-label="Location"
                            className="sm:ml-auto"
                        >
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

                <ul
                    aria-label="Publishing"
                    className="mb-4 grid gap-4 text-sm sm:grid-cols-2 xl:grid-cols-4"
                >
                    {locations
                        .filter(
                            ({ id, is_active }) =>
                                is_active && (!locationId || id === locationId),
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

                {shifts.length === 0 && (
                    <div className="mb-4 flex flex-col items-center gap-4 rounded-xl border border-dashed p-8 text-center">
                        <p className="font-medium">No shifts this week</p>
                        {actions}
                    </div>
                )}

                {staff.length > 0 && (
                    <div className="overflow-x-auto rounded-xl border bg-card">
                        <table className="w-full min-w-[60rem] table-fixed border-collapse text-sm">
                            <thead>
                                <tr className="border-b">
                                    <th
                                        scope="col"
                                        className="sticky left-0 z-10 w-40 bg-card p-3 text-left font-medium"
                                    >
                                        Staff
                                    </th>
                                    {week.days.map((day) => (
                                        <th
                                            key={day}
                                            scope="col"
                                            className={cn(
                                                'border-l p-3 text-left font-medium',
                                                day === today && 'bg-muted',
                                            )}
                                            aria-current={
                                                day === today
                                                    ? 'date'
                                                    : undefined
                                            }
                                        >
                                            {formatShortDay(day)}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {staff.map((person) => (
                                    <tr
                                        key={person.id}
                                        className="border-b last:border-b-0"
                                    >
                                        <th
                                            scope="row"
                                            className="sticky left-0 z-10 bg-card p-3 text-left align-top font-medium"
                                        >
                                            {person.name}
                                            <span className="block text-xs font-normal text-muted-foreground">
                                                {formatMinutes(
                                                    person.planned_minutes,
                                                )}
                                                {person.contracted_minutes !==
                                                    null &&
                                                    ` of ${formatMinutes(person.contracted_minutes)}`}
                                                {!person.is_active &&
                                                    ', inactive'}
                                            </span>
                                        </th>
                                        {week.days.map((day) => (
                                            <td
                                                key={day}
                                                className="group border-l p-1.5 align-top"
                                            >
                                                <div className="flex min-h-14 flex-col gap-1.5">
                                                    {shifts
                                                        .filter(
                                                            (shift) =>
                                                                shift.staff_id ===
                                                                    person.id &&
                                                                shift.day ===
                                                                    day,
                                                        )
                                                        .map((shift) => (
                                                            <ShiftButton
                                                                key={shift.id}
                                                                shift={shift}
                                                                location={
                                                                    locationId
                                                                        ? undefined
                                                                        : locationNames.get(
                                                                              shift.location_id,
                                                                          )
                                                                }
                                                                onClick={() =>
                                                                    setDraft(
                                                                        shift,
                                                                    )
                                                                }
                                                            />
                                                        ))}
                                                    {person.off_days.includes(
                                                        day,
                                                    ) ? (
                                                        <button
                                                            type="button"
                                                            className="flex-1 rounded-md bg-muted px-2 py-1.5 text-xs text-muted-foreground hover:text-foreground"
                                                            title="Remove Off"
                                                            aria-label={`${person.name} is Off on ${formatShortDay(day)}. Remove Off.`}
                                                            onClick={() =>
                                                                removeOff(
                                                                    person,
                                                                    day,
                                                                )
                                                            }
                                                        >
                                                            Off
                                                        </button>
                                                    ) : (
                                                        person.is_active && (
                                                            <button
                                                                type="button"
                                                                className="flex min-h-6 flex-1 items-center justify-center rounded-md text-muted-foreground/40 hover:bg-muted hover:text-foreground focus-visible:bg-muted focus-visible:text-foreground"
                                                                aria-label={`Add shift for ${person.name} on ${formatShortDay(day)}`}
                                                                onClick={() =>
                                                                    setDraft(
                                                                        newShift(
                                                                            day,
                                                                            person,
                                                                        ),
                                                                    )
                                                                }
                                                            >
                                                                <Plus className="size-4" />
                                                            </button>
                                                        )
                                                    )}
                                                </div>
                                            </td>
                                        ))}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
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
