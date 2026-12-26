import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import PayController from '@/actions/App/Modules/Pay/PayController';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import PeriodNav from '@/components/period-nav';
import type { Period } from '@/components/period-nav';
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
} from '@/lib/format';
import { index as attendance } from '@/routes/attendance';
import { exportMethod as exportPay, index } from '@/routes/pay';
import { show as showRecord } from '@/routes/records';

type Row = {
    staff_id: number;
    staff: string;
    pay_type: string;
    kind: 'hourly' | 'fixed_salary' | 'salary_overtime';
    counted_minutes: number;
    overtime_minutes: number;
    hourly_rate_pence: number | null;
    yearly_salary_pence: number | null;
    overtime_rate_pence: number | null;
    salary_pence: number | null;
    overtime_pay_pence: number;
    total_pence: number;
};

type OvertimeWeek = {
    staff_id: number;
    staff: string;
    starts_on: string;
    counted_minutes: number;
    contracted_minutes: number | null;
    worked_minutes: number | null;
    shortfall_minutes: number;
    max_minutes: number;
    approved_minutes: number | null;
    /** The pay type changed that week, so the owner enters the overtime. */
    needs_entry: boolean;
    can_approve: boolean;
};

type PartMonth = {
    staff_id: number;
    staff: string;
    amount_pence: number | null;
    reason: string;
};

type Props = {
    period: Period;
    rows: Row[];
    overtime: OvertimeWeek[];
    part_months: PartMonth[];
    warnings: { staff: string; message: string; record_id: number | null }[];
    total_pence: number;
    has_ended: boolean;
    finalised_on: string | null;
};

function OvertimeRow({ week }: { week: OvertimeWeek }) {
    const [isEditing, setIsEditing] = useState(false);
    const start = week.approved_minutes ?? week.worked_minutes ?? 0;
    const [hours, setHours] = useState(String(Math.floor(start / 60)));
    const [minutes, setMinutes] = useState(String(start % 60));
    const [error, setError] = useState<string>();

    const isDecided = week.approved_minutes !== null;
    const hasOvertime = week.needs_entry
        ? week.counted_minutes > 0
        : (week.worked_minutes ?? 0) > 0;

    const approve = (total: number) =>
        router.put(
            PayController.approveOvertime(week.staff_id).url,
            { week: week.starts_on, minutes: total },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setIsEditing(false);
                    setError(undefined);
                },
                onError: (errors) => setError(Object.values(errors)[0]),
            },
        );

    return (
        <li className="flex flex-wrap items-center gap-x-4 gap-y-2 border-b px-4 py-3 last:border-b-0">
            <div className="w-40">
                <p className="font-medium">{week.staff}</p>
                <p className="text-muted-foreground">
                    Week of {formatShortDay(week.starts_on)}
                </p>
            </div>
            <div className="min-w-48 flex-1">
                <p>
                    {formatMinutes(week.counted_minutes)} counted
                    {week.contracted_minutes !== null &&
                        ` of ${formatMinutes(week.contracted_minutes)} contracted`}
                </p>
                <p className="text-muted-foreground">
                    {week.needs_entry
                        ? 'The pay type changed this week. Enter any overtime.'
                        : hasOvertime
                          ? `${formatMinutes(week.worked_minutes ?? 0)} overtime`
                          : `${formatMinutes(week.shortfall_minutes)} under`}
                    {isDecided &&
                        `, ${week.approved_minutes ? formatMinutes(week.approved_minutes) : 'none'} approved`}
                </p>
                <InputError message={error} />
            </div>
            {hasOvertime && !week.can_approve && !isDecided && (
                <p className="text-muted-foreground">
                    Approve the week’s records first
                </p>
            )}
            {hasOvertime && week.can_approve && (!isDecided || isEditing) && (
                <form
                    className="flex flex-wrap items-center gap-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        approve(Number(hours) * 60 + Number(minutes));
                    }}
                >
                    <Input
                        type="number"
                        min={0}
                        className="w-18"
                        aria-label={`Overtime hours for ${week.staff}`}
                        value={hours}
                        onChange={(event) => setHours(event.target.value)}
                        required
                    />
                    h
                    <Input
                        type="number"
                        min={0}
                        max={59}
                        className="w-18"
                        aria-label={`Overtime minutes for ${week.staff}`}
                        value={minutes}
                        onChange={(event) => setMinutes(event.target.value)}
                        required
                    />
                    m<Button size="sm">Approve</Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() => approve(0)}
                    >
                        None
                    </Button>
                </form>
            )}
            {hasOvertime && isDecided && !isEditing && week.can_approve && (
                <Button
                    size="sm"
                    variant="outline"
                    onClick={() => setIsEditing(true)}
                >
                    Change
                </Button>
            )}
        </li>
    );
}

