/**
 * The app's frame, drawn as nothing but what it holds: a page test reads the
 * page, not the header, menus and modals the layout mounts around it.
 */
export const appLayoutStub = { template: '<div><slot /></div>' };

/**
 * A title's page in a shallow mount: its layout drawn for real, so the parts
 * the page hands to its slots are there to read, inside the stubbed frame.
 */
export const titlePageStubs = { TitlePageLayout: false, AppLayout: appLayoutStub };

/** A settings page: the app's frame and the settings frame inside it, both drawn as what they hold. */
export const settingsPageStubs = { AppLayout: appLayoutStub, SettingsLayout: appLayoutStub };

/** Inertia's `<Link>` as the plain link it renders, its address on it: no visit, nothing to wire. */
export const linkStub = { props: ['href'], template: '<a :href="href"><slot /></a>' };
