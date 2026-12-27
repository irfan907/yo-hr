import { useForm } from '@inertiajs/react';
import RequestsController from '@/actions/App/Modules/Attendance/RequestsController';
import InputError from '@/components/input-error';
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
import { useCurrentLocation } from '@/hooks/use-current-location';
import { formatShortDay, formatTimes } from '@/lib/format';
import type { AttendanceRow } from '@/pages/attendance/index';

export type OpenRequest = {
    id: number;
    type: string;
    /** Accepting it sets a clock-in or clock-out time. */
    sets_time: boolean;
    staff_id: number;
    staff: string;
    day: string;
    time: string | null;
    message: string | null;
    record: AttendanceRow | null;
};

export default function RequestDialog({
    request,
    onClose,
}: {
    request: OpenRequest;
    onClose: () => void;
}) {
    const location = useCurrentLocation();
    const form = useForm({ time: request.time ?? '', note: '' });
    const { data, processing } = form;
    // "request" is about the whole request, not one of the fields.
    const errors: Partial<Record<string, string>> = form.errors;
    const { record } = request;

    const answer = (decision: 'accept' | 'reject') => {
        form.transform((values) => ({
            ...values,
            time: values.time || null,
            decision,
        }));
        form.submit(
            RequestsController.update({
                location: location.id,
                staffRequest: request.id,
            }),
            {
                preserveScroll: true,
                onSuccess: onClose,
            },
        );
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[90svh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{request.type}</DialogTitle>
                    <DialogDescription>
                        {request.staff}, {formatShortDay(request.day)}
                    </DialogDescription>
                </DialogHeader>

                <form
                    className="space-y-6"
                    onSubmit={(event) => {
                        event.preventDefault();
                        answer('accept');
                    }}
                >
                    {request.message && (
                        <blockquote className="border-l-2 pl-3 text-sm">
                            {request.message}
                        </blockquote>
                    )}

                    <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                        {record?.planned && (
                            <>
                                <dt className="text-muted-foreground">
                                    Planned
                                </dt>
                                <dd>
                                    {formatTimes(
                                        record.planned.start,
                                        record.planned.end,
                                        record.planned.is_overnight,
                                    )}
                                </dd>
                            </>
                        )}
                        <dt className="text-muted-foreground">Recorded</dt>
                        <dd>
                            {record?.clocked_in
                                ? formatTimes(
                                      record.clocked_in,
                                      record.clocked_out,
                                      record.ends_next_day,
                                  )
                                : 'Nothing yet'}
                        </dd>
                        {!request.sets_time && request.time && (
                            <>
                                <dt className="text-muted-foreground">
                                    Correct time
                                </dt>
                                <dd>{request.time}</dd>
                            </>
                        )}
                    </dl>

                    {request.sets_time ? (
                        <div className="grid gap-2">
                            <Label htmlFor="time">Correct time</Label>
                            <Input
                                id="time"
                                type="time"
                                className="w-36"
                                value={data.time}
                                onChange={(event) =>
                                    form.setData('time', event.target.value)
                                }
                                required
                            />
                            <InputError message={errors.time} />
                        </div>
                    ) : (
                        <p className="text-sm text-muted-foreground">
                            Accepting this doesn’t change the record.
                        </p>
                    )}

                    <div className="grid gap-2">
                        <Label htmlFor="note">
                            Note to {request.staff} (optional)
                        </Label>
                        <Input
                            id="note"
                            maxLength={500}
                            value={data.note}
                            onChange={(event) =>
                                form.setData('note', event.target.value)
                            }
                        />
                        <InputError message={errors.note} />
                    </div>

                    <InputError message={errors.request} />

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={processing}
                            onClick={() => answer('reject')}
                        >
                            Reject
                        </Button>
                        <Button disabled={processing}>
                            {data.time === (request.time ?? '')
                                ? 'Accept'
                                : 'Accept with new time'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
