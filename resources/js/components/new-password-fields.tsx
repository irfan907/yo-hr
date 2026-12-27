import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Label } from '@/components/ui/label';

export default function NewPasswordFields({
    errors,
    passwordRules,
}: {
    errors: Partial<Record<string, string>>;
    passwordRules: string;
}) {
    return (
        <>
            <div className="grid gap-2">
                <Label htmlFor="password">Password</Label>
                <PasswordInput
                    id="password"
                    name="password"
                    autoComplete="new-password"
                    className="mt-1 block w-full"
                    autoFocus
                    placeholder="Password"
                    passwordrules={passwordRules}
                />
                <InputError message={errors.password} />
            </div>

            <div className="grid gap-2">
                <Label htmlFor="password_confirmation">Confirm password</Label>
                <PasswordInput
                    id="password_confirmation"
                    name="password_confirmation"
                    autoComplete="new-password"
                    className="mt-1 block w-full"
                    placeholder="Confirm password"
                    passwordrules={passwordRules}
                />
                <InputError
                    message={errors.password_confirmation}
                    className="mt-2"
                />
            </div>
        </>
    );
}
