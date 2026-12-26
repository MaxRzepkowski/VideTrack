import { registerMediaTypes, type MediaTypeDefinition } from '@/lib/mediaTypes';
import type { UserPreferences } from '@/types';
import type {
    ChannelData,
    ChannelKindData,
    CredentialField,
    CreditData,
    EpisodePointer,
    ListDetailsData,
    ListItemEntry,
    OutgoingWebhookData,
    TaskRunItem,
    TypePanel,
    UpNextEntry,
    UserMediaState,
    WebhookEventGroup,
    WebhookGroupOption,
} from '@/types/generated';
import type { ConnectDef, ConnectionCard, ScrobbleSourceData, WebhookEndpointData } from '@/types/integrations';
import type { MediaDetails, MediaSummary, ProfileData, VideoData } from '@/types/media';
import type { NotificationEntry } from '@/types/notifications';
import { trans } from 'laravel-vue-i18n';
import ALL_MODULES_TYPES from '../../../tests/Fixtures/media-types/all-modules.json';
import DEFAULT_PREFERENCES from '../../../tests/Fixtures/preferences/defaults.json';
import TYPE_PANELS from '../../../tests/Fixtures/tracking/type-panels.json';

/**
 * The registry as a fully configured instance shares it (every optional
 * module on), in the backend's order — the file a PHP test checks against
 * `MediaTypeRegistry`, so the front's tests run on the server's types.
 */
export const MEDIA_TYPES = ALL_MODULES_TYPES as MediaTypeDefinition[];

export function useMediaTypes(types: MediaTypeDefinition[] = MEDIA_TYPES): void {
    registerMediaTypes(types);
}

/** A title as a card receives it; only what a test cares about needs saying. */
export function mediaSummary(overrides: Partial<MediaSummary> = {}): MediaSummary {
    return {
        type: 'movie',
        ref: '1',
        provider: 'tmdb',
        title: 'Title',
        year: 2026,
        posterPath: null,
        backdropPath: null,
        communityRating: null,
        releaseDate: null,
        releaseTime: null,
        number: null,
        totalRuntime: null,
        progressTotal: null,
        extra: {},
        ...overrides,
    };
}

/** A title nobody has touched: the server's default state, overridden where a test needs. */
export function userState(overrides: Partial<UserMediaState> = {}): UserMediaState {
    return {
        watched: false,
        watchedAt: null,
        droppedAt: null,
        plays: 0,
        cycle: 1,
        completedCycles: 0,
        rating: null,
        favorite: false,
        listIds: [],
        follow: null,
        followVia: null,
        followSource: null,
        status: null,
        rootStatus: null,
        statusInherited: false,
        progress: null,
        playedAmount: null,
        droppedAmount: null,
        latestDropped: false,
        watchedEpisodes: null,
        airedEpisodes: null,
        remainingEpisodes: null,
        skippedEpisodes: null,
        remainingMinutes: null,
        watchedMinutes: null,
        position: null,
        nextEpisode: null,
        inProgress: false,
        progression: true,
        canStartOver: false,
        ...overrides,
    };
}

/**
 * The settings of an account that never chose anything — what the server
 * shares for it, from the file the server's own test holds it to.
 */
export function userPreferences(overrides: Partial<UserPreferences> = {}): UserPreferences {
    return { ...(DEFAULT_PREFERENCES as UserPreferences), ...overrides };
}

/** The kinds of title on the tracking page, every module on, as the server sends them (a PHP test checks the file). */
export function typePanels(): TypePanel[] {
    return TYPE_PANELS as TypePanel[];
}

/** A title's credit: a lead actor unless the test says otherwise. */
export function credit(overrides: Partial<CreditData> = {}): CreditData {
    return {
        personRef: '17419',
        provider: 'tmdb',
        name: 'Bryan Cranston',
        profilePath: null,
        department: 'acting',
        role: 'Walter White',
        order: 0,
        episodeCount: null,
        roles: [],
        ...overrides,
    };
}

/** One field of a form a module describes (an import source, a channel). */
export function credentialField(overrides: Partial<CredentialField> = {}): CredentialField {
    return { key: 'webhook_url', label: 'Webhook address', type: 'url', help: null, optional: false, secret: false, required: true, ...overrides };
}

