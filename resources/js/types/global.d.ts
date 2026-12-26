import type { Auth } from '@/types/auth';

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
            hasTestTools: boolean;
            sidebarOpen: boolean;
            [key: string]: unknown;
        };
    }
}
