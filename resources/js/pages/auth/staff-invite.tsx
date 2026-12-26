import { Head } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useClipboard } from '@/hooks/use-clipboard';

export default function StaffInvite({
    isValid,
    inviteLink,
}: {
    isValid: boolean;
    inviteLink: string;
}) {
    const [copied, copy] = useClipboard();

    if (!isValid) {
        return (
            <>
                <Head title="Invite" />
                <p className="text-center text-sm">
                    This invite has expired or was already used. Ask your
                    manager to send a new one.
                </p>
            </>
        );
    }

    return (
        <>
            <Head title="Invite" />
            <div className="space-y-6">
                <Button asChild className="w-full">
                    <a
                        href={`yohr://invite?link=${encodeURIComponent(inviteLink)}`}
                    >
                        Open the staff app
                    </a>
                </Button>
                <div className="grid gap-2">
                    <Label htmlFor="link">
                        Or paste this link into the staff app
                    </Label>
                    <div className="flex gap-2">
                        <Input
                            id="link"
                            value={inviteLink}
                            readOnly
                            onFocus={(event) => event.target.select()}
                        />
                        <Button
                            variant="outline"
                            onClick={() => void copy(inviteLink)}
                        >
                            {copied ? 'Copied' : 'Copy'}
                        </Button>
                    </div>
                </div>
            </div>
        </>
    );
}

StaffInvite.layout = {
    title: 'You’re invited',
    description: 'Open this page on your phone, with the staff app installed',
};
