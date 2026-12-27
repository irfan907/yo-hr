/** The location being managed, taken from the page's address. */
export type CurrentLocation = {
    id: number;
    name: string;
    is_active: boolean;
    /** Such as GBP. */
    currency: string;
};
