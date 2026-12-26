import { Head, router, usePage } from '@inertiajs/react';
import { Delete } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    formatMinutes,
    formatShortDay,
    formatTime,
    formatTimes,
} from '@/lib/format';
import { clock, pin as checkPin } from '@/routes/kiosk';

type Person = {
    name: string;
    situation:
        | 'ready'
        | 'too_early'
        | 'working'
        | 'on_break'
        | 'finished'
        | 'no_shift';
    record: {
        location: string;
        clocked_in: string;
        clocked_out: string | null;
        worked_minutes: number;
        breaks: { start: string; end: string | null; minutes: number }[];
    } | null;
    /** While a finished shift is still open, this is the next one, once it can be started. */
    shift: {
        day: string;
        start: string;
        end: string;
        is_overnight: boolean;
        location: string;
        opens_at: string;
    } | null;
};

type Action = 'clock_in' | 'clock_out' | 'start_break' | 'end_break';
type Choice = { action: Action; label: string; withoutShift?: boolean };

const PIN_LENGTH = 6;
/** Nobody should find the last person's page open. */
const IDLE_MS = 30_000;
const DONE_MS = 4_000;
const REFRESH_MS = 60 * 60_000;
const PHOTO_WIDTH = 640;

/** A refusal comes back with the first message to show. */
async function send(url: string, fields: Record<string, string | Blob>) {
    const body = new FormData();
    Object.entries(fields).forEach(([name, value]) => body.append(name, value));
    let response: Response;

    try {
        response = await fetch(url, {
            method: 'POST',
            headers: { Accept: 'application/json' },
            body,
        });
    } catch {
        throw new Error(
            'No internet, so nothing was recorded. Try again, or tell your manager.',
        );
    }

    const answer = await response.json().catch(() => null);

    if (response.ok && answer) {
        return answer as Person;
    }

    if (response.status === 403) {
        // The owner removed this kiosk, so show that.
        router.reload();
    }

    const errors = answer?.errors as Record<string, string[]> | undefined;
    throw new Error(
        (errors && Object.values(errors)[0]?.[0]) ??
            'Something went wrong. Try again in a moment.',
    );
}

function choicesFor({ situation, shift }: Person): Choice[] {
    const next: Choice[] = shift
        ? [
              {
                  action: 'clock_in',
                  label: `Start your ${formatTime(shift.start)} shift`,
              },
          ]
        : [];

    switch (situation) {
        case 'ready':
            return [{ action: 'clock_in', label: 'Clock in' }];
        case 'working':
            return [
                { action: 'clock_out', label: 'Clock out' },
                { action: 'start_break', label: 'Start break' },
                ...next,
            ];
        case 'on_break':
            return [
                { action: 'end_break', label: 'End break' },
                { action: 'clock_out', label: 'Clock out' },
                ...next,
            ];
        case 'too_early':
            return [];
        default:
            return [
                {
                    action: 'clock_in',
                    label: 'Clock in without a shift',
                    withoutShift: true,
                },
            ];
    }
}

function describeNow({ situation, record, shift }: Person): string {
    if (situation === 'on_break' && record) {
        return `On break since ${formatTime(record.breaks.at(-1)?.start ?? '')}`;
    }

    if (situation === 'working' && record) {
        return `Working since ${formatTime(record.clocked_in)}, ${formatMinutes(record.worked_minutes)} so far`;
    }

    if (shift) {
        const times = `${formatShortDay(shift.day)}, ${formatTimes(shift.start, shift.end, shift.is_overnight)} at ${shift.location}`;

        return situation === 'too_early'
            ? `Your shift is ${times}. You can clock in from ${formatTime(shift.opens_at)}.`
            : `${situation === 'ready' ? 'Your shift' : 'Next shift'}: ${times}`;
    }

    return record?.clocked_out
        ? `Finished at ${formatTime(record.clocked_out)}`
        : 'You have no shift now.';
}

function describeDone(action: Action, { record }: Person): string {
    switch (action) {
        case 'clock_in':
            return `Clocked in at ${formatTime(record?.clocked_in ?? '')}`;
        case 'clock_out':
            return `Clocked out at ${formatTime(record?.clocked_out ?? '')}`;
        case 'start_break':
            return `Break started at ${formatTime(record?.breaks.at(-1)?.start ?? '')}`;
        case 'end_break':
            return `Break ended at ${formatTime(record?.breaks.at(-1)?.end ?? '')}`;
    }
}

