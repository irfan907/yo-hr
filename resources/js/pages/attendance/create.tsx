import { Head, useForm } from '@inertiajs/react';
import RecordsController from '@/actions/App/Modules/Attendance/RecordsController';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import TimeFields from '@/pages/attendance/time-fields';
import type { TimesInput } from '@/pages/attendance/time-fields';
import { index } from '@/routes/attendance';
import { create } from '@/routes/records';

type Props = {
    /** The shift this record is for, or empty for work without a shift. */
    shift: {
        id: number;
        staff_id: number;
        location_id: number;
        clocked_in: string;
        clocked_out: string;
    } | null;
    staff: { id: number; name: string; location_ids: number[] }[];
    locations: { id: number; name: string }[];
};

export default function AddRecord({ shift, staff, locations }: Props) {
    const form = useForm<
        TimesInput & {
            staff_id: string;
            location_id: string;
            shift_id: number | null;
        }
    >({
        staff_id: String(shift?.staff_id ?? ''),
        location_id: String(shift?.location_id ?? ''),
        shift_id: shift?.id ?? null,
        clocked_in: shift?.clocked_in ?? '',
        clocked_out: shift?.clocked_out ?? '',
        breaks: [],
        reason: '',
    });
    const { data, errors, processing } = form;
    const person = staff.find(({ id }) => String(id) === data.staff_id);

    return (
        <>
            <Head title="Add record" />

            <div className="max-w-2xl px-4 py-6">
                <Heading
                    title="Add a missing record"
                    description={
                        shift
                            ? 'The planned times are filled in. Change them to what really happened.'
                            : 'For work that nobody clocked'
                    }
                />

                <form
                    className="space-y-6 rounded-xl border bg-card p-5"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.submit(RecordsController.store());
                    }}
                >
                    <div className="grid gap-6 sm:grid-cols-2">
                        <div className="grid content-start gap-2">
                            <Label htmlFor="staff_id">Person</Label>
                            <Select
                                value={data.staff_id}
                                disabled={shift !== null}
                                onValueChange={(staff_id) =>
                                    form.setData({
                                        ...data,
                                        staff_id,
                                        location_id: '',
                                    })
                                }
                            >
                                <SelectTrigger id="staff_id" className="w-full">
                                    <SelectValue placeholder="Choose" />
                                </SelectTrigger>
                                <SelectContent>
                                    {staff.map(({ id, name }) => (
                                        <SelectItem key={id} value={String(id)}>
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
                                disabled={shift !== null || !person}
                                onValueChange={(location_id) =>
                                    form.setData('location_id', location_id)
                                }
                            >
                                <SelectTrigger
                                    id="location_id"
                                    className="w-full"
                                >
                                    <SelectValue placeholder="Choose" />
                                </SelectTrigger>
                                <SelectContent>
                                    {locations
                                        .filter(({ id }) =>
                                            person?.location_ids.includes(id),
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
                            <InputError message={errors.location_id} />
                        </div>
                    </div>

                    <TimeFields
                        data={data}
                        errors={errors}
                        needsClockOut
                        onChange={(changes) =>
                            form.setData({ ...data, ...changes })
                        }
                    />

                    <Button disabled={processing}>Add record</Button>
                </form>
            </div>
        </>
    );
}

AddRecord.layout = {
    breadcrumbs: [
        { title: 'Attendance', href: index() },
        { title: 'Add record', href: create() },
    ],
};
