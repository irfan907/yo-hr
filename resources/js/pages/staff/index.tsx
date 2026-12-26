import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { create, edit, index } from '@/routes/staff';

type Filters = { search: string; location: string; status: string };

type Props = {
    staff: {
        id: number;
        name: string;
        job_role: string | null;
        is_active: boolean;
        locations: string[];
        pay_type: string | null;
        invite_status: string;
    }[];
    locations: { id: number; name: string }[];
    filters: Filters;
    hasStaff: boolean;
};

export default function StaffIndex({
    staff,
    locations,
    filters,
    hasStaff,
}: Props) {
    const [search, setSearch] = useState(filters.search);

    const applyFilters = (changes: Partial<Filters>) => {
        router.get(
            index().url,
            { ...filters, search, ...changes },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    return (
        <>
            <Head title="Staff" />

            <div className="max-w-4xl px-4 py-6">
                <div className="flex items-start justify-between gap-4">
                    <Heading
                        title="Staff"
                        description="Everyone who works shifts, including managers"
                    />
                    <Button asChild>
                        <Link href={create()}>Add staff</Link>
                    </Button>
                </div>

                {!hasStaff ? (
                    <p className="rounded-lg border border-dashed p-10 text-center font-medium">
                        Add your first staff member
                    </p>
                ) : (
                    <>
                        <div className="mb-4 flex flex-wrap gap-2">
                            <Input
                                type="search"
                                aria-label="Search by name"
                                placeholder="Search by name"
                                className="w-full sm:w-64"
                                value={search}
                                onChange={(event) => {
                                    setSearch(event.target.value);
                                    applyFilters({
                                        search: event.target.value,
                                    });
                                }}
                            />
                            <Select
                                value={filters.location || 'all'}
                                onValueChange={(value) =>
                                    applyFilters({
                                        location: value === 'all' ? '' : value,
                                    })
                                }
                            >
                                <SelectTrigger aria-label="Location">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">
                                        All locations
                                    </SelectItem>
                                    {locations.map((location) => (
                                        <SelectItem
                                            key={location.id}
                                            value={String(location.id)}
                                        >
                                            {location.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <Select
                                value={filters.status}
                                onValueChange={(status) =>
                                    applyFilters({ status })
                                }
                            >
                                <SelectTrigger aria-label="Status">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="active">
                                        Active
                                    </SelectItem>
                                    <SelectItem value="inactive">
                                        Inactive
                                    </SelectItem>
                                    <SelectItem value="all">
                                        Active and inactive
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>

                        {staff.length === 0 ? (
                            <p className="rounded-lg border border-dashed p-10 text-center text-muted-foreground">
                                No staff match these filters
                            </p>
                        ) : (
                            <ul className="divide-y rounded-lg border">
                                {staff.map((person) => (
                                    <li key={person.id}>
                                        <Link
                                            href={edit(person.id)}
                                            className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 p-4 hover:bg-muted/50"
                                        >
                                            <span className="space-y-1">
                                                <span className="flex items-center gap-2 font-medium">
                                                    {person.name}
                                                    {!person.is_active && (
                                                        <Badge variant="secondary">
                                                            Inactive
                                                        </Badge>
                                                    )}
                                                </span>
                                                <span className="block text-sm text-muted-foreground">
                                                    {[
                                                        person.job_role,
                                                        person.locations.join(
                                                            ', ',
                                                        ),
                                                    ]
                                                        .filter(Boolean)
                                                        .join(' · ')}
                                                </span>
                                            </span>
                                            <span className="text-sm text-muted-foreground">
                                                {person.pay_type} ·{' '}
                                                {person.invite_status}
                                            </span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </>
                )}
            </div>
        </>
    );
}

StaffIndex.layout = {
    breadcrumbs: [{ title: 'Staff', href: index() }],
};
