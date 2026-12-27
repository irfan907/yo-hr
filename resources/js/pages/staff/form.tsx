import { Form, Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useClipboard } from '@/hooks/use-clipboard';
import StaffController from '@/actions/App/Modules/Staff/StaffController';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import SectionCard from '@/components/section-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogClose,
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
import {
    formatAmounts,
    formatDay,
    formatShortDay,
    formatTime,
} from '@/lib/format';
import type { Amounts } from '@/lib/format';
import { cn } from '@/lib/utils';
import { index as locationsIndex } from '@/routes/locations';
import { index } from '@/routes/staff';
import { index as payTypesIndex } from '@/routes/pay-types';

type PayLine = {
    id: number;
    /** Null from the day they stopped being paid there. */
    pay_type: string | null;
    starts_on: string;
    is_current: boolean;
    rate: Amounts | null;
};

/** Someone's pay at one location. */
type LocationPay = {
    location_id: number;
    location: string;
    currency: string;
    works_here: boolean;
    pay_type_id: number | null;
    history: PayLine[];
};

type StaffMember = {
    id: number;
    name: string;
    email: string;
    phone: string | null;
    job_role: string | null;
    start_date: string;
    left_on: string | null;
    invite_status: string;
    is_active: boolean;
    can_use_kiosk_mode: boolean;
    has_kiosk_pin: boolean;
    location_ids: number[];
    future_shifts: {
        id: number;
        day: string;
        start: string;
        end: string;
        location: string;
    }[];
    pay: LocationPay[];
};

type PayType = { id: number; name: string; rate: Amounts | null };

type LocationChoice = {
    id: number;
    name: string;
    currency: string;
    pay_types: PayType[];
};

type Props = {
    staff: StaffMember | null;
    locations: LocationChoice[];
    today: string;
};

type Errors = Partial<Record<string, string>>;

