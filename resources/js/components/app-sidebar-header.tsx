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
    // On a main page the title below already says where you are.
    const isMainPage =
        breadcrumbs.length === 1 && isCurrentUrl(breadcrumbs[0].href);

    return (
        <header className="flex h-14 shrink-0 items-center gap-2 px-4">
            <div className="flex items-center gap-2">
                <SidebarTrigger className="-ml-1" />
                {!isMainPage && <Breadcrumbs breadcrumbs={breadcrumbs} />}
            </div>
            <div className="ml-auto">
                <AppearanceMenu />
            </div>
        </header>
    );
}
