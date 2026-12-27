import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import PayTypesController from '@/actions/App/Modules/Staff/PayTypesController';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
import { useCurrentLocation } from '@/hooks/use-current-location';
import { formatAmounts, formatDay } from '@/lib/format';
import type { Amounts } from '@/lib/format';
import { index } from '@/routes/pay-types';
import type { CurrentLocation } from '@/types';

type PayType = {
    id: number;
    name: string;
    kind: string;
    kind_label: string;
    is_active: boolean;
    is_assigned: boolean;
    /** Null only for one that was never given amounts. */
    rate: Amounts | null;
    rates: (Amounts & { starts_on: string })[];
    paid_break_minutes: number;
    paid_break_rules: { starts_on: string; paid_break_minutes: number }[];
    used_by: string[];
    /** The manager looking at it is or was on it, so they can’t change it. */
    is_own: boolean;
};

/** A pay type at another location, to copy. */
type OtherPayType = {
    id: number;
    name: string;
    location: string;
    currency: string;
    rate: Amounts | null;
};

type Props = {
    payTypes: PayType[];
    elsewhere: OtherPayType[];
    kinds: { value: string; label: string; amounts: (keyof Amounts)[] }[];
    today: string;
};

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

function describeBreaks(minutes: number): string {
    return minutes === 0
        ? 'Breaks are unpaid'
        : `First ${minutes} minutes of break are paid`;
}