/** What each pay type pays is set in the location's Pay types, so here it is only chosen. */
function PayTypeField({
    location,
    name,
    label,
    currentId,
    error,
}: {
    location: LocationChoice;
    name: string;
    label: string;
    currentId?: number | null;
    error?: string;
}) {
    const id = `pay-type-${location.id}`;
    const payTypesLink = (text: string) => (
        <Link
            href={payTypesIndex(location.id)}
            className="underline underline-offset-4"
        >
            {text}
        </Link>
    );

    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            {location.pay_types.length === 0 ? (
                <p className="text-sm">
                    {location.name} has no pay types yet.{' '}
                    {payTypesLink('Add one first')}.
                </p>
            ) : (
                <>
                    <Select
                        name={name}
                        defaultValue={currentId ? String(currentId) : undefined}
                        required
                    >
                        <SelectTrigger id={id} className="w-full">
                            <SelectValue placeholder="Choose a pay type" />
                        </SelectTrigger>
                        <SelectContent>
                            {location.pay_types.map(({ id, name, rate }) => (
                                <SelectItem
                                    key={id}
                                    value={String(id)}
                                    disabled={rate === null}
                                >
                                    {name}
                                    <span className="text-muted-foreground">
                                        {formatAmounts(rate, location.currency)}
                                    </span>
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <p className="text-sm text-muted-foreground">
                        Rates and salaries are set in{' '}
                        {payTypesLink(`${location.name}’s pay types`)}.
                    </p>
                </>
            )}
            <InputError message={error} />
        </div>
    );
}

const PIN_LENGTH = 6;

function randomPin(): string {
    const [number] = crypto.getRandomValues(new Uint32Array(1));

    return String(number % 10 ** PIN_LENGTH).padStart(PIN_LENGTH, '0');
}

/** Starts with a random PIN, which the owner can replace with their own. */
function PinField({
    pin,
    onChange,
    error,
    hint,
}: {
    pin: string;
    onChange: (pin: string) => void;
    error?: string;
    hint: string;
}) {
    return (
        <div className="grid gap-2">
            <Label htmlFor="pin">PIN</Label>
            <div className="flex gap-2">
                <Input
                    id="pin"
                    name="pin"
                    value={pin}
                    onChange={(event) =>
                        onChange(event.target.value.replace(/\D/g, ''))
                    }
                    inputMode="numeric"
                    autoComplete="off"
                    pattern={`[0-9]{${PIN_LENGTH}}`}
                    title={`${PIN_LENGTH} digits`}
                    maxLength={PIN_LENGTH}
                    aria-describedby="pin-hint"
                    className="w-32 font-mono tracking-widest"
                />
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => onChange(randomPin())}
                >
                    Random PIN
                </Button>
            </div>
            <p id="pin-hint" className="text-sm text-muted-foreground">
                {hint}
            </p>
            <InputError message={error} />
        </div>
    );
}

function DetailFields({
    staff,
    locations,
    today,
    errors,
    locationIds,
    onLocationsChange,
}: Pick<Props, 'staff' | 'locations' | 'today'> & {
    errors: Errors;
    locationIds: number[];
    onLocationsChange: (ids: number[]) => void;
}) {
    const removed = locations.filter(
        ({ id }) =>
            staff?.location_ids.includes(id) && !locationIds.includes(id),
    );

    return (
        <>
            <div className="grid gap-6 sm:grid-cols-2">
                <div className="grid content-start gap-2">
                    <Label htmlFor="name">Name</Label>
                    <Input
                        id="name"
                        name="name"
                        defaultValue={staff?.name}
                        maxLength={100}
                        required
                    />
                    <InputError message={errors.name} />
                </div>
                <div className="grid content-start gap-2">
                    <Label htmlFor="job_role">Job role (optional)</Label>
                    <Input
                        id="job_role"
                        name="job_role"
                        defaultValue={staff?.job_role ?? ''}
                        maxLength={100}
                    />
                    <InputError message={errors.job_role} />
                </div>
                <div className="grid content-start gap-2">
                    <Label htmlFor="email">Email</Label>
                    <Input
                        id="email"
                        name="email"
                        type="email"
                        defaultValue={staff?.email}
                        maxLength={255}
                        required
                    />
                    <InputError message={errors.email} />
                </div>
                <div className="grid content-start gap-2">
                    <Label htmlFor="phone">Phone (optional)</Label>
                    <Input
                        id="phone"
                        name="phone"
                        type="tel"
                        defaultValue={staff?.phone ?? ''}
                        maxLength={30}
                    />
                    <InputError message={errors.phone} />
                </div>
                <div className="grid content-start gap-2">
                    <Label htmlFor="start_date">Start date</Label>
                    <Input
                        id="start_date"
                        name="start_date"
                        type="date"
                        defaultValue={staff?.start_date ?? today}
                        className="w-44"
                        required
                    />
                    <InputError message={errors.start_date} />
                </div>
            </div>

            <fieldset className="grid gap-3">
                <legend className="mb-3 text-sm font-medium">Locations</legend>
                {locations.map((location) => (
                    <div key={location.id} className="flex items-center gap-3">
                        <Checkbox
                            id={`location-${location.id}`}
                            name="location_ids[]"
                            value={String(location.id)}
                            checked={locationIds.includes(location.id)}
                            onCheckedChange={(checked) =>
                                onLocationsChange(
                                    checked === true
                                        ? [...locationIds, location.id]
                                        : locationIds.filter(
                                              (id) => id !== location.id,
                                          ),
                                )
                            }
                        />
                        <Label htmlFor={`location-${location.id}`}>
                            {location.name}
                        </Label>
                    </div>
                ))}
                {removed.length > 0 && (
                    <p className="text-sm text-muted-foreground">
                        Pay at {removed.map(({ name }) => name).join(' and ')}{' '}
                        stops after today.
                    </p>
                )}
                <InputError message={errors.location_ids} />
            </fieldset>
        </>
    );
}

function AppInvite({ staff }: { staff: StaffMember }) {
    const [link, setLink] = useState<string | null>(null);
    const [error, setError] = useState<string>();
    const [isSending, setIsSending] = useState(false);
    const [copied, copy] = useClipboard();

    const send = () => {
        router.post(
            StaffController.invite(staff.id).url,
            {},
            {
                preserveScroll: true,
                onStart: () => setIsSending(true),
                onFinish: () => setIsSending(false),
                onFlash: (flash) =>
                    flash.inviteLink && setLink(flash.inviteLink as string),
                onError: (errors) => setError(errors.invite),
            },
        );
    };

    return (
        <SectionCard
            title="Staff app"
            description={staff.invite_status}
            action={
                staff.is_active &&
                staff.invite_status !== 'Joined' && (
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={send}
                        disabled={isSending}
                    >
                        {staff.invite_status === 'Not invited'
                            ? 'Send invite'
                            : 'Send a new invite'}
                    </Button>
                )
            }
        >
            {(error || link) && (
                <>
                    <InputError message={error} />
                    {link && (
                        <div className="grid gap-2">
                            <Label htmlFor="invite-link">
                                Invite emailed to {staff.email}. You can also
                                share this link, which is only shown now:
                            </Label>
                            <div className="flex gap-2">
                                <Input
                                    id="invite-link"
                                    value={link}
                                    readOnly
                                    onFocus={(event) => event.target.select()}
                                />
                                <Button
                                    variant="outline"
                                    onClick={() => void copy(link)}
                                >
                                    {copied ? 'Copied' : 'Copy'}
                                </Button>
                            </div>
                        </div>
                    )}
                </>
            )}
        </SectionCard>
    );
}

/** A PIN lets someone clock in on a tablet in kiosk mode. Turning a tablet into one needs the permission too. */
function Kiosk({ staff }: { staff: StaffMember }) {
    const { flash } = usePage();
    // Straight after adding someone, their PIN comes with the page.
    const [savedPin, setSavedPin] = useState(
        (flash.kioskPin as string | undefined) ?? null,
    );
    // The PIN being chosen, or null while nobody is choosing one.
    const [newPin, setNewPin] = useState<string | null>(null);
    const [error, setError] = useState<string>();
    const [isSaving, setIsSaving] = useState(false);
    const options = {
        preserveScroll: true,
        onStart: () => setIsSaving(true),
        onFinish: () => setIsSaving(false),
    };

    const choosePin = (pin: string | null) => {
        setNewPin(pin);
        setError(undefined);
    };

    const savePin = () =>
        router.post(
            StaffController.createPin(staff.id).url,
            { pin: newPin },
            {
                ...options,
                onSuccess: () => {
                    setSavedPin(newPin);
                    choosePin(null);
                },
                onError: (errors) => setError(errors.pin),
            },
        );

    const remove = () =>
        router.delete(StaffController.removePin(staff.id).url, {
            ...options,
            onSuccess: () => setSavedPin(null),
        });

    const allowKioskMode = (isAllowed: boolean) =>
        router.put(
            StaffController.updateKioskMode(staff.id).url,
            { can_use_kiosk_mode: isAllowed },
            options,
        );

    return (
        <SectionCard
            title="Kiosk"
            description={
                staff.has_kiosk_pin
                    ? 'Can clock in on a work tablet with a PIN'
                    : 'Can’t use a work tablet without a PIN'
            }
            action={
                <div className="flex gap-2">
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => choosePin(randomPin())}
                        disabled={isSaving || newPin !== null}
                    >
                        {staff.has_kiosk_pin
                            ? 'Create a new PIN'
                            : 'Create PIN'}
                    </Button>
                    {staff.has_kiosk_pin && (
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={remove}
                            disabled={isSaving}
                        >
                            Remove PIN
                        </Button>
                    )}
                </div>
            }
        >
            {newPin !== null && (
                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        savePin();
                    }}
                >
                    <PinField
                        pin={newPin}
                        onChange={choosePin}
                        error={error}
                        hint="Use this random PIN or type your own 6 digits. It replaces any PIN they have now."
                    />
                    <div className="flex gap-2">
                        <Button disabled={isSaving || newPin === ''}>
                            Save PIN
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => choosePin(null)}
                        >
                            Cancel
                        </Button>
                    </div>
                </form>
            )}
            {savedPin && newPin === null && (
                <p className="rounded-lg border p-4 text-sm">
                    Give {staff.name} this PIN. It’s only shown now:{' '}
                    <span
                        data-test="kiosk-pin"
                        className="font-mono text-lg font-medium tracking-widest"
                    >
                        {savedPin}
                    </span>
                </p>
            )}
            <div className="flex items-start gap-3">
                <Checkbox
                    id="can_use_kiosk_mode"
                    className="mt-0.5"
                    checked={staff.can_use_kiosk_mode}
                    disabled={isSaving}
                    onCheckedChange={(checked) =>
                        allowKioskMode(checked === true)
                    }
                />
                <div className="space-y-1">
                    <Label htmlFor="can_use_kiosk_mode">
                        Can use kiosk mode
                    </Label>
                    <p className="text-sm text-muted-foreground">
                        In the staff app on a work tablet, they can turn on
                        kiosk mode for everyone to clock in with a PIN. Only
                        their own PIN turns it off
                        {staff.has_kiosk_pin
                            ? '.'
                            : ', so create one first.'}{' '}
                        Untick this to sign their kiosk tablets out.
                    </p>
                </div>
            </div>
        </SectionCard>
    );
}

