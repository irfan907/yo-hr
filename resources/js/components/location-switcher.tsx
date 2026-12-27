import { Link, usePage } from '@inertiajs/react';
import { Check, ChevronsUpDown, MapPin } from 'lucide-react';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { SidebarMenuButton } from '@/components/ui/sidebar';
import { today } from '@/routes/attendance';

/** Says which location is open, and opens another. */
export function LocationSwitcher() {
    const { location, locationChoices } = usePage().props;
    const name = location?.name ?? 'Choose a location';

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <SidebarMenuButton variant="outline" tooltip={name}>
                    <MapPin />
                    <span>{name}</span>
                    <ChevronsUpDown className="ml-auto" />
                </SidebarMenuButton>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="min-w-56">
                {locationChoices.map((choice) => (
                    <DropdownMenuItem key={choice.id} asChild>
                        <Link
                            href={today(choice.id)}
                            aria-current={
                                choice.id === location?.id ? 'true' : undefined
                            }
                        >
                            {choice.name}
                            {choice.id === location?.id && (
                                <Check className="ml-auto" />
                            )}
                        </Link>
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
