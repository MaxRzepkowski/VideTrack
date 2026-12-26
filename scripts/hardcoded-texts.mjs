// Text a user reads, written into the front instead of a lang file: in a
// template (plain, in a readable attribute, or as a literal bound there) and in
// code (a phrase, or a word given to a field a reader sees). A single word
// elsewhere in code (`ref('Loading')`) passes: it looks like any key or code.
// Used by ui-rules.mjs.
import { parse } from '@vue/compiler-sfc';
import ts from 'typescript';

/** What stays the same in every language, listed here once. */
const SAME_IN_EVERY_LANGUAGE = new Set([
    'VideTrack',
    // The key's name on the keyboard.
    'Esc',
    // Sample values, not words.
    'email@example.com',
    'Authorization: Bearer <token>',
    'https://discord.com/api/webhooks/…',
    // Each language named in itself, so a reader finds their own.
    'English',
    'Polski',
    // The licence's own name.
    'GNU AGPL-3.0',
]);

/** A provider's own words, compared with in code and never shown. */
const PROVIDER_WORDS = new Set(['Behind the Scenes']);

/** Files whose code lists brand names, which no language translates. */
const BRAND_NAMES = new Set([
    'resources/js/components/media/game/GameStoresSection.vue',
    'resources/js/lib/browsers.ts',
    'resources/js/lib/serviceGlyphs.ts',
]);

/** Attributes, props and fields of an object whose value a reader sees, and every other label and title (`rate-label`, `similarTitle`). */
const SAYS_TEXT = /^(?:label|title|subtitle|heading|caption|hint|message|description|placeholder|failure|none|alt)$|(?:-l|L)abel$|(?:-t|T)itle$/;

/** Two letters in a row, unless they name a token (`var(--color-line)`). */
const isWord = (text) => /\p{L}{2,}/u.test(text) && !/^var\(--/.test(text) && !SAME_IN_EVERY_LANGUAGE.has(text.trim());

const isPhrase = (text) => /^\s*\p{Lu}[\p{L}'’-]*[\s,]+\p{L}{2,}/u.test(text) && isWord(text) && !PROVIDER_WORDS.has(text);

const parseCode = (code) => ts.createSourceFile('front.ts', code, ts.ScriptTarget.Latest, true);

/** The pieces of text a string or a template literal is made of. */
function piecesOf(node) {
    if (ts.isStringLiteralLike(node)) {
        return [node.text];
    }

    return ts.isTemplateExpression(node) ? [node.head.text, ...node.templateSpans.map((span) => span.literal.text)] : [];
}

/** The texts an expression can come to, down its branches; what it hands a call or compares with is not among them. */
function resultsOf(node) {
    if (ts.isParenthesizedExpression(node) || ts.isAsExpression(node)) {
        return resultsOf(node.expression);
    }

    if (ts.isArrowFunction(node)) {
        return ts.isBlock(node.body) ? [] : resultsOf(node.body);
    }

    if (ts.isConditionalExpression(node)) {
        return [...resultsOf(node.whenTrue), ...resultsOf(node.whenFalse)];
    }

    if (ts.isBinaryExpression(node)) {
        switch (node.operatorToken.kind) {
            case ts.SyntaxKind.PlusToken:
            case ts.SyntaxKind.BarBarToken:
            case ts.SyntaxKind.QuestionQuestionToken:
                return [...resultsOf(node.left), ...resultsOf(node.right)];
            case ts.SyntaxKind.AmpersandAmpersandToken:
                return resultsOf(node.right);
            default:
                return [];
        }
    }

    // A template literal says its own pieces and whatever its placeholders come to.
    return [...piecesOf(node), ...(ts.isTemplateExpression(node) ? node.templateSpans.flatMap((span) => resultsOf(span.expression)) : [])];
}

/** The words an expression of a template puts on the page. */
function wordsBound(expression) {
    const [statement] = parseCode(`(${expression})`).statements;

    return statement && ts.isExpressionStatement(statement) ? resultsOf(statement.expression).filter(isWord) : [];
}

function inTemplate(ast) {
    const problems = [];
    const report = (node, text, how) => problems.push({ line: node.loc.start.line, why: `${text} written into the template — ${how}` });

    const visit = (node) => {
        if (node.type === 2 && isWord(node.content)) {
            report(node, `text "${node.content.trim()}"`, 'name it in lang/{pl,en}/*.php');
        }

        if (node.type === 5) {
            wordsBound(node.content.content).forEach((text) => report(node, `text "${text}"`, 'name it in lang/{pl,en}/*.php'));
        }

        for (const prop of node.props ?? []) {
            if (prop.type === 6 && SAYS_TEXT.test(prop.name) && prop.value && isWord(prop.value.content)) {
                report(prop, `${prop.name}="${prop.value.content}"`, 'bind it to trans()');
            }

            const speaks =
                prop.type === 7 && (['tooltip', 'text'].includes(prop.name) || (prop.name === 'bind' && SAYS_TEXT.test(prop.arg?.content)));

            if (speaks && prop.exp) {
                wordsBound(prop.exp.content).forEach((text) => report(prop, `${prop.rawName} with "${text}"`, 'take it from trans()'));
            } else if (prop.type === 7 && prop.exp) {
                // A handler or an object bound whole is code of its own.
                const code = prop.exp.content;

                problems.push(...inCode(/^\s*\{/.test(code) ? `(${code})` : code, prop.loc.start.line));
            }
        }

        (node.children ?? []).forEach(visit);
    };

    visit(ast);

    return problems;
}

/** Literals that are no text for a reader: a module's name, a type, a key, an error for the log, a provider's words in a set. */
function speaksToNoReader(node) {
    return (
        ts.isImportDeclaration(node) ||
        ts.isExportDeclaration(node) ||
        ts.isLiteralTypeNode(node) ||
        (ts.isNewExpression(node) && /^(Set|\w*Error)$/.test(node.expression.getText()))
    );
}

function inCode(code, firstLine) {
    const source = parseCode(code);
    const problems = new Map();

    // A phrase given to a field is met twice, as the field's value and as a phrase.
    const report = (node, text) => {
        const line = firstLine + source.getLineAndCharacterOfPosition(node.getStart()).line;

        problems.set(`${line} ${text}`, {
            line,
            why: `text "${text.trim()}" written into the code — name it in lang/{pl,en}/*.php`,
        });
    };

    const visit = (node) => {
        if (speaksToNoReader(node)) {
            return;
        }

        if (ts.isPropertyAssignment(node)) {
            if (SAYS_TEXT.test(node.name.text)) {
                resultsOf(node.initializer)
                    .filter(isWord)
                    .forEach((text) => report(node, text));
            }

            visit(node.initializer);

            return;
        }

        piecesOf(node)
            .filter(isPhrase)
            .forEach((text) => report(node, text));
        node.forEachChild(visit);
    };

    visit(source);

    return [...problems.values()];
}

/** Every such text in one file of the front, as `{ line, why }`; the tests' own data says whatever it likes. */
export function hardcodedTexts(source, file) {
    if (file.startsWith('resources/js/test/')) {
        return [];
    }

    const listsBrands = BRAND_NAMES.has(file);

    if (!file.endsWith('.vue')) {
        return listsBrands ? [] : inCode(source, 1);
    }

    const { descriptor } = parse(source);
    const scripts = listsBrands ? [] : [descriptor.script, descriptor.scriptSetup].filter((block) => block !== null);

    return [
        ...(descriptor.template?.ast ? inTemplate(descriptor.template.ast) : []),
        ...scripts.flatMap((block) => inCode(block.content, block.loc.start.line)),
    ];
}
