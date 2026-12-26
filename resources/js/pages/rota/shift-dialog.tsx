import { router, useForm } from '@inertiajs/react';
import RotaController from '@/actions/App/Modules/Rota/RotaController';
import InputError from '@/components/input-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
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
import { formatShortDay } from '@/lib/format';
import type { Location, Person, Shift } from '@/pages/rota/index';

export type ShiftDraft = Partial<Shift> & { day: string };

export default function ShiftDialog({
    draft,
    staff,
    locations,
    onClose,
}: {
    draft: ShiftDraft;
    staff: Person[];
    locations: Location[];
    onClose: () => void;
}) {
    const form = useForm({
        staff_id: String(draft.staff_id ?? ''),
        location_id: String(draft.location_id ?? ''),
        day: draft.day,
        start: draft.start ?? '',
        end: draft.end ?? '',
        planned_break_minutes: String(draft.planned_break_minutes ?? 0),
        note: draft.note ?? '',
    });
    const { data, processing } = form;
    // "overlap" is a warning from the server, not one of the fields.
    const errors: Partial<Record<string, string>> = form.errors;

    const person = staff.find(({ id }) => String(id) === data.staff_id);
    const personLocations = locations.filter(({ id }) =>
        person?.location_ids.includes(id),
    );
    const finishesNextDay =
        data.start !== '' && data.end !== '' && data.end < data.start;

    // The server refuses changes after clock-in as well.
    const isLocked = draft.has_clocked_in ?? false;

    const change = (changes: Partial<typeof data>) => {
        form.setData({ ...data, ...changes });
        form.clearErrors();
    };

    const choosePerson = (staffId: string) => {
        const locationIds =
            staff.find(({ id }) => String(id) === staffId)?.location_ids ?? [];
        const keepsLocation = locationIds.includes(Number(data.location_id));

        change({
            staff_id: staffId,
            location_id: keepsLocation
                ? data.location_id
                : locationIds.length === 1
                  ? String(locationIds[0])
                  : '',
        });
    };

    const save = (allowOverlap: boolean) => {
        form.transform((values) => ({
            ...values,
            allow_overlap: allowOverlap,
        }));
        form.submit(
            draft.id ? RotaController.update(draft.id) : RotaController.store(),
            { preserveScroll: true, onSuccess: onClose },
        );
    };

    const remove = () => {
        if (draft.id) {
            router.delete(RotaController.destroy(draft.id).url, {
                preserveScroll: true,
                onSuccess: onClose,
            });
        }
    };

    const markOff = () => {
        router.put(
            RotaController.updateOff().url,
            { staff_id: data.staff_id, day: data.day, is_off: true },
            {
                preserveScroll: true,
                onSuccess: onClose,
                onError: (offErrors) =>
                    form.setError('staff_id', Object.values(offErrors)[0]),
            },
        );
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[90svh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>
                        {draft.id ? 'Edit shift' : 'Add shift'}
                    </DialogTitle>
                    <DialogDescription>
                        {person
                            ? `${person.name}, ${formatShortDay(data.day)}`
                            : 'Choose who works, where and when'}
                    </DialogDescription>
                </DialogHeader>

                <form
                    className="space-y-6"
                    onSubmit={(event) => {
                        event.preventDefault();
                        save(false);
                    }}
                >
                    {isLocked && (
                        <Alert>
                            <AlertTitle>
                                {person?.name ?? 'This person'} has clocked in
                            </AlertTitle>
                            <AlertDescription>
                                The shift can’t be changed any more. Correct the
                                attendance record instead.
                            </AlertDescription>
                        </Alert>
                    )}
                    <fieldset disabled={isLocked} className="contents">
                        <div className="grid gap-6 sm:grid-cols-2">
                            <div className="grid content-start gap-2">
                                <Label htmlFor="staff_id">Person</Label>
                                <Select
                                    value={data.staff_id}
                                    onValueChange={choosePerson}
                                    disabled={isLocked}
                                >
                                    <SelectTrigger
                                        id="staff_id"
                                        className="w-full"
                                    >
                                        <SelectValue placeholder="Choose" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {staff
                                            .filter(
                                                ({ id, is_active }) =>
                                                    is_active ||
                                                    id === draft.staff_id,
                                            )
                                            .map(({ id, name }) => (
                                                <SelectItem
                                                    key={id}
                                                    value={String(id)}
                                                >
                                                    {name}
                                                </SelectItem>
                                            ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={errors.staff_id} />
                            </div>
                            <div className="grid content-start gap-2">
                                <Label htmlFor="location_id">Location</Label>
                                <Select
                                    value={data.location_id}
                                    onValueChange={(location_id) =>
                                        change({ location_id })
                                    }
                                    disabled={!person || isLocked}
                                >
                                    <SelectTrigger
                                        id="location_id"
                                        className="w-full"
                                    >
                                        <SelectValue placeholder="Choose" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {personLocations.map(({ id, name }) => (
                                            <SelectItem
                                                key={id}
                                                value={String(id)}
                                            >
                                                {name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={errors.location_id} />
                            </div>
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="day">Day</Label>
                            <Input
                                id="day"
                                type="date"
                                className="w-44"
                                value={data.day}
                                onChange={(event) =>
                                    change({ day: event.target.value })
                                }
                                required
                            />
                            <InputError message={errors.day} />
                        </div>

                        <div className="grid grid-cols-2 gap-6">
                            <div className="grid content-start gap-2">
                                <Label htmlFor="start">Start</Label>
                                <Input
                                    id="start"
                                    type="time"
                                    value={data.start}
                                    onChange={(event) =>
                                        change({ start: event.target.value })
                                    }
                                    required
                                />
                                <InputError message={errors.start} />
                            </div>
                            <div className="grid content-start gap-2">
                                <Label htmlFor="end">
                                    End
                                    {finishesNextDay && (
                                        <span className="ml-1 font-normal text-muted-foreground">
                                            +1 day
                                        </span>
                                    )}
                                </Label>
                                <Input
                                    id="end"
                                    type="time"
                                    value={data.end}
                                    onChange={(event) =>
                                        change({ end: event.target.value })
                                    }
                                    required
                                />
                                <InputError message={errors.end} />
                            </div>
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="planned_break_minutes">
                                Planned break (minutes)
                            </Label>
                            <Input
                                id="planned_break_minutes"
                                type="number"
                                min={0}
                                max={480}
                                className="w-32"
                                value={data.planned_break_minutes}
                                onChange={(event) =>
                                    change({
                                        planned_break_minutes:
                                            event.target.value,
                                    })
                                }
                                required
                            />
                            <InputError
                                message={errors.planned_break_minutes}
                            />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="note">Note (optional)</Label>
                            <Input
                                id="note"
                                maxLength={500}
                                value={data.note}
                                onChange={(event) =>
                                    change({ note: event.target.value })
                                }
                            />
                            <InputError message={errors.note} />
                        </div>
                    </fieldset>

                    {errors.overlap && (
                        <Alert variant="destructive">
                            <AlertTitle>These shifts overlap</AlertTitle>
                            <AlertDescription>
                                {errors.overlap}
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={processing}
                                    onClick={() => save(true)}
                                >
                                    Save anyway
                                </Button>
                            </AlertDescription>
                        </Alert>
                    )}

                    {!isLocked && (
                        <DialogFooter className="sm:justify-between">
                            {draft.id ? (
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={remove}
                                >
                                    Remove shift
                                </Button>
                            ) : (
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={!person}
                                    onClick={markOff}
                                >
                                    Mark as Off
                                </Button>
                            )}
                            <Button disabled={processing}>Save shift</Button>
                        </DialogFooter>
                    )}
                </form>
            </DialogContent>
        </Dialog>
    );
}
