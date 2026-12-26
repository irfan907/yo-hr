import { Form, Head } from '@inertiajs/react';
import L from 'leaflet';
import markerIconRetina from 'leaflet/dist/images/marker-icon-2x.png';
import markerIcon from 'leaflet/dist/images/marker-icon.png';
import markerShadow from 'leaflet/dist/images/marker-shadow.png';
import 'leaflet/dist/leaflet.css';
import { useEffect, useEffectEvent, useRef, useState } from 'react';
import type { ClipboardEvent } from 'react';
import KioskController from '@/actions/App/Modules/Attendance/KioskController';
import LocationsController from '@/actions/App/Modules/Business/LocationsController';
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
import { formatDay } from '@/lib/format';
import { index } from '@/routes/locations';

type Location = {
    id: number;
    name: string;
    address: string;
    latitude: number;
    longitude: number;
    clock_in_distance_metres: number;
    is_active: boolean;
    kiosks: { id: number; set_up_on: string }[];
};

// Where the map opens before a point is chosen: the whole UK.
const UK_CENTRE: L.LatLngTuple = [54.5, -3];

function readPoint(latitude: string, longitude: string): L.LatLngTuple | null {
    const lat = Number(latitude);
    const lng = Number(longitude);

    if (latitude.trim() === '' || longitude.trim() === '') {
        return null;
    }

    return Math.abs(lat) <= 90 && Math.abs(lng) <= 180 ? [lat, lng] : null;
}

/** Click the map or drag the pin to choose the point. The circle is the clock-in distance. */
function LocationMap({
    latitude,
    longitude,
    distance,
    onChoose,
}: {
    latitude: string;
    longitude: string;
    distance: number;
    onChoose: (latitude: string, longitude: string) => void;
}) {
    const container = useRef<HTMLDivElement>(null);
    const map = useRef<L.Map | null>(null);
    const marker = useRef<L.Marker | null>(null);
    const circle = useRef<L.Circle | null>(null);
    const choose = useEffectEvent((point: L.LatLng) => {
        const { lat, lng } = point.wrap();
        onChoose(lat.toFixed(6), lng.toFixed(6));
    });

    useEffect(() => {
        if (!container.current) {
            return;
        }

        const newMap = L.map(container.current).setView(UK_CENTRE, 5);
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution:
                '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
        }).addTo(newMap);
        newMap.on('click', (event) => choose(event.latlng));
        map.current = newMap;

        return () => {
            newMap.remove();
            map.current = null;
            marker.current = null;
            circle.current = null;
        };
    }, []);

    useEffect(() => {
        const point = readPoint(latitude, longitude);

        if (!map.current || !point) {
            return;
        }

        if (!marker.current || !circle.current) {
            marker.current = L.marker(point, {
                draggable: true,
                icon: L.icon({
                    iconUrl: markerIcon,
                    iconRetinaUrl: markerIconRetina,
                    shadowUrl: markerShadow,
                    iconSize: [25, 41],
                    iconAnchor: [12, 41],
                }),
            }).addTo(map.current);
            marker.current.on('dragend', () => {
                if (marker.current) {
                    choose(marker.current.getLatLng());
                }
            });
            circle.current = L.circle(point, { radius: distance }).addTo(
                map.current,
            );
        }

        marker.current.setLatLng(point);
        circle.current.setLatLng(point).setRadius(distance);

        // Zoom in the first time; after that only move if the pin is off screen.
        if (map.current.getZoom() < 14) {
            map.current.setView(point, 16);
        } else if (!map.current.getBounds().contains(point)) {
            map.current.panTo(point);
        }
    }, [latitude, longitude, distance]);

    return (
        <div
            ref={container}
            role="application"
            aria-label="Map. Click to choose the point."
            className="isolate h-64 w-full rounded-md border"
        />
    );
}

