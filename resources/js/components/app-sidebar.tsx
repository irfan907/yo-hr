import { Link, usePage } from '@inertiajs/react';
import {
    Banknote,
    CalendarDays,
    ClipboardCheck,
    FlaskConical,
    MapPin,
    Settings,
    Sun,
    Users,
    Wallet,
} from 'lucide-react';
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
import { index as attendance } from '@/routes/attendance';
import { home } from '@/routes';
import { edit } from '@/routes/business-settings';
import { index as locations } from '@/routes/locations';
import { index as pay } from '@/routes/pay';
import { index as payTypes } from '@/routes/pay-types';
import { index as rota } from '@/routes/rota';
import { index as staff } from '@/routes/staff';
import { edit as testTools } from '@/routes/test-tools';
import type { NavItem } from '@/types';

const dailyItems: NavItem[] = [
    { title: 'Today', href: home(), icon: Sun },
    { title: 'Rota', href: rota(), icon: CalendarDays },
    { title: 'Attendance', href: attendance(), icon: ClipboardCheck },
    { title: 'Hours and pay', href: pay(), icon: Wallet },
];

const setupItems: NavItem[] = [
    { title: 'Staff', href: staff(), icon: Users },
    { title: 'Locations', href: locations(), icon: MapPin },
    { title: 'Pay types', href: payTypes(), icon: Banknote },
];

const testToolsItem: NavItem = {
    title: 'Test tools',
    href: testTools(),
    icon: FlaskConical,
};

export function AppSidebar() {
    const { props, url } = usePage();
    const { hasTestTools } = props;
    const settingsItem: NavItem = {
        title: 'Settings',
        href: edit(),
        icon: Settings,
        // Its Profile and Password tabs have their own addresses.
        isActive: url.startsWith('/admin/settings/'),
    };

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={home()} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={dailyItems} />
                <NavMain label="Set up" items={setupItems} />
            </SidebarContent>

            <SidebarFooter>
                <NavMain
                    className="p-0"
                    items={
                        hasTestTools
                            ? [testToolsItem, settingsItem]
                            : [settingsItem]
                    }
                />
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
