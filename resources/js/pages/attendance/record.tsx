import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import RecordsController from '@/actions/App/Modules/Attendance/RecordsController';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import SectionCard from '@/components/section-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useCurrentLocation } from '@/hooks/use-current-location';
import {
    formatMinutes,
    formatShortDay,
    formatTime,
    formatTimes,
} from '@/lib/format';
import type { AttendanceRow } from '@/pages/attendance/index';
import RequestDialog from '@/pages/attendance/request-dialog';
import type { OpenRequest } from '@/pages/attendance/request-dialog';
import TimeFields from '@/pages/attendance/time-fields';
import type { TimesInput } from '@/pages/attendance/time-fields';
import { index } from '@/routes/attendance';
import { show as showPhoto } from '@/routes/attendance-photos';
import type { CurrentLocation } from '@/types';

type RecordDetails = AttendanceRow & {
    id: number;
    /** Empty on older records. */
    clocked_in_with: string | null;
    clocked_out_with: string | null;
    clocked_in_input: string;
    clocked_out_input: string | null;
    break_inputs: { start: string; end: string }[];
};

type HistoryEntry = {
    action: string;
    by: string | null;
    at: string;
    reason: string | null;
    changes: { label: string; old: string | null; new: string | null }[];
};

type OtherLocation = { id: number; name: string };

type Props = {
    record: RecordDetails;
    requests: OpenRequest[];
    history: HistoryEntry[];
    /** Why it can't be approved yet. */
    approvalProblem: string | null;
    /** Why nothing here can change, once its payroll is finalised. */
    finalisedProblem: string | null;
    /** From a kiosk, until payroll is finalised. */
    photos: { id: number; label: string; time: string }[];
    /** Where else this person works. */
    otherLocations: OtherLocation[];
};

function Correction({
    record,
    onClose,
    onChanged,
}: {
    record: RecordDetails;
    onClose: () => void;
    /** Someone else changed the record while this was open. */
    onChanged: (message: string) => void;
}) {
    const location = useCurrentLocation();
    const form = useForm<TimesInput & { version: string | null }>({
        version: record.version,
        clocked_in: record.clocked_in_input,
        clocked_out: record.clocked_out_input ?? '',
        breaks: record.break_inputs,
        reason: '',
    });

    return (
        <form
            className="space-y-6 rounded-xl border bg-card p-5"
            onSubmit={(event) => {
                event.preventDefault();
                form.submit(
                    RecordsController.update({
                        location: location.id,
                        record: record.id,
                    }),
                    {
                        preserveScroll: true,
                        onSuccess: onClose,
                        onError: ({ version }) => version && onChanged(version),
                    },
                );
            }}
        >
            <h2 className="font-medium">Correct this record</h2>
            <TimeFields
                data={form.data}
                errors={form.errors}
                needsClockOut={record.clocked_out !== null}
                onChange={(changes) =>
                    form.setData({ ...form.data, ...changes })
                }
            />
            <div className="flex gap-2">
                <Button disabled={form.processing}>Save correction</Button>
                <Button type="button" variant="outline" onClick={onClose}>
                    Cancel
                </Button>
            </div>
        </form>
    );
}

function Reopening({
    record,
    onClose,
}: {
    record: RecordDetails;
    onClose: () => void;
}) {
    const location = useCurrentLocation();
    const form = useForm({ reason: '' });

    return (
        <form
            className="space-y-4 rounded-xl border bg-card p-5"
            onSubmit={(event) => {
                event.preventDefault();
                form.submit(
                    RecordsController.reopen({
                        location: location.id,
                        record: record.id,
                    }),
                    {
                        preserveScroll: true,
                        onSuccess: onClose,
                    },
                );
            }}
        >
            <div className="grid gap-2">
                <Label htmlFor="reopen_reason">Reason for reopening</Label>
                <Input
                    id="reopen_reason"
                    maxLength={500}
                    value={form.data.reason}
                    onChange={(event) =>
                        form.setData('reason', event.target.value)
                    }
                    required
                    autoFocus
                />
                <InputError message={form.errors.reason} />
            </div>
            <div className="flex gap-2">
                <Button disabled={form.processing}>Reopen record</Button>
                <Button type="button" variant="outline" onClick={onClose}>
                    Cancel
                </Button>
            </div>
        </form>
    );
}

