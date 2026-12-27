import { Form, Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import LocationsController from '@/actions/App/Modules/Business/LocationsController';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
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
import LocationFields from '@/pages/business/location-fields';
import { today } from '@/routes/attendance';
import { index } from '@/routes/locations';

type Location = {
    id: number;
    name: string;
    address: string;
    is_active: boolean;
    /** Active staff who work at no other active location. */
    only_location_of: string[];
};

export default function Locations({ locations }: { locations: Location[] }) {
    const [isAdding, setIsAdding] = useState(false);
    const [deactivating, setDeactivating] = useState<Location | null>(null);

    return (
        <>
            <Head title="Locations" />

            <div className="px-4 py-6">
                <div className="flex items-start justify-between gap-4">
                    <Heading
                        title="Locations"
                        description="The places where your staff work"
                    />
                    {locations.length > 0 && (
                        <Button onClick={() => setIsAdding(true)}>
                            Add location
                        </Button>
                    )}
                </div>

                {locations.length === 0 ? (
                    <div className="rounded-xl border border-dashed p-10 text-center">
                        <p className="mb-4 font-medium">
                            Add your first location
                        </p>
                        <Button onClick={() => setIsAdding(true)}>
                            Add location
                        </Button>
                    </div>
                ) : (
                    <ul className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                        {locations.map((location) => (
                            <li
                                key={location.id}
                                className="flex flex-col justify-between gap-4 rounded-xl border bg-card p-4"
                            >
                                <div className="min-w-0 space-y-1">
                                    <p className="flex items-center justify-between gap-2 font-medium">
                                        {location.name}
                                        {!location.is_active && (
                                            <Badge variant="secondary">
                                                Inactive
                                            </Badge>
                                        )}
                                    </p>
                                    <p className="text-sm text-muted-foreground">
                                        {location.address}
                                    </p>
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    <Button size="sm" asChild>
                                        <Link
                                            href={today(location.id)}
                                            aria-label={`Open ${location.name}`}
                                        >
                                            Open
                                        </Link>
                                    </Button>
                                    {location.is_active ? (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            aria-label={`Deactivate ${location.name}`}
                                            onClick={() =>
                                                setDeactivating(location)
                                            }
                                        >
                                            Deactivate
                                        </Button>
                                    ) : (
                                        <Form
                                            {...LocationsController.updateStatus.form(
                                                location.id,
                                            )}
                                            options={{ preserveScroll: true }}
                                        >
                                            <input
                                                type="hidden"
                                                name="is_active"
                                                value="1"
                                            />
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                aria-label={`Activate ${location.name}`}
                                            >
                                                Activate
                                            </Button>
                                        </Form>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            <Dialog open={isAdding} onOpenChange={setIsAdding}>
                <DialogContent className="max-h-[90svh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>Add location</DialogTitle>
                        <DialogDescription>
                            Staff can only clock in near the point you choose.
                        </DialogDescription>
                    </DialogHeader>
                    <Form
                        {...LocationsController.store.form()}
                        options={{ preserveScroll: true }}
                        onSuccess={() => setIsAdding(false)}
                        className="space-y-6"
                    >
                        {({ processing, errors }) => (
                            <>
                                <LocationFields errors={errors} />
                                <DialogFooter>
                                    <DialogClose asChild>
                                        <Button
                                            type="button"
                                            variant="secondary"
                                        >
                                            Cancel
                                        </Button>
                                    </DialogClose>
                                    <Button disabled={processing}>Save</Button>
                                </DialogFooter>
                            </>
                        )}
                    </Form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={deactivating !== null}
                onOpenChange={(open) => !open && setDeactivating(null)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            Deactivate {deactivating?.name}?
                        </DialogTitle>
                        <DialogDescription>
                            It stays in this list with its history, and you can
                            activate it again.
                        </DialogDescription>
                    </DialogHeader>
                    {deactivating &&
                        deactivating.only_location_of.length > 0 && (
                            <Alert>
                                <AlertTitle>
                                    Some staff work only here
                                </AlertTitle>
                                <AlertDescription>
                                    They stay active but can’t clock in until
                                    you give them another location:{' '}
                                    {deactivating.only_location_of.join(', ')}.
                                </AlertDescription>
                            </Alert>
                        )}
                    {deactivating && (
                        <Form
                            {...LocationsController.updateStatus.form(
                                deactivating.id,
                            )}
                            options={{ preserveScroll: true }}
                            onSuccess={() => setDeactivating(null)}
                        >
                            {({ processing, errors }) => (
                                <>
                                    <InputError
                                        message={errors.is_active}
                                        className="mb-4"
                                    />
                                    <DialogFooter>
                                        <input
                                            type="hidden"
                                            name="is_active"
                                            value="0"
                                        />
                                        <DialogClose asChild>
                                            <Button
                                                type="button"
                                                variant="secondary"
                                            >
                                                Cancel
                                            </Button>
                                        </DialogClose>
                                        <Button disabled={processing}>
                                            Deactivate
                                        </Button>
                                    </DialogFooter>
                                </>
                            )}
                        </Form>
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}

Locations.layout = {
    breadcrumbs: [{ title: 'Locations', href: index() }],
};