/** Each location pays them separately. */
function PayAtLocation({
    pay,
    onChange,
}: {
    pay: LocationPay;
    onChange: () => void;
}) {
    return (
        <SectionCard
            isFlush
            title={`Pay at ${pay.location}`}
            description={
                !pay.works_here
                    ? 'No longer works here'
                    : pay.pay_type_id === null
                      ? 'No pay type yet, so hours here can’t be paid'
                      : 'Their pay type, newest first'
            }
            action={
                pay.works_here && (
                    <Button variant="outline" size="sm" onClick={onChange}>
                        {pay.pay_type_id === null
                            ? 'Choose a pay type'
                            : 'Change pay type'}
                    </Button>
                )
            }
        >
            {pay.history.length > 0 && (
                <ul className="divide-y">
                    {pay.history.map((line) => (
                        <li
                            key={line.id}
                            className="space-y-1 px-5 py-4 text-sm"
                        >
                            <p className="flex items-center gap-2 font-medium">
                                From {formatDay(line.starts_on)}
                                {line.is_current && (
                                    <Badge variant="secondary">Now</Badge>
                                )}
                            </p>
                            <p className="text-muted-foreground">
                                {line.pay_type
                                    ? `${line.pay_type}: ${formatAmounts(line.rate, pay.currency)}`
                                    : 'No longer paid here'}
                            </p>
                        </li>
                    ))}
                </ul>
            )}
        </SectionCard>
    );
}

