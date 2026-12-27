import { Form, Head } from '@inertiajs/react';
import LocationsController from '@/actions/App/Modules/Business/LocationsController';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import SectionCard from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import LocationFields from '@/pages/business/location-fields';
import type { LocationDetails } from '@/pages/business/location-fields';
import { edit } from '@/routes/locations';
import type { CurrentLocation } from '@/types';

type Props = {
    settings: LocationDetails & {
        late_after_minutes: number;
        earliest_clock_in_minutes: number;
        missed_clock_out_minutes: number;
        auto_approves_records: boolean;
        takes_kiosk_photos: boolean;
        currency: string;
    };
    currencies: { code: string; label: string }[];
};

const attendanceFields = [
    {
        name: 'late_after_minutes',
        label: 'Late after',
        hint: 'Minutes after the shift starts',
        min: 0,
        max: 120,
    },
    {
        name: 'earliest_clock_in_minutes',
        label: 'Earliest clock-in',
        hint: 'Minutes before the shift starts',
        min: 0,
        max: 240,
    },
    {
        name: 'missed_clock_out_minutes',
        label: 'Missed clock-out flag',
        hint: 'Minutes after the planned finish (120 is 2 hours)',
        min: 1,
        max: 1440,
    },
] as const;

const attendanceSwitches = [
    {
        name: 'auto_approves_records',
        label: 'Approve records automatically',
        hint: 'When someone clocks out of a planned shift and there is nothing to check. Clocking in early, within the time allowed above, is fine: hours still count from the planned start. Late or unplanned records wait for you. So do managers’ own hours, unless the owner allows it for them. Records already waiting don’t change.',
    },
    {
        name: 'takes_kiosk_photos',
        label: 'Take photos on kiosks',
        hint: 'A photo each time someone clocks in or out or takes a break on a work tablet. Turning this off keeps the photos already taken until payroll is finalised.',
    },
] as const;

export default function LocationSettings({ settings, currencies }: Props) {
    const location = useCurrentLocation();

    return (
        <>
            <Head title="Location settings" />

            <div className="max-w-2xl px-4 py-6">
                <Heading
                    title="Location settings"
                    description={`These are only for ${location.name}`}
                />

                <Form
                    // Start again when another location is opened.
                    key={location.id}
                    {...LocationsController.update.form(location.id)}
                    options={{ preserveScroll: true }}
                    className="space-y-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <SectionCard
                                title="Details"
                                description="Staff can only clock in near the point you choose"
                            >
                                <LocationFields
                                    location={settings}
                                    errors={errors}
                                />
                            </SectionCard>

                            <SectionCard
                                title="Attendance"
                                description="When staff can clock in, and what you need to check"
                            >
                                {attendanceFields.map((field) => (
                                    <div
                                        key={field.name}
                                        className="grid gap-2"
                                    >
                                        <Label htmlFor={field.name}>
                                            {field.label}
                                        </Label>
                                        <Input
                                            id={field.name}
                                            name={field.name}
                                            type="number"
                                            min={field.min}
                                            max={field.max}
                                            defaultValue={settings[field.name]}
                                            aria-describedby={`${field.name}-hint`}
                                            className="w-32"
                                            required
                                        />
                                        <p
                                            id={`${field.name}-hint`}
                                            className="text-sm text-muted-foreground"
                                        >
                                            {field.hint}
                                        </p>
                                        <InputError
                                            message={errors[field.name]}
                                        />
                                    </div>
                                ))}
                                {attendanceSwitches.map((field) => (
                                    <div
                                        key={field.name}
                                        className="flex items-start gap-3"
                                    >
                                        {/* Sent when the box isn’t ticked. */}
                                        <input
                                            type="hidden"
                                            name={field.name}
                                            value="0"
                                        />
                                        <Checkbox
                                            id={field.name}
                                            name={field.name}
                                            value="1"
                                            className="mt-0.5"
                                            defaultChecked={
                                                settings[field.name]
                                            }
                                            aria-describedby={`${field.name}-hint`}
                                        />
                                        <div className="space-y-1">
                                            <Label htmlFor={field.name}>
                                                {field.label}
                                            </Label>
                                            <p
                                                id={`${field.name}-hint`}
                                                className="text-sm text-muted-foreground"
                                            >
                                                {field.hint}
                                            </p>
                                            <InputError
                                                message={errors[field.name]}
                                            />
                                        </div>
                                    </div>
                                ))}
                            </SectionCard>

                            <SectionCard
                                title="Money"
                                description="Used for this location’s pay types, totals and exports. Changing it doesn’t convert any amounts."
                            >
                                <div className="grid gap-2">
                                    <Label htmlFor="currency">Currency</Label>
                                    <Select
                                        name="currency"
                                        defaultValue={settings.currency}
                                    >
                                        <SelectTrigger
                                            id="currency"
                                            className="w-full"
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {currencies.map(
                                                ({ code, label }) => (
                                                    <SelectItem
                                                        key={code}
                                                        value={code}
                                                    >
                                                        {label}
                                                    </SelectItem>
                                                ),
                                            )}
                                        </SelectContent>
                                    </Select>
                                    <InputError message={errors.currency} />
                                </div>
                            </SectionCard>

                            <Button disabled={processing}>Save</Button>
                        </>
                    )}
                </Form>
            </div>
        </>
    );
}

LocationSettings.layout = ({ location }: { location: CurrentLocation }) => ({
    breadcrumbs: [{ title: 'Location settings', href: edit(location.id) }],
});