function PartMonthRow({ month, person }: { month: string; person: PartMonth }) {
    const form = useForm({
        month,
        amount:
            person.amount_pence === null
                ? ''
                : (person.amount_pence / 100).toFixed(2),
    });

    return (
        <li className="border-b px-4 py-3 last:border-b-0">
            <form
                className="flex flex-wrap items-center gap-x-4 gap-y-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.submit(
                        PayController.updatePartMonth(person.staff_id),
                        {
                            preserveScroll: true,
                        },
                    );
                }}
            >
                <div className="flex-1">
                    <p className="font-medium">{person.staff}</p>
                    <p className="text-muted-foreground">{person.reason}</p>
                    <InputError message={form.errors.amount} />
                </div>
                <Input
                    type="number"
                    step="0.01"
                    min={0}
                    className="w-32"
                    aria-label={`Salary for ${person.staff} this month`}
                    value={form.data.amount}
                    onChange={(event) =>
                        form.setData('amount', event.target.value)
                    }
                    required
                />
                <Button size="sm" disabled={form.processing}>
                    Save
                </Button>
            </form>
        </li>
    );
}

export default function Pay({
    period,
    rows,
    overtime,
    part_months: partMonths,
    warnings,
    total_pence: total,
    has_ended: hasEnded,
    finalised_on: finalisedOn,
}: Props) {
    const { currency } = usePage().props;
    const money = (pence: number) => formatMoney(pence, currency);
    const isMonth = period.type === 'month';
    const [isExporting, setIsExporting] = useState(false);
    const [isFinalising, setIsFinalising] = useState(false);
    const [finaliseError, setFinaliseError] = useState<string>();
    const exportUrl = exportPay({
        query: { period: period.type, date: period.from },
    }).url;
    const urlFor = (type: string, date: string) =>
        index({ query: { period: type, date } }).url;

    const rate = (row: Row) => {
        if (row.hourly_rate_pence !== null) {
            return `${money(row.hourly_rate_pence)} an hour`;
        }

        return `${money(row.yearly_salary_pence ?? 0)} a year`;
    };

    return (
        <>
            <Head title="Hours and pay" />

            <div className="px-4 py-6">
                <div className="flex flex-wrap items-start justify-between gap-x-4">
                    <Heading
                        title="Hours and pay"
                        description="Gross pay before tax, from approved records only"
                    />
                    {warnings.length > 0 ? (
                        <Button onClick={() => setIsExporting(true)}>
                            Export
                        </Button>
                    ) : (
                        <Button asChild>
                            <a href={exportUrl}>Export</a>
                        </Button>
                    )}
                </div>

                <div className="mb-6 flex flex-wrap items-center gap-2">
                    <PeriodNav
                        period={period}
                        urlFor={(date) => urlFor(period.type, date)}
                    />
                    <Select
                        value={period.type}
                        onValueChange={(type) =>
                            router.get(urlFor(type, period.from))
                        }
                    >
                        <SelectTrigger
                            aria-label="Period"
                            className="sm:ml-auto"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="week">Week</SelectItem>
                            <SelectItem value="month">Month</SelectItem>
                        </SelectContent>
                    </Select>
                </div>

                <div className="space-y-8 text-sm">
                    {warnings.length > 0 && (
                        <section aria-labelledby="left-out">
                            <h2
                                id="left-out"
                                className="mb-3 text-base font-medium"
                            >
                                Left out of these totals
                            </h2>
                            <ul className="rounded-lg border">
                                {warnings.map((warning, position) => (
                                    <li
                                        key={position}
                                        className="flex flex-wrap gap-x-4 border-b px-4 py-3 last:border-b-0"
                                    >
                                        <span className="w-40 font-medium">
                                            {warning.staff}
                                        </span>
                                        <span className="flex-1">
                                            {warning.message}
                                        </span>
                                        {warning.record_id && (
                                            <Link
                                                href={showRecord(
                                                    warning.record_id,
                                                )}
                                                className="underline underline-offset-4"
                                            >
                                                Open
                                            </Link>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}

                    {overtime.length > 0 && (
                        <section aria-labelledby="overtime">
                            <h2
                                id="overtime"
                                className="mb-3 text-base font-medium"
                            >
                                Overtime
                            </h2>
                            <ul className="rounded-lg border">
                                {overtime.map((week) => (
                                    <OvertimeRow
                                        key={`${week.staff_id}-${week.starts_on}-${week.approved_minutes}-${week.worked_minutes}`}
                                        week={week}
                                    />
                                ))}
                            </ul>
                        </section>
                    )}

                    {partMonths.length > 0 && (
                        <section aria-labelledby="part-months">
                            <h2
                                id="part-months"
                                className="mb-3 text-base font-medium"
                            >
                                Salary for part of a month
                            </h2>
                            <ul className="rounded-lg border">
                                {partMonths.map((person) => (
                                    <PartMonthRow
                                        key={`${person.staff_id}-${period.from}`}
                                        month={period.from}
                                        person={person}
                                    />
                                ))}
                            </ul>
                        </section>
                    )}

                    <section aria-labelledby="totals">
                        <h2 id="totals" className="mb-3 text-base font-medium">
                            Totals
                        </h2>
                        {rows.length === 0 ? (
                            <p className="rounded-lg border border-dashed p-8 text-center font-medium">
                                No approved hours this {period.type}
                            </p>
                        ) : (
                            <div className="overflow-x-auto rounded-lg border">
                                <table className="w-full min-w-[52rem] tabular-nums">
                                    <thead>
                                        <tr className="border-b text-right [&>th]:p-3 [&>th]:font-medium">
                                            <th
                                                scope="col"
                                                className="text-left"
                                            >
                                                Person
                                            </th>
                                            <th
                                                scope="col"
                                                className="text-left"
                                            >
                                                Rate or salary
                                            </th>
                                            <th scope="col">Counted hours</th>
                                            <th scope="col">Overtime</th>
                                            <th scope="col">Overtime pay</th>
                                            {isMonth && (
                                                <th scope="col">Salary</th>
                                            )}
                                            <th scope="col">Total</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((row, position) => (
                                            <tr
                                                key={position}
                                                className="border-b text-right align-top [&>td]:p-3"
                                            >
                                                <td className="text-left">
                                                    <span className="font-medium">
                                                        {row.staff}
                                                    </span>
                                                    <span className="block text-muted-foreground">
                                                        {row.pay_type}
                                                    </span>
                                                </td>
                                                <td className="text-left">
                                                    {rate(row)}
                                                </td>
                                                <td>
                                                    {formatMinutes(
                                                        row.counted_minutes,
                                                    )}
                                                </td>
                                                <td>
                                                    {row.overtime_minutes > 0 &&
                                                        formatMinutes(
                                                            row.overtime_minutes,
                                                        )}
                                                </td>
                                                <td>
                                                    {row.overtime_pay_pence >
                                                        0 &&
                                                        money(
                                                            row.overtime_pay_pence,
                                                        )}
                                                </td>
                                                {isMonth && (
                                                    <td>
                                                        {row.salary_pence !==
                                                            null &&
                                                            money(
                                                                row.salary_pence,
                                                            )}
                                                    </td>
                                                )}
                                                <td className="font-medium">
                                                    {money(row.total_pence)}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                    <tfoot>
                                        <tr className="text-right font-medium [&>*]:p-3">
                                            <th
                                                scope="row"
                                                colSpan={isMonth ? 6 : 5}
                                                className="text-left font-medium"
                                            >
                                                Total
                                            </th>
                                            <td>{money(total)}</td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        )}
                        {!isMonth &&
                            rows.some(({ kind }) => kind !== 'hourly') && (
                                <p className="mt-2 text-muted-foreground">
                                    A week doesn’t include monthly salaries.
                                </p>
                            )}
                    </section>

                    <section aria-labelledby="finalise">
                        <h2
                            id="finalise"
                            className="mb-1 text-base font-medium"
                        >
                            Finalise payroll
                        </h2>
                        <p className="mb-3 text-muted-foreground">
                            {finalisedOn
                                ? `Finalised on ${formatDay(finalisedOn)}. Its kiosk photos are deleted.`
                                : !hasEnded
                                  ? `You can do this once the ${period.type} is over.`
                                  : warnings.length > 0
                                    ? 'Sort out everything left out of these totals first.'
                                    : `Do this once everyone is paid. It deletes this ${period.type}’s kiosk photos.`}
                        </p>
                        {!finalisedOn && (
                            <Button
                                variant="outline"
                                disabled={!hasEnded || warnings.length > 0}
                                onClick={() => setIsFinalising(true)}
                            >
                                Finalise payroll
                            </Button>
                        )}
                    </section>
                </div>
            </div>

            <Dialog open={isExporting} onOpenChange={setIsExporting}>
                <DialogContent className="max-h-[90svh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>
                            {warnings.length === 1
                                ? '1 thing is left out'
                                : `${warnings.length} things are left out`}
                        </DialogTitle>
                        <DialogDescription>
                            The totals don’t include these. The spreadsheet
                            lists them on their own sheet.
                        </DialogDescription>
                    </DialogHeader>
                    <ul className="list-disc space-y-1 pl-5 text-sm">
                        {warnings.map((warning, position) => (
                            <li key={position}>
                                {warning.staff}, {warning.message}
                            </li>
                        ))}
                    </ul>
                    <DialogFooter>
                        <Button
                            variant="outline"
                            onClick={() => setIsExporting(false)}
                        >
                            Go back
                        </Button>
                        <Button asChild onClick={() => setIsExporting(false)}>
                            <a href={exportUrl}>Export anyway</a>
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={isFinalising} onOpenChange={setIsFinalising}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            Finalise payroll for this {period.type}?
                        </DialogTitle>
                        <DialogDescription>
                            Every kiosk photo from this {period.type} is deleted
                            for good. Hours and pay stay as they are.
                        </DialogDescription>
                    </DialogHeader>
                    <InputError message={finaliseError} />
                    <DialogFooter>
                        <Button
                            variant="outline"
                            onClick={() => setIsFinalising(false)}
                        >
                            Go back
                        </Button>
                        <Button
                            onClick={() =>
                                router.post(
                                    PayController.finalise().url,
                                    {
                                        period: period.type,
                                        date: period.from,
                                    },
                                    {
                                        preserveScroll: true,
                                        onSuccess: () => setIsFinalising(false),
                                        onError: (errors) =>
                                            setFinaliseError(errors.finalise),
                                    },
                                )
                            }
                        >
                            Finalise and delete photos
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

Pay.layout = {
    breadcrumbs: [
        { title: 'Attendance', href: attendance() },
        { title: 'Hours and pay', href: index() },
    ],
};
