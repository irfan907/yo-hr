import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import RecordsController from '@/actions/App/Modules/Attendance/RecordsController';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import SectionCard from '@/components/section-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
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

type Props = {
    record: RecordDetails;
    requests: OpenRequest[];
    history: HistoryEntry[];
    /** Why it can't be approved yet. */
    approvalProblem: string | null;
    /** From a kiosk, until payroll is finalised. */
    photos: { id: number; label: string; time: string }[];
};

function Correction({
    record,
    onClose,
}: {
    record: RecordDetails;
    onClose: () => void;
}) {
    const form = useForm<TimesInput>({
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
                form.submit(RecordsController.update(record.id), {
                    preserveScroll: true,
                    onSuccess: onClose,
                });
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
    const form = useForm({ reason: '' });

    return (
        <form
            className="space-y-4 rounded-xl border bg-card p-5"
            onSubmit={(event) => {
                event.preventDefault();
                form.submit(RecordsController.reopen(record.id), {
                    preserveScroll: true,
                    onSuccess: onClose,
                });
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

export default function Record({
    record,
    requests,
    history,
    approvalProblem,
    photos,
}: Props) {
    const [editing, setEditing] = useState<'times' | 'reopen' | null>(null);
    const [answering, setAnswering] = useState<OpenRequest | null>(null);
    const [error, setError] = useState<string>();
    const status = record.status?.value;
    const isLocked = status === 'approved' || status === 'rejected';

    const answerEarlyStart = (counts: boolean) =>
        router.put(
            RecordsController.answerEarlyStarts().url,
            { ids: [record.id], counts },
            { preserveScroll: true },
        );

    const approve = () =>
        router.put(
            RecordsController.approve(record.id).url,
            {},
            {
                preserveScroll: true,
                onStart: () => setError(undefined),
                onError: (errors) => setError(errors.approve),
            },
        );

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
                                <Button
                                    variant="outline"
                                    onClick={() => setAnswering(request)}
                                >
                                    Answer
                                </Button>
                            </div>
                        ))}

                        {record.early_minutes > 0 && !isLocked && (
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

                        {editing === 'times' && !isLocked && (
                            <Correction
                                record={record}
                                onClose={() => setEditing(null)}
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
                                        {!isLocked && (
                                            <>
                                                <Button
                                                    onClick={approve}
                                                    disabled={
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
                                            </>
                                        )}
                                        {status === 'approved' && (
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
                                                href={index({
                                                    query: { date: record.day },
                                                })}
                                            >
                                                See the week
                                            </Link>
                                        </Button>
                                    </div>
                                    {!isLocked && approvalProblem && (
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
                                description="Deleted when you finalise payroll for this day, or after 90 days"
                            >
                                <ul className="flex flex-wrap gap-4">
                                    {photos.map((photo) => (
                                        <li key={photo.id} className="text-sm">
                                            <img
                                                src={showPhoto(photo.id).url}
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

Record.layout = {
    breadcrumbs: [
        { title: 'Attendance', href: index() },
        { title: 'Record', href: index() },
    ],
};
