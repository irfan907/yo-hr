import { Link, usePage } from '@inertiajs/react';
import type { PropsWithChildren } from 'react';
import Heading from '@/components/heading';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { edit as editBusiness } from '@/routes/business-settings';
import { edit } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';
import type { NavItem } from '@/types';

const ownLoginTabs: NavItem[] = [
    { title: 'Profile', href: edit() },
    { title: 'Password', href: editSecurity() },
];

export default function SettingsLayout({ children }: PropsWithChildren) {
    const { isCurrentOrParentUrl } = useCurrentUrl();
    const isOwner = usePage().props.auth.user?.is_owner ?? false;
    const tabs = isOwner
        ? [{ title: 'Business', href: editBusiness() }, ...ownLoginTabs]
        : ownLoginTabs;

    return (
        <div className="px-4 py-6">
            <Heading
                title="Settings"
                description={
                    isOwner
                        ? 'Manage your business and your own login'
                        : 'Manage your own login'
                }
            />

            <nav
                className="mb-6 flex gap-6 border-b text-sm"
                aria-label="Settings"
            >
                {tabs.map(({ title, href }) => (
                    <Link
                        key={title}
                        href={href}
                        aria-current={
                            isCurrentOrParentUrl(href) ? 'page' : undefined
                        }
                        className="-mb-px border-b-2 border-transparent pb-3 text-muted-foreground hover:text-foreground aria-[current=page]:border-foreground aria-[current=page]:font-medium aria-[current=page]:text-foreground"
                    >
                        {title}
                    </Link>
                ))}
            </nav>

            <div className="max-w-2xl">{children}</div>
        </div>
    );
}