function LocationForm({
    location,
    onSaved,
}: {
    location: Location | null;
    onSaved: () => void;
}) {
    const [latitude, setLatitude] = useState(
        location ? String(location.latitude) : '',
    );
    const [longitude, setLongitude] = useState(
        location ? String(location.longitude) : '',
    );

    const [distance, setDistance] = useState(
        String(location?.clock_in_distance_metres ?? 100),
    );

    // Google Maps copies a point as "51.5074, -0.1278", so fill both boxes.
    const pastePoint = (event: ClipboardEvent<HTMLInputElement>) => {
        const point = event.clipboardData
            .getData('text')
            .match(/^\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*$/);

        if (point) {
            event.preventDefault();
            setLatitude(point[1]);
            setLongitude(point[2]);
        }
    };

    return (
        <Form
            {...(location
                ? LocationsController.update.form(location.id)
                : LocationsController.store.form())}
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
                            defaultValue={location?.name}
                            maxLength={100}
                            required
                        />
                        <InputError message={errors.name} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="address">Address</Label>
                        <Input
                            id="address"
                            name="address"
                            defaultValue={location?.address}
                            maxLength={255}
                            required
                        />
                        <InputError message={errors.address} />
                    </div>

                    <fieldset className="grid gap-2">
                        <legend className="mb-2 text-sm font-medium">
                            Point on the map
                        </legend>
                        <p
                            id="point-hint"
                            className="text-sm text-muted-foreground"
                        >
                            Click the entrance on the map, or paste a point
                            copied from Google Maps into either box.
                        </p>
                        <div className="grid grid-cols-2 gap-2">
                            <Input
                                name="latitude"
                                aria-label="Latitude"
                                aria-describedby="point-hint"
                                placeholder="Latitude"
                                value={latitude}
                                onChange={(event) =>
                                    setLatitude(event.target.value)
                                }
                                onPaste={pastePoint}
                                required
                            />
                            <Input
                                name="longitude"
                                aria-label="Longitude"
                                aria-describedby="point-hint"
                                placeholder="Longitude"
                                value={longitude}
                                onChange={(event) =>
                                    setLongitude(event.target.value)
                                }
                                onPaste={pastePoint}
                                required
                            />
                        </div>
                        <InputError message={errors.latitude} />
                        <InputError message={errors.longitude} />
                        <LocationMap
                            latitude={latitude}
                            longitude={longitude}
                            distance={Number(distance) || 0}
                            onChoose={(newLatitude, newLongitude) => {
                                setLatitude(newLatitude);
                                setLongitude(newLongitude);
                            }}
                        />
                    </fieldset>

                    <div className="grid gap-2">
                        <Label htmlFor="clock_in_distance_metres">
                            Clock-in distance (metres)
                        </Label>
                        <Input
                            id="clock_in_distance_metres"
                            name="clock_in_distance_metres"
                            type="number"
                            min={10}
                            max={5000}
                            value={distance}
                            onChange={(event) =>
                                setDistance(event.target.value)
                            }
                            aria-describedby="distance-hint"
                            className="w-32"
                            required
                        />
                        <p
                            id="distance-hint"
                            className="text-sm text-muted-foreground"
                        >
                            How close staff must be to clock in or out
                        </p>
                        <InputError message={errors.clock_in_distance_metres} />
                    </div>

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

export default function Locations({ locations }: { locations: Location[] }) {
    // 'new' is the add form; a location is being edited.
    const [editing, setEditing] = useState<Location | 'new' | null>(null);
    const [deactivating, setDeactivating] = useState<Location | null>(null);
    const [kioskFor, setKioskFor] = useState<Location | null>(null);

    return (
        <>
            <Head title="Locations" />

            <div className="max-w-4xl px-4 py-6">
                <div className="flex items-start justify-between gap-4">
                    <Heading
                        title="Locations"
                        description="The places where your staff work"
                    />
                    {locations.length > 0 && (
                        <Button onClick={() => setEditing('new')}>
                            Add location
                        </Button>
                    )}
                </div>

                {locations.length === 0 ? (
                    <div className="rounded-lg border border-dashed p-10 text-center">
                        <p className="mb-4 font-medium">
                            Add your first location
                        </p>
                        <Button onClick={() => setEditing('new')}>
                            Add location
                        </Button>
                    </div>
                ) : (
                    <ul className="divide-y rounded-lg border">
                        {locations.map((location) => (
                            <li
                                key={location.id}
                                className="flex flex-wrap items-center justify-between gap-4 p-4"
                            >
                                <div className="min-w-0 space-y-1">
                                    <p className="flex items-center gap-2 font-medium">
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
                                    <p className="text-sm text-muted-foreground">
                                        Clock in within{' '}
                                        {location.clock_in_distance_metres}{' '}
                                        metres
                                    </p>
                                    {location.kiosks.map((kiosk) => (
                                        <Form
                                            key={kiosk.id}
                                            {...KioskController.destroy.form(
                                                kiosk.id,
                                            )}
                                            options={{ preserveScroll: true }}
                                            className="flex items-center gap-2 text-sm"
                                        >
                                            Kiosk set up{' '}
                                            {formatDay(kiosk.set_up_on)}
                                            <Button
                                                variant="link"
                                                size="sm"
                                                className="h-auto p-0"
                                                aria-label={`Remove the kiosk at ${location.name}`}
                                            >
                                                Remove
                                            </Button>
                                        </Form>
                                    ))}
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    {location.is_active && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            aria-label={`Use this device as a kiosk at ${location.name}`}
                                            onClick={() =>
                                                setKioskFor(location)
                                            }
                                        >
                                            Use as kiosk
                                        </Button>
                                    )}
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        aria-label={`Edit ${location.name}`}
                                        onClick={() => setEditing(location)}
                                    >
                                        Edit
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

            <Dialog
                open={editing !== null}
                onOpenChange={(open) => !open && setEditing(null)}
            >
                <DialogContent className="max-h-[90svh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>
                            {editing === 'new'
                                ? 'Add location'
                                : 'Edit location'}
                        </DialogTitle>
                        <DialogDescription>
                            Staff can only clock in near the point you choose.
                        </DialogDescription>
                    </DialogHeader>
                    {editing && (
                        <LocationForm
                            location={editing === 'new' ? null : editing}
                            onSaved={() => setEditing(null)}
                        />
                    )}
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

            <Dialog
                open={kioskFor !== null}
                onOpenChange={(open) => !open && setKioskFor(null)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            Use this device as a kiosk at {kioskFor?.name}?
                        </DialogTitle>
                        <DialogDescription>
                            Do this on the work tablet. Staff can then clock in
                            on it with a PIN, which you create on their staff
                            page. You’ll be signed out here, so don’t let the
                            browser save your password.
                        </DialogDescription>
                    </DialogHeader>
                    {kioskFor && (
                        <Form {...KioskController.store.form(kioskFor.id)}>
                            {({ processing, errors }) => (
                                <>
                                    <InputError
                                        message={errors.kiosk}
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
                                            Use as kiosk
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
