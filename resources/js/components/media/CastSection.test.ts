import CastSection from '@/components/media/CastSection.vue';
import type { CastPerson } from '@/lib/credits';
import { AXE_TIMEOUT, expectAccessible } from '@/test/axe';
import { buttonNamed, screen } from '@/test/dom';
import { credit } from '@/test/factories';
import type { CollectionCredit, CreditData } from '@/types/generated';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { transChoice } from 'laravel-vue-i18n';
import { afterEach, describe, expect, it } from 'vitest';

const showCredit = (overrides: Partial<CreditData> = {}): CreditData =>
    credit({ episodeCount: 62, roles: [{ role: 'Walter White', episodeCount: 62 }], ...overrides });

const sagaCredit = (overrides: Partial<CollectionCredit> = {}): CollectionCredit => ({
    personRef: '6384',
    provider: 'tmdb',
    name: 'Keanu Reeves',
    profilePath: null,
    department: 'acting',
    roles: [{ role: 'Neo' }, { role: 'Thomas Anderson' }],
    titleCount: 4,
    ...overrides,
});

// The tile's lines under the portrait: the name, the role, the caption.
function tileLines(wrapper: ReturnType<typeof mount>): string[] {
    return wrapper.findAll('.cast-scroll a > div:not(:first-child)').map((line) => line.text());
}

describe('the cast strip', () => {
    it("says in how many episodes a show's actor appears", () => {
        const wrapper = mount(CastSection, { props: { cast: [showCredit()], crew: [] } });

        expect(tileLines(wrapper)).toEqual(['Bryan Cranston', 'Walter White', '62 episodes']);
    });

    it("says nothing under a film's actor, who has no episode count", () => {
        const wrapper = mount(CastSection, { props: { cast: [showCredit({ episodeCount: null, roles: [] })], crew: [] } });

        expect(tileLines(wrapper)).toEqual(['Bryan Cranston', 'Walter White']);
    });

    it("takes the page's own caption: a collection says in how many films, with every character", () => {
        const wrapper = mount(CastSection, {
            props: {
                cast: [sagaCredit()],
                crew: [],
                // mount() does not infer the component's credit type from its props.
                caption: ((credit: CollectionCredit) => transChoice('common.count_movie', credit.titleCount)) as (credit: CastPerson) => string,
            },
        });

        expect(tileLines(wrapper)).toEqual(['Keanu Reeves', 'Neo / Thomas Anderson', '4 movies']);
    });

    it('is not there without a cast', () => {
        expect(
            mount(CastSection, { props: { cast: [], crew: [] } })
                .find('section')
                .exists(),
        ).toBe(false);
    });
});

describe('the full list', () => {
    let mounted: VueWrapper | null = null;

    // The dialog renders into the body, so each test takes its own away.
    afterEach(() => {
        mounted?.unmount();
        mounted = null;
    });

    const CAST = [
        showCredit(),
        credit({ personRef: '84497', name: 'Aaron Paul', episodeCount: 62, roles: [{ role: 'Jesse Pinkman', episodeCount: 62 }] }),
    ];
    const CREW = [
        credit({ personRef: '66633', name: 'Vince Gilligan', department: 'directing', role: 'Director', roles: [] }),
        credit({ personRef: '66634', name: 'Peter Gould', department: 'writing', role: 'Writer', roles: [] }),
        credit({ personRef: '66633', name: 'Vince Gilligan', department: 'writing', role: 'Writer', roles: [] }),
    ];

    async function open(cast: CreditData[] = CAST, crew: CreditData[] = CREW): Promise<void> {
        mounted = mount(CastSection, { props: { cast, crew }, attachTo: document.body });
        await buttonNamed(mounted, 'See all cast & crew →').trigger('click');
        await flushPromises();
    }

    const tabs = () =>
        screen()
            .findAll('button[aria-pressed]')
            .map((tab) => tab.text());
    const people = () =>
        screen()
            .findAll('[role="dialog"] a')
            .map((person) => person.text());

    it('opens on the cast, with a tab for each crew department, each counting its people', async () => {
        await open();

        expect(tabs()).toEqual(['Cast (2)', 'Directing (1)', 'Writing (2)']);
        expect(people()).toEqual(['Bryan CranstonWalter White62 episodes', 'Aaron PaulJesse Pinkman62 episodes']);
    });

    it('lists a department with each job its people held', async () => {
        await open();

        await buttonNamed(screen(), 'Writing (2)').trigger('click');

        expect(people()).toEqual(['Peter GouldWriter', 'Vince GilliganWriter']);
    });

    it('has nothing axe finds wrong', { timeout: AXE_TIMEOUT }, async () => {
        const cast = [
            showCredit({ profilePath: '/bryan.jpg' }),
            credit({
                personRef: '84497',
                name: 'Aaron Paul',
                profilePath: '/aaron.jpg',
                episodeCount: 62,
                roles: [{ role: 'Jesse Pinkman', episodeCount: 62 }],
            }),
            credit({
                personRef: '1',
                name: 'Evan Peters',
                episodeCount: 25,
                roles: [
                    { role: 'Tate Langdon', episodeCount: 12 },
                    { role: 'Kit Walker', episodeCount: 13 },
                ],
            }),
        ];
        const wrapper = mount(CastSection, { props: { cast, crew: CREW }, attachTo: document.body });
        mounted = wrapper;

        await expectAccessible(wrapper);

        await buttonNamed(wrapper, 'See all cast & crew →').trigger('click');
        await flushPromises();

        await expectAccessible(screen().get('[role="dialog"]'));
    });

    it('gives each character a person played its own episode count', async () => {
        const evan = credit({
            personRef: '1',
            name: 'Evan Peters',
            episodeCount: 50,
            roles: [
                { role: 'Tate Langdon', episodeCount: 12 },
                { role: 'Kit Walker', episodeCount: 13 },
            ],
        });

        await open([evan], []);

        expect(people()).toEqual(['Evan PetersTate Langdon12 episodesKit Walker13 episodes']);
    });
});
