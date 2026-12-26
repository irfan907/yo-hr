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
import { formatDay } from '@/lib/format';
import { index } from '@/routes/pay-types';

type PayType = {
    id: number;
    name: string;
    kind: string;
    kind_label: string;
    is_active: boolean;
    is_assigned: boolean;
    paid_break_minutes: number;
    paid_break_rules: { starts_on: string; paid_break_minutes: number }[];
    used_by: string[];
};

type Props = {
    payTypes: PayType[];
    kinds: { value: string; label: string }[];
    today: string;
};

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
    const [breakMinutes, setBreakMinutes] = useState(
        String(payType?.paid_break_minutes ?? 0),
    );
    const breakChanged =
        payType !== null && Number(breakMinutes) !== payType.paid_break_minutes;

    return (
        <Form
            {...(payType
                ? PayTypesController.update.form(payType.id)
                : PayTypesController.store.form())}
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
                                defaultValue={payType?.kind ?? kinds[0].value}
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

export default function PayTypes({ payTypes, kinds, today }: Props) {
    const [editing, setEditing] = useState<PayType | 'new' | null>(null);

    return (
        <>
            <Head title="Pay types" />

            <div className="max-w-4xl px-4 py-6">
                <div className="flex items-start justify-between gap-4">
                    <Heading
                        title="Pay types"
                        description="The rules for each way of paying people. Each person’s own amounts are on their staff record."
                    />
                    <Button onClick={() => setEditing('new')}>
                        Add pay type
                    </Button>
                </div>

                {payTypes.length === 0 ? (
                    <p className="rounded-lg border border-dashed p-10 text-center font-medium">
                        Add your first pay type
                    </p>
                ) : (
                    <ul className="divide-y rounded-lg border">
                        {payTypes.map((payType) => (
                            <li
                                key={payType.id}
                                className="flex flex-wrap items-center justify-between gap-4 p-4"
                            >
                                <div className="min-w-0 space-y-1">
                                    <p className="flex items-center gap-2 font-medium">
                                        {payType.name}
                                        {!payType.is_active && (
                                            <Badge variant="secondary">
                                                Inactive
                                            </Badge>
                                        )}
                                    </p>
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
                                </div>
                                <Form
                                    {...PayTypesController.updateStatus.form(
                                        payType.id,
                                    )}
                                    options={{ preserveScroll: true }}
                                    className="space-y-2"
                                >
                                    {({ errors, processing }) => (
                                        <>
                                            <div className="flex justify-end gap-2">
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
                                                className="max-w-xs text-right"
                                            />
                                        </>
                                    )}
                                </Form>
                            </li>
                        ))}
                    </ul>
                )}
            </div>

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
                            Rates and salaries are set on each staff record.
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

PayTypes.layout = {
    breadcrumbs: [{ title: 'Pay types', href: index() }],
};
