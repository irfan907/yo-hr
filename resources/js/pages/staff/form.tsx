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
    formatDay,
    formatMinutes,
    formatMoney,
    formatShortDay,
    formatTime,
} from '@/lib/format';
import { cn } from '@/lib/utils';
import { index as locationsIndex } from '@/routes/locations';
import { index } from '@/routes/staff';
import { index as payTypesIndex } from '@/routes/pay-types';

type Pay = {
    pay_type_id: number;
    hourly_rate_pence: number | null;
    yearly_salary_pence: number | null;
    contracted_weekly_minutes: number | null;
    overtime_rate_pence: number | null;
};

type PayLine = Pay & { id: number; pay_type: string; starts_on: string };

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
    current_pay_id: number | null;
    future_shifts: {
        id: number;
        day: string;
        start: string;
        end: string;
        location: string;
    }[];
    pay_history: PayLine[];
};

type PayType = { id: number; name: string; amounts: (keyof Pay)[] };

type Props = {
    staff: StaffMember | null;
    locations: { id: number; name: string }[];
    payTypes: PayType[];
    today: string;
};

type Errors = Partial<Record<string, string>>;

/** The amounts are typed in pounds and hours, and stored in pence and minutes. */
const amountFields = [
    {
        column: 'hourly_rate_pence',
        name: 'hourly_rate',
        label: 'Hourly rate',
        divideBy: 100,
    },
    {
        column: 'yearly_salary_pence',
        name: 'yearly_salary',
        label: 'Yearly salary',
        divideBy: 100,
    },
    {
        column: 'contracted_weekly_minutes',
        name: 'contracted_hours',
        label: 'Contracted hours each week',
        divideBy: 60,
    },
    {
        column: 'overtime_rate_pence',
        name: 'overtime_rate',
        label: 'Overtime rate per hour',
        divideBy: 100,
    },
] as const;

