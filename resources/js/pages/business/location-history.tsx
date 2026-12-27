import { Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import { index } from '@/routes/locations';

type Props = {
    location: { id: number; name: string };
    /** The most entries shown. */
    limit: number;
    entries: {
        id: number;
        action: string;
        by: string | null;
        at: string;
        details: {
            label: string;
            old: string | null;
            new: string;
            is_changed: boolean;
        }[];
    }[];
};

export default function LocationHistory({ location, limit, entries }: Props) {
    return (
        <>
            <Head title={`${location.name} history`} />

            <div className="max-w-3xl px-4 py-6">
                <Heading
                    title={`${location.name} history`}
                    description="Who changed this location or its rota"
                />

                {entries.length === 0 ? (
                    <p className="rounded-xl border border-dashed p-8 text-center font-medium">
                        No changes yet
                    </p>
                ) : (
                    <ol className="overflow-hidden rounded-xl border bg-card text-sm">
                        {entries.map((entry) => (
                            <li
                                key={entry.id}
                                className="border-b px-5 py-3 last:border-b-0"
                            >
                                <p>
                                    <span className="font-medium">
                                        {entry.action}
                                    </span>
                                    {entry.by && ` by ${entry.by}`}
                                    <span className="text-muted-foreground">
                                        , {entry.at}
                                    </span>
                                </p>
                                {entry.details.map((detail) => (
                                    <p
                                        key={detail.label}
                                        className={
                                            detail.is_changed
                                                ? undefined
                                                : 'text-muted-foreground'
                                        }
                                    >
                                        {detail.label}:{' '}
                                        {detail.is_changed &&
                                            `${detail.old} → `}
                                        {detail.new}
                                    </p>
                                ))}
                            </li>
                        ))}
                    </ol>
                )}

                {entries.length === limit && (
                    <p className="mt-4 text-sm text-muted-foreground">
                        Showing the latest {limit} changes.
                    </p>
                )}
            </div>
        </>
    );
}

LocationHistory.layout = {
    breadcrumbs: [
        { title: 'Locations', href: index() },
        { title: 'History', href: index() },
    ],
};
