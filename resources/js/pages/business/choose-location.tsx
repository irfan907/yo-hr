import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import { home } from '@/routes';
import { today } from '@/routes/attendance';

type Props = {
    choices: {
        id: number;
        name: string;
        address: string;
        working_count: number;
        request_count: number;
    }[];
};

export default function ChooseLocation({ choices }: Props) {
    if (choices.length === 0) {
        return (
            <div className="px-4 py-6">
                <Head title="No location" />
                <p className="rounded-xl border border-dashed p-10 text-center font-medium">
                    You don’t manage any location yet. Ask the owner.
                </p>
            </div>
        );
    }

    return (
        <>
            <Head title="Choose a location" />

            <div className="px-4 py-6">
                <Heading
                    title="Choose a location"
                    description="Each one has its own rota, attendance and settings"
                />

                <ul className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    {choices.map((choice) => (
                        <li key={choice.id}>
                            <Link
                                href={today(choice.id)}
                                className="block h-full space-y-1 rounded-xl border bg-card p-5 hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            >
                                <p className="font-medium">{choice.name}</p>
                                <p className="text-sm text-muted-foreground">
                                    {choice.address}
                                </p>
                                <p className="pt-2 text-sm">
                                    {choice.working_count === 0
                                        ? 'Nobody working now'
                                        : `${choice.working_count} working now`}
                                </p>
                                {choice.request_count > 0 && (
                                    <p className="text-sm font-medium">
                                        {choice.request_count === 1
                                            ? '1 request waiting'
                                            : `${choice.request_count} requests waiting`}
                                    </p>
                                )}
                            </Link>
                        </li>
                    ))}
                </ul>
            </div>
        </>
    );
}

ChooseLocation.layout = {
    breadcrumbs: [{ title: 'Choose a location', href: home() }],
};
