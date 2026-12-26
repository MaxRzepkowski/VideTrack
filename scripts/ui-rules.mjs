// The UI bans (dots, dashes, small uppercase, colours by token…) checked over the front's
// source. Prints every violation as file:line and fails when any is not on
// the exception list below. Run: node scripts/ui-rules.mjs
import { parse } from '@vue/compiler-sfc';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { hardcodedTexts } from './hardcoded-texts.mjs';

const ROOT = new URL('..', import.meta.url).pathname;
const SOURCE = join(ROOT, 'resources/js');

/**
 * Known violations, each with the reason it is there: "rule|file". The
 * list only shrinks; new code never joins it.
 */
const EXCEPTIONS = new Set([]);

const PAINTS = '(?<![\\w-])(?:[a-z-]+:)*(?:bg|text|border|ring|fill|stroke|from|to|via|outline|divide|decoration|shadow|placeholder|accent|caret)';

const NAMED_WHITE_OR_BLACK = new RegExp(`${PAINTS}-(?:white|black)(?![\\w-])`);

// A hash is a colour as a value (`: #fff`, `="#fff"`), not in an entity
// (`&#8211;`), an anchor (`href="#add"`, `url(#fade)`) or a selector (`#add {`);
// white and black count as a value too.
const LITERAL_COLOUR =
    /(?<!&|\w|url\(["']?|href=["'])#(?:[0-9a-fA-F]{8}|[0-9a-fA-F]{6}|[0-9a-fA-F]{3,4})(?![\w-]|\s*\{)|\b(?:rgb|hsl|oklch)a?\([^)]*\)?|(?<=[\w-]:\s*|\b(?:solid|dashed|dotted)\s+|(?:fill|stroke|color)=["'])(?:white|black)(?=\s*(?:[;"'}!,)]|$))/g;

// `from-${x}` and `to-${x}` stay out: they name a field's two ends as readily as a gradient's.
const BUILT_COLOUR = new RegExp(`${PAINTS.replace('from|to|via|', '')}-(?:[a-z][a-z-]*-)?\\$\\{|--color-[\\w-]*\\$\\{`);

const PALETTE = 'slate|gray|zinc|neutral|stone|red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose';

const RULES = [
    {
        id: 'middle-dot',
        why: "'·' as a separator — use the hairline <span class=\"bg-line h-2 w-px\"> or '–' in a string",
        test: (line) => line.includes('·'),
    },
    {
        id: 'background-image',
        why: 'background-image cannot lazy-load — an absolutely positioned <img> with object-cover instead',
        test: (line) => /bg-\[url\(|backgroundImage|background-image\s*:/.test(line),
    },
    {
        id: 'tiny-uppercase',
        why: 'small uppercase labels — text-sm minimum, normal case',
        test: (line) => /\buppercase\b/.test(line) && /\btext-(xs|\[(9|10|11|12)px\])/.test(line),
    },
    {
        id: 'palette-colour',
        why: 'a Tailwind palette colour — colours come from the tokens in resources/css/app.css',
        test: (line) =>
            new RegExp(`\\b(bg|text|border|ring|fill|stroke|from|to|via|outline|divide|decoration|accent|caret)-(${PALETTE})-\\d{2,3}\\b`).test(line),
    },
    {
        // White and black are tokens by role (on-photo,
        // on-accent, scrim, highlight, paper), never by name or as a literal.
        id: 'literal-colour',
        why: 'white, black or a literal colour — use a role token from resources/css/app.css (on-photo, on-accent, scrim, highlight, paper)',
        test: (line) => NAMED_WHITE_OR_BLACK.test(line) || line.search(LITERAL_COLOUR) !== -1,
    },
    {
        // Tailwind keeps a class or a colour token only where it sees it named in full; one put
        // together at runtime compiles to nothing. A development server that saw the full name once
        // keeps it until it restarts, so the page looks right there and wrong in a build.
        id: 'built-colour-name',
        why: 'a colour class or token named at runtime (`bg-${x}`, `var(--color-${x})`) — write each name out in full',
        test: (line) => BUILT_COLOUR.test(line),
    },
    {
        // app.css defines no second palette, so these names would compile to
        // nothing.
        id: 'shadcn-colour',
        why: 'a shadcn colour name (background, foreground, card, muted…) — the tokens in resources/css/app.css instead',
        test: (line) =>
            /(?<![\w-])(bg|text|border|ring|ring-offset|fill|stroke|from|to|via|outline|divide)-(background|foreground|card|muted|muted-foreground|accent|input|primary|secondary|popover|destructive|ring)(?![\w-])/.test(
                line,
            ),
    },
];

/**
 * Places where a dot is the established sign, or the thing itself: the file
 * and what the element holds. Anywhere else it is a marker.
 */
const ESTABLISHED_DOTS = [
    // The unread mark on a notification's row.
    ['resources/js/components/notifications/NotificationRow.vue', '!item.readAt'],
    // The red "live" mark of an event on the air.
    ['resources/js/components/events/LiveBadge.vue', 'bg-live'],
    // The legend of a chart that draws each title as a dot of this colour.
    ['resources/js/components/statistics/ReleaseChart.vue', 'ratingColor('],
];

const SMALL = '(1|1\\.5|2|2\\.5|3)(?![\\w.])';
const SMALL_CIRCLE = [new RegExp(`\\bsize-${SMALL}`), new RegExp(`(?=.*\\bh-${SMALL})(?=.*\\bw-${SMALL})`, 's')];

const DOT = 'a coloured dot as a marker — a type takes its glyph from mediaTypeMeta(), a separator is the hairline';

const isDot = (classes, colouredByStyle = false) =>
    /\brounded-full\b/.test(classes) &&
    (colouredByStyle || /\bbg-(?!line\b|transparent\b)/.test(classes)) &&
    SMALL_CIRCLE.some((size) => size.test(classes));

/** The same marker as classes kept in code, a line at a time. */
const dotsInCode = (code, firstLine) => code.split('\n').flatMap((line, index) => (isDot(line) ? [{ line: firstLine + index, why: DOT }] : []));

/** A small filled circle as a type or status marker, read off the whole element: its classes may span lines and its colour may be a style. */
function colouredDots(source, file) {
    if (!file.endsWith('.vue')) {
        return dotsInCode(source, 1);
    }

    const { descriptor } = parse(source);
    const problems = [descriptor.script, descriptor.scriptSetup]
        .filter((block) => block !== null)
        .flatMap((block) => dotsInCode(block.content, block.loc.start.line));
    const written = (node, name) =>
        (node.props ?? [])
            .map((prop) => (prop.type === 6 ? prop.name === name && prop.value?.content : prop.arg?.content === name && prop.exp?.content) || '')
            .join(' ');

    const visit = (node) => {
        if (
            isDot(written(node, 'class'), /background/.test(written(node, 'style'))) &&
            !ESTABLISHED_DOTS.some(([place, holds]) => place === file && node.loc.source.includes(holds))
        ) {
            problems.push({ line: node.loc.start.line, why: DOT });
        }

        (node.children ?? []).forEach(visit);
    };

    if (descriptor.template?.ast) {
        visit(descriptor.template.ast);
    }

    return problems;
}

/** Every <img> tag needs alt, width, height and loading (CLS and lazy loading). */
function imageProblems(source) {
    const problems = [];

    for (const match of source.matchAll(/<img\b[^>]*>/gs)) {
        const tag = match[0];
        const missing = ['alt', 'width', 'height', 'loading'].filter((attribute) => !new RegExp(`(^|\\s)(:|v-bind:)?${attribute}=`).test(tag));

        if (missing.length > 0) {
            problems.push({ line: source.slice(0, match.index).split('\n').length, why: `<img> without ${missing.join(', ')}` });
        }
    }

    return problems;
}

function files(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);

        if (statSync(path).isDirectory()) {
            return path.endsWith('components/ui') ? [] : files(path);
        }

        return /\.(vue|ts)$/.test(name) && !name.endsWith('.test.ts') ? [path] : [];
    });
}

const violations = [];

for (const path of files(SOURCE)) {
    const file = relative(ROOT, path);
    const source = readFileSync(path, 'utf8');

    source.split('\n').forEach((line, index) => {
        for (const rule of RULES) {
            if (rule.test(line)) {
                violations.push({ rule: rule.id, file, line: index + 1, why: rule.why });
            }
        }
    });

    for (const problem of imageProblems(source)) {
        violations.push({ rule: 'img-attributes', file, ...problem });
    }

    for (const problem of hardcodedTexts(source, file)) {
        violations.push({ rule: 'hardcoded-text', file, ...problem });
    }

    for (const problem of colouredDots(source, file)) {
        violations.push({ rule: 'coloured-dot', file, ...problem });
    }
}

// The stylesheet names the colours, so a literal belongs to a token's own line
// there and nowhere else. A page drawn without the stylesheet (an error, the
// health check) cannot read a token and repeats its value instead.
const STYLESHEET = 'resources/css/app.css';
const VIEWS = 'resources/views';

// A quoted string is stepped over, so the `/*` of a glob opens no comment.
const withoutComments = (source) =>
    source.replace(/(?<=@(?:source|import) )'[^'\n]*'|\/\*.*?\*\/|\{\{--.*?--\}\}/gs, (found) =>
        found.startsWith("'") ? found : found.replace(/[^\n]/g, ''),
    );

const stylesheet = withoutComments(readFileSync(join(ROOT, STYLESHEET), 'utf8'));
const tokenValues = new Set([...stylesheet.matchAll(/^\s*--color-[\w-]+:\s*(#[0-9a-fA-F]{6});/gm)].map(([, value]) => value.toLowerCase()));

const isToken = (file, line, colour) => (file === STYLESHEET ? /^\s*--[\w-]+:/.test(line) : tokenValues.has(colour.toLowerCase()));

const sheets = [STYLESHEET, ...readdirSync(join(ROOT, VIEWS), { recursive: true }).map((name) => join(VIEWS, name))].filter((file) =>
    /\.(css|blade\.php)$/.test(file),
);

for (const file of sheets) {
    withoutComments(readFileSync(join(ROOT, file), 'utf8'))
        .split('\n')
        .forEach((line, index) => {
            const at = { file, line: index + 1 };

            for (const rule of RULES.filter((candidate) => candidate.id !== 'literal-colour' && candidate.test(line))) {
                violations.push({ rule: rule.id, ...at, why: rule.why });
            }

            if (NAMED_WHITE_OR_BLACK.test(line)) {
                violations.push({
                    rule: 'literal-colour',
                    ...at,
                    why: 'white or black by name — use a role token (on-photo, on-accent, scrim, highlight, paper)',
                });
            }

            for (const [colour] of line.matchAll(LITERAL_COLOUR)) {
                if (!isToken(file, line, colour)) {
                    violations.push({
                        rule: 'literal-colour',
                        ...at,
                        why: `${colour} — a colour is a token of ${STYLESHEET}, repeated by its value only in a view drawn without it`,
                    });
                }
            }

            if (/text-transform:\s*uppercase/.test(line)) {
                violations.push({ rule: 'tiny-uppercase', ...at, why: 'uppercase set in a stylesheet — normal case' });
            }
        });
}

// A sentence a user reads takes a colon, a comma or the en dash, never the em
// dash. Laravel's own groups are the framework's wording, not ours.
const FRAMEWORK_GROUPS = new Set(['auth', 'pagination', 'passwords', 'validation']);

const LOCALES = readdirSync(join(ROOT, 'lang')).filter((name) => statSync(join(ROOT, 'lang', name)).isDirectory());

for (const locale of LOCALES) {
    const dir = join(ROOT, 'lang', locale);

    for (const name of readdirSync(dir).filter((file) => file.endsWith('.php') && !FRAMEWORK_GROUPS.has(file.replace(/\.php$/, '')))) {
        const file = relative(ROOT, join(dir, name));

        readFileSync(join(dir, name), 'utf8')
            .split('\n')
            .forEach((line, index) => {
                if (/=>\s*'.*—/.test(line)) {
                    violations.push({ rule: 'em-dash', file, line: index + 1, why: "'—' in a UI text: a colon, a comma or '–' instead" });
                }
            });
    }
}

const unexpected = violations.filter((violation) => !EXCEPTIONS.has(`${violation.rule}|${violation.file}`));

for (const violation of unexpected) {
    console.log(`${violation.file}:${violation.line}  [${violation.rule}] ${violation.why}`);
}

const stale = [...EXCEPTIONS].filter((key) => !violations.some((violation) => `${violation.rule}|${violation.file}` === key));

for (const key of stale) {
    console.log(`fixed, remove from EXCEPTIONS: ${key}`);
}

if (unexpected.length > 0 || stale.length > 0) {
    console.log(`\n${unexpected.length} UI rule violation(s), ${stale.length} stale exception(s).`);
    process.exit(1);
}

console.log('UI rules hold.');
