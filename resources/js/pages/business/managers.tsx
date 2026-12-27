import { Form, Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import ManagersController from '@/actions/App/Modules/Business/ManagersController';
import { SentInvite } from '@/components/copy-link';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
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
import { index as locationsIndex } from '@/routes/locations';
import { index } from '@/routes/managers';

type Manager = {
    id: number;
    name: string;
    email: string;
    can_manage_pay: boolean;
    auto_approves_own_hours: boolean;
    /** Their own staff record, if they also work shifts. */
    staff_id: number | null;
    location_ids: number[];
    invite_status: string;
};

type Props = {
    managers: Manager[];
    locations: { id: number; name: string; is_active: boolean }[];
    /** Active staff only. */
    staff: { id: number; name: string; email: string }[];
};

type Invite = { email: string; link: string };

function locationName({ name, is_active }: Props['locations'][number]): string {
    return is_active ? name : `${name} (inactive)`;
}

function ManagerForm({
    manager,
    managers,
    locations,
    staff,
    onSaved,
    onInvited,
}: Props & {
    manager: Manager | null;
    onSaved: () => void;
    onInvited: (invite: Invite) => void;
}) {
    const [email, setEmail] = useState(manager?.email ?? '');
    // Null until someone chooses, so it can follow the email.
    const [chosenStaffId, setChosenStaffId] = useState<string | null>(null);
    // A staff record belongs to one manager at most.
    const freeStaff = staff.filter(
        ({ id }) =>
            !managers.some(
                (other) => other.staff_id === id && other.id !== manager?.id,
            ),
    );
    const sameEmail = freeStaff.find(
        (person) => person.email.toLowerCase() === email.trim().toLowerCase(),
    );
    const staffId =
        chosenStaffId ?? String(manager?.staff_id ?? sameEmail?.id ?? 'none');

    return (
        <Form
            {...(manager
                ? ManagersController.update.form(manager.id)
                : ManagersController.store.form())}
            options={{ preserveScroll: true }}
            onSuccess={onSaved}
            onFlash={(flash) =>
                flash.inviteLink &&
                onInvited({ email, link: flash.inviteLink as string })
            }
            className="space-y-6"
        >
            {({ processing, errors }) => (
                <>
                    <div className="grid gap-2">
                        <Label htmlFor="name">Name</Label>
                        <Input
                            id="name"
                            name="name"
                            defaultValue={manager?.name}
                            maxLength={255}
                            required
                        />
                        <InputError message={errors.name} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="email">Email</Label>
                        <Input
                            id="email"
                            name="email"
                            type="email"
                            value={email}
                            onChange={(event) => setEmail(event.target.value)}
                            maxLength={255}
                            required
                        />
                        <InputError message={errors.email} />
                    </div>

                    <fieldset className="grid gap-3">
                        <legend className="mb-3 text-sm font-medium">
                            Locations they manage
                        </legend>
                        {locations.map((location) => (
                            <div
                                key={location.id}
                                className="flex items-center gap-3"
                            >
                                <Checkbox
                                    id={`location-${location.id}`}
                                    name="location_ids[]"
                                    value={String(location.id)}
                                    defaultChecked={manager?.location_ids.includes(
                                        location.id,
                                    )}
                                />
                                <Label htmlFor={`location-${location.id}`}>
                                    {locationName(location)}
                                </Label>
                            </div>
                        ))}
                        {manager && (
                            <p className="text-sm text-muted-foreground">
                                Untick every location to end their access.
                            </p>
                        )}
                        <InputError message={errors.location_ids} />
                    </fieldset>

                    <div className="flex items-start gap-3">
                        {/* Sent when the box isn’t ticked. */}
                        <input type="hidden" name="can_manage_pay" value="0" />
                        <Checkbox
                            id="can_manage_pay"
                            name="can_manage_pay"
                            value="1"
                            className="mt-0.5"
                            defaultChecked={manager?.can_manage_pay}
                            aria-describedby="pay-hint"
                        />
                        <div className="space-y-1">
                            <Label htmlFor="can_manage_pay">
                                Can manage pay
                            </Label>
                            <p
                                id="pay-hint"
                                className="text-sm text-muted-foreground"
                            >
                                They see and change pay types, overtime and
                                payroll at these locations. Without it, they
                                can’t see what anyone is paid.
                            </p>
                            <InputError message={errors.can_manage_pay} />
                        </div>
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="staff_id">
                            Their own staff record (optional)
                        </Label>
                        <input
                            type="hidden"
                            name="staff_id"
                            value={staffId === 'none' ? '' : staffId}
                        />
                        <Select
                            value={staffId}
                            onValueChange={setChosenStaffId}
                        >
                            <SelectTrigger
                                id="staff_id"
                                className="w-full"
                                aria-describedby="staff-hint"
                            >
                                <SelectValue placeholder="An inactive staff member" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="none">
                                    They don’t work shifts
                                </SelectItem>
                                {freeStaff.map(({ id, name }) => (
                                    <SelectItem key={id} value={String(id)}>
                                        {name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <p
                            id="staff-hint"
                            className="text-sm text-muted-foreground"
                        >
                            Choose it if they also work shifts, so they can’t
                            approve their own hours or change their own pay.
                        </p>
                        <InputError message={errors.staff_id} />
                    </div>

                    <div className="flex items-start gap-3">
                        <input
                            type="hidden"
                            name="auto_approves_own_hours"
                            value="0"
                        />
                        <Checkbox
                            id="auto_approves_own_hours"
                            name="auto_approves_own_hours"
                            value="1"
                            className="mt-0.5"
                            defaultChecked={manager?.auto_approves_own_hours}
                            aria-describedby="own-hours-hint"
                        />
                        <div className="space-y-1">
                            <Label htmlFor="auto_approves_own_hours">
                                Approve their own hours automatically
                            </Label>
                            <p
                                id="own-hours-hint"
                                className="text-sm text-muted-foreground"
                            >
                                Only where a location’s automatic approval is
                                on. Without this, their own hours always wait
                                for someone else to approve them.
                            </p>
                            <InputError
                                message={errors.auto_approves_own_hours}
                            />
                        </div>
                    </div>

                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="secondary">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button disabled={processing}>
                            {manager ? 'Save' : 'Add and send invite'}
                        </Button>
                    </DialogFooter>
                </>
            )}
        </Form>
    );
}

export default function Managers({ managers, locations, staff }: Props) {
    const [editing, setEditing] = useState<Manager | 'new' | null>(null);
    const [invite, setInvite] = useState<Invite | null>(null);
    const [isSending, setIsSending] = useState(false);
    const [error, setError] = useState<string>();

    const resend = (manager: Manager) =>
        router.post(
            ManagersController.invite(manager.id).url,
            {},
            {
                preserveScroll: true,
                onStart: () => {
                    setIsSending(true);
                    setError(undefined);
                },
                onFinish: () => setIsSending(false),
                onFlash: (flash) =>
                    flash.inviteLink &&
                    setInvite({
                        email: manager.email,
                        link: flash.inviteLink as string,
                    }),
                onError: (errors) => setError(errors.invite),
            },
        );

    return (
        <>
            <Head title="Managers" />

            <div className="px-4 py-6">
                <div className="flex items-start justify-between gap-4">
                    <Heading
                        title="Managers"
                        description="People who log in here to run one or more locations"
                    />
                    {locations.length > 0 && (
                        <Button onClick={() => setEditing('new')}>
                            Add manager
                        </Button>
                    )}
                </div>

                <InputError message={error} className="mb-4" />
                {invite && (
                    <div className="mb-4 max-w-2xl rounded-xl border bg-card p-5">
                        <SentInvite {...invite} />
                    </div>
                )}

                {locations.length === 0 ? (
                    <div className="rounded-xl border border-dashed p-10 text-center">
                        <p className="mb-4 font-medium">
                            A manager needs a location to manage
                        </p>
                        <Button asChild>
                            <Link href={locationsIndex()}>Add a location</Link>
                        </Button>
                    </div>
                ) : managers.length === 0 ? (
                    <p className="rounded-xl border border-dashed p-10 text-center font-medium">
                        No managers yet. You run every location yourself.
                    </p>
                ) : (
                    <ul className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                        {managers.map((manager) => (
                            <li
                                key={manager.id}
                                className="flex flex-col justify-between gap-4 rounded-xl border bg-card p-4 text-sm"
                            >
                                <div className="min-w-0 space-y-1">
                                    <p className="flex items-center justify-between gap-2 text-base font-medium">
                                        {manager.name}
                                        {manager.location_ids.length === 0 && (
                                            <Badge variant="secondary">
                                                No access
                                            </Badge>
                                        )}
                                    </p>
                                    <p className="truncate text-muted-foreground">
                                        {manager.email}
                                    </p>
                                    <p>
                                        {locations
                                            .filter(({ id }) =>
                                                manager.location_ids.includes(
                                                    id,
                                                ),
                                            )
                                            .map(locationName)
                                            .join(', ')}
                                    </p>
                                    {manager.can_manage_pay && (
                                        <p>Can manage pay</p>
                                    )}
                                    {manager.auto_approves_own_hours && (
                                        <p>Own hours approved automatically</p>
                                    )}
                                    <p className="text-muted-foreground">
                                        {manager.invite_status}
                                    </p>
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        aria-label={`Edit ${manager.name}`}
                                        onClick={() => setEditing(manager)}
                                    >
                                        Edit
                                    </Button>
                                    {manager.invite_status !== 'Joined' && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            aria-label={`Send a new invite to ${manager.name}`}
                                            disabled={isSending}
                                            onClick={() => resend(manager)}
                                        >
                                            Send a new invite
                                        </Button>
                                    )}
                                </div>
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
                            {editing === 'new' ? 'Add manager' : 'Edit manager'}
                        </DialogTitle>
                        <DialogDescription>
                            {editing === 'new'
                                ? 'They get an email to choose their own password.'
                                : 'Changes apply straight away.'}
                        </DialogDescription>
                    </DialogHeader>
                    {editing && (
                        <ManagerForm
                            manager={editing === 'new' ? null : editing}
                            managers={managers}
                            locations={locations}
                            staff={staff}
                            onSaved={() => setEditing(null)}
                            onInvited={setInvite}
                        />
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}

Managers.layout = {
    breadcrumbs: [{ title: 'Managers', href: index() }],
};