function PayTypeForm({
    payType,
    kinds,
    today,
    onSaved,
}: {
    payType: PayType | null;
    kinds: Props['kinds'];
    today: string;
    onSaved: () => void;
}) {
    const location = useCurrentLocation();
    const { currency } = location;
    const [kind, setKind] = useState(payType?.kind ?? kinds[0].value);
    const needed = kinds.find(({ value }) => value === kind)?.amounts ?? [];
    const [breakMinutes, setBreakMinutes] = useState(
        String(payType?.paid_break_minutes ?? 0),
    );
    const breakChanged =
        payType !== null && Number(breakMinutes) !== payType.paid_break_minutes;

    return (
        <Form
            {...(payType
                ? PayTypesController.update.form({
                      location: location.id,
                      payType: payType.id,
                  })
                : PayTypesController.store.form(location.id))}
            options={{ preserveScroll: true }}
            onSuccess={onSaved}
            className="space-y-6"
        >
            {({ processing, errors }) => (
                <>
                    <div className="grid gap-2">
                        <Label htmlFor="name">Name</Label>
                        <Input
                            id="name"
                            name="name"
                            defaultValue={payType?.name}
                            maxLength={100}
                            required
                        />
                        <InputError message={errors.name} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="kind">Kind</Label>
                        {payType?.is_assigned ? (
                            <>
                                <input
                                    type="hidden"
                                    name="kind"
                                    value={payType.kind}
                                />
                                <p className="text-sm">
                                    {payType.kind_label}
                                    <span className="text-muted-foreground">
                                        {' '}
                                        (can’t change once assigned to someone)
                                    </span>
                                </p>
                            </>
                        ) : (
                            <Select
                                name="kind"
                                value={kind}
                                onValueChange={setKind}
                            >
                                <SelectTrigger id="kind" className="w-full">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {kinds.map((kind) => (
                                        <SelectItem
                                            key={kind.value}
                                            value={kind.value}
                                        >
                                            {kind.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        )}
                        <InputError message={errors.kind} />
                    </div>

                    {amountFields
                        .filter((field) => needed.includes(field.column))
                        .map((field) => {
                            const amount = payType?.rate?.[field.column];

                            return (
                                <div key={field.name} className="grid gap-2">
                                    <Label htmlFor={field.name}>
                                        {field.label}
                                        {field.divideBy === 100 &&
                                            ` (${currency})`}
                                    </Label>
                                    <Input
                                        id={field.name}
                                        name={field.name}
                                        type="number"
                                        step="0.01"
                                        min="0.01"
                                        defaultValue={
                                            amount
                                                ? +(
                                                      amount / field.divideBy
                                                  ).toFixed(2)
                                                : ''
                                        }
                                        className="w-44"
                                        required
                                    />
                                    <InputError message={errors[field.name]} />
                                </div>
                            );
                        })}

                    {payType?.is_assigned ? (
                        <div className="grid gap-2">
                            <Label htmlFor="starts_on">
                                If you change an amount, it starts on
                            </Label>
                            <Input
                                id="starts_on"
                                name="starts_on"
                                type="date"
                                defaultValue={today}
                                aria-describedby="starts-hint"
                                className="w-44"
                                required
                            />
                            <p
                                id="starts-hint"
                                className="text-sm text-muted-foreground"
                            >
                                It changes for everyone on this pay type, and
                                earlier shifts keep the old amount. Hourly
                                rates: any day. Contracted hours and overtime
                                rates: a Monday. Salary: the 1st of a month.
                            </p>
                            <InputError message={errors.starts_on} />
                            <ul className="space-y-1 text-sm text-muted-foreground">
                                {payType.rates.map((rate) => (
                                    <li key={rate.starts_on}>
                                        From {formatDay(rate.starts_on)}:{' '}
                                        {formatAmounts(rate, currency)}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ) : (
                        payType && (
                            <input
                                type="hidden"
                                name="starts_on"
                                value={today}
                            />
                        )
                    )}

                    <div className="grid gap-2">
                        <Label htmlFor="paid_break_minutes">
                            Paid break minutes for each shift
                        </Label>
                        <Input
                            id="paid_break_minutes"
                            name="paid_break_minutes"
                            type="number"
                            min={0}
                            max={480}
                            value={breakMinutes}
                            onChange={(event) =>
                                setBreakMinutes(event.target.value)
                            }
                            aria-describedby="break-hint"
                            className="w-32"
                            required
                        />
                        <p
                            id="break-hint"
                            className="text-sm text-muted-foreground"
                        >
                            0 means all breaks are unpaid. 30 means the first 30
                            minutes are paid and any extra is not.
                        </p>
                        <InputError message={errors.paid_break_minutes} />
                    </div>

                    {payType && (
                        <div className="grid gap-2" hidden={!breakChanged}>
                            <Label htmlFor="paid_break_starts_on">
                                New break minutes start on
                            </Label>
                            <Input
                                id="paid_break_starts_on"
                                name="paid_break_starts_on"
                                type="date"
                                defaultValue={today}
                                className="w-44"
                                required
                            />
                            <p className="text-sm text-muted-foreground">
                                Earlier shifts keep the old amount.
                            </p>
                            <InputError message={errors.paid_break_starts_on} />
                        </div>
                    )}

                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="secondary">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button disabled={processing}>Save</Button>
                    </DialogFooter>
                </>
            )}
        </Form>
    );
}

/** Starts a new pay type here with the amounts another location has today. */
function CopyForm({
    elsewhere,
    onSaved,
}: {
    elsewhere: OtherPayType[];
    onSaved: () => void;
}) {
    const location = useCurrentLocation();
    const [chosenId, setChosenId] = useState('');
    const chosen = elsewhere.find(({ id }) => String(id) === chosenId);

    return (
        <Form
            {...PayTypesController.copy.form(location.id)}
            options={{ preserveScroll: true }}
            onSuccess={onSaved}
            className="space-y-6"
        >
            {({ processing, errors }) => (
                <>
                    <div className="grid gap-2">
                        <Label htmlFor="copy_pay_type_id">Pay type</Label>
                        <Select
                            name="pay_type_id"
                            value={chosenId}
                            onValueChange={setChosenId}
                            required
                        >
                            <SelectTrigger
                                id="copy_pay_type_id"
                                className="w-full"
                            >
                                <SelectValue placeholder="Choose a pay type" />
                            </SelectTrigger>
                            <SelectContent>
                                {elsewhere.map((payType) => (
                                    <SelectItem
                                        key={payType.id}
                                        value={String(payType.id)}
                                        disabled={payType.rate === null}
                                    >
                                        {payType.name}
                                        <span className="text-muted-foreground">
                                            {payType.location}
                                        </span>
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {chosen && (
                            <p className="text-sm text-muted-foreground">
                                {chosen.location}:{' '}
                                {formatAmounts(chosen.rate, chosen.currency)}
                            </p>
                        )}
                        {chosen && chosen.currency !== location.currency && (
                            <p className="text-sm">
                                {chosen.location} uses {chosen.currency} and{' '}
                                {location.name} uses {location.currency}. The
                                amounts are copied as they are, not converted.
                            </p>
                        )}
                        <InputError message={errors.pay_type_id} />
                    </div>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="secondary">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button disabled={processing || !chosen}>Copy</Button>
                    </DialogFooter>
                </>
            )}
        </Form>
    );
}

export default function PayTypes({ payTypes, elsewhere, kinds, today }: Props) {
    const location = useCurrentLocation();
    const { currency } = location;
    const [isCopying, setIsCopying] = useState(false);
    const [editing, setEditing] = useState<PayType | 'new' | null>(null);

    return (
        <>
            <Head title="Pay types" />

            <div className="px-4 py-6">
                <div className="flex flex-wrap items-start justify-between gap-x-4 max-sm:mb-4">
                    <Heading
                        title="Pay types"
                        description="What each group of staff is paid, and which breaks are paid"
                    />
                    <div className="flex flex-wrap gap-2">
                        {elsewhere.length > 0 && (
                            <Button
                                variant="outline"
                                onClick={() => setIsCopying(true)}
                            >
                                Copy from another location
                            </Button>
                        )}
                        <Button onClick={() => setEditing('new')}>
                            Add pay type
                        </Button>
                    </div>
                </div>

                {payTypes.length === 0 ? (
                    <p className="rounded-xl border border-dashed p-10 text-center font-medium">
                        Add your first pay type
                    </p>
                ) : (
                    <ul className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                        {payTypes.map((payType) => (
                            <li
                                key={payType.id}
                                className="flex flex-col justify-between gap-4 rounded-xl border bg-card p-4"
                            >
                                <div className="min-w-0 space-y-1">
                                    <p className="flex items-center justify-between gap-2 font-medium">
                                        {payType.name}
                                        {!payType.is_active && (
                                            <Badge variant="secondary">
                                                Inactive
                                            </Badge>
                                        )}
                                    </p>
                                    <p className="text-sm">
                                        {formatAmounts(payType.rate, currency)}
                                    </p>
                                    {payType.rates
                                        .filter(
                                            (rate) => rate.starts_on > today,
                                        )
                                        .map((rate) => (
                                            <p
                                                key={rate.starts_on}
                                                className="text-sm text-muted-foreground"
                                            >
                                                From {formatDay(rate.starts_on)}
                                                :{' '}
                                                {formatAmounts(rate, currency)}
                                            </p>
                                        ))}
                                    <p className="text-sm text-muted-foreground">
                                        {payType.kind_label}.{' '}
                                        {describeBreaks(
                                            payType.paid_break_minutes,
                                        )}
                                        .
                                    </p>
                                    {payType.paid_break_rules
                                        .filter(
                                            (rule) => rule.starts_on > today,
                                        )
                                        .map((rule) => (
                                            <p
                                                key={rule.starts_on}
                                                className="text-sm text-muted-foreground"
                                            >
                                                From {formatDay(rule.starts_on)}
                                                :{' '}
                                                {describeBreaks(
                                                    rule.paid_break_minutes,
                                                ).toLowerCase()}
                                            </p>
                                        ))}
                                    {payType.used_by.length > 0 && (
                                        <p className="text-sm text-muted-foreground">
                                            Used by {payType.used_by.join(', ')}
                                        </p>
                                    )}
                                    {payType.is_own && (
                                        <p className="text-sm text-muted-foreground">
                                            This is your own pay type, so the
                                            owner changes its amounts.
                                        </p>
                                    )}
                                </div>
                                <Form
                                    {...PayTypesController.updateStatus.form({
                                        location: location.id,
                                        payType: payType.id,
                                    })}
                                    options={{ preserveScroll: true }}
                                    className="space-y-2"
                                >
                                    {({ errors, processing }) => (
                                        <>
                                            <div className="flex gap-2">
                                                {!payType.is_own && (
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        aria-label={`Edit ${payType.name}`}
                                                        onClick={() =>
                                                            setEditing(payType)
                                                        }
                                                    >
                                                        Edit
                                                    </Button>
                                                )}
                                                <input
                                                    type="hidden"
                                                    name="is_active"
                                                    value={
                                                        payType.is_active
                                                            ? '0'
                                                            : '1'
                                                    }
                                                />
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    disabled={processing}
                                                >
                                                    {payType.is_active
                                                        ? 'Deactivate'
                                                        : 'Activate'}
                                                    <span className="sr-only">
                                                        {payType.name}
                                                    </span>
                                                </Button>
                                            </div>
                                            <InputError
                                                message={errors.is_active}
                                            />
                                        </>
                                    )}
                                </Form>
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            <Dialog open={isCopying} onOpenChange={setIsCopying}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Copy from another location</DialogTitle>
                        <DialogDescription>
                            {location.name} gets its own copy with today’s
                            amounts. After that the two are separate, so
                            changing one doesn’t change the other.
                        </DialogDescription>
                    </DialogHeader>
                    <CopyForm
                        elsewhere={elsewhere}
                        onSaved={() => setIsCopying(false)}
                    />
                </DialogContent>
            </Dialog>

            <Dialog
                open={editing !== null}
                onOpenChange={(open) => !open && setEditing(null)}
            >
                <DialogContent className="max-h-[90svh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>
                            {editing === 'new'
                                ? 'Add pay type'
                                : 'Edit pay type'}
                        </DialogTitle>
                        <DialogDescription>
                            Everyone on this pay type is paid these amounts.
                        </DialogDescription>
                    </DialogHeader>
                    {editing && (
                        <PayTypeForm
                            payType={editing === 'new' ? null : editing}
                            kinds={kinds}
                            today={today}
                            onSaved={() => setEditing(null)}
                        />
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}

PayTypes.layout = ({ location }: { location: CurrentLocation }) => ({
    breadcrumbs: [{ title: 'Pay types', href: index(location.id) }],
});
