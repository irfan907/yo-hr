import type { Auth } from '@/types/auth';
import type { CurrentLocation } from '@/types/location';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            brand: { name: string; logoUrl: string | null };
            currency: string;
            auth: Auth;
            location: CurrentLocation | null;
            /** Every active location, to switch between. */
            locationChoices: { id: number; name: string }[];
            hasTestTools: boolean;
            sidebarOpen: boolean;
            [key: string]: unknown;
        };
    }
}
