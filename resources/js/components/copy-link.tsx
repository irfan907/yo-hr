import { useId } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useClipboard } from '@/hooks/use-clipboard';

export function CopyLink({ label, link }: { label: string; link: string }) {
    const id = useId();
    const [copied, copy] = useClipboard();

    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <div className="flex gap-2">
                <Input
                    id={id}
                    value={link}
                    readOnly
                    onFocus={(event) => event.target.select()}
                />
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => void copy(link)}
                >
                    {copied === link ? 'Copied' : 'Copy'}
                </Button>
            </div>
        </div>
    );
}

/** Straight after an invite is sent. The link isn’t saved, so it can’t be shown again. */
export function SentInvite({ email, link }: { email: string; link: string }) {
    return (
        <CopyLink
            label={`Invite emailed to ${email}. You can also share this link, which is only shown now:`}
            link={link}
        />
    );
}
