import { usePage } from '@inertiajs/react';
import { AppearanceMenu } from '@/components/appearance-menu';
import { Breadcrumbs } from '@/components/breadcrumbs';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

export function AppSidebarHeader({
    breadcrumbs = [],
}: {
    breadcrumbs?: BreadcrumbItemType[];
}) {
    const { isCurrentUrl } = useCurrentUrl();
    const { location, locationChoices } = usePage().props;
    // On a main page the title below already says where you are.
    const isMainPage =
        breadcrumbs.length === 1 && isCurrentUrl(breadcrumbs[0].href);

    return (
        <header className="flex h-14 shrink-0 items-center gap-2 px-4">
            <div className="flex items-center gap-2">
                <SidebarTrigger className="-ml-1" />
                {/* On a phone the menu is hidden, so say which location this is here too. */}
                {location && locationChoices.length > 1 && (
                    <span className="text-sm font-medium md:hidden">
                        {location.name}
                    </span>
                )}
                {!isMainPage && <Breadcrumbs breadcrumbs={breadcrumbs} />}
            </div>
            <div className="ml-auto">
                <AppearanceMenu />
            </div>
        </header>
    );
}
