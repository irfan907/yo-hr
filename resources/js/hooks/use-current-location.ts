import { usePage } from '@inertiajs/react';
import type { CurrentLocation } from '@/types';

/** The location in the page's address. Only for pages inside a location. */
export function useCurrentLocation(): CurrentLocation {
    const { location } = usePage().props;

    if (!location) {
        throw new Error('This page has no location in its address.');
    }

    return location;
}
