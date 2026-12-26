import { Plus, X } from 'lucide-react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type TimesInput = {
    clocked_in: string;
    clocked_out: string;
    breaks: { start: string; end: string }[];
    reason: string;
};

/** The times, breaks and reason, for correcting a record or adding a missing one. */
export default function TimeFields({
    data,
    errors,
    onChange,
    needsClockOut,
}: {
    data: TimesInput;
    errors: Partial<Record<string, string>>;
    onChange: (changes: Partial<TimesInput>) => void;
    needsClockOut: boolean;
}) {
    const breakError =
        errors.breaks ??
        Object.entries(errors).find(([field]) =>
            field.startsWith('breaks.'),
        )?.[1];

    const changeBreak = (
        position: number,
        change: Partial<TimesInput['breaks'][number]>,
    ) =>
        onChange({
            breaks: data.breaks.map((pause, index) =>
                index === position ? { ...pause, ...change } : pause,
            ),
        });

    return (
        <>
            <div className="grid gap-6 sm:grid-cols-2">
                <div className="grid content-start gap-2">
                    <Label htmlFor="clocked_in">Clock-in</Label>
                    <Input
                        id="clocked_in"
                        type="datetime-local"
                        value={data.clocked_in}
                        onChange={(event) =>
                            onChange({ clocked_in: event.target.value })
                        }
                        required
                    />
                    <InputError message={errors.clocked_in} />
                </div>
                <div className="grid content-start gap-2">
                    <Label htmlFor="clocked_out">Clock-out</Label>
                    <Input
                        id="clocked_out"
                        type="datetime-local"
                        value={data.clocked_out}
                        onChange={(event) =>
                            onChange({ clocked_out: event.target.value })
                        }
                        required={needsClockOut}
                    />
                    <InputError message={errors.clocked_out} />
                </div>
            </div>

            <fieldset className="grid gap-2">
                <legend className="mb-2 text-sm font-medium">Breaks</legend>
                {data.breaks.map((pause, position) => (
                    <div
                        key={position}
                        className="flex flex-wrap items-center gap-2"
                    >
                        <Input
                            type="datetime-local"
                            className="w-52"
                            aria-label={`Break ${position + 1} start`}
                            value={pause.start}
                            onChange={(event) =>
                                changeBreak(position, {
                                    start: event.target.value,
                                })
                            }
                            required
                        />
                        <span className="text-sm">to</span>
                        <Input
                            type="datetime-local"
                            className="w-52"
                            aria-label={`Break ${position + 1} end`}
                            value={pause.end}
                            onChange={(event) =>
                                changeBreak(position, {
                                    end: event.target.value,
                                })
                            }
                            required
                        />
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            aria-label={`Remove break ${position + 1}`}
                            onClick={() =>
                                onChange({
                                    breaks: data.breaks.filter(
                                        (_, index) => index !== position,
                                    ),
                                })
                            }
                        >
                            <X />
                        </Button>
                    </div>
                ))}
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    className="justify-self-start"
                    onClick={() =>
                        onChange({
                            breaks: [
                                ...data.breaks,
                                {
                                    start: data.clocked_in,
                                    end: data.clocked_in,
                                },
                            ],
                        })
                    }
                >
                    <Plus /> Add break
                </Button>
                <InputError message={breakError} />
            </fieldset>

            <div className="grid gap-2">
                <Label htmlFor="reason">Reason</Label>
                <Input
                    id="reason"
                    maxLength={500}
                    value={data.reason}
                    onChange={(event) =>
                        onChange({ reason: event.target.value })
                    }
                    required
                />
                <InputError message={errors.reason} />
            </div>
        </>
    );
}
