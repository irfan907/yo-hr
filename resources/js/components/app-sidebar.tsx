import { Link } from '@inertiajs/react';
import { Banknote, CalendarDays, MapPin, Settings, Users } from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { edit } from '@/routes/business-settings';
import { index as locations } from '@/routes/locations';
import { index as payTypes } from '@/routes/pay-types';
import { index as rota } from '@/routes/rota';
import { index as staff } from '@/routes/staff';
import type { NavItem } from '@/types';

const mainNavItems: NavItem[] = [
    {
        title: 'Rota',
        href: rota(),
        icon: CalendarDays,
    },
    {
        title: 'Locations',
        href: locations(),
        icon: MapPin,
    },
    {
        title: 'Pay types',
        href: payTypes(),
        icon: Banknote,
    },
    {
        title: 'Staff',
        href: staff(),
        icon: Users,
    },
    {
        title: 'Settings',
        href: edit(),
        icon: Settings,
    },
];

export function AppSidebar() {
    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={edit()} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={mainNavItems} />
            </SidebarContent>

            <SidebarFooter>
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
