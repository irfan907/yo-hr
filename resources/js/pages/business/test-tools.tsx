import { Form, Head, router } from '@inertiajs/react';
import TestToolsController from '@/actions/App/Modules/Business/TestToolsController';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { edit } from '@/routes/test-tools';

type Props = {
    now: string;
    isPretendingTime: boolean;
    place: string | null;
    locations: { id: number; name: string }[];
};

export default function TestTools({
    now,
    isPretendingTime,
    place,
    locations,
}: Props) {
    return (
        <>
            <Head title="Test tools" />

            <div className="max-w-xl px-4 py-6">
                <Heading
                    title="Test tools"
                    description="Pretend it is another time or place. The live copy never has this page."
                />

                <Form
                    key={now}
                    {...TestToolsController.updateTime.form()}
                    className="space-y-4"
                >
                    {({ errors, processing }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="time">Time</Label>
                                <Input
                                    id="time"
                                    name="time"
                                    type="datetime-local"
                                    className="w-60"
                                    defaultValue={now}
                                    required
                                />
                                <p className="text-sm text-muted-foreground">
                                    {isPretendingTime
                                        ? 'Pretend time. The clock keeps moving from here.'
                                        : 'This is the real time.'}
                                </p>
                                <InputError message={errors.time} />
                            </div>
                            <div className="flex gap-2">
                                <Button disabled={processing}>Set time</Button>
                                {isPretendingTime && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() =>
                                            router.put(
                                                TestToolsController.updateTime()
                                                    .url,
                                                { time: null },
                                            )
                                        }
                                    >
                                        Use the real time
                                    </Button>
                                )}
                            </div>
                        </>
                    )}
                </Form>

                <div className="mt-10 grid gap-2">
                    <Label htmlFor="place">Where every phone is</Label>
                    <Select
                        value={place ?? 'real'}
                        onValueChange={(value) =>
                            router.put(TestToolsController.updatePlace().url, {
                                place: value === 'real' ? null : value,
                            })
                        }
                    >
                        <SelectTrigger id="place" className="w-60">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="real">
                                Where it really is
                            </SelectItem>
                            {locations.map(({ id, name }) => (
                                <SelectItem key={id} value={String(id)}>
                                    At {name}
                                </SelectItem>
                            ))}
                            <SelectItem value="far_away">Far away</SelectItem>
                            <SelectItem value="inaccurate">
                                Not sure where it is
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </div>
            </div>
        </>
    );
}

TestTools.layout = {
    breadcrumbs: [{ title: 'Test tools', href: edit() }],
};