/** A kind of notification channel the instance offers; Discord unless told otherwise. */
export function channelKind(overrides: Partial<ChannelKindData> = {}): ChannelKindData {
    return {
        driver: 'discord',
        code: 'discord',
        label: 'Discord',
        fields: [credentialField({ secret: true })],
        setupUrl: null,
        popular: true,
        note: null,
        ...overrides,
    };
}

/** One of the user's notification channels as the settings page lists it. */
export function channelData(overrides: Partial<ChannelData> = {}): ChannelData {
    return {
        id: 4,
        driver: 'discord',
        kind: 'discord',
        kindLabel: 'Discord',
        label: 'Movie night',
        mode: 'digest',
        enabled: true,
        values: {},
        lastFailure: null,
        ...overrides,
    };
}

/** The groups of events a webhook can hear about, worded as the server words them. */
export function webhookGroups(): WebhookGroupOption[] {
    const codes: WebhookEventGroup[] = ['activity', 'ratings', 'favorites', 'status', 'lists', 'notifications'];

    return codes.map((code) => ({
        code,
        label: trans(`settings.webhook_events_${code}`),
        description: trans(`settings.webhook_events_${code}_help`),
    }));
}

/** One of the user's webhooks as the settings page lists it. */
export function outgoingWebhookData(overrides: Partial<OutgoingWebhookData> = {}): OutgoingWebhookData {
    return {
        id: 3,
        label: 'Home Assistant',
        host: 'homeassistant.local:8123',
        events: ['ratings'],
        enabled: true,
        lastFailure: null,
        // The form only puts it in; what makes a secret is the server's to check.
        newSecret: 'whsec_made-by-the-server',
        ...overrides,
    };
}

/** A notification as the bell and its page receive it: a new episode, unread, this morning. */
export function notificationEntry(overrides: Partial<NotificationEntry> = {}): NotificationEntry {
    return {
        id: 'n1',
        readAt: null,
        createdAt: '2026-10-10T09:00:00+00:00',
        event: 'episode_aired',
        title: 'New episode of Severance',
        detail: ['S02E05', 'The Return'],
        subject: 'Severance',
        label: 'New episode',
        facts: ['S02E05', 'The Return'],
        change: null,
        href: '/episode/1/2/5',
        imagePath: '/still.jpg',
        data: {},
        ...overrides,
    };
}

/** A list as its page receives it: the viewer's own, private, with nothing in it said yet. */
export function listDetails(overrides: Partial<ListDetailsData> = {}): ListDetailsData {
    return {
        id: 12,
        title: 'Weekend',
        description: null,
        systemKey: null,
        displayTitle: 'Weekend',
        collection: null,
        isPublic: false,
        backdropPath: null,
        backdrops: [],
        posters: [],
        owner: { id: 1, name: 'Alex', username: 'alex', avatar: null },
        isOwner: true,
        canDelete: true,
        followMode: null,
        collectionRelations: null,
        ...overrides,
    };
}

/** One position of a list: a film added at the start of the year unless the test says otherwise. */
export function listItemEntry(overrides: Partial<ListItemEntry> = {}): ListItemEntry {
    return {
        id: 1,
        addedAt: '2026-01-01T10:00:00+00:00',
        media: mediaSummary(),
        ...overrides,
    };
}

/** The episode a show or a season is at, as its state points to it. */
export function episodePointer(overrides: Partial<EpisodePointer> = {}): EpisodePointer {
    return { type: 'episode', ref: '1:2:5', title: 'The Return', number: 5, seasonNumber: 2, ...overrides };
}

/** How an account an import source reads through is connected: by a form, nothing held yet. */
export function connectDef(overrides: Partial<ConnectDef> = {}): ConnectDef {
    return {
        service: 'tracearr',
        name: 'Tracearr',
        method: 'form',
        fields: [],
        autoImportMinutes: 60,
        connection: null,
        errorKey: 'connection_tracearr',
        ...overrides,
    };
}

/** An account held, reading fine, that imports only when asked. */
export function connectionCard(overrides: Partial<ConnectionCard> = {}): ConnectionCard {
    return {
        id: 7,
        service: 'tracearr',
        account: 'alex',
        status: 'active',
        autoImport: false,
        lastImportedAt: null,
        lastError: null,
        ...overrides,
    };
}

