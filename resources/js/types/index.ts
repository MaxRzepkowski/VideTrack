import type { MediaTypeDefinition } from '@/lib/mediaTypes';
import type { EpisodeImage, EventEntry, IdentityProviderOption, ReleaseDateMode, UserMediaState, UserPreferences } from '@/types/generated';
import type { UserList } from '@/types/media';

export type { EpisodeImage, ReleaseDateMode, UserPreferences };

/** A list with at least one element, so its first one is no guess. */
export type NonEmpty<T> = [T, ...T[]];

export interface Auth {
    /** Null for a guest — who only ever sees the sign-in pages; every app page is behind the login. */
    user: User | null;
}

/**
 * The props the server shares with every page (HandleInertiaRequests). A type
 * rather than an interface, so it fits Inertia's own page props without an
 * index signature of its own: a prop only some pages carry is declared by the
 * code that reads it, never read as `unknown` and cast.
 */
export type SharedData = {
    auth: Auth;
    registrationEnabled: boolean;
    /** Whether a password signs in here; false where identity providers are the only way in. */
    passwordLogin: boolean;
    /** The identity providers this instance signs in with, in the order the login page offers them. */
    identityProviders: IdentityProviderOption[];
    locale: string;
    /** The same language as a tag Intl takes (`pt-BR` where `locale` is `pt_BR`). */
    languageTag: string;
    /** Whether the page's language writes every noun with a capital, inside a sentence too. */
    capitalizedNouns: boolean;
    /** Where the texts of that language are, fingerprinted: a browser keeps them until they change. */
    translations: string;
    imageBase: string;
    /** The running release ("1.4.0"), or a build label such as "dev". */
    version: string;
    /** Where the running code can be read. */
    sourceUrl: string;
    mediaTypes: MediaTypeDefinition[];
    userLists: UserList[];
    /** The state of a title the user never touched; null for guests. */
    untouchedState: UserMediaState | null;
    /** The header bell's unread counter; null for guests. The bell asks for its list when it opens. */
    unreadNotifications: number | null;
    /** The events on the viewer's calendar running now or starting within hours: the "live" button's own clock reads them. */
    liveEvents: EventEntry[];
    ziggy: {
        location: string;
        url: string;
        port: null | number;
        defaults: Record<string, unknown>;
        routes: Record<string, string>;
    };
};

export interface User {
    id: number;
    name: string;
    username: string;
    email: string;
    bio: string | null;
    avatar: string | null;
    is_private: boolean;
    /** Opens the Instance page in the menu; the page itself asks again. */
    is_admin: boolean;
    locale: string | null;
    preferences: UserPreferences;
    /** The password is a way in, so it confirms what cannot be undone; otherwise the username does. */
    password_sign_in: boolean;
}
