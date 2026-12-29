import Preferences from '@/pages/settings/Preferences.vue';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { useMediaTypes, userPreferences } from '@/test/factories';
import { setPageProps } from '@/test/page';
import { settingsPageStubs } from '@/test/stubs';
import type { MatureContentOption } from '@/types/generated';
import { router } from '@inertiajs/vue3';
import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

function page(timezone: string | null, matureContent: MatureContentOption[] = [], watchApp: string | null = null) {
    setPageProps({
        auth: {
            user: {
                id: 1,
                name: 'Ada Example',
                username: 'ada',
                email: 'test@example.com',
                bio: null,
                is_private: false,
                locale: 'en',
                avatar: null,
                preferences: userPreferences({ timezone, watch_app: watchApp }),
            },
        },
    });

    return mount(Preferences, {
        props: { regions: { PL: 'Poland' }, defaultRegion: 'PL', matureContent, watchApps: { 'app-one': 'App One', 'app-two': 'App Two' } },
        global: { stubs: { ...settingsPageStubs } },
    });
}

const zoneValues = (wrapper: ReturnType<typeof page>) =>
    wrapper
        .find('select#timezone')
        .findAll('option')
        .map((option) => option.attributes('value'));

describe('Preferences', () => {
    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        // The runtime lists some four hundred zones, each the same kind of option: two tell axe as much, in a
        // fraction of the time.
        vi.spyOn(Intl, 'supportedValuesOf').mockReturnValue(['Europe/Warsaw', 'America/New_York']);
        useMediaTypes();
        const matureContent: MatureContentOption[] = [
            { provider: 'films', types: ['movie', 'show'], levels: ['suggestive', 'adult'], level: 'suggestive' },
            { provider: 'comics', types: ['manga'], levels: ['safe', 'suggestive', 'adult'], level: 'safe' },
        ];

        await expectAccessible(page('Europe/Warsaw', matureContent, 'app-one'));
    });

    it('keeps a saved zone the browser does not list, so saving again does not drop it', () => {
        vi.spyOn(Intl, 'supportedValuesOf').mockReturnValue(['Europe/Warsaw', 'America/New_York']);

        expect(zoneValues(page('UTC'))).toEqual(['', 'UTC', 'Europe/Warsaw', 'America/New_York']);
        expect(zoneValues(page('Europe/Warsaw'))).toEqual(['', 'Europe/Warsaw', 'America/New_York']);
    });

    it('offers each choice the server knows, by its own value', () => {
        const values = (id: string) =>
            page(null)
                .find(`select#${id}`)
                .findAll('option')
                .map((option) => option.attributes('value'));

        expect(values('time_format')).toEqual(['auto', '24', '12']);
        expect(values('week_start')).toEqual(['auto', 'monday', 'sunday']);
        expect(values('up-next-sort')).toEqual(['activity', 'remaining', 'released', 'title']);
    });

    it('sets which image an episode shows on the calendar and on the countdowns, each on its own', async () => {
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => undefined);
        vi.spyOn(Intl, 'supportedValuesOf').mockReturnValue(['Europe/Warsaw']);
        const wrapper = page(null);

        expect((wrapper.find('select#calendar_episode_image').element as HTMLSelectElement).value).toBe('backdrop');

        await wrapper.find('select#countdown_episode_image').setValue('still');
        await wrapper.find('form').trigger('submit');

        expect(visit.mock.lastCall?.[1]).toMatchObject({ data: { calendar_episode_image: 'backdrop', countdown_episode_image: 'still' } });
    });

    it('shows issue covers by default and submits the choice of series covers', async () => {
        useMediaTypes();
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => undefined);
        vi.spyOn(Intl, 'supportedValuesOf').mockReturnValue(['Europe/Warsaw']);
        const wrapper = page(null);
        const choice = wrapper.get<HTMLSelectElement>('#reading-cover');
        expect(choice.element.value).toBe('issue');
        await choice.setValue('series');
        await wrapper.find('form').trigger('submit');
        expect(visit.mock.lastCall?.[1]).toMatchObject({ data: { reading_cover: 'series' } });
    });

    it('refreshes the earlier dashboard on Back after saving, and keeps the saved settings fresh on Forward', async () => {
        useMediaTypes();
        window.sessionStorage.clear();
        const remember = vi.spyOn(router, 'remember').mockImplementation(() => undefined);
        const reload = vi.spyOn(router, 'reload').mockImplementation((options) => options?.onFinish?.({} as never));
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => undefined);
        const wrapper = page(null);
        await wrapper.get('#reading-cover').setValue('series');
        await wrapper.get('form').trigger('submit');
        expect(remember).not.toHaveBeenCalled();
        await visit.mock.lastCall?.[1]?.onSuccess?.({} as never);
        expect(remember).toHaveBeenCalledWith(1, 'libraryWrites');

        for (const libraryWrites of [0, 1]) {
            const detail = { type: 'history', page: { rememberedState: { libraryWrites } } };
            document.dispatchEvent(new CustomEvent('inertia:navigate', { detail }));
            await flushPromises();
        }
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('leaves out the cover choice when no type has issues', () => {
        useMediaTypes([]);
        expect(page(null).find('#reading-cover').exists()).toBe(false);
    });

    it('asks the reading pace of each type that is read, starting from the saved one', () => {
        useMediaTypes();
        const wrapper = page(null);

        expect((wrapper.find('input#reading_pace_pages').element as HTMLInputElement).value).toBe('50');
        expect(wrapper.find('input#reading_pace_chapters').exists()).toBe(true);
        expect(wrapper.find('input#reading_pace_issues').exists()).toBe(true);
        expect(wrapper.text()).toContain('pages per hour');
    });

    it('names each reading pace above its field', () => {
        useMediaTypes();
        const label = page(null).find('label[for="reading_pace_pages"]');

        expect(label.text()).toBe('Books');
        expect(label.find('svg').attributes('aria-hidden')).toBe('true');
    });

    it('reads the reading pace with its unit, not as a bare number', () => {
        useMediaTypes();
        const wrapper = page(null);
        const unit = wrapper.find('input#reading_pace_pages').attributes('aria-describedby');

        expect(wrapper.find(`#${unit}`).text()).toBe('pages per hour');
    });

    it('sets how far each provider goes, among the levels it tells apart, and sends them together', async () => {
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => undefined);
        useMediaTypes();
        const wrapper = page(null, [
            { provider: 'films', types: ['movie', 'show'], levels: ['suggestive', 'adult'], level: 'suggestive' },
            { provider: 'comics', types: ['manga'], levels: ['safe', 'suggestive', 'adult'], level: 'safe' },
        ]);
        const levels = (id: string) =>
            wrapper
                .find(`select#${id}`)
                .findAll('option')
                .map((option) => option.attributes('value'));

        expect(wrapper.text()).toContain('Adult content');
        expect(levels('mature-films')).toEqual(['suggestive', 'adult']);
        expect(levels('mature-comics')).toEqual(['safe', 'suggestive', 'adult']);
        expect(wrapper.find('select#mature-comics').text()).toContain('Hide suggestive and adult titles');

        await wrapper.find('select#mature-films').setValue('adult');
        await wrapper.find('form').trigger('submit');

        expect(visit.mock.lastCall?.[1]).toMatchObject({ data: { mature_content: { films: 'adult', comics: 'safe' } } });
    });

    it('keeps the play button off until an app is picked, and sends the one picked', async () => {
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => undefined);
        const wrapper = page(null);
        const select = wrapper.find('select#watch-app');

        expect(select.findAll('option').map((option) => option.text())).toEqual(['Off', 'App One', 'App Two']);
        expect((select.element as HTMLSelectElement).value).toBe('');

        await select.setValue('app-two');
        await wrapper.find('form').trigger('submit');

        expect(visit.mock.lastCall?.[1]).toMatchObject({ data: { watch_app: 'app-two' } });
    });

    it('shows the app picked before', () => {
        expect((page(null, [], 'app-one').find('select#watch-app').element as HTMLSelectElement).value).toBe('app-one');
    });

    it('leaves the adult content card out where no provider files adult material', () => {
        expect(page(null).text()).not.toContain('Adult content');
    });
});
