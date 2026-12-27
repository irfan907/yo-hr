import { Form, Head } from '@inertiajs/react';
import NewPasswordFields from '@/components/new-password-fields';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { accept } from '@/routes/manager-invite';

type Props = {
    code: string;
    /** Null when the invite has expired or was already used. */
    email: string | null;
    passwordRules: string;
};

export default function ManagerInvite({ code, email, passwordRules }: Props) {
    return (
        <>
            <Head title="Invite" />

            {email === null ? (
                <p className="text-center text-sm">
                    This invite has expired or was already used. Ask the owner
                    to send a new one.
                </p>
            ) : (
                <Form
                    {...accept.form(code)}
                    resetOnSuccess={['password', 'password_confirmation']}
                    className="grid gap-6"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="email">
                                    Email you’ll log in with
                                </Label>
                                <Input
                                    id="email"
                                    type="email"
                                    autoComplete="username"
                                    value={email}
                                    readOnly
                                />
                            </div>
                            <NewPasswordFields
                                errors={errors}
                                passwordRules={passwordRules}
                            />
                            <Button disabled={processing}>
                                {processing && <Spinner />}
                                Save password
                            </Button>
                        </>
                    )}
                </Form>
            )}
        </>
    );
}

ManagerInvite.layout = ({ email }: Props) => ({
    title: 'You’re invited',
    description: email === null ? undefined : 'Choose a password to start',
});