/** One address a media server posts to, enabled, nothing received yet. */
export function webhookEndpoint(overrides: Partial<WebhookEndpointData> = {}): WebhookEndpointData {
    return {
        id: 3,
        label: null,
        enabled: true,
        serverUsername: null,
        url: 'https://tracker.example.com/webhooks/3',
        loopback: false,
        lastReceivedAt: null,
        lastError: null,
        deliveries: [],
        ...overrides,
    };
}

/** A media server that reports plays through webhooks, as the integrations page lists it. */
export function scrobbleSource(overrides: Partial<ScrobbleSourceData> = {}): ScrobbleSourceData {
    return {
        code: 'jellyfin',
        name: 'Jellyfin',
        description: 'What you finish on your Jellyfin server.',
        notice: null,
        instructions: [],
        canTest: false,
        endpointLimit: 3,
        labelMax: 60,
        usernameMax: 100,
        endpoints: [],
        ...overrides,
    };
}

/** What a test may say about a title's page; the rest stays empty. */
export type MediaDetailsFields<E extends object = object> = Partial<Omit<MediaDetails<E>, 'extra'>> & { extra?: Partial<MediaDetails<E>['extra']> };

/**
 * A title's page as the server sends it: the card's fields plus everything a
 * page draws, all empty. `E` is what the type's provider keeps in `extra`.
 */
export function mediaDetails<E extends object = object>(overrides: MediaDetailsFields<E> = {}): MediaDetails<E> {
    const { extra, ...fields } = overrides;

    return {
        ...mediaSummary(),
        tagline: null,
        overview: null,
        runtime: null,
        genres: [],
        status: null,
        originalLanguage: null,
        certification: null,
        certifications: [],
        releases: [],
        platformReleases: [],
        keywords: [],
        externalLinks: {},
        children: [],
        cast: [],
        crew: [],
        videos: [],
        backdrops: [],
        posters: [],
        logos: [],
        related: [],
        similar: [],
        rankings: [],
        ...fields,
        // Every key of a type's extras is optional, but TypeScript cannot see that through the generic `E`.
        extra: { ...extra } as MediaDetails<E>['extra'],
    };
}

/** A show on the Up Next shelf: its next episode, the first of ten, nothing watched yet. */
export function upNextEntry(overrides: Partial<UpNextEntry> = {}): UpNextEntry {
    return {
        show: mediaSummary({ type: 'show', ref: '95396', title: 'Severance' }),
        episode: mediaSummary({ type: 'episode', ref: '95396:1:1', title: 'Good News About Hell', number: 1, extra: { seasonNumber: 1 } }),
        poster: null,
        badge: null,
        closes: null,
        watchedEpisodes: 0,
        skippedEpisodes: 0,
        airedEpisodes: 10,
        remainingEpisodes: 10,
        remainingMinutes: 500,
        watchedMinutes: 0,
        position: 1,
        segments: [],
        ...overrides,
    };
}

/** A video of a title: an official YouTube trailer unless the test says otherwise. */
export function video(overrides: Partial<VideoData> = {}): VideoData {
    return { key: 'trailer', site: 'YouTube', type: 'Trailer', name: 'Trailer', official: true, publishedAt: null, ...overrides };
}

/** A user's profile as the user pages head it: Alex, public, nothing filled in. */
export function profile(overrides: Partial<ProfileData> = {}): ProfileData {
    return { id: 1, name: 'Alex', username: 'alex', bio: null, avatar: null, isPrivate: false, memberSince: null, ...overrides };
}

/** A finished run of a background task: an import from Trakt that went through, this morning. */
export function taskRun(overrides: Partial<TaskRunItem> = {}): TaskRunItem {
    return {
        id: 1,
        name: 'import-trakt',
        label: 'Import from Trakt.tv',
        status: 'success',
        summary: 'Processed 3 entries.',
        errors: [],
        details: [],
        queuedAt: '2026-10-10T11:00:00+00:00',
        finishedAt: '2026-10-10T11:01:00+00:00',
        ...overrides,
    };
}