function PayFields({
    payTypes,
    current,
    errors,
}: {
    payTypes: PayType[];
    current?: PayLine;
    errors: Errors;
}) {
    const { currency } = usePage().props;
    const [payTypeId, setPayTypeId] = useState(
        String(current?.pay_type_id ?? ''),
    );
    const needed =
        payTypes.find((payType) => String(payType.id) === payTypeId)?.amounts ??
        [];

    return (
        <>
            <div className="grid gap-2">
                <Label htmlFor="pay_type_id">Pay type</Label>
                <Select
                    name="pay_type_id"
                    value={payTypeId}
                    onValueChange={setPayTypeId}
                    required
                >
                    <SelectTrigger id="pay_type_id" className="w-full">
                        <SelectValue placeholder="Choose a pay type" />
                    </SelectTrigger>
                    <SelectContent>
                        {payTypes.map((payType) => (
                            <SelectItem
                                key={payType.id}
                                value={String(payType.id)}
                            >
                                {payType.name}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <InputError message={errors.pay_type_id} />
            </div>

            {amountFields
                .filter((field) => needed.includes(field.column))
                .map((field) => {
                    const amount = current?.[field.column];

                    return (
                        <div key={field.name} className="grid gap-2">
                            <Label htmlFor={field.name}>
                                {field.label}
                                {field.divideBy === 100 && ` (${currency})`}
                            </Label>
                            <Input
                                id={field.name}
                                name={field.name}
                                type="number"
                                step="0.01"
                                min="0.01"
                                defaultValue={
                                    amount
                                        ? +(amount / field.divideBy).toFixed(2)
                                        : ''
                                }
                                className="w-44"
                                required
                            />
                            <InputError message={errors[field.name]} />
                        </div>
                    );
                })}
        </>
    );
}

function DetailFields({
    staff,
    locations,
    today,
    errors,
}: Pick<Props, 'staff' | 'locations' | 'today'> & { errors: Errors }) {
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
                            defaultChecked={staff?.location_ids.includes(
                                location.id,
                            )}
                        />
                        <Label htmlFor={`location-${location.id}`}>
                            {location.name}
                        </Label>
                    </div>
                ))}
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
    const [pin, setPin] = useState<string | null>(null);
    const [isSaving, setIsSaving] = useState(false);
    const options = {
        preserveScroll: true,
        onStart: () => setIsSaving(true),
        onFinish: () => setIsSaving(false),
    };

    const create = () =>
        router.post(
            StaffController.createPin(staff.id).url,
            {},
            {
                ...options,
                onFlash: (flash) =>
                    flash.kioskPin && setPin(flash.kioskPin as string),
            },
        );

    const remove = () =>
        router.delete(StaffController.removePin(staff.id).url, {
            ...options,
            onSuccess: () => setPin(null),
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
                        onClick={create}
                        disabled={isSaving}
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
            {pin && (
                <p className="rounded-lg border p-4 text-sm">
                    Give {staff.name} this PIN. It’s only shown now:{' '}
                    <span
                        data-test="kiosk-pin"
                        className="font-mono text-lg font-medium tracking-widest"
                    >
                        {pin}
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

function PayHistory({
    staff,
    onChange,
}: {
    staff: StaffMember;
    onChange: () => void;
}) {
    const { currency } = usePage().props;

    const describe = (line: PayLine) =>
        [
            line.hourly_rate_pence &&
                `${formatMoney(line.hourly_rate_pence, currency)} an hour`,
            line.yearly_salary_pence &&
                `${formatMoney(line.yearly_salary_pence, currency)} a year`,
            line.contracted_weekly_minutes &&
                `${formatMinutes(line.contracted_weekly_minutes)} a week`,
            line.overtime_rate_pence &&
                `overtime ${formatMoney(line.overtime_rate_pence, currency)} an hour`,
        ]
            .filter(Boolean)
            .join(', ');

    return (
        <SectionCard
            isFlush
            title="Pay"
            description="Every change is kept, newest first"
            action={
                <Button variant="outline" size="sm" onClick={onChange}>
                    Change pay
                </Button>
            }
        >
            <ul className="divide-y">
                {staff.pay_history.map((line) => (
                    <li key={line.id} className="space-y-1 px-5 py-4 text-sm">
                        <p className="flex items-center gap-2 font-medium">
                            From {formatDay(line.starts_on)}
                            {line.id === staff.current_pay_id && (
                                <Badge variant="secondary">Now</Badge>
                            )}
                        </p>
                        <p className="text-muted-foreground">
                            {line.pay_type}: {describe(line)}
                        </p>
                    </li>
                ))}
            </ul>
        </SectionCard>
    );
}

export default function StaffForm({
    staff,
    locations,
    payTypes,
    today,
}: Props) {
    const [openDialog, setOpenDialog] = useState<'pay' | 'status' | null>(null);
    const currentPay = staff?.pay_history.find(
        (line) => line.id === staff.current_pay_id,
    );

    if (!staff && (locations.length === 0 || payTypes.length === 0)) {
        return (
            <div className="max-w-2xl px-4 py-6">
                <Head title="Add staff" />
                <Heading
                    title="Add staff"
                    description="Before adding staff, you need at least one active location and one active pay type."
                />
                <div className="flex gap-2">
                    {locations.length === 0 && (
                        <Button asChild>
                            <Link href={locationsIndex()}>Add a location</Link>
                        </Button>
                    )}
                    {payTypes.length === 0 && (
                        <Button asChild>
                            <Link href={payTypesIndex()}>Add a pay type</Link>
                        </Button>
                    )}
                </div>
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
                            onClick={() => setOpenDialog('status')}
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
                                            description="Applies from the start date"
                                        >
                                            <PayFields
                                                payTypes={payTypes}
                                                errors={errors}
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
                            <PayHistory
                                staff={staff}
                                onChange={() => setOpenDialog('pay')}
                            />
                            <AppInvite staff={staff} />
                            {staff.is_active && <Kiosk staff={staff} />}
                        </div>
                    )}
                </div>
            </div>

            {staff && (
                <Dialog
                    open={openDialog !== null}
                    onOpenChange={(open) => !open && setOpenDialog(null)}
                >
                    {openDialog === 'pay' && (
                        <DialogContent className="max-h-[90svh] overflow-y-auto">
                            <DialogHeader>
                                <DialogTitle>Change pay</DialogTitle>
                                <DialogDescription>
                                    Earlier shifts keep the old pay. To correct
                                    a mistake, use the same start date as the
                                    line in the history.
                                </DialogDescription>
                            </DialogHeader>
                            <Form
                                {...StaffController.changePay.form(staff.id)}
                                options={{ preserveScroll: true }}
                                onSuccess={() => setOpenDialog(null)}
                                className="space-y-6"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <PayFields
                                            payTypes={payTypes}
                                            current={currentPay}
                                            errors={errors}
                                        />
                                        <div className="grid gap-2">
                                            <Label htmlFor="starts_on">
                                                Starts on
                                            </Label>
                                            <Input
                                                id="starts_on"
                                                name="starts_on"
                                                type="date"
                                                className="w-44"
                                                aria-describedby="starts-hint"
                                                required
                                            />
                                            <p
                                                id="starts-hint"
                                                className="text-sm text-muted-foreground"
                                            >
                                                Hourly rates: any day.
                                                Contracted hours and overtime
                                                rates: a Monday. Salary and pay
                                                type: the 1st of a month.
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
                                            <Button disabled={processing}>
                                                Save
                                            </Button>
                                        </DialogFooter>
                                    </>
                                )}
                            </Form>
                        </DialogContent>
                    )}
                    {openDialog === 'status' && (
                        <DialogContent>
                            <DialogHeader>
                                <DialogTitle>
                                    {staff.is_active
                                        ? 'Deactivate'
                                        : 'Activate'}{' '}
                                    {staff.name}?
                                </DialogTitle>
                                <DialogDescription>
                                    {staff.is_active
                                        ? 'Their access ends straight away. Their history is kept, and you can activate them again.'
                                        : 'They can be given shifts again.'}
                                </DialogDescription>
                            </DialogHeader>
                            {staff.is_active &&
                                staff.future_shifts.length > 0 && (
                                    <div className="space-y-2 text-sm">
                                        <p className="font-medium">
                                            These future shifts will be removed:
                                        </p>
                                        <ul className="max-h-48 list-disc space-y-1 overflow-y-auto pl-5">
                                            {staff.future_shifts.map(
                                                (shift) => (
                                                    <li key={shift.id}>
                                                        {formatShortDay(
                                                            shift.day,
                                                        )}
                                                        ,{' '}
                                                        {formatTime(
                                                            shift.start,
                                                        )}{' '}
                                                        –{' '}
                                                        {formatTime(shift.end)}{' '}
                                                        at {shift.location}
                                                    </li>
                                                ),
                                            )}
                                        </ul>
                                    </div>
                                )}
                            <Form
                                {...StaffController.updateStatus.form(staff.id)}
                                options={{ preserveScroll: true }}
                                onSuccess={() => setOpenDialog(null)}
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
                    )}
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
