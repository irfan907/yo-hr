import { Link, usePage } from '@inertiajs/react';
import {
    Banknote,
    CalendarDays,
    ClipboardCheck,
    FlaskConical,
    History,
    MapPin,
    Settings,
    SlidersHorizontal,
    Sun,
    UserCog,
    Users,
    Wallet,
} from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { LocationSwitcher } from '@/components/location-switcher';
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
import { index as attendance, today } from '@/routes/attendance';
import { home } from '@/routes';
import { edit as editBusiness } from '@/routes/business-settings';
import {
    edit as editLocation,
    history,
    index as locations,
} from '@/routes/locations';
import { index as managers } from '@/routes/managers';
import { index as pay } from '@/routes/pay';
import { index as payTypes } from '@/routes/pay-types';
import { edit as editProfile } from '@/routes/profile';
import { index as rota } from '@/routes/rota';
import { index as staff } from '@/routes/staff';
import { edit as testTools } from '@/routes/test-tools';
import type { NavItem } from '@/types';

/** What a location has of its own. */
function locationItems(id: number, canManagePay: boolean): NavItem[] {
    return [
        { title: 'Today', href: today(id), icon: Sun },
        { title: 'Rota', href: rota(id), icon: CalendarDays },
        { title: 'Attendance', href: attendance(id), icon: ClipboardCheck },
        ...(canManagePay
            ? [
                  { title: 'Hours and pay', href: pay(id), icon: Wallet },
                  { title: 'Pay types', href: payTypes(id), icon: Banknote },
              ]
            : []),
        { title: 'History', href: history(id), icon: History },
        {
            title: 'Location settings',
            href: editLocation(id),
            icon: SlidersHorizontal,
        },
    ];
}

const staffItem: NavItem = { title: 'Staff', href: staff(), icon: Users };

const businessItems: NavItem[] = [
    staffItem,
    { title: 'Managers', href: managers(), icon: UserCog },
    { title: 'Locations', href: locations(), icon: MapPin },
];

const testToolsItem: NavItem = {
    title: 'Test tools',
    href: testTools(),
    icon: FlaskConical,
};

export function AppSidebar() {
    const { props, url } = usePage();
    const { auth, hasTestTools, location, locationChoices } = props;
    const isOwner = auth.user?.is_owner ?? false;
    const hasOneLocation = locationChoices.length === 1;
    // With only one there is nothing to choose, so it is always open.
    const openLocation =
        location ?? (hasOneLocation ? locationChoices[0] : null);
    const canSwitch =
        locationChoices.length > 0 &&
        !(hasOneLocation && openLocation?.id === locationChoices[0].id);
    const settingsItem: NavItem = {
        title: 'Settings',
        href: isOwner ? editBusiness() : editProfile(),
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
                    {canSwitch && (
                        <SidebarMenuItem>
                            <LocationSwitcher />
                        </SidebarMenuItem>
                    )}
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                {openLocation && (
                    <NavMain
                        items={locationItems(
                            openLocation.id,
                            auth.can_manage_pay,
                        )}
                    />
                )}
                {isOwner ? (
                    <NavMain label="Whole business" items={businessItems} />
                ) : (
                    <NavMain items={[staffItem]} />
                )}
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
