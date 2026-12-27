import { Form, Head, usePage } from '@inertiajs/react';
import { useState } from 'react';
import BusinessSettingsController from '@/actions/App/Modules/Business/BusinessSettingsController';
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
import { edit } from '@/routes/business-settings';

type Props = {
    settings: {
        brand_name: string;
        brand_colour: string;
        currency: string;
        late_after_minutes: number;
        earliest_clock_in_minutes: number;
        missed_clock_out_minutes: number;
        auto_approves_records: boolean;
        takes_kiosk_photos: boolean;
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
        hint: 'When someone clocks out of a planned shift and there is nothing to check. Clocking in early, within the time allowed above, is fine: hours still count from the planned start. Late or unplanned records wait for you. Records already waiting don’t change.',
    },
    {
        name: 'takes_kiosk_photos',
        label: 'Take photos on kiosks',
        hint: 'A photo each time someone clocks in or out or takes a break on a work tablet. Turning this off keeps the photos already taken until payroll is finalised.',
    },
] as const;

/** Black or white, whichever has more contrast on the colour (WCAG formula). */
function readableTextOn(colour: string): '#000000' | '#ffffff' {
    const [red, green, blue] = [1, 3, 5].map((start) => {
        const channel = parseInt(colour.slice(start, start + 2), 16) / 255;

        return channel <= 0.04045
            ? channel / 12.92
            : ((channel + 0.055) / 1.055) ** 2.4;
    });
    const luminance = 0.2126 * red + 0.7152 * green + 0.0722 * blue;
    const contrastWithBlack = (luminance + 0.05) / 0.05;
    const contrastWithWhite = 1.05 / (luminance + 0.05);

    return contrastWithBlack >= contrastWithWhite ? '#000000' : '#ffffff';
}

function BrandPreview({ colour }: { colour: string }) {
    const onBrand = { backgroundColor: colour, color: readableTextOn(colour) };

    return (
        <div
            className="space-y-4 rounded-lg border bg-white p-4 text-sm text-black"
            data-test="brand-preview"
        >
            <p className="text-neutral-600">Staff app preview</p>
            <div
                className="rounded-md px-4 py-3 text-center font-medium"
                style={onBrand}
            >
                Clock in
            </div>
            <div className="flex items-center justify-between">
                <span
                    className="underline decoration-2 underline-offset-4"
                    style={{ textDecorationColor: colour }}
                >
                    View my rota
                </span>
                <span className="rounded-full px-3 py-1" style={onBrand}>
                    Today
                </span>
            </div>
        </div>
    );
}

export default function BusinessSettings({ settings, currencies }: Props) {
    const { brand } = usePage().props;
    const [colour, setColour] = useState(settings.brand_colour);
    const isValidColour = /^#[0-9a-f]{6}$/i.test(colour);
    // While a code is half typed, keep showing the last complete colour.
    const [previewColour, setPreviewColour] = useState(settings.brand_colour);

    const changeColour = (value: string) => {
        setColour(value);

        if (/^#[0-9a-f]{6}$/i.test(value)) {
            setPreviewColour(value);
        }
    };

    return (
        <>
            <Head title="Business settings" />

            <h1 className="sr-only">Business settings</h1>

            <Form
                {...BusinessSettingsController.update.form()}
                options={{ preserveScroll: true }}
                resetOnSuccess={['logo', 'remove_logo']}
                className="space-y-4"
            >
                {({ processing, errors }) => (
                    <>
                        <SectionCard
                            title="Brand"
                            description="The name and logo appear here and in the staff app. The colour is for the staff app."
                        >
                            <div className="grid gap-2">
                                <Label htmlFor="brand_name">Brand name</Label>
                                <Input
                                    id="brand_name"
                                    name="brand_name"
                                    defaultValue={settings.brand_name}
                                    maxLength={60}
                                    required
                                />
                                <InputError message={errors.brand_name} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="logo">Logo</Label>
                                <Input
                                    id="logo"
                                    name="logo"
                                    type="file"
                                    accept="image/png,image/jpeg,image/webp"
                                    aria-describedby="logo-hint"
                                />
                                <p
                                    id="logo-hint"
                                    className="text-sm text-muted-foreground"
                                >
                                    PNG, JPG or WebP, up to 1 MB. Leave empty to
                                    keep the current logo.
                                </p>
                                <InputError message={errors.logo} />
                                {brand.logoUrl && (
                                    <div className="flex items-center gap-3">
                                        <Checkbox
                                            id="remove_logo"
                                            name="remove_logo"
                                            value="1"
                                        />
                                        <Label htmlFor="remove_logo">
                                            Remove the current logo
                                        </Label>
                                    </div>
                                )}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="brand_colour">
                                    Brand colour
                                </Label>
                                <div className="flex gap-2">
                                    <Input
                                        type="color"
                                        aria-label="Pick a brand colour"
                                        className="w-14 shrink-0 p-1"
                                        value={previewColour}
                                        onChange={(event) =>
                                            changeColour(event.target.value)
                                        }
                                    />
                                    <Input
                                        id="brand_colour"
                                        name="brand_colour"
                                        value={colour}
                                        onChange={(event) =>
                                            changeColour(event.target.value)
                                        }
                                        maxLength={7}
                                        spellCheck={false}
                                        aria-invalid={!isValidColour}
                                        required
                                    />
                                </div>
                                <InputError message={errors.brand_colour} />
                                <BrandPreview colour={previewColour} />
                            </div>
                        </SectionCard>

                        <SectionCard
                            title="Money"
                            description="Used for pay rates, totals and exports"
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
                                        {currencies.map((currency) => (
                                            <SelectItem
                                                key={currency.code}
                                                value={currency.code}
                                            >
                                                {currency.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={errors.currency} />
                            </div>
                        </SectionCard>

                        <SectionCard
                            title="Attendance"
                            description="When staff can clock in, and what you need to check"
                        >
                            {attendanceFields.map((field) => (
                                <div key={field.name} className="grid gap-2">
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
                                    <InputError message={errors[field.name]} />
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
                                        defaultChecked={settings[field.name]}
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

                        <Button disabled={processing}>Save</Button>
                    </>
                )}
            </Form>
        </>
    );
}

BusinessSettings.layout = {
    breadcrumbs: [{ title: 'Business settings', href: edit() }],
};
