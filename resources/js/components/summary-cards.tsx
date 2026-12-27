/** The few numbers that sum up the list below. */
export default function SummaryCards({
    items,
}: {
    items: { label: string; value: string | number }[];
}) {
    return (
        <dl className="mb-4 grid grid-cols-2 gap-4 lg:grid-cols-4">
            {items.map(({ label, value }) => (
                <div
                    key={label}
                    className="flex flex-col-reverse justify-end rounded-xl border bg-card p-4"
                >
                    <dt className="text-sm text-muted-foreground">{label}</dt>
                    <dd className="text-2xl font-semibold tabular-nums">
                        {value}
                    </dd>
                </div>
            ))}
        </dl>
    );
}