function PinPad({
    pin,
    busy,
    onChange,
}: {
    pin: string;
    busy: boolean;
    onChange: (pin: string) => void;
}) {
    const press = useCallback(
        (key: string) => {
            if (busy) {
                return;
            }

            if (key === 'Backspace') {
                onChange(pin.slice(0, -1));
            } else if (/^\d$/.test(key) && pin.length < PIN_LENGTH) {
                onChange(pin + key);
            }
        },
        [pin, busy, onChange],
    );

    useEffect(() => {
        const type = (event: KeyboardEvent) => press(event.key);
        window.addEventListener('keydown', type);

        return () => window.removeEventListener('keydown', type);
    }, [press]);

    return (
        <div className="space-y-6">
            <p
                role="status"
                aria-label={`${pin.length} of ${PIN_LENGTH} digits entered`}
                className="flex justify-center gap-3"
            >
                {Array.from({ length: PIN_LENGTH }, (_, position) => (
                    <span
                        key={position}
                        className={`size-4 rounded-full border-2 border-foreground ${position < pin.length ? 'bg-foreground' : ''}`}
                    />
                ))}
            </p>
            <div className="grid grid-cols-3 gap-3">
                {['1', '2', '3', '4', '5', '6', '7', '8', '9', '', '0'].map(
                    (digit) =>
                        digit ? (
                            <Button
                                key={digit}
                                variant="outline"
                                className="h-18 text-2xl"
                                disabled={busy}
                                onClick={() => press(digit)}
                            >
                                {digit}
                            </Button>
                        ) : (
                            <span key="gap" />
                        ),
                )}
                <Button
                    variant="ghost"
                    className="h-18"
                    aria-label="Delete the last digit"
                    disabled={busy}
                    onClick={() => press('Backspace')}
                >
                    <Delete className="size-7" />
                </Button>
            </div>
        </div>
    );
}

/** The camera is on only while someone is choosing what to do. */
function Actions({
    person,
    busy,
    onChoose,
}: {
    person: Person;
    busy: boolean;
    onChoose: (choice: Choice, photo: Blob) => void;
}) {
    const video = useRef<HTMLVideoElement>(null);
    const [camera, setCamera] = useState<'starting' | 'on' | 'off'>('starting');
    const choices = choicesFor(person);
    const needsCamera = choices.length > 0;

    useEffect(() => {
        if (!needsCamera) {
            return;
        }

        let stream: MediaStream | null = null;
        let isClosed = false;
        const stop = () => stream?.getTracks().forEach((track) => track.stop());

        const start = async () => {
            try {
                // Browsers have no camera at all on an address without https.
                stream = await navigator.mediaDevices.getUserMedia({
                    video: { facingMode: 'user', width: { ideal: 1280 } },
                });

                if (isClosed || !video.current) {
                    return stop();
                }

                video.current.srcObject = stream;
                await video.current.play();
                setCamera('on');
            } catch {
                if (!isClosed) {
                    setCamera('off');
                }
            }
        };

        void start();

        return () => {
            isClosed = true;
            stop();
        };
    }, [needsCamera]);

    const choose = (choice: Choice) => {
        const source = video.current;
        const canvas = document.createElement('canvas');

        if (!source?.videoWidth) {
            return setCamera('off');
        }

        canvas.width = PHOTO_WIDTH;
        canvas.height = Math.round(
            (PHOTO_WIDTH * source.videoHeight) / source.videoWidth,
        );
        canvas
            .getContext('2d')
            ?.drawImage(source, 0, 0, canvas.width, canvas.height);
        canvas.toBlob(
            (photo) => (photo ? onChoose(choice, photo) : setCamera('off')),
            'image/jpeg',
            0.75,
        );
    };

    if (!needsCamera) {
        return null;
    }

    return (
        <div className="space-y-4">
            {camera === 'off' ? (
                <p role="alert" className="rounded-lg border p-4">
                    The camera isn’t working, so you can’t clock in here. Use
                    the app on your phone, or tell your manager.
                </p>
            ) : (
                <>
                    <video
                        ref={video}
                        muted
                        playsInline
                        aria-label="You, on the camera"
                        className="mx-auto aspect-4/3 w-64 -scale-x-100 rounded-lg bg-muted object-cover"
                    />
                    <p className="text-sm text-muted-foreground">
                        Pressing a button takes your photo.
                    </p>
                    {choices.map((choice, position) => (
                        <Button
                            key={choice.label}
                            variant={position === 0 ? 'default' : 'outline'}
                            className="h-16 w-full text-xl"
                            disabled={busy || camera !== 'on'}
                            onClick={() => choose(choice)}
                        >
                            {choice.label}
                        </Button>
                    ))}
                </>
            )}
        </div>
    );
}