export default function StaffForm({ staff, locations, today }: Props) {
    const [isChangingStatus, setIsChangingStatus] = useState(false);
    // The location whose pay type is being changed.
    const [changingPay, setChangingPay] = useState<LocationPay | null>(null);
    const payLocation = locations.find(
        ({ id }) => id === changingPay?.location_id,
    );
    const [locationIds, setLocationIds] = useState(staff?.location_ids ?? []);
    const [pin, setPin] = useState(randomPin);

    if (!staff && locations.length === 0) {
        return (
            <div className="max-w-2xl px-4 py-6">
                <Head title="Add staff" />
                <Heading
                    title="Add staff"
                    description="Before adding staff, you need at least one active location with a pay type."
                />
                <Button asChild>
                    <Link href={locationsIndex()}>Add a location</Link>
                </Button>
            </div>
        );
    }

    return (
        <>
            <Head title={staff?.name ?? 'Add staff'} />

            <div className={cn('px-4 py-6', !staff && 'max-w-2xl')}>
                <div className="flex items-start justify-between gap-4">
                    <Heading
                        title={staff?.name ?? 'Add staff'}
                        description={
                            staff && !staff.is_active
                                ? `Inactive${staff.left_on ? ` since ${formatDay(staff.left_on)}` : ''}`
                                : undefined
                        }
                    />
                    {staff && (
                        <Button
                            variant="outline"
                            onClick={() => setIsChangingStatus(true)}
                        >
                            {staff.is_active ? 'Deactivate' : 'Activate'}
                        </Button>
                    )}
                </div>

                <div
                    className={cn(
                        'grid items-start gap-4',
                        staff && 'xl:grid-cols-2',
                    )}
                >
                    <Form
                        {...(staff
                            ? StaffController.update.form(staff.id)
                            : StaffController.store.form())}
                        options={{ preserveScroll: true }}
                        className="min-w-0 space-y-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <SectionCard title="Details">
                                    <DetailFields
                                        staff={staff}
                                        locations={locations}
                                        today={today}
                                        errors={errors}
                                        locationIds={locationIds}
                                        onLocationsChange={setLocationIds}
                                    />
                                    {staff && (
                                        <Button disabled={processing}>
                                            Save details
                                        </Button>
                                    )}
                                </SectionCard>

                                {!staff && (
                                    <>
                                        <SectionCard
                                            title="Pay"
                                            description={
                                                locationIds.length === 0
                                                    ? 'Choose their locations first'
                                                    : 'Applies from the start date'
                                            }
                                        >
                                            {locations
                                                .filter(({ id }) =>
                                                    locationIds.includes(id),
                                                )
                                                .map((location) => (
                                                    <PayTypeField
                                                        key={location.id}
                                                        location={location}
                                                        name={`pay_type_ids[${location.id}]`}
                                                        label={`Pay type at ${location.name}`}
                                                        error={
                                                            (errors as Errors)[
                                                                `pay_type_ids.${location.id}`
                                                            ]
                                                        }
                                                    />
                                                ))}
                                        </SectionCard>
                                        <SectionCard
                                            title="Kiosk"
                                            description="For clocking in on a work tablet"
                                        >
                                            <PinField
                                                pin={pin}
                                                onChange={setPin}
                                                error={errors.pin}
                                                hint="Use this random PIN or type your own 6 digits. Leave it empty for no PIN."
                                            />
                                        </SectionCard>
                                        <Button disabled={processing}>
                                            Add staff
                                        </Button>
                                    </>
                                )}
                            </>
                        )}
                    </Form>

                    {staff && (
                        <div className="grid min-w-0 gap-4">
                            {staff.pay.map((pay) => (
                                <PayAtLocation
                                    key={pay.location_id}
                                    pay={pay}
                                    onChange={() => setChangingPay(pay)}
                                />
                            ))}
                            <AppInvite staff={staff} />
                            {staff.is_active && <Kiosk staff={staff} />}
                        </div>
                    )}
                </div>
            </div>

            {staff && (
                <Dialog
                    open={changingPay !== null}
                    onOpenChange={(open) => !open && setChangingPay(null)}
                >
                    {changingPay && payLocation && (
                        <DialogContent className="max-h-[90svh] overflow-y-auto">
                            <DialogHeader>
                                <DialogTitle>
                                    Pay type at {payLocation.name}
                                </DialogTitle>
                                <DialogDescription>
                                    {changingPay.history.length === 0
                                        ? 'It is only for this location, and also covers any earlier shifts here.'
                                        : 'Earlier shifts keep the old pay type. To correct a mistake, use the same start date as the line in the history.'}
                                </DialogDescription>
                            </DialogHeader>
                            <Form
                                {...StaffController.changePay.form(staff.id)}
                                options={{ preserveScroll: true }}
                                onSuccess={() => setChangingPay(null)}
                                className="space-y-6"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <PayTypeField
                                            location={payLocation}
                                            name="pay_type_id"
                                            label="Pay type"
                                            currentId={changingPay.pay_type_id}
                                            error={errors.pay_type_id}
                                        />
                                        <div className="grid gap-2">
                                            <Label htmlFor="starts_on">
                                                Starts on
                                            </Label>
                                            <Input
                                                id="starts_on"
                                                name="starts_on"
                                                type="date"
                                                defaultValue={
                                                    changingPay.history
                                                        .length === 0
                                                        ? today
                                                        : undefined
                                                }
                                                className="w-44"
                                                aria-describedby="starts-hint"
                                                required
                                            />
                                            <p
                                                id="starts-hint"
                                                className="text-sm text-muted-foreground"
                                            >
                                                Any day. If a salary starts or
                                                stops partway through a month,
                                                you enter that month’s salary in
                                                this location’s Hours and pay.
                                            </p>
                                            <InputError
                                                message={errors.starts_on}
                                            />
                                        </div>
                                        <DialogFooter>
                                            <DialogClose asChild>
                                                <Button
                                                    type="button"
                                                    variant="secondary"
                                                >
                                                    Cancel
                                                </Button>
                                            </DialogClose>
                                            <Button
                                                disabled={
                                                    processing ||
                                                    payLocation.pay_types
                                                        .length === 0
                                                }
                                            >
                                                Save
                                            </Button>
                                        </DialogFooter>
                                    </>
                                )}
                            </Form>
                        </DialogContent>
                    )}
                </Dialog>
            )}

            {staff && (
                <Dialog
                    open={isChangingStatus}
                    onOpenChange={setIsChangingStatus}
                >
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>
                                {staff.is_active ? 'Deactivate' : 'Activate'}{' '}
                                {staff.name}?
                            </DialogTitle>
                            <DialogDescription>
                                {staff.is_active
                                    ? 'Their access ends straight away. Their history is kept, and you can activate them again.'
                                    : 'They can be given shifts again.'}
                            </DialogDescription>
                        </DialogHeader>
                        {staff.is_active && staff.future_shifts.length > 0 && (
                            <div className="space-y-2 text-sm">
                                <p className="font-medium">
                                    These future shifts will be removed:
                                </p>
                                <ul className="max-h-48 list-disc space-y-1 overflow-y-auto pl-5">
                                    {staff.future_shifts.map((shift) => (
                                        <li key={shift.id}>
                                            {formatShortDay(shift.day)},{' '}
                                            {formatTime(shift.start)} –{' '}
                                            {formatTime(shift.end)} at{' '}
                                            {shift.location}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}
                        <Form
                            {...StaffController.updateStatus.form(staff.id)}
                            options={{ preserveScroll: true }}
                            onSuccess={() => setIsChangingStatus(false)}
                        >
                            {({ processing, errors }) => (
                                <>
                                    <input
                                        type="hidden"
                                        name="is_active"
                                        value={staff.is_active ? '0' : '1'}
                                    />
                                    <InputError
                                        message={errors.is_active}
                                        className="mb-4"
                                    />
                                    <DialogFooter>
                                        <DialogClose asChild>
                                            <Button
                                                type="button"
                                                variant="secondary"
                                            >
                                                Cancel
                                            </Button>
                                        </DialogClose>
                                        <Button disabled={processing}>
                                            {staff.is_active
                                                ? 'Deactivate'
                                                : 'Activate'}
                                        </Button>
                                    </DialogFooter>
                                </>
                            )}
                        </Form>
                    </DialogContent>
                </Dialog>
            )}
        </>
    );
}

StaffForm.layout = {
    breadcrumbs: [
        { title: 'Staff', href: index() },
        { title: 'Staff member', href: index() },
    ],
};