/** For a record that was made at the wrong location. */
function Moving({
    record,
    otherLocations,
    onClose,
}: {
    record: RecordDetails;
    otherLocations: OtherLocation[];
    onClose: () => void;
}) {
    const location = useCurrentLocation();
    const form = useForm({
        location_id:
            otherLocations.length === 1 ? String(otherLocations[0].id) : '',
        reason: '',
    });
    const { data, processing } = form;
    // "request" is about the whole record, not one of the fields.
    const errors: Partial<Record<string, string>> = form.errors;

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Move to another location</DialogTitle>
                    <DialogDescription>
                        {record.planned
                            ? `The planned shift stays at ${location.name}, so this record will show as having no shift.`
                            : `This record will no longer show at ${location.name}.`}
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="space-y-6"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.submit(
                            RecordsController.move({
                                location: location.id,
                                record: record.id,
                            }),
                            { onSuccess: onClose },
                        );
                    }}
                >
                    <div className="grid gap-2">
                        <Label htmlFor="move_location">New location</Label>
                        <Select
                            value={data.location_id}
                            onValueChange={(id) =>
                                form.setData('location_id', id)
                            }
                        >
                            <SelectTrigger
                                id="move_location"
                                className="w-full"
                            >
                                <SelectValue placeholder="Choose" />
                            </SelectTrigger>
                            <SelectContent>
                                {otherLocations.map(({ id, name }) => (
                                    <SelectItem key={id} value={String(id)}>
                                        {name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <InputError message={errors.location_id} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="move_reason">Reason</Label>
                        <Input
                            id="move_reason"
                            maxLength={500}
                            value={data.reason}
                            onChange={(event) =>
                                form.setData('reason', event.target.value)
                            }
                            required
                        />
                        <InputError message={errors.reason} />
                    </div>
                    <InputError message={errors.request} />
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <Button disabled={processing}>Move record</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export default function Record({
    record,
    requests,
    history,
    approvalProblem,
    finalisedProblem,
    photos,
    otherLocations,
}: Props) {
    const location = useCurrentLocation();
    const isOwn = record.staff_id === usePage().props.auth.own_staff_id;
    const [isMoving, setIsMoving] = useState(false);
    const [editing, setEditing] = useState<'times' | 'reopen' | null>(null);
    const [answering, setAnswering] = useState<OpenRequest | null>(null);
    const [error, setError] = useState<string>();
    const [isSending, setIsSending] = useState(false);
    const status = record.status?.value;
    const canChange = !isOwn && finalisedProblem === null;
    const isOpen = canChange && status !== 'approved' && status !== 'rejected';

    const answerEarlyStart = (counts: boolean) => {
        setIsSending(true);
        router.put(
            RecordsController.answerEarlyStarts(location.id).url,
            { ids: [record.id], counts },
            { preserveScroll: true, onFinish: () => setIsSending(false) },
        );
    };

    const approve = () => {
        setIsSending(true);
        router.put(
            RecordsController.approve({
                location: location.id,
                record: record.id,
            }).url,
            { version: record.version },
            {
                preserveScroll: true,
                onStart: () => setError(undefined),
                onError: (errors) => setError(errors.version ?? errors.approve),
                onFinish: () => setIsSending(false),
            },
        );
    };

    const facts: [string, React.ReactNode][] = [
        [
            'Planned',
            record.planned
                ? `${formatTimes(record.planned.start, record.planned.end, record.planned.is_overnight)}, ${record.planned.break_minutes ? `${formatMinutes(record.planned.break_minutes)} break` : 'no break'}`
                : 'No shift',
        ],
        [
            'Actual',
            formatTimes(
                record.clocked_in ?? '',
                record.clocked_out,
                record.ends_next_day,
            ),
        ],
        [
            'Recorded with',
            [
                record.clocked_in_with && `In: ${record.clocked_in_with}`,
                record.clocked_out_with && `Out: ${record.clocked_out_with}`,
            ]
                .filter(Boolean)
                .join(', ') || 'Not known',
        ],
        [
            'Breaks',
            record.breaks.length
                ? `${formatMinutes(record.break_minutes)}: ${record.breaks.map((pause) => formatTimes(pause.start, pause.end)).join(', ')}`
                : 'None',
        ],
        [
            'Counted hours',
            record.counted_minutes === null
                ? 'None yet'
                : formatMinutes(record.counted_minutes),
        ],
        ['Status', record.status?.label],
    ];

    return (
        <>
            <Head title={`${record.staff}, ${formatShortDay(record.day)}`} />

            <div className="px-4 py-6">
                <div>
                    <Heading
                        title={record.staff}
                        description={`${formatShortDay(record.day)}, ${record.location}`}
                    />
                    <div className="-mt-4 mb-6 flex flex-wrap gap-1 empty:hidden">
                        {record.flags.map((flag) => (
                            <Badge key={flag.value} variant="outline">
                                {flag.label}
                            </Badge>
                        ))}
                    </div>
                </div>

                <div className="grid items-start gap-4 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                    <div className="grid gap-4">
                        {requests.map((request) => (
                            <div
                                key={request.id}
                                className="flex flex-wrap items-center justify-between gap-2 rounded-xl border bg-card p-5 text-sm"
                            >
                                <div>
                                    <p className="font-medium">
                                        {request.type}
                                    </p>
                                    {request.message && (
                                        <p className="text-muted-foreground">
                                            {request.message}
                                        </p>
                                    )}
                                </div>
                                {!isOwn && (
                                    <Button
                                        variant="outline"
                                        onClick={() => setAnswering(request)}
                                    >
                                        Answer
                                    </Button>
                                )}
                            </div>
                        ))}

                        {record.early_minutes > 0 && isOpen && (
                            <div className="space-y-3 rounded-xl border bg-card p-5 text-sm">
                                <p>
                                    <span className="font-medium">
                                        Started{' '}
                                        {formatMinutes(record.early_minutes)}{' '}
                                        early.
                                    </span>{' '}
                                    {record.counts_early_start === null
                                        ? 'Should that time count?'
                                        : record.counts_early_start
                                          ? 'That time counts.'
                                          : 'That time doesn’t count.'}
                                </p>
                                <div className="flex gap-2">
                                    {record.counts_early_start !== true && (
                                        <Button
                                            variant="outline"
                                            disabled={isSending}
                                            onClick={() =>
                                                answerEarlyStart(true)
                                            }
                                        >
                                            Count
                                        </Button>
                                    )}
                                    {record.counts_early_start !== false && (
                                        <Button
                                            variant="outline"
                                            disabled={isSending}
                                            onClick={() =>
                                                answerEarlyStart(false)
                                            }
                                        >
                                            Don’t count
                                        </Button>
                                    )}
                                </div>
                            </div>
                        )}

                        {editing === 'times' && isOpen && (
                            <Correction
                                record={record}
                                onClose={() => {
                                    setEditing(null);
                                    setError(undefined);
                                }}
                                onChanged={(message) => {
                                    setEditing(null);
                                    setError(message);
                                }}
                            />
                        )}
                        {editing === 'reopen' && (
                            <Reopening
                                record={record}
                                onClose={() => setEditing(null)}
                            />
                        )}
                        <SectionCard title="Hours">
                            {' '}
                            <dl className="grid grid-cols-[8rem_1fr] gap-y-2 text-sm">
                                {facts.map(([label, value]) => (
                                    <div key={label} className="contents">
                                        <dt className="text-muted-foreground">
                                            {label}
                                        </dt>
                                        <dd>{value}</dd>
                                    </div>
                                ))}
                            </dl>
                            {editing === null && (
                                <div className="space-y-2">
                                    <div className="flex flex-wrap gap-2">
                                        {isOpen && (
                                            <>
                                                <Button
                                                    onClick={approve}
                                                    disabled={
                                                        isSending ||
                                                        approvalProblem !== null
                                                    }
                                                >
                                                    Approve
                                                </Button>
                                                <Button
                                                    variant="outline"
                                                    onClick={() =>
                                                        setEditing('times')
                                                    }
                                                >
                                                    Correct times
                                                </Button>
                                                {otherLocations.length > 0 && (
                                                    <Button
                                                        variant="outline"
                                                        onClick={() =>
                                                            setIsMoving(true)
                                                        }
                                                    >
                                                        Move to another location
                                                    </Button>
                                                )}
                                            </>
                                        )}
                                        {status === 'approved' && canChange && (
                                            <Button
                                                variant="outline"
                                                onClick={() =>
                                                    setEditing('reopen')
                                                }
                                            >
                                                Reopen
                                            </Button>
                                        )}
                                        <Button variant="ghost" asChild>
                                            <Link
                                                href={index(location.id, {
                                                    query: { date: record.day },
                                                })}
                                            >
                                                See the week
                                            </Link>
                                        </Button>
                                    </div>
                                    {isOwn && (
                                        <p className="text-sm text-muted-foreground">
                                            This is your own record, so the
                                            owner approves it and makes any
                                            changes.
                                        </p>
                                    )}
                                    {finalisedProblem && (
                                        <p className="text-sm text-muted-foreground">
                                            {finalisedProblem}
                                        </p>
                                    )}
                                    {isOpen && approvalProblem && (
                                        <p className="text-sm text-muted-foreground">
                                            {approvalProblem}
                                        </p>
                                    )}
                                    <InputError message={error} />
                                </div>
                            )}
                        </SectionCard>
                    </div>
                    <div className="grid gap-4">
                        {' '}
                        {photos.length > 0 && (
                            <SectionCard
                                title="Kiosk photos"
                                description="Deleted when payroll is finalised for this day, or after 90 days"
                            >
                                <ul className="flex flex-wrap gap-4">
                                    {photos.map((photo) => (
                                        <li key={photo.id} className="text-sm">
                                            <img
                                                src={
                                                    showPhoto({
                                                        location: location.id,
                                                        photo: photo.id,
                                                    }).url
                                                }
                                                alt={`${record.staff}, ${photo.label}`}
                                                className="mb-1 h-36 rounded-lg border"
                                            />
                                            {photo.label},{' '}
                                            {formatTime(photo.time)}
                                        </li>
                                    ))}
                                </ul>
                            </SectionCard>
                        )}
                        {history.length > 0 && (
                            <SectionCard title="History" isFlush>
                                <ol className="text-sm">
                                    {history.map((entry, position) => (
                                        <li
                                            key={position}
                                            className="border-b px-5 py-3 last:border-b-0"
                                        >
                                            <p>
                                                <span className="font-medium">
                                                    {entry.action}
                                                </span>
                                                {entry.by && ` by ${entry.by}`}
                                                <span className="text-muted-foreground">
                                                    , {entry.at}
                                                </span>
                                            </p>
                                            {entry.changes.map((change) => (
                                                <p key={change.label}>
                                                    {change.label}:{' '}
                                                    {change.old ?? 'none'} →{' '}
                                                    {change.new ?? 'none'}
                                                </p>
                                            ))}
                                            {entry.reason && (
                                                <p className="text-muted-foreground">
                                                    {entry.reason}
                                                </p>
                                            )}
                                        </li>
                                    ))}
                                </ol>
                            </SectionCard>
                        )}
                    </div>
                </div>
            </div>

            {isMoving && (
                <Moving
                    record={record}
                    otherLocations={otherLocations}
                    onClose={() => setIsMoving(false)}
                />
            )}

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

Record.layout = ({ location }: { location: CurrentLocation }) => ({
    breadcrumbs: [
        { title: 'Attendance', href: index(location.id) },
        { title: 'Record', href: index(location.id) },
    ],
});