export default function Kiosk({ location }: { location: string | null }) {
    const { brand } = usePage().props;
    const [pin, setPin] = useState('');
    const [person, setPerson] = useState<Person | null>(null);
    const [done, setDone] = useState<string | null>(null);
    const [problem, setProblem] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const reset = useCallback(() => {
        setPin('');
        setPerson(null);
        setDone(null);
        setProblem(null);
    }, []);

    // Picks up new versions, and keeps the tablet set up. Offline, it does nothing.
    useEffect(() => {
        const timer = setInterval(() => router.reload(), REFRESH_MS);

        return () => clearInterval(timer);
    }, []);

    // Starts again after each thing that happens.
    useEffect(() => {
        if (busy || (!person && !pin && !problem)) {
            return;
        }

        const timer = setTimeout(reset, done ? DONE_MS : IDLE_MS);

        return () => clearTimeout(timer);
    }, [busy, person, pin, done, problem, reset]);

    const run = async (work: () => Promise<void>, onFail?: () => void) => {
        setBusy(true);
        setProblem(null);

        try {
            await work();
        } catch (error) {
            setProblem((error as Error).message);
            onFail?.();
        } finally {
            setBusy(false);
        }
    };

    const enterPin = (entered: string) => {
        setPin(entered);
        setProblem(null);

        if (entered.length === PIN_LENGTH) {
            void run(
                async () =>
                    setPerson(await send(checkPin().url, { pin: entered })),
                () => setPin(''),
            );
        }
    };

    const choose = ({ action, withoutShift }: Choice, photo: Blob) =>
        run(async () => {
            const answer = await send(clock().url, {
                pin,
                action,
                without_shift: withoutShift ? '1' : '0',
                photo,
            });
            setPerson(answer);
            setDone(describeDone(action, answer));
        });

    return (
        <>
            <Head title="Kiosk" />

            <main className="flex min-h-svh flex-col items-center justify-center gap-8 p-6 text-center select-none">
                <header className="space-y-2">
                    {brand.logoUrl && (
                        <img
                            src={brand.logoUrl}
                            alt=""
                            className="mx-auto h-14 object-contain"
                        />
                    )}
                    <p className="text-lg font-medium">{brand.name}</p>
                    {location && (
                        <p className="text-muted-foreground">{location}</p>
                    )}
                </header>

                {!location ? (
                    <div className="max-w-sm space-y-2">
                        <h1 className="text-xl font-medium">
                            This device isn’t a kiosk
                        </h1>
                        <p className="text-muted-foreground">
                            The owner can set it up: sign in on this device,
                            open Locations and choose “Use as kiosk”.
                        </p>
                    </div>
                ) : (
                    <div className="w-full max-w-sm space-y-6">
                        <div className="space-y-2">
                            <h1 className="text-2xl font-medium">
                                {person ? person.name : 'Enter your PIN'}
                            </h1>
                            {person && (
                                <p
                                    aria-live="polite"
                                    className={
                                        done
                                            ? 'text-2xl'
                                            : 'text-muted-foreground'
                                    }
                                >
                                    {done ?? describeNow(person)}
                                </p>
                            )}
                            {problem && (
                                <p role="alert" className="text-destructive">
                                    {problem}
                                </p>
                            )}
                        </div>

                        {!person && (
                            <PinPad pin={pin} busy={busy} onChange={enterPin} />
                        )}
                        {person && !done && (
                            <Actions
                                person={person}
                                busy={busy}
                                onChoose={choose}
                            />
                        )}
                        {person && (
                            <Button
                                variant="ghost"
                                className="h-14 w-full text-lg"
                                disabled={busy}
                                onClick={reset}
                            >
                                {done ? 'Done' : 'Cancel'}
                            </Button>
                        )}
                        {!person && (
                            <p className="text-sm text-muted-foreground">
                                We take a photo when you clock in or out or take
                                a break. Only your manager can see it, and it’s
                                deleted after payroll is finalised, or after 90
                                days.
                            </p>
                        )}
                    </div>
                )}
            </main>
        </>
    );
}
