import { Head } from '@inertiajs/react';
import { CopyLink } from '@/components/copy-link';
import { Button } from '@/components/ui/button';

export default function StaffInvite({
    isValid,
    inviteLink,
}: {
    isValid: boolean;
    inviteLink: string;
}) {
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
                <CopyLink
                    label="Or paste this link into the staff app"
                    link={inviteLink}
                />
            </div>
        </>
    );
}

StaffInvite.layout = {
    title: 'You’re invited',
    description: 'Open this page on your phone, with the staff app installed',
};
