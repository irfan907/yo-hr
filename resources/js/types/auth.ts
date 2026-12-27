export type User = {
    id: number;
    name: string;
    email: string;
    is_owner: boolean;
};

export type Auth = {
    /** Null on pages opened without logging in. */
    user: User | null;
    can_manage_pay: boolean;
    /** A manager can’t approve their own hours or change their own pay. Always null for the owner. */
    own_staff_id: number | null;
};
